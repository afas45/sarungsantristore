<?php
/**
 * Sarung Santri Store - Manajemen Varian & Stok
 * Matrix varian: foto per varian (max 3), quick edit stok, bulk stok masuk, riwayat stok
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);

$db = Database::conn();

$productId = (int)($_GET['product_id'] ?? 0);
if (!$productId) {
    flashMessage('error', 'Produk tidak ditemukan.');
    redirect(BASE_URL . '/admin/products.php');
}

$stmt = $db->prepare("SELECT * FROM products WHERE id = ?");
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product) {
    flashMessage('error', 'Produk tidak ditemukan.');
    redirect(BASE_URL . '/admin/products.php');
}

// Fetch product prices from product_prices table (harga per produk, bukan per varian)
try {
    $stmtPP = $db->prepare("
        SELECT pp.label, pp.selling_price, pt.name as price_type
        FROM product_prices pp
        JOIN price_types pt ON pp.price_type_id = pt.id
        WHERE pp.product_id = ?
        ORDER BY pp.min_qty ASC
    ");
    $stmtPP->execute([$productId]);
    $productPrices = $stmtPP->fetchAll();
} catch (PDOException $e) {
    $productPrices = [];
}

// Group prices by label
$pricesByLabel = [];
foreach ($productPrices as $p) {
    $pricesByLabel[$p['label']] = $p['selling_price'];
}

$pageTitle = 'Varian: ' . $product['name'];
$breadcrumbs = [
    ['label' => 'Produk', 'url' => BASE_URL . '/admin/products.php'],
    ['label' => $product['name']]
];

// =============================================
// AUTO-CREATE stock_logs TABLE IF NOT EXISTS
// =============================================
try {
    $db->exec("CREATE TABLE IF NOT EXISTS stock_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        product_variation_id INT NOT NULL,
        qty_change INT NOT NULL,
        qty_before INT NOT NULL DEFAULT 0,
        qty_after INT NOT NULL DEFAULT 0,
        change_type ENUM('restok','penjualan','adjustment','opname') NOT NULL DEFAULT 'adjustment',
        note VARCHAR(255),
        created_by INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_var_id (product_variation_id)
    )");
} catch (PDOException $e) { /* Table might already exist */ }

// =============================================
// AJAX: IMPORT MASSAL FOTO VARIAN (Nama file = SKU)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajax_import_photo') {
    header('Content-Type: application/json; charset=utf-8');

    $autoCreate = !empty($_POST['auto_create']) && $_POST['auto_create'] !== '0';
    $overwrite  = !empty($_POST['overwrite']) && $_POST['overwrite'] !== '0';
    $defaultQty = max(0, (int)($_POST['default_stock'] ?? 0));
    $customName = sanitize($_POST['variation_name'] ?? '');
    $customSlot = isset($_POST['img_slot']) ? (int)$_POST['img_slot'] : 0;
    $customSku  = trim(sanitize($_POST['sku'] ?? ''));

    if (empty($_FILES['photo']['name']) || ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'status' => 'error', 'message' => 'File foto gagal diunggah atau tidak valid.']);
        exit;
    }

    $origName = (string)$_FILES['photo']['name'];
    $baseName = trim((string)pathinfo($origName, PATHINFO_FILENAME));
    if ($baseName === '') {
        echo json_encode(['success' => false, 'status' => 'error', 'message' => 'Nama file tidak valid untuk acuan SKU.']);
        exit;
    }

    // Helper: gabungkan SKU induk + nama foto (contoh: ABG + 1 => ABG-1)
    $parentSku = trim((string)($product['sku'] ?? ''));
    $buildSkuWithParent = static function (string $rawName) use ($parentSku): string {
        $rawName = trim($rawName);
        if ($rawName === '' || $parentSku === '') return $rawName;
        $pLen = strlen($parentSku);
        if (strcasecmp($rawName, $parentSku) === 0) return $rawName;
        if (strncasecmp($rawName, $parentSku, $pLen) === 0) {
            $nextChar = substr($rawName, $pLen, 1);
            if ($nextChar === '-' || $nextChar === '_') return $rawName;
        }
        return $parentSku . '-' . $rawName;
    };

    $findSkuInDb = static function (string $candidate, bool $sameProductOnly = false) use ($db, $productId): ?array {
        if ($sameProductOnly) {
            $st = $db->prepare("SELECT id, product_id, sku FROM product_variations WHERE product_id = ? AND LOWER(TRIM(sku)) = LOWER(TRIM(?)) LIMIT 1");
            $st->execute([$productId, $candidate]);
        } else {
            $st = $db->prepare("SELECT id, product_id, sku FROM product_variations WHERE LOWER(TRIM(sku)) = LOWER(TRIM(?)) LIMIT 1");
            $st->execute([$candidate]);
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    };

    // Parse SKU dan slot foto (1/2/3)
    $sku  = $customSku !== '' ? $customSku : $buildSkuWithParent($baseName);
    $slot = ($customSlot >= 1 && $customSlot <= 3) ? $customSlot : 1;

    // Jika SKU belum ditentukan secara manual:
    // 1) cek kecocokan langsung (SKU induk-nama file, lalu nama file asli di produk ini saja utk kompatibilitas SKU lama)
    // 2) cek suffix slot _2 / -2 / _3 / -3
    // 3) cek suffix _1 / -1 bila SKU dasarnya ada
    if ($customSku === '') {
        $prefixedName = $buildSkuWithParent($baseName);
        $exactMatch = $findSkuInDb($prefixedName);
        if (!$exactMatch && strcasecmp($prefixedName, $baseName) !== 0) {
            $exactMatch = $findSkuInDb($baseName, true);
        }

        if ($exactMatch) {
            $sku  = $exactMatch['sku'];
            $slot = ($customSlot >= 1 && $customSlot <= 3) ? $customSlot : 1;
        } elseif (preg_match('/^(.+)[-_]([23])$/', $baseName, $m)) {
            $subBase = trim($m[1]);
            $subPrefixed = $buildSkuWithParent($subBase);
            $subMatch = $findSkuInDb($subPrefixed) ?: (strcasecmp($subPrefixed, $subBase) !== 0 ? $findSkuInDb($subBase, true) : null);
            $sku  = $subMatch ? $subMatch['sku'] : $subPrefixed;
            $slot = (int)$m[2];
        } elseif (preg_match('/^(.+)[-_](1)$/', $baseName, $m)) {
            $subBase = trim($m[1]);
            $subPrefixed = $buildSkuWithParent($subBase);
            $subMatch = $findSkuInDb($subPrefixed) ?: (strcasecmp($subPrefixed, $subBase) !== 0 ? $findSkuInDb($subBase, true) : null);
            if ($subMatch) {
                $sku  = $subMatch['sku'];
                $slot = 1;
            }
        }
    }

    // Cari variasi di database berdasarkan SKU (case-insensitive)
    $stmtVar = $db->prepare("SELECT id, product_id, sku, variation_name, image, image2, image3 FROM product_variations WHERE LOWER(TRIM(sku)) = LOWER(TRIM(?)) LIMIT 1");
    $stmtVar->execute([$sku]);
    $existingVar = $stmtVar->fetch(PDO::FETCH_ASSOC);

    if ($existingVar && (int)$existingVar['product_id'] !== $productId) {
        echo json_encode([
            'success' => false,
            'status'  => 'conflict',
            'sku'     => $sku,
            'slot'    => $slot,
            'message' => "SKU \"{$sku}\" sudah terdaftar pada produk lain.",
        ]);
        exit;
    }

    $slotCol = $slot === 1 ? 'image' : ('image' . $slot);

    // Jika varian sudah ada & slot sudah terisi & tidak overwrite -> skip
    if ($existingVar && !empty($existingVar[$slotCol]) && !$overwrite) {
        echo json_encode([
            'success' => true,
            'status'  => 'skipped',
            'sku'     => $existingVar['sku'],
            'slot'    => $slot,
            'message' => "Dilewati (foto slot {$slot} sudah terisi).",
        ]);
        exit;
    }

    // Jika varian belum ada dan auto-create dimatikan -> skip
    if (!$existingVar && !$autoCreate) {
        echo json_encode([
            'success' => false,
            'status'  => 'skipped',
            'sku'     => $sku,
            'slot'    => $slot,
            'message' => "SKU \"{$sku}\" belum terdaftar (auto-buat dimatikan).",
        ]);
        exit;
    }

    // Upload & optimasi gambar ke uploads/variants/
    $upload = uploadImage($_FILES['photo'], 'variants');
    if (!$upload['success']) {
        echo json_encode([
            'success' => false,
            'status'  => 'error',
            'sku'     => $sku,
            'slot'    => $slot,
            'message' => $upload['message'] ?? 'Gagal mengunggah gambar.',
        ]);
        exit;
    }

    try {
        if ($existingVar) {
            $oldImg = $existingVar[$slotCol] ?? '';
            $db->prepare("UPDATE product_variations SET {$slotCol} = ?, is_active = 1 WHERE id = ? AND product_id = ?")
               ->execute([$upload['path'], $existingVar['id'], $productId]);
            ensureWarehouseSchema($db);
            ensureVariationBalances($db, (int)$existingVar['id']);
            if (!empty($oldImg) && $oldImg !== $upload['path']) {
                deleteUploadedFile($oldImg);
            }
            echo json_encode([
                'success'        => true,
                'status'         => 'updated',
                'sku'            => $existingVar['sku'],
                'variation_name' => $existingVar['variation_name'] ?: $existingVar['sku'],
                'slot'           => $slot,
                'path'           => $upload['path'],
                'message'        => "Foto slot {$slot} diperbarui untuk \"{$existingVar['sku']}\".",
            ]);
        } else {
            // Buat nama varian otomatis dari SKU jika kosong
            $varName = $customName;
            if ($varName === '') {
                $parentSku = trim((string)($product['sku'] ?? ''));
                $derived = $sku;
                if ($parentSku !== '' && stripos($derived, $parentSku) === 0) {
                    $rest = ltrim(substr($derived, strlen($parentSku)), "-_ \t");
                    if ($rest !== '') $derived = $rest;
                }
                $varName = trim((string)preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', $derived)));
                if ($varName === '') $varName = $sku;
            }

            $db->prepare("INSERT INTO product_variations (product_id, sku, variation_name, {$slotCol}, stock_qty, base_price, is_active) VALUES (?, ?, ?, ?, 0, ?, 1)")
               ->execute([$productId, $sku, $varName, $upload['path'], $product['base_price']]);
            $newVarId = (int)$db->lastInsertId();

            // Stok awal dari import massal masuk ke Gudang (WAREHOUSE)
            $userId = getCurrentUser()['id'] ?? null;
            ensureWarehouseSchema($db);
            ensureVariationBalances($db, $newVarId);

            if ($defaultQty > 0) {
                warehouseReceipt(
                    $db,
                    [['variation_id' => $newVarId, 'qty' => $defaultQty]],
                    'IMP-VAR-' . $sku,
                    $userId ? (int)$userId : null,
                    'Stok awal import massal varian & foto',
                    null,
                    'WAREHOUSE'
                );
                $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, 0, ?, 'restok', 'Import massal varian & foto (Gudang)', ?)")
                   ->execute([$newVarId, $defaultQty, $defaultQty, $userId]);
            }

            echo json_encode([
                'success'        => true,
                'status'         => 'created',
                'sku'            => $sku,
                'variation_name' => $varName,
                'slot'           => $slot,
                'path'           => $upload['path'],
                'message'        => "Varian baru \"{$varName}\" ({$sku}) dibuat + foto slot {$slot}.",
            ]);
        }
    } catch (PDOException $e) {
        deleteUploadedFile($upload['path']);
        echo json_encode([
            'success' => false,
            'status'  => 'error',
            'sku'     => $sku,
            'slot'    => $slot,
            'message' => 'Error database: ' . $e->getMessage(),
        ]);
    }
    exit;
}

