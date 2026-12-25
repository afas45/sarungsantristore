<?php
/**
 * Sarung Santri Store - Menu Gudang (Multi-Lokasi & Transfer Dua Arah)
 *
 * Aturan stok:
 *  - Kasir (POS) : hanya memotong Rak Toko (STORE_SHELF - reserved Rak)
 *  - E-Commerce  : gabungan Rak Toko + Gudang - reservasi E-Commerce
 *  - Transfer    : dua arah (WAREHOUSE <-> STORE_SHELF) dengan FOR UPDATE + idempotency key
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin', 'Gudang']);

$db = Database::conn();
ensureWarehouseSchema($db);

$pageTitle = 'Gudang & Stok';
$breadcrumbs = [['label' => 'Inventaris'], ['label' => 'Gudang']];

$locMap  = getLocationMap($db);
$whId    = (int)($locMap['WAREHOUSE'] ?? 0);
$shelfId = (int)($locMap['STORE_SHELF'] ?? 0);
$dmgId   = (int)($locMap['DAMAGED'] ?? 0);

// =============================================
// HANDLE POST ACTIONS (via service layer)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $userId   = (int)($_SESSION['user_id'] ?? 0);
    $idemKey  = trim($_POST['idempotency_key'] ?? '');
    $refCode  = sanitize($_POST['reference_code'] ?? '');
    $notes    = sanitize($_POST['notes'] ?? '');
    $retTab   = sanitize($_POST['return_tab'] ?? 'stocks');

    try {
        if ($action === 'transfer') {
            $direction = strtoupper(sanitize($_POST['direction'] ?? 'TO_SHELF'));
            $varIds    = $_POST['variation_id'] ?? [];
            $qtys      = $_POST['qty'] ?? [];
            $itemsMap  = [];
            foreach ($varIds as $i => $vid) {
                $vid = (int)$vid;
                $q   = (int)($qtys[$i] ?? 0);
                if ($vid > 0 && $q > 0) {
                    $itemsMap[$vid] = ($itemsMap[$vid] ?? 0) + $q;
                }
            }
            $items = [];
            foreach ($itemsMap as $vid => $q) {
                $items[] = ['variation_id' => $vid, 'qty' => $q];
            }
            if (empty($items)) {
                throw new Exception('Pilih minimal 1 varian dengan jumlah transfer lebih dari 0.');
            }
            if ($refCode === '') {
                $refCode = ($direction === 'TO_WAREHOUSE' ? 'TRF-WH-' : 'TRF-SH-') . date('Ymd-His');
            }
            $res = warehouseTransfer($db, $direction, $items, $refCode, $userId, $notes, $idemKey ?: null);
            if (!empty($res['duplicate'])) {
                flashMessage('info', 'Transfer ini sudah pernah diproses sebelumnya (idempotency check).');
            } else {
                flashMessage('success', $res['message'] . " (Ref: {$refCode})");
                logActivity('Transfer Stok', 'Gudang', "Arah: $direction, Ref: $refCode");
            }
            redirect(BASE_URL . '/admin/warehouse.php?tab=transfer');
        }

        if ($action === 'receipt') {
            $varIds = $_POST['variation_id'] ?? [];
            $qtys   = $_POST['qty'] ?? [];
            $items  = [];
            foreach ($varIds as $i => $vid) {
                $vid = (int)$vid;
                $q   = (int)($qtys[$i] ?? 0);
                if ($vid > 0 && $q > 0) {
                    $items[] = ['variation_id' => $vid, 'qty' => $q];
                }
            }
            if ($refCode === '') {
                $refCode = 'WH-IN-' . date('Ymd-His');
            }
            $res = warehouseReceipt($db, $items, $refCode, $userId, $notes, $idemKey ?: null, 'WAREHOUSE');
            if (!empty($res['duplicate'])) {
                flashMessage('info', 'Barang masuk ini sudah pernah dicatat sebelumnya (idempotency check).');
            } else {
                flashMessage('success', $res['message'] . " (Ref: {$refCode})");
                logActivity('Barang Masuk', 'Gudang', "Ref: $refCode");
            }
            redirect(BASE_URL . '/admin/warehouse.php?tab=receipt');
        }

        if ($action === 'ajax_update_min_stock') {
            header('Content-Type: application/json; charset=utf-8');
            $varId    = (int)($_POST['variation_id'] ?? 0);
            $minStock = max(0, (int)($_POST['min_stock'] ?? 0));
            if ($varId <= 0) {
                echo json_encode(['success' => false, 'message' => 'ID varian tidak valid.']);
                exit;
            }
            ensureVariationBalances($db, $varId);
            $db->prepare("UPDATE product_variations SET min_stock = ? WHERE id = ?")
               ->execute([$minStock, $varId]);
            $db->prepare("UPDATE inventory_balances SET min_stock = ? WHERE product_variation_id = ? AND location_id IN (?, ?)")
               ->execute([$minStock, $varId, $whId, $shelfId]);

            $bd = getVariationStockBreakdown($db, $varId);
            $shelfQty = (int)$bd['shelf_qty'];
            $whQty    = (int)$bd['warehouse_qty'];
            $totQty   = $shelfQty + $whQty;
            if ($shelfQty <= 0 && $whQty <= 0) {
                $status = 'EMPTY';
            } elseif ($shelfQty <= $minStock || $totQty <= $minStock) {
                $status = 'CRITICAL';
            } else {
                $status = 'OK';
            }

            // Hitung ulang total kritis/habis untuk KPI & chip filter
            $critCount = (int)$db->query("
                SELECT COUNT(*) FROM (
                    SELECT pv.id
                    FROM product_variations pv
                    JOIN products p ON p.id = pv.product_id
                    LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = $whId
                    LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = $shelfId
                    WHERE p.is_active = 1 AND pv.is_active = 1
                      AND (
                          (COALESCE(ib_s.quantity, 0) <= 0 AND COALESCE(ib_w.quantity, 0) <= 0)
                          OR COALESCE(ib_s.quantity, 0) <= COALESCE(ib_s.min_stock, pv.min_stock, 5)
                          OR (COALESCE(ib_s.quantity, 0) + COALESCE(ib_w.quantity, 0)) <= COALESCE(ib_s.min_stock, pv.min_stock, 5)
                      )
                ) t
            ")->fetchColumn();

            logActivity('Edit Min Stok', 'Gudang', "Var #$varId, Min. Stok: $minStock");
            echo json_encode([
                'success'        => true,
                'variation_id'   => $varId,
                'min_stock'      => $minStock,
                'status'         => $status,
                'critical_count' => $critCount,
                'message'        => "Min. stok disimpan ({$minStock}).",
            ]);
            exit;
        }

        if ($action === 'adjust') {
            $varId    = (int)($_POST['variation_id'] ?? 0);
            $locCode  = strtoupper(sanitize($_POST['location'] ?? 'WAREHOUSE'));
            $physQty  = (int)($_POST['physical_qty'] ?? 0);
            $mvType   = strtoupper(sanitize($_POST['movement_type'] ?? 'ADJUSTMENT'));
            if (!in_array($mvType, ['ADJUSTMENT', 'RETURN'], true)) $mvType = 'ADJUSTMENT';
            if ($refCode === '') {
                $refCode = 'ADJ-' . date('Ymd-His');
            }
            $res = warehouseAdjust($db, $varId, $locCode, $physQty, $refCode, $userId, $notes, $idemKey ?: null, $mvType);
            if (!empty($res['duplicate'])) {
                flashMessage('info', 'Penyesuaian stok ini sudah pernah diproses sebelumnya.');
            } else {
                flashMessage('success', $res['message']);
                logActivity('Opname Lokasi', 'Gudang', "Lokasi: $locCode, Var #$varId, Fisik: $physQty");
            }
            redirect(BASE_URL . '/admin/warehouse.php?tab=adjust');
        }
    } catch (Exception $e) {
        if (($_POST['action'] ?? '') === 'ajax_update_min_stock') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        flashMessage('error', $e->getMessage());
        redirect(BASE_URL . '/admin/warehouse.php?tab=' . urlencode($retTab));
    }
}

// =============================================
// FILTERS & TAB
// =============================================
$activeTab = $_GET['tab'] ?? 'stocks';
if (!in_array($activeTab, ['stocks', 'transfer', 'receipt', 'adjust', 'movements'], true)) {
    $activeTab = 'stocks';
}
$search     = sanitize($_GET['search'] ?? '');
$statusF    = sanitize($_GET['status'] ?? '');
$mvLocation = strtoupper(sanitize($_GET['mv_location'] ?? ''));
$mvType     = strtoupper(sanitize($_GET['mv_type'] ?? ''));
$mvVarId    = (int)($_GET['mv_var_id'] ?? 0);

// Fetch all active variations with stock breakdown & thumbnails
$allVars = $db->query("
    SELECT
        pv.id AS variation_id,
        pv.product_id,
        p.name AS product_name,
        p.sku AS product_sku,
        p.image AS product_image,
        pv.variation_name,
        pv.sku AS variation_sku,
        pv.image AS var_image,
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
    LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = $whId
    LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = $shelfId
    LEFT JOIN inventory_balances ib_d ON ib_d.product_variation_id = pv.id AND ib_d.location_id = $dmgId
    WHERE p.is_active = 1 AND pv.is_active = 1
    ORDER BY p.name ASC, pv.variation_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$totals = [
    'warehouse' => 0,
    'shelf'     => 0,
    'damaged'   => 0,
    'reserved'  => 0,
    'ecom_avail'=> 0,
    'critical'  => 0,
];
$filteredStocks = [];
foreach ($allVars as &$r) {
    $r['warehouse_qty']      = (int)$r['warehouse_qty'];
    $r['shelf_qty']          = (int)$r['shelf_qty'];
    $r['damaged_qty']        = (int)$r['damaged_qty'];
    $r['warehouse_reserved'] = (int)$r['warehouse_reserved'];
    $r['shelf_reserved']     = (int)$r['shelf_reserved'];
    $r['reserved_qty']       = $r['warehouse_reserved'] + $r['shelf_reserved'];
    $r['total_sellable']     = $r['warehouse_qty'] + $r['shelf_qty'];
    $r['pos_available']      = max(0, $r['shelf_qty'] - $r['shelf_reserved']);
    $r['ecom_available']     = max(0, $r['total_sellable'] - $r['reserved_qty']);
    $r['min_stock']          = (int)$r['min_stock'];
    $r['display_name']       = $r['product_name'] . (!empty($r['variation_name']) ? ' - ' . $r['variation_name'] : '');
    $r['thumb']              = !empty($r['var_image']) ? $r['var_image'] : ($r['product_image'] ?? '');

    if ($r['shelf_qty'] <= 0 && $r['warehouse_qty'] <= 0) {
        $r['status'] = 'EMPTY';
    } elseif ($r['shelf_qty'] <= $r['min_stock'] || $r['total_sellable'] <= $r['min_stock']) {
        $r['status'] = 'CRITICAL';
    } else {
        $r['status'] = 'OK';
    }

    $totals['warehouse']  += $r['warehouse_qty'];
    $totals['shelf']      += $r['shelf_qty'];
    $totals['damaged']    += $r['damaged_qty'];
    $totals['reserved']   += $r['reserved_qty'];
    $totals['ecom_avail'] += $r['ecom_available'];
    if ($r['status'] !== 'OK') $totals['critical']++;

    if ($search !== '' && mb_stripos($r['display_name'] . ' ' . $r['variation_sku'] . ' ' . $r['product_sku'] . ' ' . ($r['category_name'] ?? ''), $search) === false) continue;
    if ($statusF === 'critical' && $r['status'] !== 'CRITICAL') continue;
    if ($statusF === 'empty' && $r['status'] !== 'EMPTY') continue;
    if ($statusF === 'low' && $r['status'] === 'OK') continue;
    if ($statusF === 'ok' && $r['status'] !== 'OK') continue;
    $filteredStocks[] = $r;
}
unset($r);

// Export CSV saldo stok gudang
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=stok_gudang_' . date('Ymd_His') . '.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['SKU', 'Produk', 'Varian', 'Kategori', 'Stok Gudang', 'Stok Rak Toko', 'Total (Rak+Gudang)', 'Min. Stok', 'Reservasi E-Com', 'Tersedia POS (Rak)', 'Tersedia E-Com', 'Rusak/Retur', 'Status']);
    foreach ($filteredStocks as $r) {
        fputcsv($out, [
            $r['variation_sku'],
            $r['product_name'],
            $r['variation_name'] ?: '-',
            $r['category_name'] ?: '-',
            $r['warehouse_qty'],
            $r['shelf_qty'],
            $r['total_sellable'],
            $r['min_stock'],
            $r['reserved_qty'],
            $r['pos_available'],
            $r['ecom_available'],
            $r['damaged_qty'],
            $r['status'],
        ]);
    }
    fclose($out);
    exit;
}

// Fetch movements log (only when viewing movements tab)
$movements = [];
if ($activeTab === 'movements') {
    $mvWhere = "WHERE 1=1";
    $mvParams = [];
    if ($mvVarId > 0) {
        $mvWhere .= " AND sm.product_variation_id = ?";
        $mvParams[] = $mvVarId;
    }
    if ($mvLocation !== '' && isset($locMap[$mvLocation])) {
        $lid = $locMap[$mvLocation];
        $mvWhere .= " AND (sm.source_location_id = ? OR sm.destination_location_id = ?)";
        $mvParams[] = $lid;
        $mvParams[] = $lid;
    }
    if ($mvType !== '') {
        $mvWhere .= " AND sm.movement_type = ?";
        $mvParams[] = $mvType;
    }
    $mvStmt = $db->prepare("
        SELECT sm.*, p.name AS product_name, pv.variation_name, pv.sku AS variation_sku,
               ls.name AS source_name, ld.name AS dest_name, u.full_name AS actor_name
        FROM stock_movements sm
        JOIN products p ON p.id = sm.product_id
        JOIN product_variations pv ON pv.id = sm.product_variation_id
        LEFT JOIN locations ls ON ls.id = sm.source_location_id
        LEFT JOIN locations ld ON ld.id = sm.destination_location_id
        LEFT JOIN users u ON u.id = sm.created_by
        $mvWhere
        ORDER BY sm.created_at DESC, sm.id DESC
        LIMIT 200
    ");
    $mvStmt->execute($mvParams);
    $movements = $mvStmt->fetchAll(PDO::FETCH_ASSOC);
}

$movementLabels = [
    'PURCHASE_IN'           => ['label' => 'Barang Masuk',     'bg' => '#dcfce7', 'color' => '#166534', 'icon' => 'package-plus'],
    'TRANSFER_TO_SHELF'     => ['label' => 'Gudang → Rak',     'bg' => '#dbeafe', 'color' => '#1d4ed8', 'icon' => 'arrow-right-circle'],
    'TRANSFER_TO_WAREHOUSE' => ['label' => 'Rak → Gudang',     'bg' => '#e0e7ff', 'color' => '#4338ca', 'icon' => 'arrow-left-circle'],
    'POS_SALE_OUT'          => ['label' => 'Keluar POS',       'bg' => '#fee2e2', 'color' => '#b91c1c', 'icon' => 'shopping-cart'],
    'ECOM_RESERVE'          => ['label' => 'Reservasi E-Com',  'bg' => '#fef3c7', 'color' => '#b45309', 'icon' => 'clock'],
    'ECOM_RELEASE'          => ['label' => 'Batal Reservasi',  'bg' => '#f1f5f9', 'color' => '#334155', 'icon' => 'rotate-ccw'],
    'ECOM_FULFILL_OUT'      => ['label' => 'Kirim E-Com',      'bg' => '#ffedd5', 'color' => '#c2410c', 'icon' => 'truck'],
    'ADJUSTMENT'            => ['label' => 'Opname / Koreksi', 'bg' => '#f3e8ff', 'color' => '#7e22ce', 'icon' => 'clipboard-check'],
    'RETURN'                => ['label' => 'Retur',            'bg' => '#ccfbf1', 'color' => '#0f766e', 'icon' => 'corner-down-left'],
];

$formIdemKeyTransfer = 'trf-' . bin2hex(random_bytes(8));
$formIdemKeyReceipt  = 'rcp-' . bin2hex(random_bytes(8));
$formIdemKeyAdjust   = 'adj-' . bin2hex(random_bytes(8));

include INCLUDES_PATH . '/header.php';
?>

<style>
/* ===== WAREHOUSE — NATIVE ADMIN THEME ===== */
.wh-tabs {
    display: flex;
    align-items: center;
    gap: 4px;
    border-bottom: 1px solid var(--border-color);
    margin-bottom: 16px;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}
