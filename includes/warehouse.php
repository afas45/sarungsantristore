<?php
/**
 * Sarung Santri Store - Warehouse & Multi-Location Inventory Service Layer
 *
 * Aturan stok antar-kanal:
 *  - Lokasi: WAREHOUSE (Gudang), STORE_SHELF (Rak Toko), DAMAGED (Rusak/Retur)
 *  - Kasir (POS): hanya membaca & memotong STORE_SHELF (quantity - reserved_ecommerce_qty)
 *  - E-Commerce : membaca (WAREHOUSE.quantity + STORE_SHELF.quantity) - total reserved_ecommerce_qty
 *                 reservasi memprioritaskan WAREHOUSE terlebih dahulu, baru STORE_SHELF
 *  - Transfer   : dua arah (WAREHOUSE <-> STORE_SHELF) dengan FOR UPDATE (urutan location_id ASC)
 *                 dan idempotency_key agar aman terhadap race condition & double-submit
 */

/**
 * Buat skema tabel gudang & backfill aman dari product_variations.stock_qty (idempotent)
 */
function ensureWarehouseSchema(PDO $db): void {
    static $ready = false;
    if ($ready) return;

    try {
        // Cek keberadaan 5 tabel gudang tanpa DDL (aman dipanggil di dalam transaksi MySQL)
        $reqTables = ['locations', 'inventory_balances', 'stock_movements', 'inventory_idempotency', 'sale_inventory_allocations'];
        $placeholders = implode(',', array_fill(0, count($reqTables), '?'));
        $chk = $db->prepare("
            SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ($placeholders)
        ");
        $chk->execute($reqTables);
        $tablesExist = ((int)$chk->fetchColumn() === count($reqTables));

        // Jika seluruh tabel sudah ada dan sedang berada di dalam transaksi aktif,
        // jangan jalankan DDL ataupun query migrasi berat (hindari implicit commit MySQL).
        if ($tablesExist && $db->inTransaction()) {
            $ready = true;
            return;
        }

        // Hindari menjalankan CREATE TABLE saat transaksi aktif agar tidak memicu implicit commit
        if (!$tablesExist && $db->inTransaction()) {
            return;
        }

        $ready = true;

        if (!$tablesExist) {
            // 1. Master lokasi stok
            $db->exec("CREATE TABLE IF NOT EXISTS locations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(32) NOT NULL UNIQUE,
                name VARCHAR(100) NOT NULL,
                is_sellable_pos TINYINT(1) NOT NULL DEFAULT 0,
                is_sellable_ecommerce TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $stmtLoc = $db->prepare("
                INSERT IGNORE INTO locations (code, name, is_sellable_pos, is_sellable_ecommerce)
                VALUES (?, ?, ?, ?)
            ");
            $stmtLoc->execute(['WAREHOUSE',   'Gudang',        0, 1]);
            $stmtLoc->execute(['STORE_SHELF', 'Rak Toko',      1, 1]);
            $stmtLoc->execute(['DAMAGED',     'Rusak / Retur', 0, 0]);

            // 2. Saldo stok per (product_variation_id, location_id)
            $db->exec("CREATE TABLE IF NOT EXISTS inventory_balances (
                id INT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NOT NULL,
                product_variation_id INT NOT NULL,
                location_id INT NOT NULL,
                quantity INT NOT NULL DEFAULT 0,
                reserved_ecommerce_qty INT NOT NULL DEFAULT 0,
                min_stock INT NOT NULL DEFAULT 5,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uk_inv_var_loc (product_variation_id, location_id),
                INDEX idx_inv_product (product_id),
                INDEX idx_inv_location (location_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 3. Log mutasi append-only (kartu stok / audit trail)
            $db->exec("CREATE TABLE IF NOT EXISTS stock_movements (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                product_id INT NOT NULL,
                product_variation_id INT NOT NULL,
                movement_type ENUM(
                    'PURCHASE_IN',
                    'TRANSFER_TO_SHELF',
                    'TRANSFER_TO_WAREHOUSE',
                    'POS_SALE_OUT',
                    'ECOM_RESERVE',
                    'ECOM_RELEASE',
                    'ECOM_FULFILL_OUT',
                    'ADJUSTMENT',
                    'RETURN'
                ) NOT NULL,
                quantity INT NOT NULL,
                source_location_id INT NULL,
                destination_location_id INT NULL,
                before_source_qty INT NULL,
                after_source_qty INT NULL,
                before_dest_qty INT NULL,
                after_dest_qty INT NULL,
                reference_code VARCHAR(100) NULL,
                idempotency_key VARCHAR(120) NULL,
                notes TEXT NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_sm_var (product_variation_id),
                INDEX idx_sm_type (movement_type),
                INDEX idx_sm_ref (reference_code),
                INDEX idx_sm_idem (idempotency_key),
                INDEX idx_sm_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 4. Tabel idempotency key untuk mencegah double-submit mutasi
            $db->exec("CREATE TABLE IF NOT EXISTS inventory_idempotency (
                idempotency_key VARCHAR(120) PRIMARY KEY,
                operation VARCHAR(60) NOT NULL,
                response_json TEXT NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 5. Alokasi reservasi/fulfillment E-Commerce per baris pesanan
            $db->exec("CREATE TABLE IF NOT EXISTS sale_inventory_allocations (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                sale_id INT NOT NULL,
                product_variation_id INT NOT NULL,
                location_id INT NOT NULL,
                reserved_qty INT NOT NULL DEFAULT 0,
                fulfilled_qty INT NOT NULL DEFAULT 0,
                released_qty INT NOT NULL DEFAULT 0,
                status ENUM('RESERVED','FULFILLED','RELEASED') NOT NULL DEFAULT 'RESERVED',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_sia_sale (sale_id),
                INDEX idx_sia_var (product_variation_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } else {
            // Pastikan master lokasi tetap terisi tanpa DDL
            $locCnt = (int)$db->query("SELECT COUNT(*) FROM locations")->fetchColumn();
            if ($locCnt < 3) {
                $stmtLoc = $db->prepare("
                    INSERT IGNORE INTO locations (code, name, is_sellable_pos, is_sellable_ecommerce)
                    VALUES (?, ?, ?, ?)
                ");
                $stmtLoc->execute(['WAREHOUSE',   'Gudang',        0, 1]);
                $stmtLoc->execute(['STORE_SHELF', 'Rak Toko',      1, 1]);
                $stmtLoc->execute(['DAMAGED',     'Rusak / Retur', 0, 0]);
            }
        }

        // 6. Backfill aman: pindahkan saldo awal product_variations.stock_qty ke STORE_SHELF
        //    (hanya untuk variasi yang belum punya baris saldo di inventory_balances)
        $locMap = getLocationMap($db);
        $shelfId = $locMap['STORE_SHELF'] ?? 0;
        $whId    = $locMap['WAREHOUSE'] ?? 0;
        $dmgId   = $locMap['DAMAGED'] ?? 0;

        if ($shelfId && $whId && $dmgId) {
            $missingCount = (int)$db->query("
                SELECT COUNT(*) FROM product_variations pv
                LEFT JOIN inventory_balances ib
                    ON ib.product_variation_id = pv.id AND ib.location_id = {$shelfId}
                WHERE ib.id IS NULL
            ")->fetchColumn();

            if ($missingCount > 0) {
                // Backfill STORE_SHELF dari stock_qty lama
                $db->exec("
                    INSERT IGNORE INTO inventory_balances (product_id, product_variation_id, location_id, quantity, reserved_ecommerce_qty, min_stock)
                    SELECT pv.product_id, pv.id, {$shelfId}, GREATEST(0, COALESCE(pv.stock_qty, 0)), 0, COALESCE(pv.min_stock, 5)
                    FROM product_variations pv
                ");
                // Inisialisasi WAREHOUSE = 0
                $db->exec("
                    INSERT IGNORE INTO inventory_balances (product_id, product_variation_id, location_id, quantity, reserved_ecommerce_qty, min_stock)
                    SELECT pv.product_id, pv.id, {$whId}, 0, 0, COALESCE(pv.min_stock, 5)
                    FROM product_variations pv
                ");
                // Inisialisasi DAMAGED = 0
                $db->exec("
                    INSERT IGNORE INTO inventory_balances (product_id, product_variation_id, location_id, quantity, reserved_ecommerce_qty, min_stock)
                    SELECT pv.product_id, pv.id, {$dmgId}, 0, 0, 0
                    FROM product_variations pv
                ");
            }
        }

        // 7. Pastikan role Gudang dan permission menu_gudang tersedia
        $roleStmt = $db->prepare("SELECT id FROM roles WHERE LOWER(role_name) = 'gudang' LIMIT 1");
        $roleStmt->execute();
        $gudangRoleId = $roleStmt->fetchColumn();
        if (!$gudangRoleId) {
            $db->prepare("INSERT INTO roles (role_name, description) VALUES ('Gudang', 'Staf manajemen stok gudang & transfer')")
               ->execute();
            $gudangRoleId = (int)$db->lastInsertId();
            // Default permissions for Gudang staff
            $defaultPerms = ['menu_dashboard', 'menu_gudang', 'menu_produk', 'menu_monitor_stok', 'menu_pembelian', 'menu_surat_jalan', 'menu_opname', 'action_view_stock'];
            $pIns = $db->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_key) VALUES (?, ?)");
            foreach ($defaultPerms as $permKey) {
                $pIns->execute([$gudangRoleId, $permKey]);
            }
        }
        // Pastikan Admin (role_id = 2) juga punya menu_gudang
        $db->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_key) VALUES (2, 'menu_gudang')")->execute();
    } catch (PDOException $e) {
        // Biarkan tidak crash jika izin DDL terbatas
    }
}

/**
 * Ambil map code => id untuk tabel locations
 */
function getLocationMap(PDO $db): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $rows = $db->query("SELECT id, code FROM locations")->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $map[$r['code']] = (int)$r['id'];
    }
    if (!empty($map)) {
        $cache = $map;
    }
    return $map;
}

function getLocationIdByCode(PDO $db, string $code): int {
    ensureWarehouseSchema($db);
    $map = getLocationMap($db);
    $code = strtoupper(trim($code));
    if (!isset($map[$code])) {
        throw new Exception("Lokasi inventaris '$code' tidak ditemukan.");
    }
    return (int)$map[$code];
}

function getLocationLabel(string $code): string {
    switch (strtoupper($code)) {
        case 'WAREHOUSE':   return 'Gudang';
        case 'STORE_SHELF': return 'Rak Toko';
        case 'DAMAGED':     return 'Rusak / Retur';
        default:            return $code;
    }
}

/**
 * Pastikan baris inventory_balances ada untuk suatu variasi di ketiga lokasi
 */
function ensureVariationBalances(PDO $db, int $varId): int {
    ensureWarehouseSchema($db);
    $stmt = $db->prepare("SELECT product_id, COALESCE(stock_qty, 0) AS stock_qty, COALESCE(min_stock, 5) AS min_stock FROM product_variations WHERE id = ?");
    $stmt->execute([$varId]);
    $var = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$var) {
        throw new Exception("Varian produk tidak ditemukan (ID: $varId).");
    }
    $productId = (int)$var['product_id'];
    $minStock  = (int)$var['min_stock'];
    $locMap    = getLocationMap($db);

    $checkStmt = $db->prepare("SELECT COUNT(*) FROM inventory_balances WHERE product_variation_id = ?");
    $checkStmt->execute([$varId]);
    $existingCount = (int)$checkStmt->fetchColumn();

    $insStmt = $db->prepare("
        INSERT IGNORE INTO inventory_balances (product_id, product_variation_id, location_id, quantity, reserved_ecommerce_qty, min_stock)
        VALUES (?, ?, ?, ?, 0, ?)
    ");
    // Jika belum pernah diinisialisasi sama sekali, taruh stock_qty lama di STORE_SHELF
    $shelfInit = ($existingCount === 0) ? max(0, (int)$var['stock_qty']) : 0;
    $insStmt->execute([$productId, $varId, $locMap['STORE_SHELF'], $shelfInit, $minStock]);
    $insStmt->execute([$productId, $varId, $locMap['WAREHOUSE'],   0, $minStock]);
    $insStmt->execute([$productId, $varId, $locMap['DAMAGED'],     0, 0]);

    return $productId;
}

/**
 * Sinkronkan cache product_variations.stock_qty = STORE_SHELF.quantity + WAREHOUSE.quantity
 * (agar modul legacy tetap akurat, namun POS & E-Commerce tetap membaca dari inventory_balances)
 */
function syncVariationStockCache(PDO $db, int $varId): void {
    $locMap = getLocationMap($db);
    $shelfId = (int)($locMap['STORE_SHELF'] ?? 0);
    $whId    = (int)($locMap['WAREHOUSE'] ?? 0);
    if (!$shelfId || !$whId) return;

    $stmt = $db->prepare("
        SELECT COALESCE(SUM(quantity), 0)
        FROM inventory_balances
        WHERE product_variation_id = ? AND location_id IN (?, ?)
    ");
    $stmt->execute([$varId, $shelfId, $whId]);
    $totalSellable = max(0, (int)$stmt->fetchColumn());

    $db->prepare("UPDATE product_variations SET stock_qty = ? WHERE id = ?")
       ->execute([$totalSellable, $varId]);
}

/**
 * Helper lock baris saldo secara terurut berdasarkan location_id ASC (cegah deadlock!)
 */
function lockVariationBalances(PDO $db, int $varId, array $locationIds): array {
    $uniqueIds = array_values(array_unique(array_map('intval', $locationIds)));
    sort($uniqueIds);
    $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
    $stmt = $db->prepare("
        SELECT * FROM inventory_balances
        WHERE product_variation_id = ? AND location_id IN ($placeholders)
        ORDER BY location_id ASC
        FOR UPDATE
    ");
    $stmt->execute(array_merge([$varId], $uniqueIds));
    $locked = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $locked[(int)$row['location_id']] = $row;
    }
    return $locked;
}

/**
 * Ambil breakdown stok lengkap satu variasi
 */
function getVariationStockBreakdown(PDO $db, int $varId): array {
    ensureWarehouseSchema($db);
    $locMap = getLocationMap($db);
    $whId    = (int)($locMap['WAREHOUSE'] ?? 0);
    $shelfId = (int)($locMap['STORE_SHELF'] ?? 0);
    $dmgId   = (int)($locMap['DAMAGED'] ?? 0);

    $stmt = $db->prepare("
        SELECT location_id, quantity, reserved_ecommerce_qty, min_stock
        FROM inventory_balances
        WHERE product_variation_id = ?
    ");
    $stmt->execute([$varId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        try {
            ensureVariationBalances($db, $varId);
            $stmt->execute([$varId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return [
                'warehouse_qty' => 0, 'shelf_qty' => 0, 'damaged_qty' => 0,
                'warehouse_reserved' => 0, 'shelf_reserved' => 0, 'reserved_qty' => 0,
                'pos_available_qty' => 0, 'ecommerce_available_qty' => 0, 'total_sellable_qty' => 0,
            ];
        }
    }

    $whQty = 0; $whRes = 0;
    $shQty = 0; $shRes = 0;
    $dmQty = 0;
    foreach ($rows as $r) {
        $lid = (int)$r['location_id'];
        if ($lid === $whId) {
            $whQty = (int)$r['quantity'];
            $whRes = (int)$r['reserved_ecommerce_qty'];
        } elseif ($lid === $shelfId) {
            $shQty = (int)$r['quantity'];
            $shRes = (int)$r['reserved_ecommerce_qty'];
        } elseif ($lid === $dmgId) {
            $dmQty = (int)$r['quantity'];
        }
    }

    $totalReserved = $whRes + $shRes;
    $totalSellable = $whQty + $shQty;
    return [
        'warehouse_qty'           => $whQty,
        'shelf_qty'               => $shQty,
        'damaged_qty'             => $dmQty,
        'warehouse_reserved'      => $whRes,
        'shelf_reserved'          => $shRes,
        'reserved_qty'            => $totalReserved,
        'pos_available_qty'       => max(0, $shQty - $shRes),
        'ecommerce_available_qty' => max(0, $totalSellable - $totalReserved),
        'total_sellable_qty'      => $totalSellable,
    ];
}

/**
 * Hitung jumlah stok kritis (untuk badge menu Gudang di sidebar)
 */
function getWarehouseLowStockCount(PDO $db): int {
    ensureWarehouseSchema($db);
    $locMap = getLocationMap($db);
    $whId    = (int)($locMap['WAREHOUSE'] ?? 0);
    $shelfId = (int)($locMap['STORE_SHELF'] ?? 0);
    if (!$whId || !$shelfId) return 0;

    try {
        $stmt = $db->prepare("
            SELECT COUNT(*) FROM (
                SELECT pv.id
                FROM product_variations pv
                JOIN products p ON p.id = pv.product_id
                LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = ?
                LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = ?
                WHERE p.is_active = 1 AND pv.is_active = 1
                  AND (
                      COALESCE(ib_s.quantity, 0) <= COALESCE(ib_s.min_stock, pv.min_stock, 5)
                      OR (COALESCE(ib_s.quantity, 0) + COALESCE(ib_w.quantity, 0)) <= COALESCE(pv.min_stock, 5)
                  )
            ) t
        ");
        $stmt->execute([$shelfId, $whId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Cek / catat idempotency key (harus dipanggil di dalam transaksi aktif)
 * Mengembalikan response array lama jika key sudah pernah diproses, atau null jika baru.
 */
function claimIdempotencyKey(PDO $db, ?string $key, string $operation, ?int $userId = null): ?array {
    if (!$key) return null;
    $key = trim($key);
    if ($key === '') return null;

    $stmt = $db->prepare("SELECT response_json FROM inventory_idempotency WHERE idempotency_key = ? FOR UPDATE");
    $stmt->execute([$key]);
    $existing = $stmt->fetchColumn();
    if ($existing !== false) {
        $decoded = json_decode((string)$existing, true);
        return is_array($decoded) ? $decoded : ['success' => true, 'duplicate' => true, 'message' => 'Transaksi sudah pernah diproses.'];
    }

    $db->prepare("INSERT INTO inventory_idempotency (idempotency_key, operation, created_by) VALUES (?, ?, ?)")
       ->execute([$key, $operation, $userId]);
    return null;
}

function finalizeIdempotencyKey(PDO $db, ?string $key, array $response): void {
    if (!$key || trim($key) === '') return;
    $db->prepare("UPDATE inventory_idempotency SET response_json = ? WHERE idempotency_key = ?")
       ->execute([json_encode($response, JSON_UNESCAPED_UNICODE), trim($key)]);
}

/**
 * Tulis satu baris audit mutasi ke stock_movements (append-only)
 */
function logStockMovement(PDO $db, array $data): void {
    $stmt = $db->prepare("
        INSERT INTO stock_movements (
            product_id, product_variation_id, movement_type, quantity,
            source_location_id, destination_location_id,
            before_source_qty, after_source_qty,
            before_dest_qty, after_dest_qty,
            reference_code, idempotency_key, notes, created_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        (int)$data['product_id'],
        (int)$data['product_variation_id'],
        $data['movement_type'],
        (int)$data['quantity'],
        $data['source_location_id'] ?? null,
        $data['destination_location_id'] ?? null,
        $data['before_source_qty'] ?? null,
        $data['after_source_qty'] ?? null,
        $data['before_dest_qty'] ?? null,
        $data['after_dest_qty'] ?? null,
        $data['reference_code'] ?? null,
        $data['idempotency_key'] ?? null,
        $data['notes'] ?? null,
        $data['created_by'] ?? null,
    ]);
}

/**
 * 1. BARANG MASUK KE GUDANG (PO / Supplier Receipt)
 */
function warehouseReceipt(PDO $db, array $items, string $refCode, ?int $userId, string $notes = '', ?string $idempotencyKey = null, string $locationCode = 'WAREHOUSE'): array {
    ensureWarehouseSchema($db);
    $destId = getLocationIdByCode($db, $locationCode);
    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();

    try {
        if ($dup = claimIdempotencyKey($db, $idempotencyKey, 'RECEIPT', $userId)) {
            if ($ownTx) $db->commit();
            return $dup;
        }

        $processed = [];
        foreach ($items as $it) {
            $varId = (int)($it['variation_id'] ?? 0);
            $qty   = (int)($it['qty'] ?? 0);
            if ($varId <= 0 || $qty <= 0) continue;

            $productId = ensureVariationBalances($db, $varId);
            $locked = lockVariationBalances($db, $varId, [$destId]);
            $before = (int)$locked[$destId]['quantity'];
            $after  = $before + $qty;

            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
               ->execute([$after, $locked[$destId]['id']]);

            logStockMovement($db, [
                'product_id'              => $productId,
                'product_variation_id'    => $varId,
                'movement_type'           => 'PURCHASE_IN',
                'quantity'                => $qty,
                'source_location_id'      => null,
                'destination_location_id' => $destId,
                'before_source_qty'       => null,
                'after_source_qty'        => null,
                'before_dest_qty'         => $before,
                'after_dest_qty'          => $after,
                'reference_code'          => $refCode,
                'idempotency_key'         => $idempotencyKey,
                'notes'                   => $notes ?: ('Barang masuk ke ' . getLocationLabel($locationCode)),
                'created_by'              => $userId,
            ]);

            syncVariationStockCache($db, $varId);
            $processed[] = [
                'variation_id' => $varId,
                'qty'          => $qty,
                'before_qty'   => $before,
                'after_qty'    => $after,
            ];
        }

        if (empty($processed)) {
            throw new Exception('Tidak ada item valid untuk barang masuk.');
        }

        $response = [
            'success'        => true,
            'reference_code' => $refCode,
            'location'       => $locationCode,
            'items'          => $processed,
            'message'        => count($processed) . ' item berhasil masuk ke ' . getLocationLabel($locationCode) . '.',
        ];
        finalizeIdempotencyKey($db, $idempotencyKey, $response);
        if ($ownTx) $db->commit();
        return $response;
    } catch (Exception $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * 2. TRANSFER DUA ARAH: TO_SHELF (Gudang -> Rak Toko) | TO_WAREHOUSE (Rak Toko -> Gudang)
 */
function warehouseTransfer(PDO $db, string $direction, array $items, string $refCode, ?int $userId, string $notes = '', ?string $idempotencyKey = null): array {
    ensureWarehouseSchema($db);
    $direction = strtoupper(trim($direction));
    if (!in_array($direction, ['TO_SHELF', 'TO_WAREHOUSE'], true)) {
        throw new Exception("Arah transfer tidak valid: '$direction'. Gunakan TO_SHELF atau TO_WAREHOUSE.");
    }

    $srcCode  = ($direction === 'TO_SHELF') ? 'WAREHOUSE'   : 'STORE_SHELF';
    $destCode = ($direction === 'TO_SHELF') ? 'STORE_SHELF' : 'WAREHOUSE';
    $mvType   = ($direction === 'TO_SHELF') ? 'TRANSFER_TO_SHELF' : 'TRANSFER_TO_WAREHOUSE';

    $srcId  = getLocationIdByCode($db, $srcCode);
    $destId = getLocationIdByCode($db, $destCode);

    // Urutkan item berdasarkan variation_id ASC agar locking antar transaksi selalu konsisten (cegah deadlock)
    $cleanItems = [];
    foreach ($items as $it) {
        $varId = (int)($it['variation_id'] ?? 0);
        $qty   = (int)($it['qty'] ?? 0);
        if ($varId > 0 && $qty > 0) {
            if (!isset($cleanItems[$varId])) $cleanItems[$varId] = 0;
            $cleanItems[$varId] += $qty;
        }
    }
    ksort($cleanItems);

    if (empty($cleanItems)) {
        throw new Exception('Pilih minimal satu item dengan jumlah transfer lebih dari 0.');
    }

    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();

    try {
        if ($dup = claimIdempotencyKey($db, $idempotencyKey, 'TRANSFER_' . $direction, $userId)) {
            if ($ownTx) $db->commit();
            return $dup;
        }

        $processed = [];
        foreach ($cleanItems as $varId => $qty) {
            $productId = ensureVariationBalances($db, $varId);
            // Lock kedua baris sekaligus dengan urutan location_id ASC
            $locked = lockVariationBalances($db, $varId, [$srcId, $destId]);
            $srcRow  = $locked[$srcId];
            $destRow = $locked[$destId];

            $srcBefore  = (int)$srcRow['quantity'];
            $srcRes     = (int)$srcRow['reserved_ecommerce_qty'];
            $srcAvail   = max(0, $srcBefore - $srcRes);
            $destBefore = (int)$destRow['quantity'];

            if ($qty > $srcAvail) {
                $nameStmt = $db->prepare("SELECT CONCAT(p.name, IF(pv.variation_name IS NOT NULL AND pv.variation_name != '', CONCAT(' - ', pv.variation_name), '')) FROM product_variations pv JOIN products p ON p.id = pv.product_id WHERE pv.id = ?");
                $nameStmt->execute([$varId]);
                $itemName = $nameStmt->fetchColumn() ?: ("Varian #$varId");
                throw new Exception("Stok {$itemName} di " . getLocationLabel($srcCode) . " tidak cukup untuk transfer. Tersedia: {$srcAvail} (Fisik: {$srcBefore}, Reservasi E-Com: {$srcRes}), diminta: {$qty}.");
            }

            $srcAfter  = $srcBefore - $qty;
            $destAfter = $destBefore + $qty;

            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
               ->execute([$srcAfter, $srcRow['id']]);
            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
               ->execute([$destAfter, $destRow['id']]);

            logStockMovement($db, [
                'product_id'              => $productId,
                'product_variation_id'    => $varId,
                'movement_type'           => $mvType,
                'quantity'                => $qty,
                'source_location_id'      => $srcId,
                'destination_location_id' => $destId,
                'before_source_qty'       => $srcBefore,
                'after_source_qty'        => $srcAfter,
                'before_dest_qty'         => $destBefore,
                'after_dest_qty'          => $destAfter,
                'reference_code'          => $refCode,
                'idempotency_key'         => $idempotencyKey,
                'notes'                   => $notes ?: ('Transfer ' . getLocationLabel($srcCode) . ' → ' . getLocationLabel($destCode)),
                'created_by'              => $userId,
            ]);

            syncVariationStockCache($db, $varId);
            $processed[] = [
                'variation_id' => $varId,
                'qty'          => $qty,
                'source_before'=> $srcBefore,
                'source_after' => $srcAfter,
                'dest_before'  => $destBefore,
                'dest_after'   => $destAfter,
            ];
        }

        $response = [
            'success'        => true,
            'direction'      => $direction,
            'reference_code' => $refCode,
            'items'          => $processed,
            'message'        => 'Transfer ' . getLocationLabel($srcCode) . ' → ' . getLocationLabel($destCode) . ' berhasil (' . count($processed) . ' item).',
        ];
        finalizeIdempotencyKey($db, $idempotencyKey, $response);
        if ($ownTx) $db->commit();
        return $response;
    } catch (Exception $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * 3. OPNAME / PENYESUAIAN DI LOKASI SPESIFIK
 */
function warehouseAdjust(PDO $db, int $varId, string $locationCode, int $physicalQty, string $refCode, ?int $userId, string $notes = '', ?string $idempotencyKey = null, string $movementType = 'ADJUSTMENT'): array {
    ensureWarehouseSchema($db);
    if ($physicalQty < 0) {
        throw new Exception('Jumlah stok fisik tidak boleh negatif.');
    }
    $locId = getLocationIdByCode($db, $locationCode);
    $ownTx = !$db->inTransaction();
    if ($ownTx) $db->beginTransaction();

    try {
        if ($dup = claimIdempotencyKey($db, $idempotencyKey, 'ADJUST_' . $locationCode, $userId)) {
            if ($ownTx) $db->commit();
            return $dup;
        }

        $productId = ensureVariationBalances($db, $varId);
        $locked = lockVariationBalances($db, $varId, [$locId]);
        $row    = $locked[$locId];
        $before = (int)$row['quantity'];
        $resQty = (int)$row['reserved_ecommerce_qty'];

        if ($physicalQty < $resQty) {
            throw new Exception("Stok fisik (" . $physicalQty . ") tidak boleh lebih kecil dari jumlah reservasi E-Commerce aktif (" . $resQty . ") di " . getLocationLabel($locationCode) . ".");
        }

        $diff = $physicalQty - $before;
        $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
           ->execute([$physicalQty, $row['id']]);

        if ($diff !== 0) {
            logStockMovement($db, [
                'product_id'              => $productId,
                'product_variation_id'    => $varId,
                'movement_type'           => $movementType,
                'quantity'                => abs($diff),
                'source_location_id'      => $diff < 0 ? $locId : null,
                'destination_location_id' => $diff > 0 ? $locId : null,
                'before_source_qty'       => $diff < 0 ? $before : null,
                'after_source_qty'        => $diff < 0 ? $physicalQty : null,
                'before_dest_qty'         => $diff > 0 ? $before : null,
                'after_dest_qty'          => $diff > 0 ? $physicalQty : null,
                'reference_code'          => $refCode,
                'idempotency_key'         => $idempotencyKey,
                'notes'                   => $notes ?: ('Penyesuaian ' . getLocationLabel($locationCode) . ": $before → $physicalQty"),
                'created_by'              => $userId,
            ]);
        }

        syncVariationStockCache($db, $varId);
        $response = [
            'success'      => true,
            'variation_id' => $varId,
            'location'     => $locationCode,
            'before_qty'   => $before,
            'after_qty'    => $physicalQty,
            'diff'         => $diff,
            'message'      => 'Stok ' . getLocationLabel($locationCode) . " diperbarui: $before → $physicalQty.",
        ];
        finalizeIdempotencyKey($db, $idempotencyKey, $response);
        if ($ownTx) $db->commit();
        return $response;
    } catch (Exception $e) {
        if ($ownTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * 4. POS CHECKOUT: HANYA MEMOTONG STORE_SHELF (tolak jika kurang atau jika terpakai reservasi E-Commerce)
 */
function posDeductShelfStock(PDO $db, int $varId, int $qty, string $refCode, ?int $userId = null, string $notes = ''): void {
    ensureWarehouseSchema($db);
    if ($qty <= 0) return;

    $shelfId = getLocationIdByCode($db, 'STORE_SHELF');
    $productId = ensureVariationBalances($db, $varId);
    $locked = lockVariationBalances($db, $varId, [$shelfId]);
    $row = $locked[$shelfId];

    $before = (int)$row['quantity'];
    $resQty = (int)$row['reserved_ecommerce_qty'];
    $avail  = max(0, $before - $resQty);

    if ($qty > $avail) {
        $bd = getVariationStockBreakdown($db, $varId);
        $whInfo = $bd['warehouse_qty'] > 0 ? " (Tersedia di Gudang: {$bd['warehouse_qty']} — perlu transfer ke Rak Toko)" : '';
        throw new Exception("Stok Rak Toko tidak mencukupi! Tersedia di Rak: {$avail}, diminta: {$qty}{$whInfo}");
    }

    $after = $before - $qty;
    $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
       ->execute([$after, $row['id']]);

    logStockMovement($db, [
        'product_id'              => $productId,
        'product_variation_id'    => $varId,
        'movement_type'           => 'POS_SALE_OUT',
        'quantity'                => $qty,
        'source_location_id'      => $shelfId,
        'destination_location_id' => null,
        'before_source_qty'       => $before,
        'after_source_qty'        => $after,
        'before_dest_qty'         => null,
        'after_dest_qty'          => null,
        'reference_code'          => $refCode,
        'notes'                   => $notes ?: "Penjualan Kasir (POS) #$refCode",
        'created_by'              => $userId,
    ]);

    syncVariationStockCache($db, $varId);
}

/**
 * 5. POS RETUR / PEMBATALAN: kembalikan stok ke Rak Toko (STORE_SHELF)
 */
function posRestoreShelfStock(PDO $db, int $varId, int $qty, string $refCode, ?int $userId = null, string $notes = '', string $movementType = 'RETURN'): void {
    ensureWarehouseSchema($db);
    if ($qty <= 0) return;

    $shelfId = getLocationIdByCode($db, 'STORE_SHELF');
    $productId = ensureVariationBalances($db, $varId);
    $locked = lockVariationBalances($db, $varId, [$shelfId]);
    $row = $locked[$shelfId];

    $before = (int)$row['quantity'];
    $after  = $before + $qty;
    $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
       ->execute([$after, $row['id']]);

    logStockMovement($db, [
        'product_id'              => $productId,
        'product_variation_id'    => $varId,
        'movement_type'           => $movementType,
        'quantity'                => $qty,
        'source_location_id'      => null,
        'destination_location_id' => $shelfId,
        'before_source_qty'       => null,
        'after_source_qty'        => null,
        'before_dest_qty'         => $before,
        'after_dest_qty'          => $after,
        'reference_code'          => $refCode,
        'notes'                   => $notes ?: "Retur/Pembatalan ke Rak Toko #$refCode",
        'created_by'              => $userId,
    ]);

    syncVariationStockCache($db, $varId);
}

/**
 * 6. E-COMMERCE CHECKOUT: RESERVASI STOK (Prioritas: WAREHOUSE dulu, lalu STORE_SHELF)
 *    Menghindari bentrok dengan stok Rak Toko kasir & mencegah overselling.
 */
function ecommerceReserveStock(PDO $db, int $saleId, int $varId, int $qty, string $refCode, ?int $userId = null, string $notes = ''): void {
    ensureWarehouseSchema($db);
    if ($qty <= 0) return;

    $whId    = getLocationIdByCode($db, 'WAREHOUSE');
    $shelfId = getLocationIdByCode($db, 'STORE_SHELF');
    $productId = ensureVariationBalances($db, $varId);

    // Lock kedua baris secara terurut location_id ASC (mencegah deadlock dengan POS & transfer)
    $locked = lockVariationBalances($db, $varId, [$whId, $shelfId]);
    $whAvail = max(0, (int)$locked[$whId]['quantity'] - (int)$locked[$whId]['reserved_ecommerce_qty']);
    $shAvail = max(0, (int)$locked[$shelfId]['quantity'] - (int)$locked[$shelfId]['reserved_ecommerce_qty']);
    $totalAvail = $whAvail + $shAvail;

    if ($qty > $totalAvail) {
        throw new Exception("Stok E-Commerce tidak mencukupi! Tersedia: {$totalAvail} (Gudang: {$whAvail} + Rak: {$shAvail}), diminta: {$qty}.");
    }

    // Prioritas alokasi: WAREHOUSE terlebih dahulu, sisa dari STORE_SHELF
    $fromWh = min($qty, $whAvail);
    $fromSh = $qty - $fromWh;

    if ($fromWh > 0) {
        $db->prepare("UPDATE inventory_balances SET reserved_ecommerce_qty = reserved_ecommerce_qty + ? WHERE id = ?")
           ->execute([$fromWh, $locked[$whId]['id']]);
        $db->prepare("INSERT INTO sale_inventory_allocations (sale_id, product_variation_id, location_id, reserved_qty, status) VALUES (?, ?, ?, ?, 'RESERVED')")
           ->execute([$saleId, $varId, $whId, $fromWh]);
        logStockMovement($db, [
            'product_id'              => $productId,
            'product_variation_id'    => $varId,
            'movement_type'           => 'ECOM_RESERVE',
            'quantity'                => $fromWh,
            'source_location_id'      => $whId,
            'destination_location_id' => null,
            'before_source_qty'       => (int)$locked[$whId]['quantity'],
            'after_source_qty'        => (int)$locked[$whId]['quantity'],
            'reference_code'          => $refCode,
            'notes'                   => $notes ?: "Reservasi E-Commerce (Gudang) #$refCode",
            'created_by'              => $userId,
        ]);
    }

    if ($fromSh > 0) {
        $db->prepare("UPDATE inventory_balances SET reserved_ecommerce_qty = reserved_ecommerce_qty + ? WHERE id = ?")
           ->execute([$fromSh, $locked[$shelfId]['id']]);
        $db->prepare("INSERT INTO sale_inventory_allocations (sale_id, product_variation_id, location_id, reserved_qty, status) VALUES (?, ?, ?, ?, 'RESERVED')")
           ->execute([$saleId, $varId, $shelfId, $fromSh]);
        logStockMovement($db, [
            'product_id'              => $productId,
            'product_variation_id'    => $varId,
            'movement_type'           => 'ECOM_RESERVE',
            'quantity'                => $fromSh,
            'source_location_id'      => $shelfId,
            'destination_location_id' => null,
            'before_source_qty'       => (int)$locked[$shelfId]['quantity'],
            'after_source_qty'        => (int)$locked[$shelfId]['quantity'],
            'reference_code'          => $refCode,
            'notes'                   => $notes ?: "Reservasi E-Commerce (Rak Toko) #$refCode",
            'created_by'              => $userId,
        ]);
    }
}

/**
 * 7. E-COMMERCE FULFILLMENT (saat pesanan dikirim / selesai):
 *    Potong quantity & kurangi reserved_ecommerce_qty sesuai alokasi.
 */
function ecommerceFulfillOrder(PDO $db, int $saleId, string $refCode, ?int $userId = null, string $notes = ''): void {
    ensureWarehouseSchema($db);
    $stmt = $db->prepare("SELECT * FROM sale_inventory_allocations WHERE sale_id = ? AND status = 'RESERVED' ORDER BY product_variation_id ASC, location_id ASC FOR UPDATE");
    $stmt->execute([$saleId]);
    $allocs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($allocs as $a) {
        $varId = (int)$a['product_variation_id'];
        $locId = (int)$a['location_id'];
        $qty   = (int)$a['reserved_qty'];
        if ($qty <= 0) continue;

        $productId = ensureVariationBalances($db, $varId);
        $locked = lockVariationBalances($db, $varId, [$locId]);
        $row = $locked[$locId];

        $before = (int)$row['quantity'];
        $after  = max(0, $before - $qty);
        $newRes = max(0, (int)$row['reserved_ecommerce_qty'] - $qty);

        $db->prepare("UPDATE inventory_balances SET quantity = ?, reserved_ecommerce_qty = ? WHERE id = ?")
           ->execute([$after, $newRes, $row['id']]);
        $db->prepare("UPDATE sale_inventory_allocations SET fulfilled_qty = ?, status = 'FULFILLED' WHERE id = ?")
           ->execute([$qty, $a['id']]);

        logStockMovement($db, [
            'product_id'              => $productId,
            'product_variation_id'    => $varId,
            'movement_type'           => 'ECOM_FULFILL_OUT',
            'quantity'                => $qty,
            'source_location_id'      => $locId,
            'destination_location_id' => null,
            'before_source_qty'       => $before,
            'after_source_qty'        => $after,
            'reference_code'          => $refCode,
            'notes'                   => $notes ?: "Pengiriman/Fulfillment E-Commerce #$refCode",
            'created_by'              => $userId,
        ]);

        syncVariationStockCache($db, $varId);
    }
}

/**
 * 8. E-COMMERCE CANCEL / DELETE:
 *    - Jika masih RESERVED -> lepas reservasi (ECOM_RELEASE) tanpa mengubah quantity fisik
 *    - Jika sudah FULFILLED -> kembalikan quantity fisik ke lokasi asalnya (RETURN)
 *    - Jika order lama tanpa record allocation -> kembalikan ke STORE_SHELF
 */
function ecommerceReleaseOrRestoreOrder(PDO $db, int $saleId, string $refCode, ?int $userId = null, string $notes = ''): void {
    ensureWarehouseSchema($db);
    $stmt = $db->prepare("SELECT * FROM sale_inventory_allocations WHERE sale_id = ? AND status IN ('RESERVED', 'FULFILLED') ORDER BY product_variation_id ASC, location_id ASC FOR UPDATE");
    $stmt->execute([$saleId]);
    $allocs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($allocs)) {
        // Fallback kompatibilitas order lama sebelum sistem reservasi
        $sdStmt = $db->prepare("SELECT product_variation_id, qty FROM sale_details WHERE sale_id = ?");
        $sdStmt->execute([$saleId]);
        foreach ($sdStmt->fetchAll(PDO::FETCH_ASSOC) as $sd) {
            posRestoreShelfStock($db, (int)$sd['product_variation_id'], (int)$sd['qty'], $refCode, $userId, $notes ?: "Pembatalan pesanan lama #$refCode", 'RETURN');
        }
        return;
    }

    foreach ($allocs as $a) {
        $varId = (int)$a['product_variation_id'];
        $locId = (int)$a['location_id'];
        $productId = ensureVariationBalances($db, $varId);
        $locked = lockVariationBalances($db, $varId, [$locId]);
        $row = $locked[$locId];

        if ($a['status'] === 'RESERVED') {
            $qty = (int)$a['reserved_qty'];
            $newRes = max(0, (int)$row['reserved_ecommerce_qty'] - $qty);
            $db->prepare("UPDATE inventory_balances SET reserved_ecommerce_qty = ? WHERE id = ?")
               ->execute([$newRes, $row['id']]);
            $db->prepare("UPDATE sale_inventory_allocations SET released_qty = ?, status = 'RELEASED' WHERE id = ?")
               ->execute([$qty, $a['id']]);

            logStockMovement($db, [
                'product_id'              => $productId,
                'product_variation_id'    => $varId,
                'movement_type'           => 'ECOM_RELEASE',
                'quantity'                => $qty,
                'source_location_id'      => null,
                'destination_location_id' => $locId,
                'before_dest_qty'         => (int)$row['quantity'],
                'after_dest_qty'          => (int)$row['quantity'],
                'reference_code'          => $refCode,
                'notes'                   => $notes ?: "Pelepasan reservasi E-Commerce #$refCode",
                'created_by'              => $userId,
            ]);
        } elseif ($a['status'] === 'FULFILLED') {
            $qty = (int)$a['fulfilled_qty'];
            $before = (int)$row['quantity'];
            $after  = $before + $qty;
            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
               ->execute([$after, $row['id']]);
            $db->prepare("UPDATE sale_inventory_allocations SET released_qty = ?, status = 'RELEASED' WHERE id = ?")
               ->execute([$qty, $a['id']]);

            logStockMovement($db, [
                'product_id'              => $productId,
                'product_variation_id'    => $varId,
                'movement_type'           => 'RETURN',
                'quantity'                => $qty,
                'source_location_id'      => null,
                'destination_location_id' => $locId,
                'before_dest_qty'         => $before,
                'after_dest_qty'          => $after,
                'reference_code'          => $refCode,
                'notes'                   => $notes ?: "Retur pesanan E-Commerce #$refCode",
                'created_by'              => $userId,
            ]);
            syncVariationStockCache($db, $varId);
        }
    }
}

/**
 * Terapkan perubahan stok manual (+/-) dari menu Produk / Kelola Varian:
 *  - Penambahan (> 0) selalu masuk ke Gudang (WAREHOUSE) via warehouseReceipt()
 *  - Pengurangan (< 0) mengurangi Gudang terlebih dahulu, lalu Rak Toko jika Gudang tidak cukup
 *  - Otomatis menyinkronkan product_variations.stock_qty = Gudang + Rak Toko
 */
function applyManualStockDelta(PDO $db, int $varId, int $delta, string $refCode, ?int $userId, string $notes = ''): array {
    ensureWarehouseSchema($db);
    ensureVariationBalances($db, $varId);

    $beforeBd = getVariationStockBreakdown($db, $varId);
    $beforeTotal = (int)$beforeBd['warehouse_qty'] + (int)$beforeBd['shelf_qty'];

    if ($delta === 0) {
        syncVariationStockCache($db, $varId);
        return ['before' => $beforeTotal, 'after' => $beforeTotal, 'delta' => 0];
    }

    if ($delta > 0) {
        warehouseReceipt(
            $db,
            [['variation_id' => $varId, 'qty' => $delta]],
            $refCode,
            $userId,
            $notes ?: 'Restok / penambahan stok manual ke Gudang',
            null,
            'WAREHOUSE'
        );
    } else {
        $need = abs($delta);
        $ownTx = !$db->inTransaction();
        if ($ownTx) $db->beginTransaction();
        try {
            $locMap  = getLocationMap($db);
            $whId    = (int)$locMap['WAREHOUSE'];
            $shelfId = (int)$locMap['STORE_SHELF'];
            $locked  = lockVariationBalances($db, $varId, [$whId, $shelfId]);

            $whQty   = (int)$locked[$whId]['quantity'];
            $whRes   = (int)$locked[$whId]['reserved_ecommerce_qty'];
            $whAvail = max(0, $whQty - $whRes);
            $shQty   = (int)$locked[$shelfId]['quantity'];
            $shRes   = (int)$locked[$shelfId]['reserved_ecommerce_qty'];
            $shAvail = max(0, $shQty - $shRes);

            $takeWh = min($need, $whAvail);
            $need  -= $takeWh;
            $takeSh = min($need, $shAvail);
            $productId = (int)$locked[$whId]['product_id'];

            if ($takeWh > 0) {
                $afterWh = $whQty - $takeWh;
                $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
                   ->execute([$afterWh, $locked[$whId]['id']]);
                logStockMovement($db, [
                    'product_id'              => $productId,
                    'product_variation_id'    => $varId,
                    'movement_type'           => 'ADJUSTMENT',
                    'quantity'                => $takeWh,
                    'source_location_id'      => $whId,
                    'destination_location_id' => null,
                    'before_source_qty'       => $whQty,
                    'after_source_qty'        => $afterWh,
                    'reference_code'          => $refCode,
                    'notes'                   => $notes ?: 'Pengurangan stok manual (Gudang)',
                    'created_by'              => $userId,
                ]);
            }

            if ($takeSh > 0) {
                $afterSh = $shQty - $takeSh;
                $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")
                   ->execute([$afterSh, $locked[$shelfId]['id']]);
                logStockMovement($db, [
                    'product_id'              => $productId,
                    'product_variation_id'    => $varId,
                    'movement_type'           => 'ADJUSTMENT',
                    'quantity'                => $takeSh,
                    'source_location_id'      => $shelfId,
                    'destination_location_id' => null,
                    'before_source_qty'       => $shQty,
                    'after_source_qty'        => $afterSh,
                    'reference_code'          => $refCode,
                    'notes'                   => $notes ?: 'Pengurangan stok manual (Rak Toko)',
                    'created_by'              => $userId,
                ]);
            }

            syncVariationStockCache($db, $varId);
            if ($ownTx) $db->commit();
        } catch (Exception $e) {
            if ($ownTx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    $afterBd = getVariationStockBreakdown($db, $varId);
    $afterTotal = (int)$afterBd['warehouse_qty'] + (int)$afterBd['shelf_qty'];
    return [
        'before' => $beforeTotal,
        'after'  => $afterTotal,
        'delta'  => $afterTotal - $beforeTotal,
    ];
}