// =============================================
// HANDLE ACTIONS
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'add_variation') {
        $sku = sanitize($_POST['sku'] ?? '');
        $variation_name = sanitize($_POST['variation_name'] ?? '');
        $stock_qty = (int)$_POST['stock_qty'];
        
        // Handle variant image upload (max 3)
        $imgPaths = ['var_image' => null, 'var_image2' => null, 'var_image3' => null];
        foreach (['var_image', 'var_image2', 'var_image3'] as $imgField) {
            if (!empty($_FILES[$imgField]['name'])) {
                $upload = uploadImage($_FILES[$imgField], 'variants');
                if ($upload['success']) {
                    $imgPaths[$imgField] = $upload['path'];
                } else {
                    flashMessage('error', $upload['message']);
                    redirect(BASE_URL . '/admin/variations.php?product_id=' . $productId);
                }
            }
        }
        
        if (empty($sku)) {
            // Auto-generate SKU from parent SKU and variation name
            $parentSku = $product['sku'] ?: 'SKU';
            $varPart = $variation_name ? str_replace(' ', '-', trim($variation_name)) : rand(100, 999);
            $sku = $parentSku . '-' . $varPart;
        }

        // Cek duplikasi SKU secara case-insensitive
        $stmt = $db->prepare("SELECT COUNT(*) FROM product_variations WHERE LOWER(TRIM(sku)) = LOWER(TRIM(?))");
        $stmt->execute([$sku]);
        if ($stmt->fetchColumn() > 0) {
            flashMessage('error', 'Gagal! SKU Varian "' . htmlspecialchars($sku) . '" sudah digunakan.');
            redirect(BASE_URL . '/admin/variations.php?product_id=' . $productId);
            exit;
        }
        
        try {
            $stmt = $db->prepare("INSERT INTO product_variations (product_id, sku, variation_name, image, image2, image3, stock_qty, base_price, is_active) VALUES (?, ?, ?, ?, ?, ?, 0, ?, 1)");
            $stmt->execute([$productId, $sku, $variation_name ?: null, $imgPaths['var_image'], $imgPaths['var_image2'], $imgPaths['var_image3'], $product['base_price']]);
            $newVarId = (int)$db->lastInsertId();
            
            // Stok awal varian baru masuk ke Gudang (WAREHOUSE)
            $userId = getCurrentUser()['id'] ?? null;
            ensureWarehouseSchema($db);
            ensureVariationBalances($db, $newVarId);
            
            if ($stock_qty > 0) {
                warehouseReceipt(
                    $db,
                    [['variation_id' => $newVarId, 'qty' => $stock_qty]],
                    'VAR-INIT-' . $sku,
                    $userId ? (int)$userId : null,
                    'Stok awal varian baru',
                    null,
                    'WAREHOUSE'
                );
                $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$newVarId, $stock_qty, 0, $stock_qty, 'restok', 'Stok awal varian baru (Gudang)', $userId]);
            }
            
            flashMessage('success', 'Varian "' . htmlspecialchars($variation_name ?: $sku) . '" berhasil ditambahkan.' . ($stock_qty > 0 ? ' Stok awal masuk ke Gudang.' : ''));
        } catch (PDOException $e) {
            if ($e->getCode() == '23000') {
                flashMessage('error', 'Gagal! SKU "' . htmlspecialchars($sku) . '" sudah digunakan.');
            } else {
                flashMessage('error', 'Terjadi kesalahan sistem saat menambah varian.');
            }
        }
    }
    
    if ($action === 'edit_variation') {
        $id = (int)$_POST['var_id'];
        $sku = sanitize($_POST['sku'] ?? '');
        $variation_name = sanitize($_POST['variation_name'] ?? '');
        $new_stock = (int)$_POST['stock_qty'];
        
        // Handle variant image upload
        $imgPaths = ['var_image' => null, 'var_image2' => null, 'var_image3' => null];
        foreach (['var_image', 'var_image2', 'var_image3'] as $imgField) {
            if (!empty($_FILES[$imgField]['name'])) {
                $upload = uploadImage($_FILES[$imgField], 'variants');
                if ($upload['success']) $imgPaths[$imgField] = $upload['path'];
            }
        }
        
        if (empty($sku)) {
            // Auto-generate SKU from parent SKU and variation name
            $parentSku = $product['sku'] ?: 'SKU';
            $varPart = $variation_name ? str_replace(' ', '-', trim($variation_name)) : rand(100, 999);
            $sku = $parentSku . '-' . $varPart;
        }
        
        $stmt = $db->prepare("SELECT image, image2, image3, stock_qty FROM product_variations WHERE id = ?");
        $stmt->execute([$id]);
        $oldVar = $stmt->fetch(PDO::FETCH_ASSOC);
        $oldStock = (int)$oldVar['stock_qty'];
        
        $finalImg = $imgPaths['var_image'] ?: $oldVar['image'];
        if ($imgPaths['var_image'] && !empty($oldVar['image'])) deleteUploadedFile($oldVar['image']);
        $finalImg2 = $imgPaths['var_image2'] ?: $oldVar['image2'];
        if ($imgPaths['var_image2'] && !empty($oldVar['image2'])) deleteUploadedFile($oldVar['image2']);
        $finalImg3 = $imgPaths['var_image3'] ?: $oldVar['image3'];
        if ($imgPaths['var_image3'] && !empty($oldVar['image3'])) deleteUploadedFile($oldVar['image3']);
        
        // Cek duplikasi SKU secara case-insensitive
        $stmt = $db->prepare("SELECT COUNT(*) FROM product_variations WHERE LOWER(TRIM(sku)) = LOWER(TRIM(?)) AND id != ?");
        $stmt->execute([$sku, $id]);
        if ($stmt->fetchColumn() > 0) {
            flashMessage('error', 'Gagal! SKU Varian "' . htmlspecialchars($sku) . '" sudah digunakan.');
            redirect(BASE_URL . '/admin/variations.php?product_id=' . $productId);
            exit;
        }

        try {
            $stmt = $db->prepare("UPDATE product_variations SET sku=?, variation_name=?, image=?, image2=?, image3=? WHERE id=? AND product_id=?");
            $stmt->execute([$sku, $variation_name ?: null, $finalImg, $finalImg2, $finalImg3, $id, $productId]);
            
            ensureWarehouseSchema($db);
            ensureVariationBalances($db, $id);
            $bdOld = getVariationStockBreakdown($db, $id);
            $oldTotal = (int)$bdOld['warehouse_qty'] + (int)$bdOld['shelf_qty'];
            $diff = $new_stock - $oldTotal;
            
            // Log & terapkan perubahan stok (penambahan masuk ke Gudang, pengurangan kurangi Gudang dulu lalu Rak)
            if ($diff !== 0) {
                $note = sanitize($_POST['stock_note'] ?? ($diff > 0 ? 'Penambahan stok manual (Gudang)' : 'Pengurangan stok manual'));
                $userId = getCurrentUser()['id'] ?? null;
                $res = applyManualStockDelta($db, $id, $diff, 'VAR-EDIT-' . $id . '-' . time(), $userId ? (int)$userId : null, $note);
                if ($res['delta'] !== 0) {
                    $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                       ->execute([$id, $res['delta'], $res['before'], $res['after'], $res['delta'] > 0 ? 'restok' : 'adjustment', $note, $userId]);
                }
            } else {
                syncVariationStockCache($db, $id);
            }
            
            flashMessage('success', 'Varian berhasil diperbarui.');
        } catch (PDOException $e) {
            if ($e->getCode() == '23000') {
                flashMessage('error', 'Gagal! SKU "' . htmlspecialchars($sku) . '" sudah digunakan.');
            } else {
                flashMessage('error', 'Terjadi kesalahan sistem saat memperbarui varian.');
            }
        }
    }
    
    if ($action === 'quick_stock') {
        // Quick add/subtract stock for a variant (penambahan masuk ke Gudang)
        $var_id = (int)$_POST['var_id'];
        $qty_change = (int)$_POST['qty_change'];
        $change_type = in_array($_POST['change_type'] ?? '', ['restok', 'penjualan', 'adjustment']) ? $_POST['change_type'] : 'adjustment';
        $note = sanitize($_POST['note'] ?? '');
        $userId = getCurrentUser()['id'] ?? null;
        
        $stmt = $db->prepare("SELECT id FROM product_variations WHERE id = ? AND product_id = ?");
        $stmt->execute([$var_id, $productId]);
        if ($stmt->fetchColumn()) {
            $res = applyManualStockDelta(
                $db,
                $var_id,
                $qty_change,
                'VAR-QS-' . $var_id . '-' . time(),
                $userId ? (int)$userId : null,
                $note ?: ($qty_change > 0 ? 'Penambahan stok manual ke Gudang' : 'Pengurangan stok manual')
            );
            $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
               ->execute([$var_id, $res['delta'], $res['before'], $res['after'], $change_type, $note ?: 'Perubahan stok manual (Gudang)', $userId]);
            flashMessage('success', 'Stok berhasil diperbarui: ' . $res['before'] . ' → ' . $res['after'] . ' pcs' . ($qty_change > 0 ? ' (masuk ke Gudang)' : ''));
        }
    }
    
    if ($action === 'bulk_stock') {
        // Bulk distribute stock to multiple variants (penambahan masuk ke Gudang)
        $varStocks = $_POST['bulk_stock'] ?? [];
        $bulkNote = sanitize($_POST['bulk_note'] ?? 'Restok massal');
        $userId = getCurrentUser()['id'] ?? null;
        $updated = 0;
        $batchRef = 'VAR-BULK-' . date('Ymd-His');
        
        foreach ($varStocks as $varId => $qty) {
            $varId = (int)$varId;
            $qty = (int)$qty;
            if ($qty === 0) continue;
            
            // Verify variant belongs to this product
            $stmt = $db->prepare("SELECT id FROM product_variations WHERE id = ? AND product_id = ?");
            $stmt->execute([$varId, $productId]);
            if (!$stmt->fetchColumn()) continue;
            
            $res = applyManualStockDelta(
                $db,
                $varId,
                $qty,
                $batchRef,
                $userId ? (int)$userId : null,
                $bulkNote . ($qty > 0 ? ' (Gudang)' : '')
            );
            if ($res['delta'] !== 0) {
                $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$varId, $res['delta'], $res['before'], $res['after'], 'restok', $bulkNote . ($qty > 0 ? ' (Gudang)' : ''), $userId]);
                $updated++;
            }
        }
        
        flashMessage('success', "Stok massal berhasil diperbarui untuk $updated varian (penambahan masuk ke Gudang).");
    }
    
    if ($action === 'delete_variation') {
        $id = (int)$_POST['var_id'];
        try {
            $stmt = $db->prepare("SELECT COUNT(*) FROM sale_details WHERE product_variation_id = ?");
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() > 0) {
                flashMessage('error', 'Varian tidak bisa dihapus karena sudah ada transaksi penjualan.');
            } else {
                $stmt = $db->prepare("SELECT image, image2, image3 FROM product_variations WHERE id = ?");
                $stmt->execute([$id]);
                $imgs = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $db->prepare("DELETE FROM product_variations WHERE id = ? AND product_id = ?")->execute([$id, $productId]);
                
                if (!empty($imgs['image'])) deleteUploadedFile($imgs['image']);
                if (!empty($imgs['image2'])) deleteUploadedFile($imgs['image2']);
                if (!empty($imgs['image3'])) deleteUploadedFile($imgs['image3']);
                flashMessage('success', 'Varian berhasil dihapus.');
            }
        } catch (PDOException $e) {
            flashMessage('error', 'Gagal menghapus varian: ' . $e->getMessage());
        }
    }
    
    if ($action === 'delete_var_image') {
        $id = (int)$_POST['var_id'];
        $imgSlot = (int)($_POST['img_slot'] ?? 1);
        
        $stmt = $db->prepare("SELECT image, image2, image3 FROM product_variations WHERE id = ? AND product_id = ?");
        $stmt->execute([$id, $productId]);
        $imgs = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($imgSlot === 1 && !empty($imgs['image'])) {
            deleteUploadedFile($imgs['image']);
            $db->prepare("UPDATE product_variations SET image = NULL WHERE id = ?")->execute([$id]);
        } elseif ($imgSlot === 2 && !empty($imgs['image2'])) {
            deleteUploadedFile($imgs['image2']);
            $db->prepare("UPDATE product_variations SET image2 = NULL WHERE id = ?")->execute([$id]);
        } elseif ($imgSlot === 3 && !empty($imgs['image3'])) {
            deleteUploadedFile($imgs['image3']);
            $db->prepare("UPDATE product_variations SET image3 = NULL WHERE id = ?")->execute([$id]);
        }
        flashMessage('success', 'Foto varian berhasil dihapus.');
    }
    
    // Harga produk kini dikelola di halaman Harga Produk (/admin/prices.php)
    // Action add_tier dan delete_tier sudah dipindahkan ke prices.php
    
    if ($action === 'distribute_stock') {
        // Bongkar stok dari satu varian Seri ke varian-varian spesifik
        $sourceVarId = (int)$_POST['source_var_id'];
        $distribusi  = $_POST['distribusi'] ?? []; // [target_var_id => qty]
        $note        = sanitize($_POST['dist_note'] ?? 'Distribusi stok bongkar seri');
        $userId      = getCurrentUser()['id'] ?? null;
        
        // Validate source belongs to this product
        $stmt = $db->prepare("SELECT stock_qty, variation_name, sku FROM product_variations WHERE id = ? AND product_id = ?");
        $stmt->execute([$sourceVarId, $productId]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$source) {
            flashMessage('error', 'Varian sumber tidak ditemukan.');
        } else {
            $sourceStock    = (int)$source['stock_qty'];
            $sourceName     = $source['variation_name'] ?: $source['sku'];
            $totalDistribusi = 0;
            $validItems     = [];
            
            foreach ($distribusi as $targetId => $qty) {
                $targetId = (int)$targetId;
                $qty      = (int)$qty;
                if ($qty <= 0 || $targetId === $sourceVarId) continue;
                // Verify target belongs to this product
                $chk = $db->prepare("SELECT id, stock_qty, variation_name, sku FROM product_variations WHERE id = ? AND product_id = ?");
                $chk->execute([$targetId, $productId]);
                $target = $chk->fetch(PDO::FETCH_ASSOC);
                if (!$target) continue;
                $validItems[$targetId] = ['qty' => $qty, 'old_stock' => (int)$target['stock_qty'], 'name' => ($target['variation_name'] ?: $target['sku'])];
                $totalDistribusi += $qty;
            }
            
            if ($totalDistribusi <= 0) {
                flashMessage('error', 'Tidak ada stok yang akan didistribusikan.');
            } elseif ($totalDistribusi > $sourceStock) {
                flashMessage('error', "Jumlah distribusi ($totalDistribusi) melebihi stok varian sumber ($sourceStock).");
            } else {
                try {
                    ensureWarehouseSchema($db);
                    $db->beginTransaction();
                    
                    $distRef = 'DIST-' . date('Ymd-His');
                    $locMap = getLocationMap($db);
                    $whId = (int)$locMap['WAREHOUSE'];
                    $shId = (int)$locMap['STORE_SHELF'];
                    
                    ensureVariationBalances($db, $sourceVarId);
                    $srcLocked = lockVariationBalances($db, $sourceVarId, [$whId, $shId]);
                    $srcWh = (int)$srcLocked[$whId]['quantity'];
                    $srcSh = (int)$srcLocked[$shId]['quantity'];
                    $srcWhAvail = max(0, $srcWh - (int)$srcLocked[$whId]['reserved_ecommerce_qty']);
                    $srcShAvail = max(0, $srcSh - (int)$srcLocked[$shId]['reserved_ecommerce_qty']);
                    $sourceStock = $srcWh + $srcSh;
                    if ($totalDistribusi > ($srcWhAvail + $srcShAvail)) {
                        throw new Exception("Stok tersedia (di luar reservasi E-Commerce) tidak mencukupi untuk bongkar seri.");
                    }
                    
                    // Kurangi dari sumber (prioritas Gudang dulu, lalu Rak Toko)
                    $takeFromWh = min($totalDistribusi, $srcWhAvail);
                    $takeFromSh = $totalDistribusi - $takeFromWh;
                    if ($takeFromWh > 0) {
                        $afterSrcWh = $srcWh - $takeFromWh;
                        $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")->execute([$afterSrcWh, $srcLocked[$whId]['id']]);
                        logStockMovement($db, [
                            'product_id' => $productId, 'product_variation_id' => $sourceVarId,
                            'movement_type' => 'ADJUSTMENT', 'quantity' => $takeFromWh,
                            'source_location_id' => $whId, 'destination_location_id' => null,
                            'before_source_qty' => $srcWh, 'after_source_qty' => $afterSrcWh,
                            'reference_code' => $distRef, 'notes' => "Bongkar seri ke varian spesifik. $note", 'created_by' => $userId,
                        ]);
                    }
                    if ($takeFromSh > 0) {
                        $afterSrcSh = $srcSh - $takeFromSh;
                        $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")->execute([$afterSrcSh, $srcLocked[$shId]['id']]);
                        logStockMovement($db, [
                            'product_id' => $productId, 'product_variation_id' => $sourceVarId,
                            'movement_type' => 'ADJUSTMENT', 'quantity' => $takeFromSh,
                            'source_location_id' => $shId, 'destination_location_id' => null,
                            'before_source_qty' => $srcSh, 'after_source_qty' => $afterSrcSh,
                            'reference_code' => $distRef, 'notes' => "Bongkar seri ke varian spesifik. $note", 'created_by' => $userId,
                        ]);
                    }
                    syncVariationStockCache($db, $sourceVarId);
                    $newSourceStock = $sourceStock - $totalDistribusi;
                    $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                       ->execute([$sourceVarId, -$totalDistribusi, $sourceStock, $newSourceStock, 'restok', "Bongkar seri: -$totalDistribusi pcs ke varian spesifik. $note", $userId]);
                    
                    // Tambah stok ke masing-masing target (diprioritaskan ke Gudang agar stok hasil bongkar rapi)
                    $remWh = $takeFromWh;
                    foreach ($validItems as $targetId => $info) {
                        ensureVariationBalances($db, $targetId);
                        $tLocked = lockVariationBalances($db, $targetId, [$whId, $shId]);
                        $tWh = (int)$tLocked[$whId]['quantity'];
                        $tSh = (int)$tLocked[$shId]['quantity'];
                        $tBefore = $tWh + $tSh;
                        
                        $addWh = min($info['qty'], $remWh);
                        $remWh -= $addWh;
                        $addSh = $info['qty'] - $addWh;
                        
                        if ($addWh > 0) {
                            $afterTWh = $tWh + $addWh;
                            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")->execute([$afterTWh, $tLocked[$whId]['id']]);
                            logStockMovement($db, [
                                'product_id' => $productId, 'product_variation_id' => $targetId,
                                'movement_type' => 'ADJUSTMENT', 'quantity' => $addWh,
                                'source_location_id' => null, 'destination_location_id' => $whId,
                                'before_dest_qty' => $tWh, 'after_dest_qty' => $afterTWh,
                                'reference_code' => $distRef, 'notes' => "Hasil bongkar seri \"$sourceName\". $note", 'created_by' => $userId,
                            ]);
                        }
                        if ($addSh > 0) {
                            $afterTSh = $tSh + $addSh;
                            $db->prepare("UPDATE inventory_balances SET quantity = ? WHERE id = ?")->execute([$afterTSh, $tLocked[$shId]['id']]);
                            logStockMovement($db, [
                                'product_id' => $productId, 'product_variation_id' => $targetId,
                                'movement_type' => 'ADJUSTMENT', 'quantity' => $addSh,
                                'source_location_id' => null, 'destination_location_id' => $shId,
                                'before_dest_qty' => $tSh, 'after_dest_qty' => $afterTSh,
                                'reference_code' => $distRef, 'notes' => "Hasil bongkar seri \"$sourceName\". $note", 'created_by' => $userId,
                            ]);
                        }
                        syncVariationStockCache($db, $targetId);
                        $newTargetStock = $tBefore + $info['qty'];
                        $db->prepare("INSERT INTO stock_logs (product_variation_id, qty_change, qty_before, qty_after, change_type, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$targetId, $info['qty'], $tBefore, $newTargetStock, 'restok', "Distribusi dari varian \"$sourceName\": +{$info['qty']} pcs. $note", $userId]);
                    }
                    
                    $db->commit();
                    flashMessage('success', "Berhasil mendistribusikan $totalDistribusi pcs dari varian \"$sourceName\" ke " . count($validItems) . " varian.");
                } catch (Exception $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    flashMessage('error', 'Gagal mendistribusikan stok: ' . $e->getMessage());
                }
            }
        }
    }
    
    redirect(BASE_URL . '/admin/variations.php?product_id=' . $productId);
}