.wh-tabs::-webkit-scrollbar { height: 0; }
.wh-tab {
    position: relative;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 10px 14px 12px;
    font-size: 0.85rem;
    font-weight: 600;
    color: var(--gray-500);
    text-decoration: none;
    white-space: nowrap;
    transition: color 0.15s ease;
}
.wh-tab:hover { color: var(--primary-700); }
.wh-tab.active { color: var(--primary-700); }
.wh-tab.active::after {
    content: '';
    position: absolute;
    left: 8px;
    right: 8px;
    bottom: -1px;
    height: 2.5px;
    border-radius: 999px;
    background: var(--primary-600);
}
.wh-tab-count {
    font-size: 0.7rem;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 999px;
    background: var(--gray-100);
    color: var(--gray-600);
}
.wh-tab.active .wh-tab-count {
    background: var(--primary-50);
    color: var(--primary-700);
}

.wh-table-compact thead th {
    position: sticky;
    top: 0;
    z-index: 5;
    background: #fdf8f6;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
    padding: 10px 14px !important;
    font-size: 0.75rem;
    white-space: nowrap;
    vertical-align: middle;
}
.wh-table-compact tbody td {
    padding: 10px 14px !important;
    vertical-align: middle;
    font-size: 0.84rem;
}

.wh-prod {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 220px;
}
.wh-thumb {
    width: 40px;
    height: 40px;
    border-radius: 6px;
    object-fit: cover;
    border: 1px solid var(--gray-200);
    flex-shrink: 0;
    background: var(--gray-50);
}
.wh-thumb-ph {
    width: 40px;
    height: 40px;
    border-radius: 6px;
    background: var(--gray-100);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-400);
    flex-shrink: 0;
}
.wh-sku-code {
    font-family: var(--font-mono);
    font-size: 0.72rem;
    color: var(--gray-600);
    background: var(--gray-100);
    padding: 1px 6px;
    border-radius: 4px;
}
.wh-qty-wh    { background: #eff6ff; color: #1d4ed8; font-weight: 700; padding: 3px 9px; border-radius: 6px; font-size: 0.84rem; font-variant-numeric: tabular-nums; display: inline-block; min-width: 42px; }
.wh-qty-shelf { background: #f0fdf4; color: #15803d; font-weight: 700; padding: 3px 9px; border-radius: 6px; font-size: 0.84rem; font-variant-numeric: tabular-nums; display: inline-block; min-width: 42px; }
.wh-qty-zero  { background: var(--gray-100); color: var(--gray-400); font-weight: 600; padding: 3px 9px; border-radius: 6px; font-size: 0.84rem; font-variant-numeric: tabular-nums; display: inline-block; min-width: 42px; }

.wh-seg {
    display: inline-flex;
    background: var(--gray-100);
    border-radius: var(--border-radius-sm);
    padding: 3px;
    gap: 2px;
}
.wh-seg a {
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--gray-600);
    text-decoration: none;
    white-space: nowrap;
}
.wh-seg a:hover { color: var(--gray-900); }
.wh-seg a.active {
    background: #fff;
    color: var(--gray-900);
    box-shadow: var(--shadow-xs);
}
.wh-seg a.danger.active { color: var(--danger); }

.wh-split {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 310px;
    gap: 16px;
    align-items: start;
}
.wh-summary-card {
    position: sticky;
    top: 84px;
}
.wh-summary-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 0.84rem;
    color: var(--gray-600);
    padding: 8px 0;
    border-bottom: 1px dashed var(--border-color);
}
.wh-summary-row:last-of-type { border-bottom: none; }
.wh-summary-row strong {
    color: var(--gray-900);
    font-variant-numeric: tabular-nums;
}

