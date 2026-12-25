<?php
/**
 * Sarung Santri Store - API Gudang & Multi-Lokasi Stok
 *
 * Endpoints:
 *  - GET  ?action=stocks           -> Daftar saldo (warehouse_qty, shelf_qty, reserved_qty, ecommerce_available_qty, pos_available_qty, status)
 *  - GET  ?action=movements        -> Riwayat mutasi / kartu stok (append-only)
 *  - GET  ?action=low_stock_count  -> Jumlah stok kritis untuk badge
 *  - POST action=receipts          -> Barang masuk ke WAREHOUSE
 *  - POST action=transfers         -> Transfer dua arah (TO_SHELF | TO_WAREHOUSE) + idempotency_key
 *  - POST action=adjustments       -> Opname / penyesuaian / rusak di lokasi spesifik
 */
require_once __DIR__ . '/../config/app.php';

if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Silakan login terlebih dahulu.'], 401);
}

$db = Database::conn();
ensureWarehouseSchema($db);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$locMap = getLocationMap($db);
$whId    = (int)($locMap['WAREHOUSE'] ?? 0);
$shelfId = (int)($locMap['STORE_SHELF'] ?? 0);
$dmgId   = (int)($locMap['DAMAGED'] ?? 0);

// =============================================
// GET ENDPOINTS
// =============================================
if ($method === 'GET') {
    if (!isOwner() && !hasPermission('menu_gudang') && !hasPermission('action_view_stock') && !hasPermission('menu_pos')) {
        jsonResponse(['success' => false, 'message' => 'Akses ditolak.'], 403);
    }

    $action = $_GET['action'] ?? 'stocks';

    if ($action === 'low_stock_count') {
        jsonResponse(['success' => true, 'count' => getWarehouseLowStockCount($db)]);
    }

    if ($action === 'stocks') {
        $search    = sanitize($_GET['search'] ?? '');
        $productId = (int)($_GET['product_id'] ?? 0);
        $statusF   = sanitize($_GET['status'] ?? '');
        $limit     = min(500, max(1, (int)($_GET['limit'] ?? 200)));

        $where = "WHERE p.is_active = 1 AND pv.is_active = 1";
        $params = [$whId, $shelfId, $dmgId];

        if ($productId > 0) {
            $where .= " AND pv.product_id = ?";
            $params[] = $productId;
        }
        if ($search !== '') {
            $where .= " AND (p.name LIKE ? OR p.sku LIKE ? OR pv.sku LIKE ? OR pv.variation_name LIKE ?)";
            $like = "%$search%";
            array_push($params, $like, $like, $like, $like);
        }

        $stmt = $db->prepare("
            SELECT
                pv.id AS variation_id,
                pv.product_id,
                p.name AS product_name,
                p.sku AS product_sku,
                pv.variation_name,
                pv.sku AS variation_sku,
                c.name AS category_name,
                COALESCE(ib_w.quantity, 0) AS warehouse_qty,
                COALESCE(ib_w.reserved_ecommerce_qty, 0) AS warehouse_reserved,
                COALESCE(ib_s.quantity, 0) AS shelf_qty,
                COALESCE(ib_s.reserved_ecommerce_qty, 0) AS shelf_reserved,
                COALESCE(ib_d.quantity, 0) AS damaged_qty,
                COALESCE(ib_s.min_stock, pv.min_stock, 5) AS min_stock
            FROM product_variations pv
            JOIN products p ON p.id = pv.product_id
            LEFT JOIN categories c ON c.id = p.category_id
            LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = ?
            LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = ?
            LEFT JOIN inventory_balances ib_d ON ib_d.product_variation_id = pv.id AND ib_d.location_id = ?
            $where
            ORDER BY p.name ASC, pv.variation_name ASC
            LIMIT $limit
        ");
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $whQty   = (int)$r['warehouse_qty'];
            $shQty   = (int)$r['shelf_qty'];
            $dmQty   = (int)$r['damaged_qty'];
            $resQty  = (int)$r['warehouse_reserved'] + (int)$r['shelf_reserved'];
            $posAv   = max(0, $shQty - (int)$r['shelf_reserved']);
            $ecomAv  = max(0, ($whQty + $shQty) - $resQty);
            $minStk  = (int)$r['min_stock'];

            if ($shQty <= 0 && $whQty <= 0) {
                $status = 'EMPTY';
            } elseif ($shQty <= $minStk || ($shQty + $whQty) <= $minStk) {
                $status = 'CRITICAL';
            } else {
                $status = 'OK';
            }

            if ($statusF === 'critical' && $status !== 'CRITICAL') continue;
            if ($statusF === 'empty' && $status !== 'EMPTY') continue;
            if ($statusF === 'low' && !in_array($status, ['CRITICAL', 'EMPTY'], true)) continue;
            if ($statusF === 'ok' && $status !== 'OK') continue;

            $rows[] = [
                'variation_id'            => (int)$r['variation_id'],
                'product_id'              => (int)$r['product_id'],
                'product_name'            => $r['product_name'],
                'product_sku'             => $r['product_sku'],
                'variation_name'          => $r['variation_name'],
                'variation_sku'           => $r['variation_sku'],
                'category_name'           => $r['category_name'],
                'warehouse_qty'           => $whQty,
                'shelf_qty'               => $shQty,
                'damaged_qty'             => $dmQty,
                'warehouse_reserved'      => (int)$r['warehouse_reserved'],
                'shelf_reserved'          => (int)$r['shelf_reserved'],
                'reserved_qty'            => $resQty,
                'total_sellable_qty'      => $whQty + $shQty,
                'pos_available_qty'       => $posAv,
                'ecommerce_available_qty' => $ecomAv,
                'min_stock'               => $minStk,
                'status'                  => $status,
            ];
        }
        jsonResponse(['success' => true, 'data' => $rows]);
    }

    if ($action === 'movements') {
        $varId    = (int)($_GET['variation_id'] ?? 0);
        $locCode  = strtoupper(sanitize($_GET['location'] ?? ''));
        $mvType   = strtoupper(sanitize($_GET['type'] ?? ''));
        $dateFrom = sanitize($_GET['date_from'] ?? '');
        $dateTo   = sanitize($_GET['date_to'] ?? '');
        $limit    = min(500, max(1, (int)($_GET['limit'] ?? 150)));

        $where = "WHERE 1=1";
        $params = [];
        if ($varId > 0) {
            $where .= " AND sm.product_variation_id = ?";
            $params[] = $varId;
        }
        if ($locCode !== '' && isset($locMap[$locCode])) {
            $lid = $locMap[$locCode];
            $where .= " AND (sm.source_location_id = ? OR sm.destination_location_id = ?)";
            $params[] = $lid;
            $params[] = $lid;
        }
        if ($mvType !== '') {
            $where .= " AND sm.movement_type = ?";
            $params[] = $mvType;
        }
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where .= " AND DATE(sm.created_at) >= ?";
            $params[] = $dateFrom;
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where .= " AND DATE(sm.created_at) <= ?";
            $params[] = $dateTo;
        }

        $stmt = $db->prepare("
            SELECT
                sm.*,
                p.name AS product_name,
                pv.variation_name,
                pv.sku AS variation_sku,
                ls.code AS source_code,
                ls.name AS source_name,
                ld.code AS dest_code,
                ld.name AS dest_name,
                u.full_name AS actor_name
            FROM stock_movements sm
            JOIN products p ON p.id = sm.product_id
            JOIN product_variations pv ON pv.id = sm.product_variation_id
            LEFT JOIN locations ls ON ls.id = sm.source_location_id
            LEFT JOIN locations ld ON ld.id = sm.destination_location_id
            LEFT JOIN users u ON u.id = sm.created_by
            $where
            ORDER BY sm.created_at DESC, sm.id DESC
            LIMIT $limit
        ");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    jsonResponse(['success' => false, 'message' => 'Aksi GET tidak dikenal.'], 400);
}

// =============================================
// POST ENDPOINTS (RBAC: Pemilik, Admin, Gudang)
// =============================================
if ($method === 'POST') {
    if (!isOwner() && !hasPermission('menu_gudang')) {
        jsonResponse(['success' => false, 'message' => 'Akses ditolak: hanya Admin / Staf Gudang yang dapat mengubah stok gudang.'], 403);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $action   = $input['action'] ?? ($_GET['action'] ?? '');
    $userId   = (int)($_SESSION['user_id'] ?? 0);
    $idemKey  = $input['idempotency_key'] ?? ($_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? null);
    $refCode  = sanitize($input['reference_code'] ?? '');
    $notes    = sanitize($input['notes'] ?? '');

    try {
        if ($action === 'receipts') {
            $items = $input['items'] ?? [];
            if (!is_array($items) || empty($items)) {
                throw new Exception('Daftar item barang masuk wajib diisi.');
            }
            if ($refCode === '') {
                $refCode = 'WH-IN-' . date('Ymd-His');
            }
            $locCode = strtoupper(sanitize($input['location'] ?? 'WAREHOUSE'));
            $res = warehouseReceipt($db, $items, $refCode, $userId, $notes, $idemKey, $locCode);
            logActivity('Barang Masuk', 'Gudang', "Ref: {$refCode}, " . count($items) . ' item');
            jsonResponse($res);
        }

        if ($action === 'transfers') {
            $direction = strtoupper(sanitize($input['direction'] ?? ''));
            $items = $input['items'] ?? [];
            if (!is_array($items) || empty($items)) {
                throw new Exception('Daftar item transfer wajib diisi.');
            }
            if ($refCode === '') {
                $prefix = ($direction === 'TO_WAREHOUSE') ? 'TRF-WH-' : 'TRF-SH-';
                $refCode = $prefix . date('Ymd-His');
            }
            $res = warehouseTransfer($db, $direction, $items, $refCode, $userId, $notes, $idemKey);
            logActivity('Transfer Stok', 'Gudang', "Arah: {$direction}, Ref: {$refCode}");
            jsonResponse($res);
        }

        if ($action === 'adjustments') {
            $varId    = (int)($input['variation_id'] ?? 0);
            $locCode  = strtoupper(sanitize($input['location'] ?? 'WAREHOUSE'));
            $physQty  = isset($input['physical_qty']) ? (int)$input['physical_qty'] : -1;
            $mvType   = strtoupper(sanitize($input['movement_type'] ?? 'ADJUSTMENT'));
            if (!in_array($mvType, ['ADJUSTMENT', 'RETURN'], true)) {
                $mvType = 'ADJUSTMENT';
            }
            if ($varId <= 0 || $physQty < 0) {
                throw new Exception('Varian produk dan jumlah fisik (>= 0) wajib diisi.');
            }
            if ($refCode === '') {
                $refCode = 'ADJ-' . date('Ymd-His');
            }
            $res = warehouseAdjust($db, $varId, $locCode, $physQty, $refCode, $userId, $notes, $idemKey, $mvType);
            logActivity('Penyesuaian Stok', 'Gudang', "Lokasi: {$locCode}, Var #{$varId}, Fisik: {$physQty}");
            jsonResponse($res);
        }

        jsonResponse(['success' => false, 'message' => 'Aksi POST tidak dikenal.'], 400);
    } catch (Exception $e) {
        jsonResponse(['success' => false, 'message' => $e->getMessage()], 400);
    }
}

jsonResponse(['success' => false, 'message' => 'Method tidak didukung.'], 405);