// =============================================
// FETCH VARIATIONS (stok disinkronkan dari Gudang + Rak Toko)
// =============================================
ensureWarehouseSchema($db);
$varLocMap = getLocationMap($db);
$varWhId   = (int)($varLocMap['WAREHOUSE'] ?? 0);
$varShId   = (int)($varLocMap['STORE_SHELF'] ?? 0);

$stmt = $db->prepare("
    SELECT pv.*,
           COALESCE(ib_w.quantity, 0) AS warehouse_qty,
           COALESCE(ib_s.quantity, 0) AS shelf_qty,
           (COALESCE(ib_w.quantity, 0) + COALESCE(ib_s.quantity, 0)) AS stock_qty
    FROM product_variations pv
    LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = $varWhId
    LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = $varShId
    WHERE pv.product_id = ?
    ORDER BY pv.id
");
$stmt->execute([$productId]);
$variations = $stmt->fetchAll();

// Fetch last 5 stock logs per variation
foreach ($variations as &$var) {
    $stmtLog = $db->prepare("SELECT * FROM stock_logs WHERE product_variation_id = ? ORDER BY created_at DESC LIMIT 5");
    $stmtLog->execute([$var['id']]);
    $var['stock_logs'] = $stmtLog->fetchAll();
}
unset($var);

// Total stock
$totalStock = array_sum(array_column($variations, 'stock_qty'));

// Category name
$stmt = $db->prepare("SELECT name FROM categories WHERE id = ?");
$stmt->execute([$product['category_id']]);
$categoryName = $stmt->fetchColumn() ?: '-';

include INCLUDES_PATH . '/header.php';
?>

<style>
/* Variant Grid Container */
.variant-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
@media (max-width: 768px) {
    .variant-grid {
        grid-template-columns: 1fr;
    }
    .variant-card-header {
        min-width: max-content;
    }
    .toolbar {
        flex-wrap: wrap;
        gap: 12px;
    }
    .toolbar > div {
        margin-left: 0 !important;
        width: 100%;
        justify-content: flex-start;
        flex-wrap: wrap;
    }
}

/* Variant Matrix Styles */
.variant-matrix-card {
    background: var(--card-bg);
    border-radius: var(--border-radius);
    border: 1px solid var(--border-color);
    box-shadow: var(--shadow-xs);
    margin-bottom: 0;
    overflow-x: auto;
    overflow-y: hidden;
    -webkit-overflow-scrolling: touch;
    transition: box-shadow var(--transition-fast);
}
.variant-matrix-card:hover { box-shadow: var(--shadow-md); }

.variant-card-header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    background: linear-gradient(135deg, #fdf8f6, #faf0ec);
    border-bottom: 1px solid var(--border-color);
}

.variant-photos {
    display: flex;
    gap: 6px;
    align-items: center;
}

.variant-photo-slot {
    position: relative;
    width: 52px;
    height: 52px;
    border-radius: var(--border-radius-sm);
    overflow: hidden;
    background: var(--gray-100);
    border: 2px dashed var(--border-color);
    flex-shrink: 0;
}

.variant-photo-slot img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.variant-photo-slot .photo-del {
    position: absolute;
    top: 2px;
    right: 2px;
    width: 18px;
    height: 18px;
    background: rgba(220, 38, 38, 0.85);
    color: #fff;
    border: none;
    border-radius: 50%;
    font-size: 10px;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    line-height: 1;
    padding: 0;
    transition: background var(--transition-fast);
}

.variant-photo-slot .photo-del:hover { background: #dc2626; }

.variant-photo-slot.empty {
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--gray-300);
    cursor: pointer;
    transition: all var(--transition-fast);
}

.variant-photo-slot.empty:hover {
    border-color: var(--primary-400);
    background: var(--primary-50);
    color: var(--primary-400);
}

.stock-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: var(--primary-600);
    color: #fff;
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 0.8125rem;
    font-weight: 700;
    white-space: nowrap;
}

.stock-badge .stock-unit {
    font-size: 0.68em;
    opacity: 0.9;
    line-height: 1;
}

.stock-badge.low { background: var(--danger); }
.stock-badge.medium { background: var(--warning); }

@media (max-width: 768px) {
    .stock-badge {
        font-size: 0.75rem;
        padding: 5px 10px;
    }

    .stock-badge .stock-unit {
        font-size: 0.7em;
    }
}

.quick-stock-form {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 10px 18px;
    background: #fffaf8;
    border-top: 1px solid var(--border-color);
    flex-wrap: wrap;
}