.wh-dir-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
.wh-dir-btn {
    border: 1.5px solid var(--border-color);
    border-radius: var(--border-radius-sm);
    padding: 13px 15px;
    background: #fff;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 12px;
    text-align: left;
    transition: all 0.15s ease;
}
.wh-dir-btn:hover { border-color: var(--primary-400); background: var(--primary-50); }
.wh-dir-btn.active {
    border-color: var(--primary-600);
    background: #fdf8f6;
    box-shadow: 0 0 0 2px rgba(188, 57, 8, 0.12);
}
.wh-dir-icon {
    width: 36px;
    height: 36px;
    border-radius: 8px;
    background: var(--gray-100);
    color: var(--gray-600);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.wh-dir-btn.active .wh-dir-icon {
    background: var(--primary-600);
    color: #fff;
}
.wh-dir-name { font-weight: 700; font-size: 0.88rem; color: var(--gray-900); }
.wh-dir-hint { font-size: 0.74rem; color: var(--gray-500); margin-top: 1px; }

/* Full-Width Bulk Transfer Layout */
.wh-trf-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
}
.wh-trf-dir-switch {
    display: inline-flex;
    background: var(--gray-100);
    border: 1px solid var(--border-color);
    border-radius: 10px;
    padding: 3px;
    gap: 3px;
}
.wh-trf-dir-btn {
    border: none;
    background: transparent;
    color: var(--gray-600);
    padding: 8px 14px;
    border-radius: 7px;
    font-size: 0.82rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    cursor: pointer;
    white-space: nowrap;
    transition: all 0.15s ease;
}
.wh-trf-dir-btn:hover {
    color: var(--gray-900);
}
.wh-trf-dir-btn.active {
    background: var(--primary-600);
    color: #fff;
    box-shadow: var(--shadow-xs);
}
.wh-trf-toolbar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
}
.wh-trf-filters-left {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
    flex: 1;
    min-width: 240px;
}
.wh-trf-bulkbar {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    background: var(--gray-50);
    border: 1px solid var(--border-color);
    border-radius: var(--border-radius-sm);
    padding: 10px 14px;
}
.wh-trf-scroll {
    border: 1px solid var(--border-color);
    border-radius: var(--border-radius-sm);
    max-height: 520px;
    overflow: auto;
}
.wh-trf-table {
    margin: 0;
    width: 100%;
    font-size: 0.84rem;
}
.wh-trf-table thead th {
    position: sticky;
    top: 0;
    z-index: 4;
    background: #fdf8f6;
    box-shadow: 0 1px 2px rgba(0,0,0,0.05);
    padding: 11px 14px !important;
    font-size: 0.74rem;
    white-space: nowrap;
    vertical-align: middle;
}
.wh-trf-table tbody td {
    padding: 10px 14px !important;
    vertical-align: middle;
}
.wh-trf-table tbody tr.is-picked {
    background: #fffaf5;
}
.wh-trf-table tbody tr.is-invalid {
    background: #fef2f2;
}
.wh-trf-qty-wrap {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.wh-trf-qty-input {
    width: 72px;
    padding: 5px 8px !important;
    text-align: center;
    font-weight: 700;
    font-size: 0.84rem;
    font-variant-numeric: tabular-nums;
}
.wh-trf-max-btn {
    border: 1px solid var(--border-color);
    background: #fff;
    color: var(--primary-700);
    font-size: 0.71rem;
    font-weight: 700;
    padding: 6px 8px;
    border-radius: 6px;
    cursor: pointer;
    line-height: 1;
}
.wh-trf-max-btn:hover {
    background: var(--primary-50);
    border-color: var(--primary-500);
}
.wh-trf-footer {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 16px 20px;
}
.wh-trf-footer-grid {
    display: grid;
    grid-template-columns: minmax(180px, 1fr) minmax(200px, 1.4fr) auto;
    gap: 12px;
    align-items: end;
}
.wh-trf-submit-box {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    justify-content: flex-end;
}
.wh-trf-summary-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #fff;
    border: 1px solid var(--border-color);
    border-radius: 8px;
    padding: 8px 12px;
    font-size: 0.82rem;
    white-space: nowrap;
}
.wh-trf-cart {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    max-height: 120px;
    overflow-y: auto;
    padding: 8px 10px;
    border: 1px solid var(--border-color);
    border-radius: 8px;
    background: #fff;
}
.wh-trf-cart-item {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 9px;
    border-radius: 999px;
    border: 1px solid var(--border-color);
    background: #fdf8f6;
    font-size: 0.74rem;
    max-width: 260px;
}
.wh-trf-cart-del {
    border: none;
    background: none;
    color: var(--gray-400);
    cursor: pointer;
    font-size: 0.95rem;
    line-height: 1;
    padding: 0 2px;
}
.wh-trf-cart-del:hover { color: var(--danger); }

@media (max-width: 960px) {
    .wh-trf-footer-grid {
        grid-template-columns: 1fr 1fr;
    }
    .wh-trf-submit-box {
        grid-column: 1 / -1;
        justify-content: space-between;
    }
}
@media (max-width: 640px) {
    .wh-trf-dir-switch { width: 100%; }
    .wh-trf-dir-btn { flex: 1; justify-content: center; padding: 8px 8px; font-size: 0.76rem; }
    .wh-trf-footer-grid { grid-template-columns: 1fr; }
    .wh-trf-submit-box { width: 100%; }
    .wh-trf-submit-box .btn-primary { flex: 1; justify-content: center; }
}

