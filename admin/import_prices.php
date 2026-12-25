<?php
/**
 * Sarung Santri Store - Import & Export Harga Produk + Manajemen Tipe Harga
 *
 * Aturan import:
 *  - Kolom harga KOSONG  → tidak diupdate (skip)
 *  - Kolom harga = 0     → disimpan sebagai 0 (update ke 0)
 *  - Kolom harga > 0     → disimpan/diupdate sesuai nilai
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);

$db = Database::conn();
$pageTitle = 'Import & Export Harga';

// =============================================
// MANAJEMEN TIPE HARGA (add / delete)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (($_POST['action'] ?? '') === 'add_price_type') {
        $name = sanitize($_POST['price_type_name'] ?? '');
        if ($name) {
            $db->prepare("INSERT IGNORE INTO price_types (name) VALUES (?)")->execute([$name]);
            flashMessage('success', 'Tipe harga "' . htmlspecialchars($name) . '" berhasil ditambahkan.');
            logActivity('Add', 'Tipe Harga', 'Tambah tipe harga: ' . $name);
        }
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    if (($_POST['action'] ?? '') === 'delete_price_type') {
        $id = (int)$_POST['price_type_id'];
        if ($id === 1 || $id === 2) {
            flashMessage('error', 'Tipe harga bawaan sistem tidak dapat dihapus.');
        } else {
            $stmt = $db->prepare("SELECT name FROM price_types WHERE id = ?");
            $stmt->execute([$id]);
            $pt = $stmt->fetch();
            if ($pt) {
                $db->prepare("UPDATE customers SET price_type_id = 1 WHERE price_type_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM product_prices WHERE price_type_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM tiered_prices WHERE price_type_id = ?")->execute([$id]);
                $db->prepare("DELETE FROM price_types WHERE id = ?")->execute([$id]);
                flashMessage('success', 'Tipe harga "' . htmlspecialchars($pt['name']) . '" berhasil dihapus.');
                logActivity('Delete', 'Tipe Harga', 'Hapus tipe harga: ' . $pt['name']);
            }
        }
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    if (($_POST['action'] ?? '') === 'clear_all_prices') {
        try {
            $totalBefore = (int)$db->query("SELECT COUNT(*) FROM product_prices")->fetchColumn();
            if ($totalBefore === 0) {
                flashMessage('info', 'Data harga produk sudah kosong.');
            } else {
                $db->exec("DELETE FROM product_prices");
                logActivity('Hapus', 'Harga Produk', "Kosongkan seluruh harga produk ({$totalBefore} data)");
                flashMessage('success', "Berhasil mengosongkan seluruh harga produk (<strong>{$totalBefore}</strong> data harga dihapus). Data produk, stok, dan HPP tetap aman.");
            }
        } catch (PDOException $e) {
            flashMessage('error', 'Gagal mengosongkan harga produk: ' . $e->getMessage());
        }
        redirect(BASE_URL . '/admin/import_prices.php');
    }
}

// =============================================
// EXPORT HARGA PRODUK → CSV
// =============================================
if (isset($_GET['export'])) {
    exportProductPricesCsv($db);
}

// =============================================
// IMPORT HARGA PRODUK ← CSV
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_product_prices') {

    if (empty($_FILES['csv_file_pp']['name']) || $_FILES['csv_file_pp']['error'] !== UPLOAD_ERR_OK) {
        flashMessage('error', 'Pilih file CSV yang valid.');
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    $handle = fopen($_FILES['csv_file_pp']['tmp_name'], 'r');
    // Strip BOM jika ada
    $bom = fread($handle, 3);
    if ($bom !== "\xEF\xBB\xBF") rewind($handle);

    $delimiter = ',';
    $hdrs = fgetcsv($handle, 0, $delimiter);
    // Deteksi delimiter titik koma (sering dihasilkan Excel versi Indonesia)
    if ($hdrs !== false && count($hdrs) === 1 && strpos($hdrs[0], ';') !== false) {
        rewind($handle);
        if ($bom === "\xEF\xBB\xBF") fread($handle, 3);
        $delimiter = ';';
        $hdrs = fgetcsv($handle, 0, $delimiter);
    }
    if ($hdrs === false) {
        flashMessage('error', 'File CSV kosong atau format tidak valid.');
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    // Trim semua header untuk antisipasi spasi ekstra
    $hdrs = array_map('trim', $hdrs);

    // Cari indeks kolom wajib
    $skuIdx   = array_search('SKU Induk', $hdrs);
    $nameIdx  = array_search('Nama Produk', $hdrs);
    $hppIdx   = array_search('HPP', $hdrs);
    $labelIdx = array_search('Label Harga', $hdrs);
    $mqIdx    = array_search('Min. Qty', $hdrs);
    if ($mqIdx === false) {
        $mqIdx = array_search('Min Qty', $hdrs);
    }

    if ($skuIdx === false) {
        flashMessage('error', 'Kolom "SKU Induk" tidak ditemukan. Pastikan menggunakan template yang diekspor dari sistem ini.');
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    // Mapping kolom harga → tipe harga
    $ptMap = []; // [column_index => ['id'=>.., 'name'=>..]]
    $pts   = $db->query("SELECT id, name FROM price_types")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pts as $pt) {
        $colName = ($pt['name'] === 'Umum') ? 'Harga Umum' : 'Harga ' . $pt['name'];
        $idx = array_search($colName, $hdrs);
        if ($idx !== false) {
            $ptMap[$idx] = $pt;
        }
    }

    if (empty($ptMap) && $mqIdx === false && $hppIdx === false) {
        flashMessage('error', 'Tidak ada kolom harga atau Min. Qty yang dikenali. Pastikan header CSV sesuai (contoh: "Min. Qty", "Harga Umum", "Harga Reseller").');
        redirect(BASE_URL . '/admin/import_prices.php');
    }

    // Siapkan statement
    $stmtFindProd = $db->prepare("SELECT id FROM products WHERE sku = ? LIMIT 1");
    $stmtFindProdByName = $db->prepare("SELECT id FROM products WHERE name = ? OR name = ? LIMIT 1");
    $stmtUpdateHpp = $db->prepare("UPDATE products SET last_base_price = base_price, base_price = ? WHERE id = ?");
    $stmtFindExistingMinQty = $db->prepare("SELECT min_qty FROM product_prices WHERE product_id = ? AND label = ? LIMIT 1");
    $stmtUpdateMinQty = $db->prepare("UPDATE product_prices SET min_qty = ? WHERE product_id = ? AND label = ?");
    $stmtUpsertPrice = $db->prepare("
        INSERT INTO product_prices (product_id, label, price_type_id, min_qty, selling_price)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE min_qty = VALUES(min_qty), selling_price = VALUES(selling_price)
    ");

    $cntUpdated = 0;
    $cntSkipped = 0;
    $cntError   = 0;
    $errLines   = [];

    $lineNum = 1; // header sudah dibaca
    while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
        $lineNum++;
        $row = array_map('trim', $row);

        $sku      = $row[$skuIdx] ?? '';
        $prodName = ($nameIdx !== false) ? ($row[$nameIdx] ?? '') : '';

        // Skip baris kosong total (tanpa SKU dan tanpa Nama Produk)
        if ($sku === '' && $prodName === '') continue;

        // Cari produk berdasarkan SKU, fallback ke Nama Produk jika SKU kosong
        $pid = false;
        if ($sku !== '') {
            $stmtFindProd->execute([$sku]);
            $pid = $stmtFindProd->fetchColumn();
        } elseif ($prodName !== '') {
            $stmtFindProdByName->execute([$prodName, sanitize($prodName)]);
            $pid = $stmtFindProdByName->fetchColumn();
        }
        if (!$pid) {
            $cntError++;
            $ident = $sku !== '' ? "SKU \"{$sku}\"" : "Produk \"{$prodName}\"";
            $errLines[] = "Baris {$lineNum}: {$ident} tidak ditemukan.";
            continue;
        }

        // Tentukan label dan min_qty
        $label = ($labelIdx !== false && isset($row[$labelIdx]) && $row[$labelIdx] !== '')
                  ? $row[$labelIdx]
                  : '';

        $hasMinQtyInput = ($mqIdx !== false && isset($row[$mqIdx]) && $row[$mqIdx] !== '');
        if ($hasMinQtyInput) {
            $minQty = max(1, (int)$row[$mqIdx]);
        } elseif ($label !== '' && strtolower($label) !== 'ecer') {
            $stmtFindExistingMinQty->execute([$pid, $label]);
            $existingMq = $stmtFindExistingMinQty->fetchColumn();
            $minQty = ($existingMq !== false) ? max(1, (int)$existingMq) : 1;
        } else {
            $minQty = 1;
        }

        // Paksa label 'Ecer' jika min_qty = 1
        if ($minQty == 1) {
            $label = 'Ecer';
        } elseif (empty($label)) {
            $label = 'Grosir';
        }

        try {
            // Update HPP hanya jika kolom HPP tidak kosong
            if ($hppIdx !== false && isset($row[$hppIdx]) && $row[$hppIdx] !== '') {
                $hpp = (float)str_replace(['.', ','], ['', '.'], $row[$hppIdx]);
                $stmtUpdateHpp->execute([$hpp, $pid]);
            }

            $rowHasUpdate = false;

            // Sinkronkan Min. Qty untuk semua tipe harga pada label ini jika kolom Min. Qty diisi
            if ($hasMinQtyInput) {
                $stmtUpdateMinQty->execute([$minQty, $pid, $label]);
                if ($stmtUpdateMinQty->rowCount() > 0) {
                    $rowHasUpdate = true;
                }
            }

            // Proses setiap kolom harga
            foreach ($ptMap as $ci => $pt) {
                // Kolom tidak ada atau kosong → skip, tidak ubah harga
                if (!isset($row[$ci]) || $row[$ci] === '') continue;

                // Kolom berisi nilai (0 atau lebih) → simpan/update
                $price = (float)str_replace(['.', ','], ['', '.'], $row[$ci]);
                $stmtUpsertPrice->execute([$pid, $label, $pt['id'], $minQty, $price]);
                $rowHasUpdate = true;
            }

            if ($rowHasUpdate) {
                $cntUpdated++;
            } else {
                $cntSkipped++;
            }
        } catch (PDOException $e) {
            $cntError++;
            $errLines[] = "Baris {$lineNum}: SKU \"{$sku}\" — error database.";
        }
    }
    fclose($handle);

    // Pesan ringkasan
    $msg = "Import selesai: <strong>{$cntUpdated}</strong> baris harga diperbarui";
    if ($cntSkipped > 0) $msg .= ", <strong>{$cntSkipped}</strong> baris dilewati (tidak ada perubahan harga / Min. Qty)";
    if ($cntError   > 0) $msg .= ", <strong>{$cntError}</strong> baris gagal";
    $msg .= '.';

    logActivity('Impor', 'Harga Produk', "Import {$cntUpdated} baris harga dari CSV");
    flashMessage('success', $msg);

    // Simpan detail error ke session untuk ditampilkan
    if (!empty($errLines)) {
        $_SESSION['import_price_errors'] = $errLines;
    }
    redirect(BASE_URL . '/admin/import_prices.php');
}

// =============================================
// DATA UNTUK HALAMAN
// =============================================
$priceTypes = $db->query("
    SELECT * FROM price_types
    ORDER BY CASE WHEN name = 'Reseller' THEN 0 WHEN name = 'Umum' THEN 1 ELSE 2 END, id ASC
")->fetchAll();
$totalPriceRows = (int)$db->query("SELECT COUNT(*) FROM product_prices")->fetchColumn();
$pricedProducts = (int)$db->query("SELECT COUNT(DISTINCT product_id) FROM product_prices")->fetchColumn();
$unpricedProducts = (int)$db->query("SELECT COUNT(*) FROM products p WHERE NOT EXISTS (SELECT 1 FROM product_prices pp WHERE pp.product_id = p.id)")->fetchColumn();

// Ambil error detail dari session jika ada
$importDetailErrors = $_SESSION['import_price_errors'] ?? [];
unset($_SESSION['import_price_errors']);

$breadcrumbs = [
    ['label' => 'Harga Produk', 'url' => BASE_URL . '/admin/prices.php'],
    ['label' => 'Import & Export Harga'],
];
include INCLUDES_PATH . '/header.php';
?>

<style>
.ip-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(340px,100%), 1fr)); gap: 16px; }
.ip-hint { font-size: 0.82rem; color: var(--gray-600); line-height: 1.6; }
.ip-hint code { background: var(--gray-100); padding: 1px 6px; border-radius: 4px; font-size: 0.77rem; }
.pt-badge-sys { background: var(--primary-100); color: var(--primary-700); padding: 2px 7px; border-radius: 4px; font-size: 0.68rem; font-weight: 600; margin-left: 6px; }
.pt-table thead th { background: #fdf8f6; height: 42px; padding: 8px 14px; vertical-align: middle; font-size: 0.75rem; }
.pt-table tbody tr { height: 48px; }
.pt-table td { height: 48px; padding: 8px 14px; vertical-align: middle; box-sizing: border-box; }
@media (max-width: 768px) {
    .stats-grid { grid-template-columns: repeat(2, 1fr) !important; gap: 10px !important; }
    .stats-grid .stat-card { padding: 12px 10px !important; flex-direction: column !important; align-items: flex-start !important; min-height: 110px !important; gap: 8px !important; border-radius: 12px !important; }
    .stats-grid .stat-icon { width: 36px !important; height: 36px !important; border-radius: 10px !important; margin: 0 0 2px 0 !important; }
    .stats-grid .stat-label { font-size: 0.72rem !important; }
    .stats-grid .stat-value { font-size: clamp(0.95rem, 3.6vw, 1.2rem) !important; }
    .stats-grid .stat-change { font-size: 0.65rem !important; }
}
</style>

<!-- ===== STATS OVERVIEW (Seragam dengan Menu Lainnya) ===== -->
<div class="stats-grid" style="margin-bottom: 20px;">
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="check-circle-2" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Produk Berharga</div>
            <div class="stat-value"><?= number_format($pricedProducts) ?></div>
            <div class="stat-change">produk sudah diset</div>
        </div>
    </div>

    <div class="stat-card info">
        <div class="stat-icon info">
            <i data-lucide="tags" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Baris Harga</div>
            <div class="stat-value"><?= number_format($totalPriceRows) ?></div>
            <div class="stat-change">data tersimpan</div>
        </div>
    </div>

    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="layers" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Tipe Harga</div>
            <div class="stat-value"><?= number_format(count($priceTypes)) ?></div>
            <div class="stat-change">level harga aktif</div>
        </div>
    </div>

    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="alert-circle" style="width:22px;height:22px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Belum Ada Harga</div>
            <div class="stat-value"><?= number_format($unpricedProducts) ?></div>
            <div class="stat-change">perlu dilengkapi</div>
        </div>
    </div>
</div>

<!-- ===== TOOLBAR ===== -->
<div class="toolbar">
    <div style="display:flex; align-items:center; gap:8px; flex:1;">
        <a href="<?= BASE_URL ?>/admin/prices.php" class="btn btn-outline" style="gap:6px;">
            <i data-lucide="arrow-left" style="width:15px;height:15px;"></i> Kembali ke Harga Produk
        </a>
    </div>
    <div class="filter-group">
        <button type="button" class="btn btn-outline" onclick="openModal('modalClearPrices')" style="gap:8px; color:var(--danger); border-color:var(--danger);" <?= $totalPriceRows === 0 ? 'disabled' : '' ?> title="Hapus seluruh data harga jual produk">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>
            Kosongkan Harga<?= $totalPriceRows > 0 ? ' (' . number_format($totalPriceRows, 0, ',', '.') . ')' : '' ?>
        </button>

        <a href="?export=1" class="btn btn-outline" style="gap:8px; color:darkred; border-color:darkred;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
            Ekspor Harga (CSV)
        </a>
    </div>
</div>

<!-- ===== DETAIL ERROR (jika ada) ===== -->
<?php if (!empty($importDetailErrors)): ?>
<div class="alert alert-warning" style="margin-bottom:20px;">
    <div class="alert-icon"><i data-lucide="alert-triangle" style="width:18px;height:18px;"></i></div>
    <div class="alert-message">
        <strong>Detail baris gagal:</strong>
        <ul style="margin:6px 0 0 18px; padding:0;">
            <?php foreach (array_slice($importDetailErrors, 0, 15) as $err): ?>
                <li style="font-size:0.82rem;"><?= htmlspecialchars($err) ?></li>
            <?php endforeach; ?>
            <?php if (count($importDetailErrors) > 15): ?>
                <li style="color:var(--gray-500);">... dan <?= count($importDetailErrors) - 15 ?> baris lainnya.</li>
            <?php endif; ?>
        </ul>
    </div>
</div>
<?php endif; ?>

<!-- ===== IMPORT + PANDUAN ===== -->
<div class="ip-grid" style="margin-bottom:20px;">

    <!-- Panduan -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title" style="display:flex; align-items:center; gap:8px; margin:0;">
                <i data-lucide="book-open" style="width:18px;height:18px;color:var(--primary-600);"></i>
                Panduan Import Harga
            </h3>
        </div>
        <div class="card-body">
            <ol class="ip-hint" style="padding-left:18px; margin:0;">
                <li style="margin-bottom:8px;">Klik <strong>Ekspor Harga (CSV)</strong> di kanan atas untuk mengunduh template CSV berisi data harga saat ini.</li>
                <li style="margin-bottom:8px;">Buka file di Excel / Google Sheets. Kolom yang tersedia:<br>
                    <code>SKU Induk | Nama Produk | Kategori | HPP | Label Harga | Min. Qty | Harga Umum | Harga Reseller | ...</code>
                </li>
                <li style="margin-bottom:8px;">Edit harga atau <code>Min. Qty</code> yang ingin diperbarui. <strong>Aturan kolom harga:</strong>
                    <ul style="margin:4px 0 0 16px; padding:0; list-style:disc;">
                        <li><strong>Kosong</strong> → tidak diubah (aman untuk dilewati)</li>
                        <li><strong>0</strong> → harga diset ke 0</li>
                        <li><strong>Angka &gt; 0</strong> → harga diperbarui ke nilai tersebut</li>
                    </ul>
                </li>
                <li style="margin-bottom:8px;">Kolom <code>Min. Qty</code> dapat diedit (minimal 1) untuk memperbarui minimal pembelian pada <code>Label Harga</code> terkait.</li>
                <li style="margin-bottom:8px;">Satu SKU boleh punya beberapa baris untuk tier berbeda (Min. Qty berbeda).</li>
                <li style="margin-bottom:8px;"><strong>Jangan ubah</strong> kolom <code>SKU Induk</code>. Simpan sebagai format <strong>CSV</strong>.</li>
                <li>Upload file CSV di form sebelah, lalu klik <strong>Impor Harga Produk</strong>.</li>
            </ol>
        </div>
    </div>

    <!-- Form Import -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title" style="display:flex; align-items:center; gap:8px; margin:0;">
                <i data-lucide="upload" style="width:18px;height:18px;color:var(--primary-600);"></i>
                Impor Harga Produk
            </h3>
        </div>
        <div class="card-body">
            <p class="ip-hint" style="margin-bottom:16px;">
                Upload file CSV hasil ekspor yang sudah diedit. Hanya kolom yang terisi yang akan diperbarui — kolom kosong aman dibiarkan.
            </p>
            <form method="POST" enctype="multipart/form-data" style="display:flex; flex-direction:column; gap:16px;">
                <input type="hidden" name="action" value="import_product_prices">
                <div class="form-group">
                    <label class="form-label">File CSV Harga Produk <span class="required">*</span></label>
                    <input type="file" name="csv_file_pp" class="form-control" accept=".csv" required style="padding:10px;">
                    <span class="form-hint">Format: hasil ekspor dari tombol "Ekspor Harga (CSV)"</span>
                </div>
                <button type="submit" class="btn btn-primary" style="align-self:flex-start; gap:8px;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Impor Harga Produk
                </button>
            </form>
        </div>
    </div>

</div>

<!-- ===== MANAJEMEN TIPE HARGA ===== -->
<div class="card">
    <div class="card-header">
        <h3 class="card-title" style="display:flex; align-items:center; gap:8px; margin:0;">
            <i data-lucide="tags" style="width:18px;height:18px;color:var(--primary-600);"></i>
            Manajemen Tipe Harga
        </h3>
    </div>
    <div class="card-body">
        <p class="ip-hint" style="margin-bottom:16px;">
            Tipe harga menentukan kolom harga di menu <strong>Harga Produk</strong> dan CSV ekspor. Tambah tipe baru di sini, maka kolom baru akan otomatis muncul.
        </p>
        <div style="display:flex; flex-wrap:wrap; gap:20px; align-items:flex-start;">

            <!-- Form Tambah Tipe -->
            <div style="flex:1; min-width:260px;">
                <form method="POST" style="background:var(--gray-50); padding:16px; border-radius:var(--border-radius-sm); border:1px solid var(--border-color); display:flex; flex-direction:column; gap:12px;">
                    <input type="hidden" name="action" value="add_price_type">
                    <div class="form-group" style="margin:0;">
                        <label class="form-label">Nama Tipe Harga Baru</label>
                        <input type="text" name="price_type_name" class="form-control" required placeholder="Contoh: Reseller VIP, Shopee, TikTok">
                        <span class="form-hint">Nama ini akan menjadi kolom baru di CSV dan menu Harga Produk.</span>
                    </div>
                    <button type="submit" class="btn btn-primary" style="gap:6px;">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        Tambah Tipe Harga
                    </button>
                </form>
            </div>

            <!-- Tabel Tipe Harga -->
            <div class="table-responsive" style="flex:2; min-width:min(280px,100%); border:1px solid var(--border-color); border-radius:var(--border-radius-sm); overflow:hidden;">
                <table class="table pt-table" style="margin:0;">
                    <thead>
                        <tr>
                            <th style="width:60px;">ID</th>
                            <th>Nama Tipe Harga</th>
                            <th style="width:80px; text-align:center;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($priceTypes as $pt): ?>
                        <tr>
                            <td style="color:var(--gray-400); font-size:0.78rem;"><?= $pt['id'] ?></td>
                            <td>
                                <strong><?= htmlspecialchars($pt['name']) ?></strong>
                                <?php if ($pt['id'] == 1 || $pt['id'] == 2): ?>
                                    <span class="pt-badge-sys">Bawaan Sistem</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <?php if ($pt['id'] != 1 && $pt['id'] != 2): ?>
                                <form method="POST" onsubmit="return confirm('Hapus tipe harga &quot;<?= addslashes(htmlspecialchars($pt['name'])) ?>&quot;?\n\nSemua harga produk dengan tipe ini akan ikut terhapus, dan pelanggan terkait akan dialihkan ke tipe Umum.');" style="display:inline;">
                                    <input type="hidden" name="action" value="delete_price_type">
                                    <input type="hidden" name="price_type_id" value="<?= $pt['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline" style="color:var(--danger); border-color:var(--danger); padding:3px 8px;" title="Hapus">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/></svg>
                                    </button>
                                </form>
                                <?php else: ?>
                                    <span style="color:var(--gray-300); font-size:0.75rem;">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        </div>
    </div>
</div>

<!-- ===== MODAL KONFIRMASI KOSONGKAN HARGA ===== -->
<div class="modal-overlay" id="modalClearPrices">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header">
            <h3 class="modal-title" style="color:var(--danger);">Kosongkan Semua Harga Produk</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalClearPrices')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="clear_all_prices">
            <div class="modal-body">
                <div style="background:#fef2f2; border:1px solid #fecaca; color:#991b1b; padding:12px 14px; border-radius:8px; font-size:0.85rem; line-height:1.5; margin-bottom:12px;">
                    <strong>Peringatan:</strong> Tindakan ini akan menghapus seluruh data harga jual produk (<strong><?= number_format($totalPriceRows, 0, ',', '.') ?></strong> baris di tabel harga) secara permanen.
                </div>
                <p style="font-size:0.82rem; color:var(--gray-600); margin:0;">
                    Data produk, varian, stok, kategori, dan HPP (modal) <strong>tidak akan dihapus</strong>. Anda dapat mengisi kembali harga lewat <strong>Impor Harga (CSV)</strong> atau menu <strong>Harga Produk</strong>.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalClearPrices')">Batal</button>
                <button type="submit" class="btn" style="background:var(--danger); color:#fff; border-color:var(--danger);">Ya, Kosongkan Harga</button>
            </div>
        </form>
    </div>
</div>

<?php include INCLUDES_PATH . '/footer.php'; ?>