.quick-stock-input {
    width: 90px;
    padding: 6px 10px;
    border: 1.5px solid var(--border-color);
    border-radius: var(--border-radius-sm);
    font-size: 0.875rem;
    font-weight: 600;
    text-align: center;
}

.quick-stock-input:focus {
    border-color: var(--primary-500);
    outline: none;
    box-shadow: 0 0 0 2px rgba(188, 57, 8, 0.1);
}

.log-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 0;
    border-bottom: 1px solid var(--border-color);
    font-size: 0.75rem;
}

.log-item:last-child { border-bottom: none; }

.log-change.positive { color: var(--success); font-weight: 700; }
.log-change.negative { color: var(--danger); font-weight: 700; }

.total-stock-banner {
    background: linear-gradient(135deg, var(--primary-700), var(--primary-800));
    color: #fff;
    border-radius: var(--border-radius);
    padding: 16px 24px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 20px;
    gap: 16px;
    box-shadow: var(--shadow-md);
}

.variant-name-tag {
    font-size: 0.9375rem;
    font-weight: 700;
    color: var(--gray-800);
}

.variant-sku-tag {
    font-size: 0.75rem;
    color: var(--gray-500);
    font-family: var(--font-mono);
}
</style>

<!-- Product Header Card -->
<div class="card mb-24" style="background: linear-gradient(135deg, var(--primary-600) 0%, var(--primary-800) 100%); color:#fff; border:none;">
    <div class="card-body" style="padding: 20px 24px;">
        <div class="d-flex items-center gap-16 justify-between flex-wrap">
            <div class="d-flex items-center gap-16">
                <?php if ($product['image']): ?>
                    <img src="<?= BASE_URL . '/' . $product['image'] ?>" style="width:72px;height:72px;border-radius:var(--border-radius);object-fit:cover;border:3px solid rgba(255,255,255,0.3);">
                <?php else: ?>
                    <div style="width:72px;height:72px;border-radius:var(--border-radius);background:rgba(255,255,255,0.15);display:flex;align-items:center;justify-content:center;">
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,0.8)" stroke-width="2"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
                    </div>
                <?php endif; ?>
                <div>
                    <div style="font-size:0.75rem;opacity:0.7;margin-bottom:2px;">📦 <?= htmlspecialchars($categoryName) ?></div>
                    <h3 style="color:#fff; font-size:1.25rem; margin-bottom:4px;"><?= htmlspecialchars($product['name']) ?></h3>
                    <div style="display:flex; gap:12px; flex-wrap:wrap; font-size:0.8rem; opacity:0.9;">
                        <span>HPP: <strong><?= formatRupiah($product['base_price']) ?></strong></span>
                        <?php if (!empty($pricesByLabel['Eceran'])): ?>
                        <span>Eceran: <strong><?= formatRupiah($pricesByLabel['Eceran']) ?></strong></span>
                        <?php endif; ?>
                        <?php if (!empty($pricesByLabel['Grosir'])): ?>
                        <span>Grosir: <strong><?= formatRupiah($pricesByLabel['Grosir']) ?></strong></span>
                        <?php endif; ?>
                        <?php if (!empty($pricesByLabel['Reseller'])): ?>
                        <span>Reseller: <strong><?= formatRupiah($pricesByLabel['Reseller']) ?></strong></span>
                        <?php endif; ?>
                        <?php if (empty($productPrices)): ?>
                        <span style="background:rgba(246,170,28,0.2); padding:2px 8px; border-radius:10px; color:#f6aa1c;">⚠ Belum ada harga</span>
                        <?php endif; ?>
                        <a href="<?= BASE_URL ?>/admin/prices.php?search=<?= urlencode($product['name']) ?>" style="color:#fff; text-decoration:underline;">Atur Harga</a>
                    </div>
                </div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:0.75rem; opacity:0.7;">Total Stok Semua Varian</div>
                <div style="font-size:2rem; font-weight:800; color:#f6aa1c;"><?= formatNumber($totalStock) ?></div>
                <div style="font-size:0.75rem; opacity:0.7;">pcs · <?= count($variations) ?> varian</div>
            </div>
        </div>
    </div>
</div>

<!-- Action Toolbar -->
<style>
@media (max-width: 768px) {
    .toolbar .btn-text { display: none; }
    .toolbar .btn { padding: 8px !important; }
}
</style>
<div class="toolbar">
    <div class="d-flex items-center gap-8">
        <a href="<?= BASE_URL ?>/admin/products.php" class="btn btn-outline" style="gap:6px;" title="Kembali">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
            <span class="btn-text">Kembali</span>
        </a>
        <h3 style="font-size:1rem; margin:0;">Manajemen Varian & Stok</h3>
    </div>
    <div class="d-flex gap-8 items-center" style="margin-left:auto;">
        <a href="<?= BASE_URL ?>/admin/stock_monitor.php?product_id=<?= $productId ?>" class="btn btn-outline" style="gap:6px;" title="Monitor Stok">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
            <span class="btn-text">Monitor Stok</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/prices.php?search=<?= urlencode($product['name']) ?>" class="btn btn-outline" style="gap:6px;" title="Atur Harga">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
            <span class="btn-text">Atur Harga</span>
        </a>
        <button class="btn btn-outline" onclick="openModal('modalBulkImportPhoto')" id="btnBulkImportPhoto" style="gap:6px; color:darkgreen; border-color:darkgreen;" title="Import Massal Varian & Foto (SKU)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
            <span class="btn-text">Import Massal &amp; Foto</span>
        </button>
        <button class="btn btn-outline" onclick="openModal('modalBulkStock')" id="btnBulkStock" title="Atur Stok Masuk">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
            <span class="btn-text">Atur Stok Masuk</span>
        </button>
        <button class="btn btn-primary" onclick="openModal('modalAddVar')" id="btnTambahVarian" title="Tambah Varian">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            <span class="btn-text">Tambah Varian</span>
        </button>
    </div>
</div>

<!-- Variant Matrix -->
<?php if (empty($variations)): ?>
<div class="card">
    <div class="card-body">
        <div class="empty-state">
            <div class="empty-state-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
            </div>
            <div class="empty-state-title">Belum ada varian</div>
            <div class="empty-state-text">Tambahkan varian produk (warna, motif, ukuran) beserta stok dan foto</div>
            <button class="btn btn-primary" onclick="openModal('modalAddVar')">+ Tambah Varian Pertama</button>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="variant-grid">
<?php foreach ($variations as $var): ?>
<?php 
$stockLevel = (int)$var['stock_qty'];
$stockClass = $stockLevel <= 5 ? 'low' : ($stockLevel <= 20 ? 'medium' : '');
?>
<div class="variant-matrix-card" id="varCard<?= $var['id'] ?>">
    <!-- Variant Header Row -->
    <div class="variant-card-header">
        <!-- Foto Slot -->
        <div class="variant-photos">
            <?php foreach ([1, 2, 3] as $slot): 
                $imgKey = $slot === 1 ? 'image' : 'image' . $slot;
                $imgSrc = $var[$imgKey] ?? null;
                $isInherited = false;
                if ($slot === 1 && empty($imgSrc) && !empty($product['image'])) {
                    $imgSrc = $product['image'];
                    $isInherited = true;
                }
            ?>
            <div class="variant-photo-slot <?= ($imgSrc && !$isInherited) ? '' : 'empty' ?>" 
                 title="<?= ($imgSrc && !$isInherited) ? 'Klik untuk ganti foto ' . $slot : 'Klik untuk tambah foto ' . $slot ?>"
                 onclick="triggerPhotoUpload(<?= $var['id'] ?>, <?= $slot ?>)" style="cursor:pointer;">
                <?php if ($imgSrc): ?>
                    <img src="<?= BASE_URL . '/' . $imgSrc ?>" alt="Foto <?= $slot ?>">
                    <?php if (!$isInherited): ?>
                    <form method="POST" style="display:contents" onsubmit="return confirm('Hapus foto ' + <?= $slot ?> + '?')">
                        <input type="hidden" name="action" value="delete_var_image">
                        <input type="hidden" name="var_id" value="<?= $var['id'] ?>">
                        <input type="hidden" name="img_slot" value="<?= $slot ?>">
                        <button type="submit" class="photo-del" title="Hapus Foto" onclick="event.stopPropagation();">&times;</button>
                    </form>
                    <?php else: ?>
                    <div style="position:absolute; bottom:2px; right:2px; background:rgba(0,0,0,0.6); color:#fff; font-size:8px; padding:2px 4px; border-radius:4px; pointer-events:none;">Utama</div>
                    <?php endif; ?>
                <?php else: ?>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        
        <!-- Variant Info -->
        <div style="flex:1; min-width:0;">
            <div class="variant-name-tag"><?= htmlspecialchars($var['variation_name'] ?: 'Random') ?></div>
            <div class="variant-sku-tag">SKU: <?= htmlspecialchars($var['sku']) ?></div>
        </div>
        
        <!-- Stock Badge -->
        <div class="stock-badge <?= $stockClass ?>" id="stockDisplay<?= $var['id'] ?>">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
            <span id="stockNum<?= $var['id'] ?>"><?= formatNumber($stockLevel) ?></span>
            <span class="stock-unit">pcs</span>
        </div>
        
        <!-- Action Buttons -->
        <div class="d-flex gap-6 items-center">
            <button class="btn btn-sm btn-outline" style="padding: 6px;" title="Riwayat Stok (Log)" onclick="toggleStockLog(<?= $var['id'] ?>)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
            </button>
            <?php if ($var['stock_qty'] > 0 && count($variations) > 1): ?>
            <button type="button" class="btn btn-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none; padding: 6px;" 
                title="Distribusi Stok (Bongkar Seri)"
                onclick="openDistribusiModal(<?= htmlspecialchars(json_encode([
                    'id' => $var['id'],
                    'sku' => $var['sku'],
                    'variation_name' => $var['variation_name'],
                    'stock_qty' => $var['stock_qty']
                ]), ENT_QUOTES, 'UTF-8') ?>)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
            </button>
            <?php endif; ?>
            <button class="btn btn-sm btn-outline" style="padding: 6px;" title="Edit Varian" onclick="editVariation(<?= htmlspecialchars(json_encode([
                'id' => $var['id'],
                'sku' => $var['sku'],
                'variation_name' => $var['variation_name'],
                'stock_qty' => $var['stock_qty']
            ]), ENT_QUOTES, 'UTF-8') ?>)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
            </button>
            <form method="POST" style="display:inline">
                <input type="hidden" name="action" value="delete_variation">
                <input type="hidden" name="var_id" value="<?= $var['id'] ?>">
                <button type="submit" class="btn btn-sm btn-outline" style="color:var(--danger); padding: 6px;" title="Hapus Varian">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                </button>
            </form>
        </div>
    </div>

    
    <!-- Stock Log (hidden by default) -->
    <div id="stockLog<?= $var['id'] ?>" style="display:none; padding: 12px 18px; background: #fffaf8; border-top: 1px solid var(--border-color);">
        <div class="text-sm text-semibold text-muted mb-8">📋 Riwayat Stok (5 Terakhir)</div>
        <?php if (empty($var['stock_logs'])): ?>
            <div class="text-xs text-muted">Belum ada riwayat perubahan stok.</div>
        <?php else: ?>
            <?php foreach ($var['stock_logs'] as $log): ?>
            <div class="log-item">
                <span class="log-change <?= $log['qty_change'] >= 0 ? 'positive' : 'negative' ?>">
                    <?= $log['qty_change'] >= 0 ? '+' : '' ?><?= $log['qty_change'] ?>
                </span>
                <span class="badge badge-gray" style="font-size:0.65rem;"><?= $log['change_type'] ?></span>
                <span class="text-xs" style="flex:1;"><?= htmlspecialchars($log['note'] ?? '-') ?></span>
                <span class="text-xs text-muted"><?= $log['qty_before'] ?> → <?= $log['qty_after'] ?></span>
                <span class="text-xs text-muted"><?= date('d/m H:i', strtotime($log['created_at'])) ?></span>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<!-- Hidden file inputs for photo upload per slot -->