.wh-rows-box {
    border: 1px solid var(--border-color);
    border-radius: var(--border-radius-sm);
    overflow: hidden;
    background: #fff;
}
.wh-row-item {
    padding: 12px 14px;
    border-bottom: 1px solid var(--border-color);
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.wh-row-item:last-child { border-bottom: none; }
.wh-row-main {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.wh-row-preview {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    font-size: 0.76rem;
    color: var(--gray-600);
    background: var(--gray-50);
    border-radius: 6px;
    padding: 6px 10px;
    font-variant-numeric: tabular-nums;
}
.wh-row-preview .sep { color: var(--gray-300); }
.wh-row-err { color: var(--danger); font-size: 0.74rem; font-weight: 700; }
.wh-icon-del {
    width: 34px;
    height: 34px;
    border-radius: 6px;
    border: 1px solid var(--border-color);
    background: #fff;
    color: var(--gray-400);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    flex-shrink: 0;
}
.wh-icon-del:hover { color: var(--danger); border-color: #fecaca; background: #fef2f2; }

@media (max-width: 1024px) {
    .wh-split { grid-template-columns: 1fr; }
    .wh-summary-card { position: static; }
}
@media (max-width: 768px) {
    .stats-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 10px !important; }
    .stats-grid .stat-card { padding: 12px 10px !important; flex-direction: column !important; align-items: flex-start !important; min-height: 110px !important; gap: 8px !important; border-radius: 12px !important; }
    .stats-grid .stat-icon { width: 36px !important; height: 36px !important; border-radius: 10px !important; margin: 0 0 2px 0 !important; }
    .stats-grid .stat-label { font-size: 0.72rem !important; }
    .stats-grid .stat-value { font-size: clamp(0.95rem, 3.6vw, 1.2rem) !important; }
    .stats-grid .stat-change { font-size: 0.65rem !important; }
    .wh-dir-grid { grid-template-columns: 1fr; }
}
</style>

<!-- Stats Overview (Seragam dengan Monitor Stok & Dashboard) -->
<div class="stats-grid" style="margin-bottom: 20px;">
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="warehouse" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Stok Gudang</div>
            <div class="stat-value"><?= number_format($totals['warehouse']) ?></div>
            <div class="stat-change">unit tersimpan</div>
        </div>
    </div>

    <div class="stat-card info">
        <div class="stat-icon info">
            <i data-lucide="store" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Stok Rak Toko</div>
            <div class="stat-value"><?= number_format($totals['shelf']) ?></div>
            <div class="stat-change">siap di Kasir</div>
        </div>
    </div>

    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="shopping-bag" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Tersedia E-Com</div>
            <div class="stat-value"><?= number_format($totals['ecom_avail']) ?></div>
            <div class="stat-change"><?= $totals['reserved'] > 0 ? number_format($totals['reserved']) . ' unit direservasi' : 'pcs real-time' ?></div>
        </div>
    </div>

    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="alert-circle" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Perlu Restock</div>
            <div class="stat-value" id="whCriticalStatVal"><?= number_format($totals['critical']) ?></div>
            <div class="stat-change">varian kritis / habis</div>
        </div>
    </div>
</div>

<!-- Tabs -->
<nav class="wh-tabs" aria-label="Navigasi Gudang">
    <a href="?tab=stocks" class="wh-tab <?= $activeTab === 'stocks' ? 'active' : '' ?>">
        <i data-lucide="boxes" style="width:15px;height:15px;"></i> Saldo Stok
        <span class="wh-tab-count"><?= count($allVars) ?></span>
    </a>
    <a href="?tab=transfer" class="wh-tab <?= $activeTab === 'transfer' ? 'active' : '' ?>">
        <i data-lucide="arrow-left-right" style="width:15px;height:15px;"></i> Transfer
    </a>
    <a href="?tab=receipt" class="wh-tab <?= $activeTab === 'receipt' ? 'active' : '' ?>">
        <i data-lucide="package-plus" style="width:15px;height:15px;"></i> Barang Masuk
    </a>
    <a href="?tab=adjust" class="wh-tab <?= $activeTab === 'adjust' ? 'active' : '' ?>">
        <i data-lucide="clipboard-check" style="width:15px;height:15px;"></i> Opname
    </a>
    <a href="?tab=movements" class="wh-tab <?= $activeTab === 'movements' ? 'active' : '' ?>">
        <i data-lucide="history" style="width:15px;height:15px;"></i> Mutasi
    </a>
</nav>

<?php if ($activeTab === 'stocks'): ?>
<!-- ========== TAB 1: SALDO STOK ========== -->
<div class="toolbar">
    <form method="GET" style="display:flex; gap:8px; align-items:center; flex:1; flex-wrap:wrap;">
        <input type="hidden" name="tab" value="stocks">
        <input type="hidden" name="status" value="<?= htmlspecialchars($statusF) ?>">
        <div class="search-box" style="flex:1; max-width:280px; margin-right:4px;">
            <svg class="search-icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
            </svg>
            <input type="text" name="search" class="form-control" placeholder="Cari produk, SKU, varian..." value="<?= htmlspecialchars($search) ?>">
        </div>
        <div class="wh-seg">
            <?php $sBase = '?tab=stocks&search=' . urlencode($search); ?>
            <a href="<?= $sBase ?>" class="<?= $statusF === '' ? 'active' : '' ?>">Semua</a>
            <a href="<?= $sBase ?>&status=low" class="danger <?= $statusF === 'low' ? 'active' : '' ?>">Kritis (<span id="whCriticalChipCount"><?= $totals['critical'] ?></span>)</a>
            <a href="<?= $sBase ?>&status=ok" class="<?= $statusF === 'ok' ? 'active' : '' ?>">Aman</a>
        </div>
    </form>
    <div class="filter-group">
        <?php if ($search || $statusF): ?>
            <a href="?tab=stocks" class="btn btn-ghost">✕ Reset</a>
        <?php endif; ?>
        <a href="?tab=stocks&search=<?= urlencode($search) ?>&status=<?= urlencode($statusF) ?>&export=csv" class="btn btn-outline" style="gap:6px; color:darkred; border-color:darkred;">
            <i data-lucide="download" style="width:15px;height:15px;"></i> Ekspor CSV
        </a>
        <a href="?tab=transfer" class="btn btn-primary" style="gap:6px;">
            <i data-lucide="arrow-left-right" style="width:15px;height:15px;"></i> Transfer Stok
        </a>
    </div>
</div>

<div class="card">
    <div class="table-responsive">
        <?php if (empty($filteredStocks)): ?>
        <div style="padding:56px 20px; text-align:center; color:var(--gray-400);">
            <i data-lucide="package-search" style="width:36px;height:36px;margin-bottom:10px;opacity:0.5;"></i>
            <div style="font-weight:600; color:var(--gray-700); margin-bottom:4px;">Tidak ada data produk</div>
            <div style="font-size:0.84rem;">Coba ubah kata kunci pencarian atau filter status.</div>
        </div>
        <?php else: ?>
        <table class="table wh-table-compact" style="margin:0;">
            <thead>
                <tr>
                    <th>Produk</th>
                    <th style="text-align:center; width:100px;">Gudang</th>
                    <th style="text-align:center; width:100px;">Rak Toko</th>
                    <th style="text-align:center; width:100px;">Total</th>
                    <th style="text-align:center; width:105px;">Min. Stok</th>
                    <th style="text-align:center; width:100px;">Status</th>
                    <th style="text-align:right; width:140px;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filteredStocks as $row): ?>
                    <tr>
                        <td>
                            <div class="wh-prod">
                                <?php if (!empty($row['thumb'])): ?>
                                    <img src="<?= BASE_URL . '/' . htmlspecialchars($row['thumb']) ?>" class="wh-thumb" alt="" loading="lazy">
                                <?php else: ?>
                                    <div class="wh-thumb-ph"><i data-lucide="package" style="width:18px;height:18px;"></i></div>
                                <?php endif; ?>
                                <div style="min-width:0;">
                                    <div style="font-weight:700; color:var(--gray-900); line-height:1.25;"><?= htmlspecialchars($row['product_name']) ?></div>
                                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; font-size:0.74rem; color:var(--gray-500); margin-top:2px;">
                                        <span><?= htmlspecialchars($row['variation_name'] ?: 'Default') ?></span>
                                        <span class="wh-sku-code"><?= htmlspecialchars($row['variation_sku']) ?></span>
                                        <?php if ($row['damaged_qty'] > 0): ?>
                                            <span class="badge badge-danger" style="font-size:0.65rem; padding:1px 6px;">Rusak: <?= $row['damaged_qty'] ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <span class="<?= $row['warehouse_qty'] > 0 ? 'wh-qty-wh' : 'wh-qty-zero' ?>"><?= number_format($row['warehouse_qty']) ?></span>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <span class="<?= $row['shelf_qty'] > 0 ? 'wh-qty-shelf' : 'wh-qty-zero' ?>"><?= number_format($row['shelf_qty']) ?></span>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <div style="font-weight:800; color:var(--gray-900); font-variant-numeric:tabular-nums;"><?= number_format($row['total_sellable']) ?> pcs</div>
                            <?php if ($row['reserved_qty'] > 0): ?>
                                <div style="font-size:0.69rem; font-weight:600; color:#b45309;"><?= $row['reserved_qty'] ?> direservasi</div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <div style="display:inline-flex; align-items:center; gap:4px; justify-content:center;">
                                <input type="number"
                                       class="form-control wh-min-stock-input"
                                       min="0"
                                       value="<?= $row['min_stock'] ?>"
                                       data-var-id="<?= $row['variation_id'] ?>"
                                       data-orig="<?= $row['min_stock'] ?>"
                                       title="Ubah batas stok minimal lalu tekan Enter atau klik di luar"
                                       style="width:64px; padding:4px 6px; text-align:center; font-weight:700; font-size:0.82rem; font-variant-numeric:tabular-nums;"
                                       onchange="saveWhMinStock(this)"
                                       onkeydown="if(event.key==='Enter'){event.preventDefault(); this.blur();}">
                            </div>
                        </td>
                        <td style="text-align:center; white-space:nowrap;" id="whStatusCell_<?= $row['variation_id'] ?>">
                            <?php if ($row['status'] === 'EMPTY'): ?>
                                <span class="badge badge-danger">Habis</span>
                            <?php elseif ($row['status'] === 'CRITICAL'): ?>
                                <span class="badge badge-warning">Kritis</span>
                            <?php else: ?>
                                <span class="badge badge-success">Aman</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:right; white-space:nowrap;">
                            <div style="display:inline-flex; gap:4px; align-items:center;">
                                <a href="?tab=transfer&var_id=<?= $row['variation_id'] ?>" class="btn btn-sm btn-outline" style="gap:4px;">
                                    <i data-lucide="arrow-left-right" style="width:13px;height:13px;"></i> Transfer
                                </a>
                                <a href="?tab=movements&mv_var_id=<?= $row['variation_id'] ?>" class="btn btn-sm btn-ghost btn-icon" title="Riwayat Mutasi">
                                    <i data-lucide="history" style="width:15px;height:15px;"></i>
                                </a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <div class="card-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <div class="text-sm text-muted">Menampilkan <strong><?= count($filteredStocks) ?></strong> dari <strong><?= count($allVars) ?></strong> varian aktif</div>
        <div class="text-xs text-muted">Kasir hanya memotong <strong>Rak Toko</strong> · E-Commerce memakai <strong>Total − Reservasi</strong></div>
    </div>
</div>

<?php elseif ($activeTab === 'transfer'): ?>
<!-- ========== TAB 2: TRANSFER STOK MASSAL (DUA ARAH) ========== -->
<?php
$trfProductList = [];
foreach ($allVars as $tv) {
    $pid = (int)$tv['product_id'];
    if (!isset($trfProductList[$pid])) {
        $trfProductList[$pid] = $tv['product_name'];
    }
}
asort($trfProductList);
?>
<form method="POST" id="formTransfer" onsubmit="return submitBulkTransfer(this);">
    <input type="hidden" name="action" value="transfer">
    <input type="hidden" name="return_tab" value="transfer">
    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars($formIdemKeyTransfer) ?>">
    <input type="hidden" name="direction" id="transferDirection" value="TO_SHELF">
    <div id="trfHiddenInputs"></div>

    <div class="card">
        <div class="card-header wh-trf-head">
            <div>
                <h3 class="card-title" style="margin:0;">Transfer Stok Massal</h3>
                <div class="text-xs text-muted" style="margin-top:2px;">Pindahkan stok dua arah antara Gudang dan Rak Toko secara langsung untuk banyak varian.</div>
            </div>
            <div class="wh-trf-dir-switch" role="group" aria-label="Arah Transfer">
                <button type="button" class="wh-trf-dir-btn active" data-dir="TO_SHELF" onclick="setTransferDirection('TO_SHELF')">
                    <i data-lucide="warehouse" style="width:14px;height:14px;"></i>
                    Gudang → Rak Toko
                </button>
                <button type="button" class="wh-trf-dir-btn" data-dir="TO_WAREHOUSE" onclick="setTransferDirection('TO_WAREHOUSE')">
                    <i data-lucide="store" style="width:14px;height:14px;"></i>
                    Rak Toko → Gudang
                </button>
            </div>
        </div>

        <div class="card-body" style="display:flex; flex-direction:column; gap:12px; padding:16px 20px;">
            <!-- Filter & Pencarian (1 baris lega) -->
            <div class="wh-trf-toolbar">
                <div class="wh-trf-filters-left">
                    <div class="search-box" style="flex:1; max-width:300px; min-width:180px; margin:0;">
                        <svg class="search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
                        </svg>
                        <input type="text" id="trfSearch" class="form-control" placeholder="Cari produk, SKU, varian..." oninput="renderBulkTransferTable()">
                    </div>
                    <select id="trfProductFilter" class="form-control" style="width:220px; max-width:100%;" onchange="renderBulkTransferTable()">
                        <option value="0">Semua Produk</option>
                        <?php foreach ($trfProductList as $pid => $pname): ?>
                            <option value="<?= $pid ?>"><?= htmlspecialchars($pname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="wh-seg" id="trfModeSeg">
                    <a href="javascript:void(0)" data-mode="has_stock" class="active" onclick="setTrfFilterMode('has_stock')">Ada Stok</a>
                    <a href="javascript:void(0)" data-mode="critical" class="danger" onclick="setTrfFilterMode('critical')">Rak Kritis</a>
                    <a href="javascript:void(0)" data-mode="picked" onclick="setTrfFilterMode('picked')">Dipilih (<span id="trfPickedChip">0</span>)</a>
                    <a href="javascript:void(0)" data-mode="all" onclick="setTrfFilterMode('all')">Semua</a>
                </div>
            </div>

            <!-- Baris Aksi Massal -->
            <div class="wh-trf-bulkbar">
                <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                    <span class="text-xs text-muted" style="font-weight:700; margin-right:2px;">Aksi Massal:</span>
                    <button type="button" class="btn btn-sm btn-outline" onclick="bulkFillVisibleMax()" style="font-size:0.76rem;">Isi Semua Max</button>
                    <button type="button" class="btn btn-sm btn-outline" id="btnFillShortage" onclick="bulkFillShortage()" style="font-size:0.76rem;" title="Isi qty agar stok Rak mencapai Min. Stok">Tutup Kurang Min.</button>
                    <div style="display:inline-flex; align-items:center; gap:4px; margin-left:4px;">
                        <input type="number" id="trfBatchQty" class="form-control" min="1" placeholder="Qty" style="width:68px; padding:4px 6px; font-size:0.78rem; text-align:center;">
                        <button type="button" class="btn btn-sm btn-outline" onclick="bulkApplyQty()" style="font-size:0.76rem;">Set ke Tampil</button>
                    </div>
                </div>
                <div style="display:flex; gap:10px; align-items:center;">
                    <span class="text-xs text-muted" id="trfVisibleCount">0 varian tampil</span>
                    <button type="button" class="btn btn-sm btn-ghost" onclick="clearAllTransferQty()" style="color:var(--danger); font-size:0.76rem;">Reset Qty</button>
                </div>
            </div>

            <!-- Tabel Full-Width Input Transfer Massal -->
            <div class="wh-trf-scroll">
                <table class="table wh-trf-table">
                    <thead>
                        <tr>
                            <th style="width:40px; text-align:center;">
                                <input type="checkbox" id="trfCheckAll" title="Centang semua baris tampil (isi Qty 1 jika masih 0)" onchange="toggleCheckAllVisible(this.checked)">
                            </th>
                            <th>Produk / Varian</th>
                            <th style="text-align:center; width:100px;" id="trfColSrcHead">Gudang</th>
                            <th style="text-align:center; width:100px;" id="trfColDstHead">Rak Toko</th>
                            <th style="text-align:center; width:146px;">Qty Transfer</th>
                            <th style="width:210px;">Simulasi Akhir</th>
                        </tr>
                    </thead>
                    <tbody id="trfTableBody"></tbody>
                </table>
            </div>
        </div>

        <!-- Footer: Ringkasan, Item Dipilih, Referensi, Catatan & Tombol Submit -->
        <div class="card-footer wh-trf-footer">
            <div id="trfCartWrap" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                    <span class="text-xs" style="font-weight:700; color:var(--gray-700);">Item Dipilih (tetap tersimpan meski ganti filter):</span>
                    <button type="button" onclick="clearAllTransferQty()" style="border:none; background:none; color:var(--danger); font-size:0.74rem; font-weight:700; cursor:pointer; padding:0;">Kosongkan Semua</button>
                </div>
                <div id="trfCartList" class="wh-trf-cart"></div>
            </div>

            <div id="trfInvalidAlert" style="display:none; font-size:0.78rem; font-weight:700; color:var(--danger); background:#fef2f2; border:1px solid #fecaca; border-radius:6px; padding:8px 12px;">
                Ada item dengan Qty melebihi stok tersedia di lokasi asal. Harap perbaiki sebelum memproses transfer.
            </div>

            <div class="wh-trf-footer-grid">
                <div class="form-group" style="margin:0;">
                    <label class="form-label" style="font-size:0.76rem; margin-bottom:4px;">Kode Referensi (Opsional)</label>
                    <input type="text" name="reference_code" class="form-control" placeholder="Otomatis jika dikosongkan">
                </div>
                <div class="form-group" style="margin:0;">
                    <label class="form-label" style="font-size:0.76rem; margin-bottom:4px;">Catatan (Opsional)</label>
                    <input type="text" name="notes" class="form-control" placeholder="Mis. Restock massal akhir pekan">
                </div>
                <div class="wh-trf-submit-box">
                    <div class="wh-trf-summary-pill">
                        <strong id="trfSumDir" style="color:var(--gray-700);">Gudang → Rak</strong>
                        <span style="color:var(--gray-300);">|</span>
                        <span id="trfSumItems">0 varian</span>
                        <span style="color:var(--gray-300);">|</span>
                        <strong id="trfSumQty" style="color:var(--primary-700);">0 pcs</strong>
                    </div>
                    <button type="submit" id="trfSubmitBtn" class="btn btn-primary" style="gap:6px; white-space:nowrap; height:40px; padding:0 18px;" disabled>
                        <i data-lucide="check" style="width:16px;height:16px;"></i> Proses Transfer
                    </button>
                </div>
            </div>
        </div>
    </div>
</form>

<?php elseif ($activeTab === 'receipt'): ?>
<!-- ========== TAB 3: BARANG MASUK ========== -->
<form method="POST" class="wh-split">
    <input type="hidden" name="action" value="receipt">
    <input type="hidden" name="return_tab" value="receipt">
    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars($formIdemKeyReceipt) ?>">

    <div class="card">
        <div class="card-header">
            <div>
                <h3 class="card-title" style="margin:0;">Barang Masuk ke Gudang</h3>
                <div class="text-xs text-muted" style="margin-top:2px;">Catat stok masuk dari PO atau supplier ke lokasi Gudang.</div>
            </div>
        </div>
        <div class="card-body" style="display:flex; flex-direction:column; gap:18px;">
            <div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <label class="form-label" style="margin:0;">Daftar Item Masuk</label>
                    <button type="button" class="btn btn-outline btn-sm" onclick="addReceiptRow()" style="gap:5px;">
                        <i data-lucide="plus" style="width:14px;height:14px;"></i> Tambah Item
                    </button>
                </div>
                <div id="receiptRows" class="wh-rows-box"></div>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px;">
                <div class="form-group" style="margin:0;">
                    <label class="form-label">No. PO / Surat Jalan</label>
                    <input type="text" name="reference_code" class="form-control" placeholder="Otomatis jika dikosongkan">
                </div>
                <div class="form-group" style="margin:0;">
                    <label class="form-label">Supplier / Catatan</label>
                    <input type="text" name="notes" class="form-control" placeholder="Catatan penerimaan barang">
                </div>
            </div>
        </div>
    </div>

    <aside class="card wh-summary-card">
        <div class="card-header">
            <h3 class="card-title" style="margin:0;">Ringkasan Penerimaan</h3>
        </div>
        <div class="card-body" style="display:flex; flex-direction:column; gap:12px;">
            <div>
                <div class="wh-summary-row"><span>Tujuan</span><strong>Gudang</strong></div>
                <div class="wh-summary-row"><span>Jumlah Varian</span><strong id="rcpSumItems">0 varian</strong></div>
                <div class="wh-summary-row"><span>Total Masuk</span><strong id="rcpSumQty" style="color:var(--success);">0 pcs</strong></div>
            </div>
            <div style="font-size:0.77rem; line-height:1.5; color:var(--gray-500); background:var(--gray-50); border-radius:6px; padding:10px 12px;">
                Stok langsung tersedia di <strong>E-Commerce</strong>. Untuk dijual di Kasir, lakukan transfer dari Gudang ke Rak Toko.
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%; justify-content:center; gap:6px;">
                <i data-lucide="save" style="width:15px;height:15px;"></i> Simpan Barang Masuk
            </button>
            <a href="?tab=stocks" class="btn btn-outline btn-sm" style="width:100%; justify-content:center;">Kembali ke Saldo Stok</a>
        </div>
    </aside>
</form>

<?php elseif ($activeTab === 'adjust'): ?>
<!-- ========== TAB 4: OPNAME / PENYESUAIAN ========== -->
<form method="POST" class="wh-split">
    <input type="hidden" name="action" value="adjust">
    <input type="hidden" name="return_tab" value="adjust">
    <input type="hidden" name="idempotency_key" value="<?= htmlspecialchars($formIdemKeyAdjust) ?>">

    <div class="card">
        <div class="card-header">
            <div>
                <h3 class="card-title" style="margin:0;">Opname &amp; Penyesuaian</h3>
                <div class="text-xs text-muted" style="margin-top:2px;">Sesuaikan jumlah fisik stok di Gudang, Rak Toko, atau barang rusak.</div>
            </div>
        </div>
        <div class="card-body" style="display:flex; flex-direction:column; gap:16px;">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px;">
                <div class="form-group" style="margin:0;">
                    <label class="form-label">Lokasi <span class="required">*</span></label>
                    <select name="location" id="adjLocation" class="form-control" onchange="updateAdjustPreview()">
                        <option value="WAREHOUSE">Gudang</option>
                        <option value="STORE_SHELF">Rak Toko</option>
                        <option value="DAMAGED">Rusak / Retur</option>
                    </select>
                </div>
                <div class="form-group" style="margin:0;">
                    <label class="form-label">Jenis Penyesuaian</label>
                    <select name="movement_type" class="form-control">
                        <option value="ADJUSTMENT">Opname / Koreksi Stok</option>
                        <option value="RETURN">Retur Barang</option>
                    </select>
                </div>
            </div>

            <div class="form-group" style="margin:0;">
                <label class="form-label">Produk / Varian <span class="required">*</span></label>
                <select name="variation_id" id="adjVarId" class="form-control" required onchange="updateAdjustPreview()">
                    <option value="">-- Pilih Produk / Varian --</option>
                    <?php foreach ($allVars as $v): ?>
                        <option value="<?= $v['variation_id'] ?>">
                            [<?= htmlspecialchars($v['variation_sku']) ?>] <?= htmlspecialchars($v['display_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:12px;">
                <div class="form-group" style="margin:0;">
                    <label class="form-label">Jumlah Fisik Baru <span class="required">*</span></label>
                    <input type="number" name="physical_qty" id="adjPhysQty" class="form-control" min="0" required oninput="updateAdjustPreview()" placeholder="0" style="font-weight:700;">
                </div>
                <div class="form-group" style="margin:0;">
                    <label class="form-label">Kode Referensi</label>
                    <input type="text" name="reference_code" class="form-control" placeholder="Otomatis jika dikosongkan">
                </div>
            </div>

            <div class="form-group" style="margin:0;">
                <label class="form-label">Alasan Penyesuaian</label>
                <textarea name="notes" class="form-control" rows="2" placeholder="Contoh: Selisih hitung fisik atau kemasan rusak"></textarea>
            </div>
        </div>
    </div>

    <aside class="card wh-summary-card">
        <div class="card-header">
            <h3 class="card-title" style="margin:0;">Perbandingan Stok</h3>
        </div>
        <div class="card-body" style="display:flex; flex-direction:column; gap:12px;">
            <div>
                <div class="wh-summary-row"><span>Stok Sistem</span><strong id="adjSysVal">—</strong></div>
                <div class="wh-summary-row"><span>Reservasi E-Com</span><strong id="adjResVal" style="color:#b45309;">—</strong></div>
                <div class="wh-summary-row"><span>Stok Fisik Baru</span><strong id="adjNewVal">—</strong></div>
                <div class="wh-summary-row"><span>Selisih</span><strong id="adjDiffVal" style="font-size:1rem;">—</strong></div>
            </div>
            <div style="font-size:0.77rem; line-height:1.5; color:var(--gray-500); background:var(--gray-50); border-radius:6px; padding:10px 12px;">
                Selisih otomatis tercatat dalam riwayat <strong>Mutasi</strong> lengkap dengan nama operator dan waktu perubahan.
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%; justify-content:center; gap:6px;">
                <i data-lucide="save" style="width:15px;height:15px;"></i> Simpan Penyesuaian
            </button>
            <a href="?tab=stocks" class="btn btn-outline btn-sm" style="width:100%; justify-content:center;">Kembali ke Saldo Stok</a>
        </div>
    </aside>
</form>

<?php else: ?>
<!-- ========== TAB 5: RIWAYAT MUTASI ========== -->
<div class="toolbar">
    <form method="GET" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; width:100%;">
        <input type="hidden" name="tab" value="movements">
        <select name="mv_var_id" class="form-control" style="max-width:260px; flex:1; min-width:170px;">
            <option value="0">Semua Produk</option>
            <?php foreach ($allVars as $v): ?>
                <option value="<?= $v['variation_id'] ?>" <?= $mvVarId === $v['variation_id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($v['display_name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="mv_location" class="form-control" style="width:150px;">
            <option value="">Semua Lokasi</option>
            <option value="WAREHOUSE" <?= $mvLocation === 'WAREHOUSE' ? 'selected' : '' ?>>Gudang</option>
            <option value="STORE_SHELF" <?= $mvLocation === 'STORE_SHELF' ? 'selected' : '' ?>>Rak Toko</option>
            <option value="DAMAGED" <?= $mvLocation === 'DAMAGED' ? 'selected' : '' ?>>Rusak / Retur</option>
        </select>
        <select name="mv_type" class="form-control" style="width:180px;">
            <option value="">Semua Jenis</option>
            <?php foreach ($movementLabels as $code => $meta): ?>
                <option value="<?= $code ?>" <?= $mvType === $code ? 'selected' : '' ?>><?= $meta['label'] ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-primary" style="gap:5px;">
            <i data-lucide="filter" style="width:14px;height:14px;"></i> Filter
        </button>
        <?php if ($mvVarId || $mvLocation || $mvType): ?>
            <a href="?tab=movements" class="btn btn-ghost">✕ Reset</a>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <div class="table-responsive">
        <?php if (empty($movements)): ?>
        <div style="padding:56px 20px; text-align:center; color:var(--gray-400);">
            <i data-lucide="history" style="width:36px;height:36px;margin-bottom:10px;opacity:0.5;"></i>
            <div style="font-weight:600; color:var(--gray-700); margin-bottom:4px;">Belum ada riwayat mutasi</div>
            <div style="font-size:0.84rem;">Pergerakan barang masuk, transfer, penjualan, dan opname tercatat otomatis di sini.</div>
        </div>
        <?php else: ?>
        <table class="table wh-table-compact" style="margin:0;">
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>Jenis</th>
                    <th>Produk</th>
                    <th style="text-align:center;">Qty</th>
                    <th>Pergerakan</th>
                    <th>Ref &amp; Catatan</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($movements as $m):
                    $meta = $movementLabels[$m['movement_type']] ?? ['label' => $m['movement_type'], 'bg' => '#f1f5f9', 'color' => '#334155', 'icon' => 'activity'];
                    $srcTxt = $m['source_name'] ? ($m['source_name'] . ($m['before_source_qty'] !== null ? " ({$m['before_source_qty']}→{$m['after_source_qty']})" : '')) : 'Eksternal';
                    $dstTxt = $m['dest_name'] ? ($m['dest_name'] . ($m['before_dest_qty'] !== null ? " ({$m['before_dest_qty']}→{$m['after_dest_qty']})" : '')) : 'Keluar';
                ?>
                    <tr>
                        <td style="white-space:nowrap; font-size:0.79rem; color:var(--gray-500);"><?= formatTanggal($m['created_at'], true) ?></td>
                        <td style="white-space:nowrap;">
                            <span class="badge" style="background:<?= $meta['bg'] ?>; color:<?= $meta['color'] ?>; display:inline-flex; align-items:center; gap:5px;">
                                <i data-lucide="<?= $meta['icon'] ?>" style="width:12px;height:12px;"></i>
                                <?= $meta['label'] ?>
                            </span>
                        </td>
                        <td>
                            <div style="font-weight:700; color:var(--gray-900);"><?= htmlspecialchars($m['product_name']) ?></div>
                            <div class="text-xs text-muted"><?= htmlspecialchars($m['variation_name'] ?: $m['variation_sku']) ?></div>
                        </td>
                        <td style="text-align:center; font-weight:800; font-variant-numeric:tabular-nums;"><?= (int)$m['quantity'] ?></td>
                        <td style="font-size:0.79rem; white-space:nowrap;">
                            <span style="color:var(--gray-600);"><?= htmlspecialchars($srcTxt) ?></span>
                            <span style="color:var(--primary-600); font-weight:700; margin:0 5px;">→</span>
                            <span style="color:var(--gray-900); font-weight:600;"><?= htmlspecialchars($dstTxt) ?></span>
                        </td>
                        <td style="font-size:0.79rem;">
                            <div>
                                <span class="wh-sku-code"><?= htmlspecialchars($m['reference_code'] ?: '-') ?></span>
                                <?php if (!empty($m['notes'])): ?>
                                    <span style="color:var(--gray-700); margin-left:4px;"><?= htmlspecialchars($m['notes']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="text-xs text-muted" style="margin-top:2px;">oleh <?= htmlspecialchars($m['actor_name'] ?: 'Sistem') ?></div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <div class="card-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
        <div class="text-sm text-muted">Menampilkan maks. 200 mutasi terbaru</div>
        <div class="text-xs text-muted">Log bersifat permanen untuk kebutuhan audit</div>
    </div>
</div>
<?php endif; ?>

<script>
const whVariants = <?= in_array($activeTab, ['transfer', 'receipt', 'adjust'], true) ? json_encode($allVars) : '[]' ?>;
const preselectVarId = <?= (int)($_GET['var_id'] ?? 0) ?>;

function escH(s) {
    return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function getVarById(id) {
    return whVariants.find(v => Number(v.variation_id) === Number(id)) || null;
}

// === INLINE EDIT MIN. STOK ===
async function saveWhMinStock(input) {
    if (!input) return;
    const varId = parseInt(input.dataset.varId, 10) || 0;
    const orig  = parseInt(input.dataset.orig, 10) || 0;
    const val   = Math.max(0, parseInt(input.value, 10) || 0);
    input.value = val;
    if (varId <= 0 || val === orig) return;

    input.disabled = true;
    input.style.opacity = '0.6';

    const fd = new FormData();
    fd.append('action', 'ajax_update_min_stock');
    fd.append('variation_id', String(varId));
    fd.append('min_stock', String(val));

    try {
        const resp = await fetch('<?= BASE_URL ?>/admin/warehouse.php', {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await resp.json();
        if (!data.success) throw new Error(data.message || 'Gagal menyimpan');

        input.dataset.orig = String(data.min_stock);
        input.style.borderColor = '#16a34a';
        input.style.background = '#f0fdf4';
        setTimeout(() => {
            input.style.borderColor = '';
            input.style.background = '';
        }, 1200);

        const cell = document.getElementById('whStatusCell_' + varId);
        if (cell) {
            if (data.status === 'EMPTY') {
                cell.innerHTML = '<span class="badge badge-danger">Habis</span>';
            } else if (data.status === 'CRITICAL') {
                cell.innerHTML = '<span class="badge badge-warning">Kritis</span>';
            } else {
                cell.innerHTML = '<span class="badge badge-success">Aman</span>';
            }
        }
        const statEl = document.getElementById('whCriticalStatVal');
        if (statEl && data.critical_count !== undefined) {
            statEl.textContent = Number(data.critical_count).toLocaleString('id-ID');
        }
        const chipEl = document.getElementById('whCriticalChipCount');
        if (chipEl && data.critical_count !== undefined) {
            chipEl.textContent = data.critical_count;
        }
        if (typeof showToast === 'function') {
            showToast(data.message || 'Min. stok diperbarui.', 'success');
        }
    } catch (err) {
        input.value = orig;
        input.style.borderColor = '#dc2626';
        setTimeout(() => { input.style.borderColor = ''; }, 1500);
        if (typeof showToast === 'function') {
            showToast('Gagal menyimpan Min. Stok: ' + err.message, 'error');
        } else {
            alert('Gagal menyimpan Min. Stok: ' + err.message);
        }
    } finally {
        input.disabled = false;
        input.style.opacity = '';
    }
}

function buildVarOptions(selectedId = 0) {
    return '<option value="">-- Pilih Produk / Varian --</option>' + whVariants.map(v => {
        const sel = Number(v.variation_id) === Number(selectedId) ? ' selected' : '';
        return `<option value="${v.variation_id}"${sel}>[${escH(v.variation_sku)}] ${escH(v.display_name)} (G:${v.warehouse_qty} · R:${v.shelf_qty})</option>`;
    }).join('');
}

// === BULK TRANSFER STATE & ENGINE ===
const trfQtyMap = {}; // { variation_id: qty }
let trfFilterMode = 'has_stock';

function getTrfDirMeta() {
    const dir = document.getElementById('transferDirection')?.value || 'TO_SHELF';
    const toShelf = dir === 'TO_SHELF';
    return { dir, toShelf, srcLabel: toShelf ? 'Gudang' : 'Rak Toko', dstLabel: toShelf ? 'Rak Toko' : 'Gudang' };
}

function getTrfVarStats(v, toShelf) {
    const srcBefore = toShelf ? v.warehouse_qty : v.shelf_qty;
    const srcRes    = toShelf ? v.warehouse_reserved : v.shelf_reserved;
    const srcAvail  = Math.max(0, srcBefore - srcRes);
    const dstBefore = toShelf ? v.shelf_qty : v.warehouse_qty;
    return { srcBefore, srcRes, srcAvail, dstBefore };
}

function getFilteredTrfVars() {
    const q = (document.getElementById('trfSearch')?.value || '').trim().toLowerCase();
    const pid = parseInt(document.getElementById('trfProductFilter')?.value || '0', 10) || 0;
    const { toShelf } = getTrfDirMeta();

    return whVariants.filter(v => {
        if (pid > 0 && Number(v.product_id) !== pid) return false;
        if (q !== '') {
            const hay = `${v.product_name} ${v.variation_name || ''} ${v.variation_sku || ''} ${v.product_sku || ''} ${v.category_name || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        const st = getTrfVarStats(v, toShelf);
        const pickedQty = trfQtyMap[v.variation_id] || 0;
        if (trfFilterMode === 'has_stock') return st.srcAvail > 0 || pickedQty > 0;
        if (trfFilterMode === 'critical')  return (v.shelf_qty <= v.min_stock && st.srcAvail > 0) || pickedQty > 0;
        if (trfFilterMode === 'picked')    return pickedQty > 0;
        return true;
    });
}

function setTransferDirection(dir) {
    const inp = document.getElementById('transferDirection');
    if (inp) inp.value = dir;
    document.querySelectorAll('.wh-trf-dir-btn').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-dir') === dir);
    });
    const meta = getTrfDirMeta();
    const srcHead = document.getElementById('trfColSrcHead');
    const dstHead = document.getElementById('trfColDstHead');
    const shortBtn = document.getElementById('btnFillShortage');
    if (srcHead) srcHead.textContent = meta.srcLabel;
    if (dstHead) dstHead.textContent = meta.dstLabel;
    if (shortBtn) shortBtn.style.display = meta.toShelf ? '' : 'none';
    renderBulkTransferTable();
}

function setTrfFilterMode(mode) {
    trfFilterMode = mode;
    document.querySelectorAll('#trfModeSeg a').forEach(a => {
        a.classList.toggle('active', a.getAttribute('data-mode') === mode);
    });
    renderBulkTransferTable();
}

function renderBulkTransferTable() {
    const tbody = document.getElementById('trfTableBody');
    if (!tbody) return;
    const { toShelf, srcLabel, dstLabel } = getTrfDirMeta();
    const rows = getFilteredTrfVars();
    const countEl = document.getElementById('trfVisibleCount');
    if (countEl) countEl.textContent = rows.length + ' varian tampil';

    if (rows.length === 0) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:32px 16px; color:var(--gray-400);">Tidak ada varian yang cocok dengan filter ini. Coba pilih tab <strong>Semua</strong> atau ubah pencarian.</td></tr>`;
        updateTrfSummary();
        return;
    }

    tbody.innerHTML = rows.map(v => {
        const st = getTrfVarStats(v, toShelf);
        const qty = trfQtyMap[v.variation_id] || 0;
        const invalid = qty > st.srcAvail;
        const srcAfter = st.srcBefore - qty;
        const dstAfter = st.dstBefore + qty;
        const trClass = invalid ? 'is-invalid' : (qty > 0 ? 'is-picked' : '');
        const simHtml = qty > 0
            ? `<div style="font-size:0.74rem; line-height:1.35; font-variant-numeric:tabular-nums;">
                 <span>${srcLabel}: <strong>${st.srcBefore}</strong> → <strong style="color:${invalid ? '#b91c1c' : '#1d4ed8'};">${srcAfter}</strong></span><br>
                 <span>${dstLabel}: <strong>${st.dstBefore}</strong> → <strong style="color:#15803d;">${dstAfter}</strong></span>
                 ${invalid ? `<div style="color:#b91c1c; font-weight:700;">Melebihi maks (${st.srcAvail})!</div>` : ''}
               </div>`
            : `<span style="font-size:0.74rem; color:var(--gray-400);">Maks: ${st.srcAvail} pcs</span>`;

        return `<tr id="trfRow_${v.variation_id}" class="${trClass}">
            <td style="text-align:center;">
                <input type="checkbox" class="trf-chk" data-vid="${v.variation_id}" ${qty > 0 ? 'checked' : ''} ${st.srcAvail <= 0 && qty <= 0 ? 'disabled' : ''} onchange="onTrfRowCheck(${v.variation_id}, this.checked)">
            </td>
            <td>
                <div style="font-weight:700; color:var(--gray-900); line-height:1.25;">${escH(v.product_name)}</div>
                <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center; font-size:0.72rem; color:var(--gray-500); margin-top:2px;">
                    <span>${escH(v.variation_name || 'Default')}</span>
                    <span class="wh-sku-code">${escH(v.variation_sku)}</span>
                    ${v.shelf_qty <= v.min_stock ? `<span style="color:#b45309; font-weight:700;">Min: ${v.min_stock}</span>` : ''}
                </div>
            </td>
            <td style="text-align:center; white-space:nowrap;">
                <span class="${st.srcAvail > 0 ? (toShelf ? 'wh-qty-wh' : 'wh-qty-shelf') : 'wh-qty-zero'}">${st.srcBefore}</span>
                ${st.srcRes > 0 ? `<div style="font-size:0.65rem; color:#b45309; font-weight:600; margin-top:2px;">Resv: ${st.srcRes}</div>` : ''}
            </td>
            <td style="text-align:center; white-space:nowrap;">
                <span class="${st.dstBefore > 0 ? (toShelf ? 'wh-qty-shelf' : 'wh-qty-wh') : 'wh-qty-zero'}">${st.dstBefore}</span>
            </td>
            <td style="text-align:center; white-space:nowrap;">
                <div class="wh-trf-qty-wrap">
                    <input type="number" min="0" max="${st.srcAvail > 0 ? st.srcAvail : 0}" value="${qty > 0 ? qty : ''}" placeholder="0"
                           class="form-control wh-trf-qty-input"
                           ${st.srcAvail <= 0 && qty <= 0 ? 'disabled' : ''}
                           oninput="onTrfQtyInput(${v.variation_id}, this.value)">
                    <button type="button" class="wh-trf-max-btn" ${st.srcAvail <= 0 ? 'disabled' : ''} onclick="setTrfSingleMax(${v.variation_id})">Max</button>
                </div>
            </td>
            <td class="trf-sim-cell">${simHtml}</td>
        </tr>`;
    }).join('');

    updateTrfCheckAllState(rows);
    updateTrfSummary();
}

function updateTrfRowDom(vid) {
    const rowEl = document.getElementById('trfRow_' + vid);
    const v = getVarById(vid);
    if (!rowEl || !v) return;
    const { toShelf, srcLabel, dstLabel } = getTrfDirMeta();
    const st = getTrfVarStats(v, toShelf);
    const qty = trfQtyMap[vid] || 0;
    const invalid = qty > st.srcAvail;
    const srcAfter = st.srcBefore - qty;
    const dstAfter = st.dstBefore + qty;

    rowEl.className = invalid ? 'is-invalid' : (qty > 0 ? 'is-picked' : '');
    const chk = rowEl.querySelector('.trf-chk');
    if (chk) chk.checked = qty > 0;
    const simCell = rowEl.querySelector('.trf-sim-cell');
    if (simCell) {
        simCell.innerHTML = qty > 0
            ? `<div style="font-size:0.74rem; line-height:1.35; font-variant-numeric:tabular-nums;">
                 <span>${srcLabel}: <strong>${st.srcBefore}</strong> → <strong style="color:${invalid ? '#b91c1c' : '#1d4ed8'};">${srcAfter}</strong></span><br>
                 <span>${dstLabel}: <strong>${st.dstBefore}</strong> → <strong style="color:#15803d;">${dstAfter}</strong></span>
                 ${invalid ? `<div style="color:#b91c1c; font-weight:700;">Melebihi maks (${st.srcAvail})!</div>` : ''}
               </div>`
            : `<span style="font-size:0.74rem; color:var(--gray-400);">Maks: ${st.srcAvail} pcs</span>`;
    }
}

function onTrfQtyInput(vid, rawVal) {
    const qty = Math.max(0, parseInt(rawVal || '0', 10) || 0);
    if (qty > 0) trfQtyMap[vid] = qty;
    else delete trfQtyMap[vid];
    updateTrfRowDom(vid);
    updateTrfCheckAllState(getFilteredTrfVars());
    updateTrfSummary();
}

function onTrfRowCheck(vid, checked) {
    const v = getVarById(vid);
    if (!v) return;
    const { toShelf } = getTrfDirMeta();
    const st = getTrfVarStats(v, toShelf);
    if (checked) {
        trfQtyMap[vid] = st.srcAvail > 0 ? 1 : 0;
        if (trfQtyMap[vid] <= 0) delete trfQtyMap[vid];
    } else {
        delete trfQtyMap[vid];
    }
    const rowEl = document.getElementById('trfRow_' + vid);
    const inp = rowEl?.querySelector('.wh-trf-qty-input');
    if (inp) inp.value = trfQtyMap[vid] || '';
    updateTrfRowDom(vid);
    updateTrfCheckAllState(getFilteredTrfVars());
    updateTrfSummary();
}

function setTrfSingleMax(vid) {
    const v = getVarById(vid);
    if (!v) return;
    const { toShelf } = getTrfDirMeta();
    const st = getTrfVarStats(v, toShelf);
    if (st.srcAvail > 0) trfQtyMap[vid] = st.srcAvail;
    else delete trfQtyMap[vid];
    const rowEl = document.getElementById('trfRow_' + vid);
    const inp = rowEl?.querySelector('.wh-trf-qty-input');
    if (inp) inp.value = trfQtyMap[vid] || '';
    updateTrfRowDom(vid);
    updateTrfCheckAllState(getFilteredTrfVars());
    updateTrfSummary();
}

function toggleCheckAllVisible(checked) {
    const { toShelf } = getTrfDirMeta();
    getFilteredTrfVars().forEach(v => {
        const st = getTrfVarStats(v, toShelf);
        if (checked) {
            if (st.srcAvail > 0 && !(trfQtyMap[v.variation_id] > 0)) {
                trfQtyMap[v.variation_id] = 1;
            }
        } else {
            delete trfQtyMap[v.variation_id];
        }
    });
    renderBulkTransferTable();
}

function updateTrfCheckAllState(visibleRows) {
    const allEl = document.getElementById('trfCheckAll');
    if (!allEl) return;
    const { toShelf } = getTrfDirMeta();
    const eligible = visibleRows.filter(v => getTrfVarStats(v, toShelf).srcAvail > 0);
    if (eligible.length === 0) {
        allEl.checked = false;
        allEl.indeterminate = false;
        return;
    }
    const picked = eligible.filter(v => (trfQtyMap[v.variation_id] || 0) > 0).length;
    allEl.checked = picked === eligible.length;
    allEl.indeterminate = picked > 0 && picked < eligible.length;
}

function bulkFillVisibleMax() {
    const { toShelf } = getTrfDirMeta();
    getFilteredTrfVars().forEach(v => {
        const st = getTrfVarStats(v, toShelf);
        if (st.srcAvail > 0) trfQtyMap[v.variation_id] = st.srcAvail;
    });
    renderBulkTransferTable();
}

function bulkFillShortage() {
    const { toShelf } = getTrfDirMeta();
    if (!toShelf) return;
    let filled = 0;
    getFilteredTrfVars().forEach(v => {
        const st = getTrfVarStats(v, true);
        const need = Math.max(0, (v.min_stock || 0) - v.shelf_qty);
        const take = Math.min(need, st.srcAvail);
        if (take > 0) {
            trfQtyMap[v.variation_id] = take;
            filled++;
        }
    });
    if (filled === 0 && typeof showToast === 'function') {
        showToast('Tidak ada varian tampil yang kekurangan stok Rak dari batas Min. Stok.', 'info');
    }
    renderBulkTransferTable();
}

function bulkApplyQty() {
    const q = Math.max(0, parseInt(document.getElementById('trfBatchQty')?.value || '0', 10) || 0);
    if (q <= 0) {
        if (typeof showToast === 'function') showToast('Masukkan jumlah Qty terlebih dahulu.', 'warning');
        return;
    }
    const { toShelf } = getTrfDirMeta();
    getFilteredTrfVars().forEach(v => {
        const st = getTrfVarStats(v, toShelf);
        if (st.srcAvail > 0) {
            trfQtyMap[v.variation_id] = Math.min(q, st.srcAvail);
        }
    });
    renderBulkTransferTable();
}

function removeTrfPicked(vid) {
    delete trfQtyMap[vid];
    renderBulkTransferTable();
}

function clearAllTransferQty() {
    Object.keys(trfQtyMap).forEach(k => delete trfQtyMap[k]);
    renderBulkTransferTable();
}

function updateTrfSummary() {
    const { toShelf } = getTrfDirMeta();
    const keys = Object.keys(trfQtyMap).filter(k => trfQtyMap[k] > 0);
    let totalQty = 0;
    let hasInvalid = false;

    const cartItemsHtml = keys.map(k => {
        const vid = Number(k);
        const qty = trfQtyMap[k];
        const v = getVarById(vid);
        if (!v) return '';
        const st = getTrfVarStats(v, toShelf);
        const invalid = qty > st.srcAvail;
        if (invalid) hasInvalid = true;
        totalQty += qty;
        return `<div class="wh-trf-cart-item" style="${invalid ? 'border-color:#fecaca; background:#fef2f2;' : ''}">
            <span style="font-weight:600; color:var(--gray-800); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="${escH(v.display_name)}">${escH(v.variation_sku || v.display_name)}</span>
            <strong style="color:${invalid ? '#b91c1c' : 'var(--primary-700)'}; white-space:nowrap;">${qty}</strong>
            <button type="button" class="wh-trf-cart-del" onclick="removeTrfPicked(${vid})" title="Hapus">&times;</button>
        </div>`;
    }).join('');

    const sumDir     = document.getElementById('trfSumDir');
    const sumItems   = document.getElementById('trfSumItems');
    const sumQty     = document.getElementById('trfSumQty');
    const pickedChip = document.getElementById('trfPickedChip');
    const cartWrap   = document.getElementById('trfCartWrap');
    const cartList   = document.getElementById('trfCartList');
    const invAlert   = document.getElementById('trfInvalidAlert');
    const subBtn     = document.getElementById('trfSubmitBtn');

    if (sumDir)     sumDir.textContent     = toShelf ? 'Gudang → Rak' : 'Rak → Gudang';
    if (sumItems)   sumItems.textContent   = keys.length + ' varian';
    if (sumQty)     sumQty.textContent     = totalQty.toLocaleString('id-ID') + ' pcs';
    if (pickedChip) pickedChip.textContent = keys.length;
    if (cartWrap)   cartWrap.style.display = keys.length > 0 ? 'block' : 'none';
    if (cartList)   cartList.innerHTML     = cartItemsHtml;
    if (invAlert)   invAlert.style.display = hasInvalid ? 'block' : 'none';
    if (subBtn)     subBtn.disabled        = (keys.length === 0 || hasInvalid);
}

function submitBulkTransfer(form) {
    const { toShelf } = getTrfDirMeta();
    const keys = Object.keys(trfQtyMap).filter(k => trfQtyMap[k] > 0);
    if (keys.length === 0) {
        if (typeof showToast === 'function') showToast('Pilih minimal 1 varian dengan Qty lebih dari 0.', 'warning');
        return false;
    }
    let totalQty = 0;
    for (const k of keys) {
        const v = getVarById(Number(k));
        if (!v) continue;
        const st = getTrfVarStats(v, toShelf);
        if (trfQtyMap[k] > st.srcAvail) {
            if (typeof showToast === 'function') showToast(`Qty untuk ${v.display_name} melebihi stok tersedia (${st.srcAvail}).`, 'error');
            return false;
        }
        totalQty += trfQtyMap[k];
    }

    const dirTxt = toShelf ? 'Gudang → Rak Toko' : 'Rak Toko → Gudang';
    if (!confirm(`Proses transfer massal ${keys.length} varian (${totalQty.toLocaleString('id-ID')} pcs) arah ${dirTxt}?`)) {
        return false;
    }

    const holder = document.getElementById('trfHiddenInputs');
    holder.innerHTML = '';
    keys.forEach(k => {
        const i1 = document.createElement('input');
        i1.type = 'hidden';
        i1.name = 'variation_id[]';
        i1.value = k;
        const i2 = document.createElement('input');
        i2.type = 'hidden';
        i2.name = 'qty[]';
        i2.value = String(trfQtyMap[k]);
        holder.appendChild(i1);
        holder.appendChild(i2);
    });
    return true;
}

// === RECEIPT ROWS ===
function addReceiptRow() {
    const container = document.getElementById('receiptRows');
    if (!container) return;
    const row = document.createElement('div');
    row.className = 'wh-row-item wh-receipt-row';
    row.innerHTML = `
        <div class="wh-row-main">
            <select name="variation_id[]" class="form-control rcp-var" style="flex:1; min-width:210px; border-radius:9px; font-size:0.84rem;" required onchange="updateReceiptSummary()">
                ${buildVarOptions(0)}
            </select>
            <input type="number" name="qty[]" class="form-control rcp-qty" style="width:92px; font-weight:700; text-align:center; border-radius:9px;" min="1" value="1" required oninput="updateReceiptSummary()" placeholder="Qty">
            <button type="button" class="wh-icon-del" onclick="removeReceiptRow(this)" title="Hapus baris">&times;</button>
        </div>
    `;
    container.appendChild(row);
    updateReceiptSummary();
}

function removeReceiptRow(btn) {
    const rows = document.querySelectorAll('.wh-receipt-row');
    if (rows.length <= 1) return;
    btn.closest('.wh-receipt-row').remove();
    updateReceiptSummary();
}

function updateReceiptSummary() {
    let validItems = 0;
    let totalQty   = 0;
    document.querySelectorAll('.wh-receipt-row').forEach(row => {
        const vid = row.querySelector('.rcp-var')?.value;
        const qty = Math.max(0, parseInt(row.querySelector('.rcp-qty')?.value || '0', 10));
        if (vid && qty > 0) {
            validItems++;
            totalQty += qty;
        }
    });
    const sumItems = document.getElementById('rcpSumItems');
    const sumQty   = document.getElementById('rcpSumQty');
    if (sumItems) sumItems.textContent = validItems + ' varian';
    if (sumQty)   sumQty.textContent   = totalQty.toLocaleString('id-ID') + ' pcs';
}

// === ADJUST PREVIEW ===
function updateAdjustPreview() {
    const sysEl  = document.getElementById('adjSysVal');
    const resEl  = document.getElementById('adjResVal');
    const newEl  = document.getElementById('adjNewVal');
    const diffEl = document.getElementById('adjDiffVal');
    if (!sysEl) return;

    const vid = document.getElementById('adjVarId')?.value;
    const loc = document.getElementById('adjLocation')?.value;
    const physRaw = document.getElementById('adjPhysQty')?.value;
    const v = getVarById(vid);
    if (!v) {
        sysEl.textContent  = '—';
        resEl.textContent  = '—';
        newEl.textContent  = '—';
        diffEl.textContent = '—';
        diffEl.style.color = '';
        return;
    }
    const cur  = loc === 'WAREHOUSE' ? v.warehouse_qty : (loc === 'DAMAGED' ? v.damaged_qty : v.shelf_qty);
    const res  = loc === 'WAREHOUSE' ? v.warehouse_reserved : (loc === 'STORE_SHELF' ? v.shelf_reserved : 0);
    const phys = physRaw !== '' ? parseInt(physRaw, 10) : cur;
    const diff = phys - cur;
    sysEl.textContent  = cur + ' pcs';
    resEl.textContent  = res + ' pcs';
    newEl.textContent  = phys + ' pcs';
    diffEl.textContent = (diff >= 0 ? '+' : '') + diff + ' pcs';
    diffEl.style.color = diff < 0 ? '#b91c1c' : (diff > 0 ? '#15803d' : '#334155');
}

document.addEventListener('DOMContentLoaded', () => {
    if (document.getElementById('trfTableBody')) {
        if (preselectVarId > 0) {
            const pv = getVarById(preselectVarId);
            if (pv) {
                // Jika stok gudang 0 tapi rak > 0, otomatis arahkan ke Rak -> Gudang
                if (pv.warehouse_qty <= 0 && pv.shelf_qty > 0) {
                    setTransferDirection('TO_WAREHOUSE');
                    trfQtyMap[preselectVarId] = 1;
                } else if (pv.warehouse_qty > 0) {
                    trfQtyMap[preselectVarId] = 1;
                }
                const pf = document.getElementById('trfProductFilter');
                if (pf) pf.value = String(pv.product_id);
                setTrfFilterMode('all');
            }
        }
        renderBulkTransferTable();
    }
    if (document.getElementById('receiptRows'))  addReceiptRow();
    if (window.lucide) lucide.createIcons();
});
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