<form method="POST" enctype="multipart/form-data" id="photoUploadForm" style="display:none;">
    <input type="hidden" name="action" value="edit_variation">
    <input type="hidden" name="var_id" id="photoUploadVarId">
    <input type="hidden" name="sku" id="photoUploadSku">
    <input type="hidden" name="variation_name" id="photoUploadName">
    <input type="number" name="stock_qty" id="photoUploadStock" value="0">
    <input type="file" name="var_image" id="photoSlot1" accept="image/*" onchange="submitPhotoForm(1)">
    <input type="file" name="var_image2" id="photoSlot2" accept="image/*" onchange="submitPhotoForm(2)">
    <input type="file" name="var_image3" id="photoSlot3" accept="image/*" onchange="submitPhotoForm(3)">
</form>

<!-- Modal: Tambah Varian -->
<div class="modal-overlay" id="modalAddVar">
    <div class="modal modal-lg">
        <div class="modal-header" style="background: linear-gradient(135deg, var(--primary-600), var(--primary-700)); color:#fff; border-radius: var(--border-radius-lg) var(--border-radius-lg) 0 0;">
            <div style="display:flex;align-items:center;gap:10px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                <h3 class="modal-title" style="color:#fff;">Tambah Varian Baru</h3>
            </div>
            <button class="modal-close" onclick="closeModal('modalAddVar')" style="color:#fff; opacity:0.8;">&times;</button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add_variation">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group" style="flex:2;">
                        <label class="form-label">Nama / Motif Varian <span class="required">*</span></label>
                        <input type="text" name="variation_name" class="form-control" placeholder="Contoh: Hitam Motif A, Hijau NU, Biru Motif C" required>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label class="form-label">SKU Varian</label>
                        <input type="text" name="sku" class="form-control" placeholder="Auto-generate jika kosong">
                        <span class="form-hint">Kosongkan untuk auto-generate</span>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label class="form-label">Stok Awal</label>
                        <input type="number" name="stock_qty" class="form-control" value="0" min="0">
                    </div>
                </div>
                
                <div style="background: var(--primary-50); border-radius: var(--border-radius-sm); padding: 10px 14px; margin-bottom: 14px; border-left: 3px solid var(--primary-400);">
                    <div class="text-sm text-semibold" style="color:var(--primary-700);">📷 Foto Varian (Maks. 3 Foto)</div>
                    <div class="text-xs text-muted">Format JPEG/PNG, maks. 2MB per foto. Foto pertama akan menjadi foto utama varian.</div>
                </div>
                
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">📷 Foto Utama Varian</label>
                        <input type="file" name="var_image" class="form-control" accept="image/jpeg,image/png,image/webp" onchange="previewVarImg(this,'varprev1')">
                        <img id="varprev1" src="" style="display:none;width:80px;height:80px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                    <div class="form-group">
                        <label class="form-label">📷 Foto 2 (Opsional)</label>
                        <input type="file" name="var_image2" class="form-control" accept="image/jpeg,image/png,image/webp" onchange="previewVarImg(this,'varprev2')">
                        <img id="varprev2" src="" style="display:none;width:80px;height:80px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                    <div class="form-group">
                        <label class="form-label">📷 Foto 3 (Opsional)</label>
                        <input type="file" name="var_image3" class="form-control" accept="image/jpeg,image/png,image/webp" onchange="previewVarImg(this,'varprev3')">
                        <img id="varprev3" src="" style="display:none;width:80px;height:80px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalAddVar')">Batal</button>
                <button type="submit" class="btn btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                    Simpan Varian
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Edit Varian -->
<div class="modal-overlay" id="modalEditVar">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title">Edit Stok & Gambar Varian</h3>
            <button class="modal-close" onclick="closeModal('modalEditVar')">&times;</button>
        </div>
        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="edit_variation">
            <input type="hidden" name="var_id" id="editVarId" value="">
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group" style="flex:2;">
                        <label class="form-label">Nama Varian</label>
                        <input type="text" name="variation_name" id="editVarName" class="form-control" placeholder="Contoh: Merah Marun, XL, dll">
                    </div>
                    <div class="form-group">
                        <label class="form-label">SKU <span class="required">*</span></label>
                        <input type="text" name="sku" id="editVarSku" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Stok Baru</label>
                        <input type="number" name="stock_qty" id="editVarStock" class="form-control" value="0" min="0">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Catatan Perubahan Stok</label>
                    <input type="text" name="stock_note" class="form-control" placeholder="Alasan perubahan stok (opsional)">
                </div>
                <div style="border-top: 1px solid var(--border-color); margin: 12px 0 14px; padding-top: 14px;">
                    <div class="text-sm text-semibold text-muted mb-8">📷 Ganti Foto Varian (Kosongkan jika tidak diubah)</div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label class="form-label">Foto Utama Baru</label>
                        <input type="file" name="var_image" class="form-control" accept="image/*" onchange="previewVarImg(this,'editprev1')">
                        <img id="editprev1" src="" style="display:none;width:60px;height:60px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Foto 2 Baru</label>
                        <input type="file" name="var_image2" class="form-control" accept="image/*" onchange="previewVarImg(this,'editprev2')">
                        <img id="editprev2" src="" style="display:none;width:60px;height:60px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Foto 3 Baru</label>
                        <input type="file" name="var_image3" class="form-control" accept="image/*" onchange="previewVarImg(this,'editprev3')">
                        <img id="editprev3" src="" style="display:none;width:60px;height:60px;object-fit:cover;border-radius:6px;margin-top:6px;" alt="">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalEditVar')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Atur Stok Masuk (Bulk) -->
<div class="modal-overlay" id="modalBulkStock">
    <div class="modal modal-lg">
        <div class="modal-header" style="background: linear-gradient(135deg, #e09210, #c07808); color:#fff; border-radius: var(--border-radius-lg) var(--border-radius-lg) 0 0;">
            <div style="display:flex;align-items:center;gap:10px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                <h3 class="modal-title" style="color:#fff;">Atur Stok Masuk (Bulk)</h3>
            </div>
            <button class="modal-close" onclick="closeModal('modalBulkStock')" style="color:#fff;">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="bulk_stock">
            <div class="modal-body">
                <div style="background: var(--gold-100); border-radius: var(--border-radius-sm); padding: 10px 14px; margin-bottom: 16px; border-left: 3px solid var(--gold-500);">
                    <div class="text-sm text-semibold" style="color:var(--gold-700);">💡 Cara Penggunaan</div>
                    <div class="text-xs text-muted">Masukkan jumlah stok yang <strong>ditambahkan</strong> per varian. Gunakan angka negatif untuk mengurangi stok. Kosongkan (atau isi 0) untuk melewati varian tersebut.</div>
                </div>
                
                <div class="form-group" style="margin-bottom: 16px;">
                    <label class="form-label">Catatan Stok Masuk</label>
                    <input type="text" name="bulk_note" class="form-control" placeholder="Contoh: Restok dari supplier Pak Ahmad - 100 pcs" value="Restok massal">
                </div>
                
                <!-- Bulk Total Calculator -->
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px;">
                    <div class="text-sm text-semibold">Distribusi Stok per Varian:</div>
                    <div class="text-sm" style="background:var(--primary-50); padding:4px 12px; border-radius:20px; color:var(--primary-700);">
                        Total Input: <strong id="bulkTotal">0</strong> pcs
                    </div>
                </div>
                
                <?php foreach ($variations as $bVar): ?>
                <div style="display:flex; align-items:center; gap:12px; padding:10px 0; border-bottom: 1px solid var(--border-color);">
                    <div style="flex:1; min-width:0;">
                        <div class="text-sm text-bold"><?= htmlspecialchars($bVar['variation_name'] ?: $bVar['sku']) ?></div>
                        <div class="text-xs text-muted">Stok saat ini: <strong><?= formatNumber($bVar['stock_qty']) ?></strong> pcs</div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span class="text-xs text-muted">+:</span>
                        <input type="number" name="bulk_stock[<?= $bVar['id'] ?>]" 
                               class="quick-stock-input bulk-qty-input" 
                               value="0" 
                               placeholder="0"
                               style="width:80px;">
                        <span class="text-xs" id="bulkNew<?= $bVar['id'] ?>" style="color:var(--success); font-weight:700; min-width:60px;">
                            = <?= formatNumber($bVar['stock_qty']) ?>
                        </span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalBulkStock')">Batal</button>
                <button type="submit" class="btn btn-gold">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/></svg>
                    Terapkan Stok Masuk
                </button>
            </div>
        </form>
    </div>
</div>

<script>
// =============================================
// DISTRIBUSI STOK (BONGKAR SERI)
// =============================================
const allVariations = <?= json_encode(array_map(fn($v) => [
    'id'             => $v['id'],
    'sku'            => $v['sku'],
    'variation_name' => $v['variation_name'],
    'stock_qty'      => $v['stock_qty'],
], $variations)) ?>;

function openDistribusiModal(sourceVar) {
    try {
        // Set source info
        document.getElementById('distSourceVarId').value = sourceVar.id;
        document.getElementById('distSourceName').textContent = sourceVar.variation_name || sourceVar.sku;
        const sourceStock = parseInt(sourceVar.stock_qty) || 0;
        document.getElementById('distSourceStok').textContent = sourceStock.toLocaleString('id-ID') + ' pcs';
        document.getElementById('distSisaStok').textContent = sourceStock.toLocaleString('id-ID') + ' pcs';
        
        // Build target rows (all variants except source)
        const container = document.getElementById('distTargetRows');
        container.innerHTML = '';
        const targets = allVariations.filter(v => String(v.id) !== String(sourceVar.id));
        
        if (targets.length === 0) {
            container.innerHTML = '<p class="text-muted text-sm">Tidak ada varian lain untuk didistribusikan.</p>';
        } else {
            targets.forEach(v => {
                const currentStock = parseInt(v.stock_qty) || 0;
                const row = document.createElement('div');
                row.className = 'dist-target-card';
                row.style.cssText = 'padding:12px; border:1px solid var(--border-color); border-radius:8px; background:#f9fafb; display:flex; flex-direction:column; justify-content:space-between;';
                row.innerHTML = `
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:10px;">
                        <div style="padding-right:8px;">
                            <div style="font-weight:600; font-size:0.9rem; line-height:1.2;">${escHtmlDist(v.variation_name || v.sku)}</div>
                            <div style="font-size:0.75rem; color:var(--muted); margin-top:4px;">SKU: ${escHtmlDist(v.sku)}</div>
                        </div>
                        <div style="font-size:0.8rem; text-align:right; white-space:nowrap;">
                            Stok: <strong>${currentStock.toLocaleString('id-ID')}</strong><br>
                            <span class="dist-new-stock" style="color:var(--success); font-weight:600;">= ${currentStock.toLocaleString('id-ID')}</span>
                        </div>
                    </div>
                    <div>
                        <input type="number" class="form-control dist-qty" min="0" value="0"
                            name="distribusi[${v.id}]"
                            data-max="${sourceStock}"
                            data-current="${currentStock}"
                            oninput="onDistQtyChange(this, ${sourceStock})"
                            placeholder="Qty Distribusi"
                            style="text-align:center; font-size:1.1rem; font-weight:700; width:100%;">
                    </div>
                `;
                container.appendChild(row);
            });
        }
        
        document.getElementById('distTotalDist').textContent = '0 pcs';
        openModal('modalDistribusi');
    } catch (e) {
        alert('Terjadi kesalahan pada fitur ini: ' + e.message);
        console.error(e);
    }
}

function escHtmlDist(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function onDistQtyChange(input, maxStock) {
    let total = 0;
    document.querySelectorAll('.dist-qty').forEach(inp => {
        total += parseInt(inp.value) || 0;
    });
    
    const sisa = maxStock - total;
    document.getElementById('distSisaStok').textContent = Math.max(0, sisa).toLocaleString('id-ID') + ' pcs';
    document.getElementById('distTotalDist').textContent = total.toLocaleString('id-ID') + ' pcs';
    
    // Color warning if over
    const sisaEl = document.getElementById('distSisaStok');
    sisaEl.style.color = sisa < 0 ? 'var(--danger)' : 'var(--success)';
    
    // Update new stock preview
    const current = parseInt(input.dataset.current) || 0;
    const qty = parseInt(input.value) || 0;
    const newStock = current + qty;
    const newStockEl = input.closest('.dist-target-card').querySelector('.dist-new-stock');
    if (newStockEl) {
        newStockEl.textContent = '= ' + newStock.toLocaleString('id-ID') + ' pcs';
        newStockEl.style.color = newStock < 0 ? 'var(--danger)' : 'var(--success)';
    }
}

// Photo slot data for quick upload
const variantData = <?= json_encode(array_map(fn($v) => [
    'id' => $v['id'],
    'sku' => $v['sku'],
    'stock_qty' => $v['stock_qty'],
    'variation_name' => $v['variation_name']
], $variations)) ?>;

function triggerPhotoUpload(varId, slot) {
    // Fill hidden form fields
    const vd = variantData.find(v => v.id == varId);
    if (!vd) return;
    document.getElementById('photoUploadVarId').value = varId;
    document.getElementById('photoUploadSku').value = vd.sku;
    document.getElementById('photoUploadName').value = vd.variation_name || '';
    document.getElementById('photoUploadStock').value = vd.stock_qty;
    
    // Trigger file input for correct slot
    document.getElementById('photoSlot' + slot).click();
}

function submitPhotoForm(slot) {
    // Auto-submit when file selected
    const form = document.getElementById('photoUploadForm');
    // Disable non-active slots to avoid sending empty files
    ['photoSlot1','photoSlot2','photoSlot3'].forEach((id, idx) => {
        document.getElementById(id).disabled = (idx + 1) !== slot;
    });
    form.submit();
}

function editVariation(varData) {
    document.getElementById('editVarId').value = varData.id;
    document.getElementById('editVarSku').value = varData.sku;
    document.getElementById('editVarName').value = varData.variation_name || '';
    document.getElementById('editVarStock').value = varData.stock_qty;
    ['editprev1','editprev2','editprev3'].forEach(id => {
        const el = document.getElementById(id);
        el.src = ''; el.style.display = 'none';
    });
    openModal('modalEditVar');
}

function toggleStockLog(varId) {
    const el = document.getElementById('stockLog' + varId);
    el.style.display = el.style.display === 'none' ? 'block' : 'none';
}

function previewVarImg(input, previewId) {
    const preview = document.getElementById(previewId);
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = e => {
            preview.src = e.target.result;
            preview.style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    }
}

// Bulk stock total calculator
const bulkInputs = document.querySelectorAll('.bulk-qty-input');
const currentStocks = <?= json_encode(array_combine(
    array_column($variations, 'id'),
    array_column($variations, 'stock_qty')
)) ?>;

bulkInputs.forEach(input => {
    input.addEventListener('input', () => {
        // Update total
        let total = 0;
        bulkInputs.forEach(i => total += parseInt(i.value) || 0);
        document.getElementById('bulkTotal').textContent = total.toLocaleString('id-ID');
        
        // Update new stock preview per variant
        const nameAttr = input.getAttribute('name');
        const varId = nameAttr.match(/\[(\d+)\]/)?.[1];
        if (varId && currentStocks[varId] !== undefined) {
            const newStock = currentStocks[varId] + (parseInt(input.value) || 0);
            const el = document.getElementById('bulkNew' + varId);
            if (el) {
                el.textContent = '= ' + Math.max(0, newStock).toLocaleString('id-ID');
                el.style.color = newStock < 0 ? 'var(--danger)' : 'var(--success)';
            }
        }
    });
});

initRupiahInput('.rupiah-input');
</script>

<!-- Modal: Distribusi Stok / Bongkar Seri -->
<div class="modal-overlay" id="modalDistribusi">
    <div class="modal modal-lg">
        <div class="modal-header" style="padding: 12px 16px; background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border-radius:var(--border-radius-lg) var(--border-radius-lg) 0 0;">
            <div style="display:flex;align-items:center;gap:8px;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 1l4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><path d="M7 23l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                <div>
                    <h3 class="modal-title" style="color:#fff; margin:0; font-size: 1rem;">Distribusi Stok / Bongkar Seri</h3>
                    <div style="font-size:0.7rem; opacity:0.85; margin-top:2px;">Pecah stok dari varian Seri ke varian spesifik</div>
                </div>
            </div>
            <button class="modal-close" onclick="closeModal('modalDistribusi')" style="color:#fff;opacity:0.8;">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="distribute_stock">
            <input type="hidden" name="source_var_id" id="distSourceVarId">
            <div class="modal-body">
                <!-- Source Info -->
                <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border:1px solid #fcd34d;border-radius:10px;padding:12px 16px;margin-bottom:16px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <div>
                            <div style="font-size:0.75rem;color:#92400e;font-weight:600;text-transform:uppercase;letter-spacing:.05em;">Varian Sumber (Stok Asal)</div>
                            <div style="font-size:1.15rem;font-weight:700;color:#78350f;margin-top:4px;" id="distSourceName"></div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.75rem;color:#92400e;">Stok Tersedia</div>
                            <div style="font-size:1.4rem;font-weight:800;color:#d97706;" id="distSourceStok"></div>
                        </div>
                    </div>
                    <div style="margin-top:12px;padding-top:12px;border-top:1px solid #fcd34d;display:flex;justify-content:space-between;">
                        <div style="font-size:0.85rem;color:#92400e;">Total Didistribusikan: <strong id="distTotalDist" style="color:#d97706;">0 pcs</strong></div>
                        <div style="font-size:0.85rem;color:#92400e;">Sisa Stok Sumber: <strong id="distSisaStok" style="color:var(--success);">0 pcs</strong></div>
                    </div>
                </div>
                
                <!-- Target Variants -->
                <div style="font-weight:600;font-size:0.9rem;margin-bottom:12px;">📦 Distribusikan ke Varian:</div>
                <div style="max-height: 40vh; overflow-y:auto; padding-right:8px;">
                    <div id="distTargetRows" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 12px;"></div>
                </div>
                
                <div class="form-group" style="margin-top:16px;">
                    <label class="form-label">Catatan</label>
                    <input type="text" name="dist_note" class="form-control" placeholder="Contoh: Bongkar barang dari supplier Februari 2026" value="Bongkar seri">
                </div>
            </div>
            <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap: wrap; gap: 12px;">
                <div style="font-size:0.82rem;color:var(--muted);">⚠️ Pastikan jumlah distribusi tidak melebihi stok sumber</div>
                <div style="display:flex;gap:8px;">
                    <button type="button" class="btn btn-outline" onclick="closeModal('modalDistribusi')">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background:linear-gradient(135deg,#f59e0b,#d97706);border-color:#d97706;"
                        onclick="
                            const total = Array.from(document.querySelectorAll('.dist-qty')).reduce((s,i)=>s+(parseInt(i.value)||0),0);
                            const max = parseInt(document.getElementById('distSourceStok').textContent.replace(/[^0-9]/g,''));
                            if(total <= 0){showToast('Masukkan jumlah distribusi minimal 1 pcs.', 'warning');return false;}
                            if(total > max){showToast('Jumlah distribusi melebihi stok yang tersedia!', 'error');return false;}
                        ">Simpan Distribusi</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Import Massal Varian & Foto (Nama File = SKU) -->
<div class="modal-overlay" id="modalBulkImportPhoto">
    <div class="modal modal-lg" style="max-width:760px;">
        <div class="modal-header" style="background: linear-gradient(135deg, #15803d, #166534); color:#fff; border-radius: var(--border-radius-lg) var(--border-radius-lg) 0 0;">
            <div style="display:flex;align-items:center;gap:10px;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                <div>
                    <h3 class="modal-title" style="color:#fff; margin:0;">Import Massal Varian &amp; Foto</h3>
                    <div style="font-size:0.74rem; opacity:0.88;">Nama file foto otomatis menjadi acuan <strong>SKU Varian</strong></div>
                </div>
            </div>
            <button class="modal-close" onclick="closeBulkImportModal()" style="color:#fff;">&times;</button>
        </div>
        <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
            <!-- Panduan Singkat -->
            <?php $bipSampleParent = trim((string)($product['sku'] ?? '')) ?: 'ABG'; ?>
            <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:10px; padding:12px 14px; font-size:0.8rem; color:#166534; line-height:1.55;">
                <strong>Aturan Penamaan File Foto (Format: <code>SKU Induk-Nama Foto</code>):</strong>
                <ul style="margin:4px 0 0 18px; padding:0;">
                    <li><code>1.jpg</code> → SKU otomatis <strong><code><?= htmlspecialchars($bipSampleParent . '-1') ?></code></strong> (<strong>Foto Utama</strong>)</li>
                    <li><code>1-2.jpg</code> / <code>1_2.jpg</code> → <strong>Foto 2</strong>, <code>1-3.jpg</code> / <code>1_3.jpg</code> → <strong>Foto 3</strong> untuk SKU <code><?= htmlspecialchars($bipSampleParent . '-1') ?></code></li>
                    <li>Jika nama file sudah diawali SKU induk (mis. <code><?= htmlspecialchars($bipSampleParent . '-1.jpg') ?></code>), tidak akan digandakan.</li>
                </ul>
            </div>

            <!-- Pengaturan -->
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(210px, 1fr)); gap:12px; align-items:center; background:var(--gray-50); border:1px solid var(--border-color); border-radius:10px; padding:12px 14px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:0.82rem; font-weight:600;">
                    <input type="checkbox" id="bipAutoCreate" checked style="width:16px;height:16px;accent-color:#15803d;">
                    Buat varian baru jika SKU belum ada
                </label>
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:0.82rem; font-weight:600;">
                    <input type="checkbox" id="bipOverwrite" checked style="width:16px;height:16px;accent-color:#15803d;">
                    Timpa foto lama jika slot terisi
                </label>
                <div style="display:flex; align-items:center; gap:8px;">
                    <label for="bipDefaultStock" style="font-size:0.78rem; color:var(--gray-600); white-space:nowrap;">Stok awal baru:</label>
                    <input type="number" id="bipDefaultStock" class="form-control" value="0" min="0" style="width:80px; padding:5px 8px; font-size:0.82rem;">
                </div>
            </div>

            <!-- Dropzone -->
            <div id="bipDropzone"
                 style="border:2px dashed #86efac; background:#f8fafc; border-radius:12px; padding:24px 16px; text-align:center; cursor:pointer; transition:all 0.15s;"
                 onclick="document.getElementById('bipFileInput').click()">
                <input type="file" id="bipFileInput" accept="image/jpeg,image/png,image/webp,image/gif" multiple style="display:none;" onchange="handleBulkPhotoFiles(this.files)">
                <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#15803d" stroke-width="1.8" style="margin-bottom:6px;"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                <div style="font-weight:700; color:var(--gray-800); font-size:0.9rem;">Klik atau seret banyak foto varian ke sini</div>
                <div style="font-size:0.76rem; color:var(--gray-500); margin-top:2px;">Format JPG / PNG / WebP / GIF · Tidak ada batas 20 file (diunggah bertahap otomatis)</div>
            </div>

            <!-- Preview & Queue Table -->
            <div id="bipQueueWrap" style="display:none;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; gap:8px; flex-wrap:wrap;">
                    <div style="font-size:0.82rem; font-weight:700; color:var(--gray-800);">
                        Daftar Antrian Foto (<span id="bipQueueCount">0</span> file)
                    </div>
                    <button type="button" class="btn btn-sm btn-ghost" onclick="clearBulkPhotoQueue()" style="color:var(--danger); font-size:0.76rem;">Kosongkan Daftar</button>
                </div>

                <!-- Progress Bar -->
                <div id="bipProgressWrap" style="display:none; margin-bottom:10px;">
                    <div style="display:flex; justify-content:space-between; font-size:0.76rem; font-weight:600; margin-bottom:4px;">
                        <span id="bipProgressText">Mengunggah...</span>
                        <span id="bipProgressPct">0%</span>
                    </div>
                    <div style="height:8px; background:var(--gray-200); border-radius:999px; overflow:hidden;">
                        <div id="bipProgressBar" style="height:100%; width:0%; background:linear-gradient(90deg,#16a34a,#15803d); transition:width 0.2s;"></div>
                    </div>
                </div>

                <div style="max-height:300px; overflow-y:auto; border:1px solid var(--border-color); border-radius:10px;">
                    <table class="table" style="margin:0; font-size:0.8rem;">
                        <thead style="position:sticky; top:0; background:var(--gray-50); z-index:2;">
                            <tr>
                                <th style="width:52px;">Foto</th>
                                <th>Nama File</th>
                                <th>Acuan SKU</th>
                                <th style="width:72px; text-align:center;">Slot</th>
                                <th>Nama Varian (Baru)</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="bipQueueBody"></tbody>
                    </table>
                </div>
            </div>

            <!-- Result Summary -->
            <div id="bipSummary" style="display:none; padding:12px 14px; border-radius:10px; font-size:0.82rem; font-weight:600;"></div>

            <!-- Shortcut CSV Import -->
            <div style="border-top:1px dashed var(--border-color); padding-top:10px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <span style="font-size:0.76rem; color:var(--gray-500);">Butuh import data teks (SKU, Nama Varian, Stok) lewat CSV?</span>
                <div style="display:flex; gap:6px; flex-wrap:wrap;">
                    <a href="<?= BASE_URL ?>/api/import.php?action=download_template&type=variations&product_id=<?= $productId ?>" class="btn btn-sm btn-outline" style="font-size:0.75rem;">Download Template CSV</a>
                    <button type="button" class="btn btn-sm btn-outline" style="font-size:0.75rem;" onclick="closeModal('modalBulkImportPhoto'); openModal('modalImport_variations');">Import CSV Varian</button>
                </div>
            </div>
        </div>
        <div class="modal-footer" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <button type="button" class="btn btn-outline" onclick="closeBulkImportModal()">Tutup</button>
            <div style="display:flex; gap:8px;">
                <button type="button" class="btn btn-primary" id="bipRefreshBtn" style="display:none;" onclick="window.location.reload()">Selesai &amp; Muat Ulang</button>
                <button type="button" class="btn btn-primary" id="bipStartBtn" style="background:linear-gradient(135deg,#16a34a,#15803d); border-color:#15803d;" onclick="startBulkPhotoUpload()" disabled>
                    Mulai Import Foto
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Import CSV Varian -->
<div class="modal-overlay" id="modalImport_variations">
    <div class="modal">
        <div class="modal-header">
            <h3 class="modal-title">Import CSV Varian</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalImport_variations')">&times;</button>
        </div>
        <form action="<?= BASE_URL ?>/api/import.php" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_csv">
            <input type="hidden" name="type" value="variations">
            <input type="hidden" name="product_id" value="<?= $productId ?>">
            <div class="modal-body">
                <div class="form-group mb-16" style="background:var(--gray-50); padding:12px; border-radius:6px; border:1px solid var(--border-color);">
                    <label class="form-label mb-8">Belum punya template?</label>
                    <a href="<?= BASE_URL ?>/api/import.php?action=download_template&type=variations&product_id=<?= $productId ?>" class="btn btn-outline btn-sm">Download Template CSV</a>
                </div>
                <div class="form-group">
                    <label class="form-label">Pilih File CSV (.csv) <span class="required">*</span></label>
                    <input type="file" name="csv_file" class="form-control" accept=".csv" required>
                    <span class="form-hint">Setelah import CSV selesai, gunakan <strong>Import Massal &amp; Foto</strong> untuk memasangkan foto berdasarkan SKU.</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalImport_variations')">Batal</button>
                <button type="submit" class="btn btn-primary">Mulai Import CSV</button>
            </div>
        </form>
    </div>
</div>

<script>
// =============================================
// IMPORT MASSAL VARIAN & FOTO (NAMA FILE = SKU)
// =============================================
const bipProductId   = <?= (int)$productId ?>;
const bipUploadUrl   = <?= json_encode(BASE_URL . '/admin/variations.php?product_id=' . $productId) ?>;
const bipParentSku   = <?= json_encode(trim((string)($product['sku'] ?? ''))) ?>;
const bipExistingVars = <?= json_encode(array_values(array_map(fn($v) => [
    'id'             => (int)$v['id'],
    'sku'            => (string)$v['sku'],
    'variation_name' => (string)($v['variation_name'] ?? ''),
    'has_img1'       => !empty($v['image']),
    'has_img2'       => !empty($v['image2']),
    'has_img3'       => !empty($v['image3']),
], $variations))) ?>;

let bipQueue = [];
let bipUploading = false;
let bipHasChanges = false;
let bipNextUid = 1;

function findBipExistingBySku(sku) {
    const key = String(sku || '').trim().toLowerCase();
    if (!key) return null;
    return bipExistingVars.find(v => String(v.sku || '').trim().toLowerCase() === key) || null;
}

function deriveBipVarName(sku) {
    let derived = String(sku || '').trim();
    if (bipParentSku && derived.toLowerCase().startsWith(bipParentSku.toLowerCase())) {
        const rest = derived.slice(bipParentSku.length).replace(/^[-_\s\t]+/, '');
        if (rest) derived = rest;
    }
    const clean = derived.replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();
    return clean || String(sku || '').trim();
}

function buildBipSkuWithParent(rawName) {
    const clean = String(rawName || '').trim();
    if (!clean || !bipParentSku) return clean;
    const pLower = bipParentSku.toLowerCase();
    const cLower = clean.toLowerCase();
    if (cLower === pLower) return clean;
    if (cLower.startsWith(pLower + '-') || cLower.startsWith(pLower + '_')) return clean;
    return bipParentSku + '-' + clean;
}

function parseBipFilename(fileName) {
    const baseName = String(fileName || '').replace(/\.[^/.]+$/, '').trim();
    if (!baseName) return { sku: '', slot: 1, existing: null };

    const prefixedName = buildBipSkuWithParent(baseName);
    let exact = findBipExistingBySku(prefixedName);
    if (!exact && prefixedName.toLowerCase() !== baseName.toLowerCase()) {
        exact = findBipExistingBySku(baseName);
    }
    if (exact) {
        return { sku: exact.sku, slot: 1, existing: exact };
    }

    const m23 = baseName.match(/^(.+)[-_]([23])$/);
    if (m23) {
        const subBase = m23[1].trim();
        const subPrefixed = buildBipSkuWithParent(subBase);
        const matchSub = findBipExistingBySku(subPrefixed) ||
            (subPrefixed.toLowerCase() !== subBase.toLowerCase() ? findBipExistingBySku(subBase) : null);
        return {
            sku: matchSub ? matchSub.sku : subPrefixed,
            slot: parseInt(m23[2], 10),
            existing: matchSub
        };
    }

    const m1 = baseName.match(/^(.+)[-_](1)$/);
    if (m1) {
        const subBase = m1[1].trim();
        const subPrefixed = buildBipSkuWithParent(subBase);
        const matchSub = findBipExistingBySku(subPrefixed) ||
            (subPrefixed.toLowerCase() !== subBase.toLowerCase() ? findBipExistingBySku(subBase) : null);
        if (matchSub) {
            return { sku: matchSub.sku, slot: 1, existing: matchSub };
        }
    }

    return { sku: prefixedName, slot: 1, existing: null };
}

function getBipDuplicateKeys() {
    const counts = {};
    bipQueue.forEach(item => {
        if (item.state !== 'pending') return;
        const k = item.sku.trim().toLowerCase() + '::' + item.slot;
        if (item.sku.trim()) counts[k] = (counts[k] || 0) + 1;
    });
    return counts;
}

function getBipBadgeInfo(item, dupCounts) {
    if (item.state === 'uploading') {
        return { text: 'Mengunggah...', bg: '#dbeafe', color: '#1d4ed8', note: '' };
    }
    if (item.state === 'created') {
        return { text: 'Dibuat', bg: '#dcfce7', color: '#15803d', note: item.message };
    }
    if (item.state === 'updated') {
        return { text: 'Diperbarui', bg: '#d1fae5', color: '#047857', note: item.message };
    }
    if (item.state === 'skipped') {
        return { text: 'Dilewati', bg: '#f3f4f6', color: '#4b5563', note: item.message };
    }
    if (item.state === 'conflict') {
        return { text: 'Konflik SKU', bg: '#fef3c7', color: '#b45309', note: item.message };
    }
    if (item.state === 'error') {
        return { text: 'Gagal', bg: '#fee2e2', color: '#b91c1c', note: item.message };
    }

    // Pending preview
    const skuClean = item.sku.trim();
    if (!skuClean) {
        return { text: 'SKU Kosong', bg: '#fee2e2', color: '#b91c1c', note: 'Isi acuan SKU terlebih dahulu.' };
    }

    const autoCreate = document.getElementById('bipAutoCreate')?.checked ?? true;
    const overwrite  = document.getElementById('bipOverwrite')?.checked ?? true;
    const existing   = findBipExistingBySku(skuClean);
    const dupKey     = skuClean.toLowerCase() + '::' + item.slot;
    const isDup      = (dupCounts && dupCounts[dupKey] > 1);
    const dupNote    = isDup ? 'Ada lebih dari 1 file untuk SKU & slot yang sama.' : '';

    if (existing) {
        const hasSlot = existing['has_img' + item.slot];
        if (hasSlot && !overwrite) {
            return { text: 'Lewati · Terisi', bg: '#f3f4f6', color: '#4b5563', note: dupNote || 'Foto slot ' + item.slot + ' sudah terisi.' };
        }
        if (hasSlot && overwrite) {
            return { text: 'Cocok · Timpa Foto', bg: '#fef3c7', color: '#b45309', note: dupNote };
        }
        return { text: 'Cocok · Update Foto', bg: '#dbeafe', color: '#1d4ed8', note: dupNote };
    }

    if (!autoCreate) {
        return { text: 'Lewati · SKU Baru', bg: '#f3f4f6', color: '#4b5563', note: 'Auto-buat dimatikan.' };
    }
    return { text: 'SKU Baru · Dibuat', bg: '#dcfce7', color: '#15803d', note: dupNote };
}

function renderBipBadgeHtml(info) {
    let html = `<span style="display:inline-block;padding:2px 8px;border-radius:999px;font-size:0.71rem;font-weight:700;white-space:nowrap;background:${info.bg};color:${info.color};">${escHtmlDist(info.text)}</span>`;
    if (info.note) {
        html += `<div style="font-size:0.68rem;color:var(--gray-500);margin-top:2px;line-height:1.25;">${escHtmlDist(info.note)}</div>`;
    }
    return html;
}

function refreshBipStatuses() {
    const dupCounts = getBipDuplicateKeys();
    bipQueue.forEach(item => {
        const row = document.getElementById('bipRow_' + item.uid);
        if (!row) return;
        const badgeCell = row.querySelector('.bip-status-cell');
        if (badgeCell) {
            badgeCell.innerHTML = renderBipBadgeHtml(getBipBadgeInfo(item, dupCounts));
        }
        const nameInput = row.querySelector('.bip-varname-input');
        if (nameInput && item.state === 'pending') {
            const existing = findBipExistingBySku(item.sku);
            if (existing) {
                nameInput.disabled = true;
                nameInput.style.background = 'var(--gray-100)';
                nameInput.value = existing.variation_name || existing.sku;
            } else {
                nameInput.disabled = bipUploading;
                nameInput.style.background = '#fff';
                if (!item.customNameEdited) {
                    item.varName = deriveBipVarName(item.sku);
                }
                if (document.activeElement !== nameInput) {
                    nameInput.value = item.varName;
                }
            }
        }
    });
    updateBipStartButton();
}

function updateBipStartButton() {
    const startBtn = document.getElementById('bipStartBtn');
    const countEl  = document.getElementById('bipQueueCount');
    const pendingCount = bipQueue.filter(i => i.state === 'pending').length;
    if (countEl) countEl.textContent = bipQueue.length;
    if (!startBtn) return;
    startBtn.disabled = bipUploading || pendingCount === 0;
    if (bipUploading) {
        startBtn.textContent = 'Mengunggah...';
    } else if (pendingCount > 0) {
        startBtn.textContent = `Mulai Import (${pendingCount} Foto)`;
    } else {
        startBtn.textContent = 'Mulai Import Foto';
    }
}

function renderBipQueue() {
    const wrap = document.getElementById('bipQueueWrap');
    const body = document.getElementById('bipQueueBody');
    if (!wrap || !body) return;

    if (bipQueue.length === 0) {
        wrap.style.display = 'none';
        body.innerHTML = '';
        updateBipStartButton();
        return;
    }

    wrap.style.display = 'block';
    const dupCounts = getBipDuplicateKeys();
    body.innerHTML = '';

    bipQueue.forEach(item => {
        const existing = findBipExistingBySku(item.sku);
        const isLocked = bipUploading || item.state !== 'pending';
        const tr = document.createElement('tr');
        tr.id = 'bipRow_' + item.uid;

        const nameVal = existing ? (existing.variation_name || existing.sku) : item.varName;
        const nameDisabled = isLocked || !!existing;
        const nameBg = nameDisabled ? 'var(--gray-100)' : '#fff';

        tr.innerHTML = `
            <td style="padding:6px 8px; vertical-align:middle;">
                <img src="${item.objectUrl}" alt="" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--border-color);display:block;">
            </td>
            <td style="padding:6px 8px; vertical-align:middle; max-width:155px;">
                <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600;color:var(--gray-800);" title="${escHtmlDist(item.file.name)}">${escHtmlDist(item.file.name)}</div>
                <div style="font-size:0.69rem;color:var(--gray-500);">${(item.file.size / 1024).toFixed(0)} KB</div>
            </td>
            <td style="padding:6px 8px; vertical-align:middle; min-width:130px;">
                <input type="text" class="form-control bip-sku-input" value="${escHtmlDist(item.sku)}"
                       ${isLocked ? 'disabled' : ''}
                       style="padding:4px 7px;font-size:0.76rem;font-family:var(--font-mono);"
                       oninput="onBipSkuInput(${item.uid}, this.value)">
            </td>
            <td style="padding:6px 8px; vertical-align:middle; text-align:center;">
                <select class="form-control bip-slot-select" ${isLocked ? 'disabled' : ''}
                        style="padding:4px 4px;font-size:0.76rem;width:58px;margin:0 auto;"
                        onchange="onBipSlotChange(${item.uid}, this.value)">
                    <option value="1" ${item.slot === 1 ? 'selected' : ''}>1</option>
                    <option value="2" ${item.slot === 2 ? 'selected' : ''}>2</option>
                    <option value="3" ${item.slot === 3 ? 'selected' : ''}>3</option>
                </select>
            </td>
            <td style="padding:6px 8px; vertical-align:middle; min-width:125px;">
                <input type="text" class="form-control bip-varname-input" value="${escHtmlDist(nameVal)}"
                       placeholder="Otomatis dari SKU"
                       ${nameDisabled ? 'disabled' : ''}
                       style="padding:4px 7px;font-size:0.76rem;background:${nameBg};"
                       oninput="onBipVarNameInput(${item.uid}, this.value)">
            </td>
            <td style="padding:6px 8px; vertical-align:middle; min-width:130px;">
                <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:6px;">
                    <div class="bip-status-cell">${renderBipBadgeHtml(getBipBadgeInfo(item, dupCounts))}</div>
                    ${item.state === 'pending' && !bipUploading
                        ? `<button type="button" onclick="removeBipItem(${item.uid})" title="Hapus dari antrian" style="border:none;background:none;color:var(--gray-400);cursor:pointer;font-size:1rem;line-height:1;padding:0 2px;">&times;</button>`
                        : ''}
                </div>
            </td>
        `;
        body.appendChild(tr);
    });

    updateBipStartButton();
}

function onBipSkuInput(uid, val) {
    const item = bipQueue.find(i => i.uid === uid);
    if (!item || item.state !== 'pending') return;
    item.sku = String(val || '').trim();
    if (!item.customNameEdited) {
        item.varName = deriveBipVarName(item.sku);
    }
    refreshBipStatuses();
}

function onBipSlotChange(uid, val) {
    const item = bipQueue.find(i => i.uid === uid);
    if (!item || item.state !== 'pending') return;
    item.slot = Math.min(3, Math.max(1, parseInt(val, 10) || 1));
    refreshBipStatuses();
}

function onBipVarNameInput(uid, val) {
    const item = bipQueue.find(i => i.uid === uid);
    if (!item || item.state !== 'pending') return;
    item.varName = String(val || '');
    item.customNameEdited = item.varName.trim() !== '';
}

function removeBipItem(uid) {
    if (bipUploading) return;
    const idx = bipQueue.findIndex(i => i.uid === uid);
    if (idx === -1) return;
    URL.revokeObjectURL(bipQueue[idx].objectUrl);
    bipQueue.splice(idx, 1);
    renderBipQueue();
}

function handleBulkPhotoFiles(fileList) {
    if (bipUploading || !fileList || fileList.length === 0) return;

    const validExt = /\.(jpe?g|png|webp|gif)$/i;
    const added = [];
    let skippedNonImg = 0;

    Array.from(fileList).forEach(file => {
        const isImg = (file.type && file.type.startsWith('image/')) || validExt.test(file.name);
        if (!isImg) {
            skippedNonImg++;
            return;
        }
        const already = bipQueue.some(q =>
            q.file.name === file.name &&
            q.file.size === file.size &&
            q.file.lastModified === file.lastModified
        );
        if (already) return;

        const parsed = parseBipFilename(file.name);
        added.push({
            uid: bipNextUid++,
            file,
            objectUrl: URL.createObjectURL(file),
            sku: parsed.sku,
            slot: parsed.slot,
            varName: deriveBipVarName(parsed.sku),
            customNameEdited: false,
            state: 'pending',
            message: ''
        });
    });

    // Sort slot 1 dulu agar foto utama membuat varian sebelum foto 2/3
    added.sort((a, b) => {
        if (a.slot !== b.slot) return a.slot - b.slot;
        return a.sku.localeCompare(b.sku, 'id', { numeric: true, sensitivity: 'base' });
    });

    bipQueue.push(...added);

    const fileInput = document.getElementById('bipFileInput');
    if (fileInput) fileInput.value = '';

    const summary = document.getElementById('bipSummary');
    if (summary && added.length > 0) summary.style.display = 'none';

    if (skippedNonImg > 0 && typeof showToast === 'function') {
        showToast(`${skippedNonImg} file bukan gambar dilewati.`, 'warning');
    }

    renderBipQueue();
}

function clearBulkPhotoQueue() {
    if (bipUploading) return;
    bipQueue.forEach(item => URL.revokeObjectURL(item.objectUrl));
    bipQueue = [];
    const fileInput = document.getElementById('bipFileInput');
    if (fileInput) fileInput.value = '';
    const progWrap = document.getElementById('bipProgressWrap');
    if (progWrap) progWrap.style.display = 'none';
    const summary = document.getElementById('bipSummary');
    if (summary) summary.style.display = 'none';
    renderBipQueue();
}

function closeBulkImportModal() {
    if (bipUploading) {
        if (typeof showToast === 'function') {
            showToast('Proses upload masih berjalan, tunggu hingga selesai.', 'warning');
        } else {
            alert('Proses upload masih berjalan, tunggu hingga selesai.');
        }
        return;
    }
    if (bipHasChanges) {
        window.location.reload();
        return;
    }
    closeModal('modalBulkImportPhoto');
}

function setBipControlsDisabled(disabled) {
    ['bipAutoCreate', 'bipOverwrite', 'bipDefaultStock', 'bipFileInput'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.disabled = disabled;
    });
}

async function startBulkPhotoUpload() {
    if (bipUploading) return;
    const pendingItems = bipQueue
        .filter(i => i.state === 'pending')
        .sort((a, b) => a.slot - b.slot);

    if (pendingItems.length === 0) return;

    bipUploading = true;
    setBipControlsDisabled(true);
    renderBipQueue();

    const autoCreate   = document.getElementById('bipAutoCreate')?.checked ? '1' : '0';
    const overwrite    = document.getElementById('bipOverwrite')?.checked ? '1' : '0';
    const defaultStock = Math.max(0, parseInt(document.getElementById('bipDefaultStock')?.value, 10) || 0);

    const progWrap = document.getElementById('bipProgressWrap');
    const progBar  = document.getElementById('bipProgressBar');
    const progText = document.getElementById('bipProgressText');
    const progPct  = document.getElementById('bipProgressPct');
    const summary  = document.getElementById('bipSummary');
    const refBtn   = document.getElementById('bipRefreshBtn');

    if (progWrap) progWrap.style.display = 'block';
    if (summary) summary.style.display = 'none';

    const stats = { created: 0, updated: 0, skipped: 0, conflict: 0, error: 0 };
    const total = pendingItems.length;

    for (let i = 0; i < total; i++) {
        const item = pendingItems[i];
        item.state = 'uploading';
        item.message = '';

        const row = document.getElementById('bipRow_' + item.uid);
        const badgeCell = row?.querySelector('.bip-status-cell');
        if (badgeCell) badgeCell.innerHTML = renderBipBadgeHtml(getBipBadgeInfo(item));
        if (row) row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

        if (progText) progText.textContent = `Mengunggah ${i + 1} / ${total}: ${item.file.name}`;
        const pctStart = Math.round((i / total) * 100);
        if (progBar) progBar.style.width = pctStart + '%';
        if (progPct) progPct.textContent = pctStart + '%';

        const fd = new FormData();
        fd.append('action', 'ajax_import_photo');
        fd.append('photo', item.file);
        fd.append('sku', item.sku.trim());
        fd.append('img_slot', String(item.slot));
        fd.append('variation_name', item.customNameEdited ? item.varName.trim() : '');
        fd.append('auto_create', autoCreate);
        fd.append('overwrite', overwrite);
        fd.append('default_stock', String(defaultStock));

        try {
            const resp = await fetch(bipUploadUrl, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await resp.json();
            const st = data.status || (data.success ? 'updated' : 'error');
            item.state = ['created', 'updated', 'skipped', 'conflict', 'error'].includes(st) ? st : 'error';
            item.message = data.message || '';
            if (stats[item.state] !== undefined) stats[item.state]++;

            if (item.state === 'created' || item.state === 'updated') {
                bipHasChanges = true;
                const returnedSku = data.sku || item.sku;
                let ex = findBipExistingBySku(returnedSku);
                const slotKey = 'has_img' + (data.slot || item.slot);
                if (!ex) {
                    ex = {
                        id: 0,
                        sku: returnedSku,
                        variation_name: data.variation_name || item.varName || returnedSku,
                        has_img1: false,
                        has_img2: false,
                        has_img3: false
                    };
                    bipExistingVars.push(ex);
                }
                ex[slotKey] = true;
            }
        } catch (err) {
            item.state = 'error';
            item.message = 'Koneksi gagal atau respons server tidak valid.';
            stats.error++;
        }

        if (badgeCell) badgeCell.innerHTML = renderBipBadgeHtml(getBipBadgeInfo(item));
        const pctDone = Math.round(((i + 1) / total) * 100);
        if (progBar) progBar.style.width = pctDone + '%';
        if (progPct) progPct.textContent = pctDone + '%';
    }

    if (progText) progText.textContent = `Selesai memproses ${total} foto.`;

    bipUploading = false;
    setBipControlsDisabled(false);
    renderBipQueue();

    if (summary) {
        const failTotal = stats.conflict + stats.error;
        const okTotal = stats.created + stats.updated;
        if (failTotal === 0 && okTotal > 0) {
            summary.style.background = '#f0fdf4';
            summary.style.border = '1px solid #bbf7d0';
            summary.style.color = '#166534';
        } else if (okTotal > 0) {
            summary.style.background = '#fffbeb';
            summary.style.border = '1px solid #fde68a';
            summary.style.color = '#92400e';
        } else {
            summary.style.background = '#fef2f2';
            summary.style.border = '1px solid #fecaca';
            summary.style.color = '#991b1b';
        }
        summary.innerHTML =
            `Hasil Import: ` +
            `<strong>${stats.created} dibuat</strong> · ` +
            `<strong>${stats.updated} diperbarui</strong> · ` +
            `<strong>${stats.skipped} dilewati</strong>` +
            (stats.conflict > 0 ? ` · <strong style="color:#b45309;">${stats.conflict} konflik</strong>` : '') +
            (stats.error > 0 ? ` · <strong style="color:#b91c1c;">${stats.error} gagal</strong>` : '');
        summary.style.display = 'block';
    }

    if (refBtn && bipHasChanges) {
        refBtn.style.display = 'inline-flex';
    }
}

(function initBipDropzone() {
    const dz = document.getElementById('bipDropzone');
    if (dz) {
        ['dragenter', 'dragover'].forEach(evt => {
            dz.addEventListener(evt, e => {
                e.preventDefault();
                e.stopPropagation();
                if (bipUploading) return;
                dz.style.borderColor = '#15803d';
                dz.style.background = '#f0fdf4';
            });
        });
        ['dragleave', 'drop'].forEach(evt => {
            dz.addEventListener(evt, e => {
                e.preventDefault();
                e.stopPropagation();
                dz.style.borderColor = '#86efac';
                dz.style.background = '#f8fafc';
            });
        });
        dz.addEventListener('drop', e => {
            if (bipUploading) return;
            const dt = e.dataTransfer;
            if (dt && dt.files && dt.files.length > 0) {
                handleBulkPhotoFiles(dt.files);
            }
        });
    }

    ['bipAutoCreate', 'bipOverwrite', 'bipDefaultStock'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('change', refreshBipStatuses);
    });

    window.addEventListener('beforeunload', e => {
        if (bipUploading) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
})();
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
