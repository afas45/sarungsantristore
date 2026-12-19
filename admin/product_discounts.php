<?php
/**
 * Kasir Ibtidaiyah - Diskon Produk
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);
if (!hasPermission('menu_diskon_produk')) {
    die("Akses ditolak.");
}

$db = Database::conn();
ensureProductDiscountsFlashSaleColumns($db);
$pageTitle = 'Diskon Produk';
$breadcrumbs = [['label' => 'Diskon Produk']];

// =============================================
// HANDLE POST ACTIONS
// =============================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_discount') {
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitize($_POST['name'] ?? '');
        $target = trim($_POST['target_item'] ?? ($_POST['product_variation_id'] ?? ''));
        $product_variation_id = null;
        $product_id = null;

        if (strpos($target, 'prod_') === 0) {
            $product_id = (int)substr($target, 5) ?: null;
        } elseif (strpos($target, 'var_') === 0) {
            $product_variation_id = (int)substr($target, 4) ?: null;
        } elseif (is_numeric($target) && (int)$target > 0) {
            $product_variation_id = (int)$target;
        }

        // Auto-lookup product_id if variation is specified
        if ($product_variation_id) {
            $stmtVar = $db->prepare("SELECT product_id FROM product_variations WHERE id = ?");
            $stmtVar->execute([$product_variation_id]);
            $product_id = (int)$stmtVar->fetchColumn() ?: null;
        }

        $discount_type = in_array($_POST['discount_type'] ?? '', ['percent', 'fixed']) ? $_POST['discount_type'] : 'percent';
        $discount_value = parseDecimalInput($_POST['discount_value'] ?? 0);
        if ($discount_type === 'percent') {
            $discount_value = max(0.01, min(100.0, $discount_value));
        } else {
            $discount_value = max(0.01, $discount_value);
        }
        $member_only = isset($_POST['member_only']) ? 1 : 0;
        $min_qty = max(1, (int)($_POST['min_qty'] ?? 1));
        $start_date = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $end_date = !empty($_POST['end_date']) ? $_POST['end_date'] : null;
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        $is_flash_sale = isset($_POST['is_flash_sale']) ? 1 : 0;
        $flash_sale_start = null;
        $flash_sale_end = null;
        if ($is_flash_sale) {
            $rawFsStart = trim((string)($_POST['flash_sale_start'] ?? ''));
            $rawFsEnd   = trim((string)($_POST['flash_sale_end'] ?? ''));
            $flash_sale_start = $rawFsStart !== '' ? date('Y-m-d H:i:s', strtotime($rawFsStart)) : null;
            $flash_sale_end   = $rawFsEnd !== '' ? date('Y-m-d H:i:s', strtotime($rawFsEnd)) : null;
        }

        if (empty($name)) {
            flashMessage('error', 'Nama diskon wajib diisi.');
        } elseif ($discount_value <= 0) {
            flashMessage('error', 'Nilai diskon harus lebih dari 0.');
        } elseif ($is_flash_sale && (!$flash_sale_start || !$flash_sale_end)) {
            flashMessage('error', 'Waktu mulai dan berakhir Flash Sale wajib diisi.');
        } elseif ($is_flash_sale && strtotime($flash_sale_end) <= strtotime($flash_sale_start)) {
            flashMessage('error', 'Waktu berakhir Flash Sale harus lebih besar dari waktu mulai.');
        } else {
            try {
                if ($id > 0) {
                    $stmt = $db->prepare("UPDATE product_discounts SET name=?, product_variation_id=?, product_id=?, discount_type=?, discount_value=?, member_only=?, min_qty=?, start_date=?, end_date=?, is_active=?, is_flash_sale=?, flash_sale_start=?, flash_sale_end=? WHERE id=?");
                    $stmt->execute([$name, $product_variation_id, $product_id, $discount_type, $discount_value, $member_only, $min_qty, $start_date, $end_date, $is_active, $is_flash_sale, $flash_sale_start, $flash_sale_end, $id]);
                    flashMessage('success', "Diskon '$name' berhasil diperbarui.");
                    logActivity('Ubah', 'Diskon Produk', "Diskon ID $id diperbarui" . ($is_flash_sale ? ' (Flash Sale)' : ''));
                } else {
                    $stmt = $db->prepare("INSERT INTO product_discounts (name, product_variation_id, product_id, discount_type, discount_value, member_only, min_qty, start_date, end_date, is_active, is_flash_sale, flash_sale_start, flash_sale_end, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                    $stmt->execute([$name, $product_variation_id, $product_id, $discount_type, $discount_value, $member_only, $min_qty, $start_date, $end_date, $is_active, $is_flash_sale, $flash_sale_start, $flash_sale_end, $_SESSION['user_id']]);
                    flashMessage('success', "Diskon '$name' berhasil ditambahkan.");
                    logActivity('Tambah', 'Diskon Produk', "Diskon '$name' ditambahkan" . ($is_flash_sale ? ' (Flash Sale)' : ''));
                }
            } catch (Exception $e) {
                flashMessage('error', 'Gagal menyimpan: ' . $e->getMessage());
            }
        }
        redirect(BASE_URL . '/admin/product_discounts.php');
    }

    if ($action === 'delete_discount') {
        $id = (int)$_POST['id'];
        $db->prepare("DELETE FROM product_discounts WHERE id = ?")->execute([$id]);
        flashMessage('success', 'Diskon berhasil dihapus.');
        logActivity('Hapus', 'Diskon Produk', "ID $id dihapus");
        redirect(BASE_URL . '/admin/product_discounts.php');
    }

    if ($action === 'toggle_active') {
        $id = (int)$_POST['id'];
        $db->prepare("UPDATE product_discounts SET is_active = NOT is_active WHERE id = ?")->execute([$id]);
        redirect(BASE_URL . '/admin/product_discounts.php');
    }
}

// =============================================
// DATA FETCH
// =============================================
$totalActive = (int)$db->query("
    SELECT COUNT(*) FROM product_discounts
    WHERE is_active = 1
      AND (end_date IS NULL OR end_date >= CURDATE())
      AND (is_flash_sale = 0 OR flash_sale_end IS NULL OR flash_sale_end >= NOW())
")->fetchColumn();
$totalFlashSale = (int)$db->query("
    SELECT COUNT(*) FROM product_discounts
    WHERE is_active = 1
      AND is_flash_sale = 1
      AND (flash_sale_start IS NULL OR flash_sale_start <= NOW())
      AND (flash_sale_end IS NULL OR flash_sale_end >= NOW())
")->fetchColumn();
$totalExpired = (int)$db->query("
    SELECT COUNT(*) FROM product_discounts
    WHERE (end_date IS NOT NULL AND end_date < CURDATE())
       OR (is_flash_sale = 1 AND flash_sale_end IS NOT NULL AND flash_sale_end < NOW())
")->fetchColumn();
$totalMemberOnly = (int)$db->query("SELECT COUNT(*) FROM product_discounts WHERE member_only = 1 AND is_active = 1")->fetchColumn();

$discounts = $db->query("
    SELECT pd.*,
        pv.variation_name,
        p.name as product_name
    FROM product_discounts pd
    LEFT JOIN product_variations pv ON pd.product_variation_id = pv.id
    LEFT JOIN products p ON pd.product_id = p.id OR pv.product_id = p.id
    ORDER BY pd.is_active DESC, pd.created_at DESC
")->fetchAll();

// For select: products
$productsList = $db->query("
    SELECT id, name FROM products WHERE is_active = 1 ORDER BY name
")->fetchAll();

// For select: product variations
$variations = $db->query("
    SELECT pv.id, pv.variation_name as var_name, p.name as prod_name, p.id as prod_id
    FROM product_variations pv
    JOIN products p ON pv.product_id = p.id
    WHERE p.is_active = 1
    ORDER BY p.name, pv.variation_name
")->fetchAll();

include INCLUDES_PATH . '/header.php';
?>

<style>
@media (max-width: 768px) {
    /* Kartu Diskon jadi Persegi Panjang Horizontal seperti Arus Kas */
    .stats-grid {
        grid-template-columns: 1fr !important;
        gap: 12px !important;
    }
    .stats-grid .stat-card {
        flex-direction: row !important;
        align-items: center !important;
        justify-content: flex-start !important;
        padding: 20px !important;
        aspect-ratio: auto !important;
        min-height: auto !important;
        border-radius: 12px !important;
    }
    .stats-grid .stat-icon {
        margin-bottom: 0 !important;
        margin-right: 16px !important;
        width: 48px !important;
        height: 48px !important;
        flex-shrink: 0 !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
    }
    .stats-grid .stat-icon svg,
    .stats-grid .stat-icon i {
        width: 24px !important;
        height: 24px !important;
    }
    .stats-grid .stat-info {
        text-align: left !important;
        display: flex !important;
        flex-direction: column !important;
        align-items: flex-start !important;
        flex: 1 !important;
    }
    .stats-grid .stat-label,
    .stats-grid .stat-value,
    .stats-grid .stat-change {
        text-align: left !important;
        width: 100% !important;
    }

    /* Header & actions */
    .discount-header-row {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 12px !important;
    }
    .discount-header-row .btn {
        width: 100% !important;
        justify-content: center !important;
    }
}
</style>

<!-- Stats -->
<div class="stats-grid" style="margin-bottom:24px;">
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="tag" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Diskon Aktif</div>
            <div class="stat-value"><?= $totalActive ?></div>
            <div class="stat-change">berlaku saat ini</div>
        </div>
    </div>
    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="zap" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Flash Sale Aktif</div>
            <div class="stat-value"><?= $totalFlashSale ?></div>
            <div class="stat-change">sedang berlangsung</div>
        </div>
    </div>
    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="users" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Khusus Member</div>
            <div class="stat-value"><?= $totalMemberOnly ?></div>
            <div class="stat-change">diskon eksklusif member</div>
        </div>
    </div>
    <div class="stat-card danger">
        <div class="stat-icon danger">
            <i data-lucide="clock" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Kadaluarsa</div>
            <div class="stat-value"><?= $totalExpired ?></div>
            <div class="stat-change">periode berakhir</div>
        </div>
    </div>
</div>

<!-- Table -->
<div class="card">
    <div class="card-body discount-header-row" style="padding:16px; display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--gray-100);">
        <div>
            <div style="font-weight:700; font-size:1rem; color:var(--gray-800);">Daftar Diskon Produk</div>
            <div class="text-sm text-muted">Atur potongan harga spesifik per produk atau variasi.</div>
        </div>
        <button type="button" class="btn btn-primary" onclick="openDiscountModal(null)">
            <i data-lucide="plus" style="width:16px;height:16px; margin-right:6px;"></i> Tambah Diskon
        </button>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Nama Diskon</th>
                        <th>Produk / Variasi</th>
                        <th>Nilai Diskon</th>
                        <th>Min. Qty</th>
                        <th>Target</th>
                        <th>Periode</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($discounts)): ?>
                        <tr><td colspan="8" class="text-center text-muted" style="padding:40px;">Belum ada diskon produk</td></tr>
                    <?php else: ?>
                        <?php foreach ($discounts as $d): ?>
                            <?php
                            $nowDate = date('Y-m-d');
                            $nowDt   = date('Y-m-d H:i:s');
                            $isFlashSale = !empty($d['is_flash_sale']);

                            $isExpired = ($d['end_date'] && $d['end_date'] < $nowDate)
                                || ($isFlashSale && !empty($d['flash_sale_end']) && $d['flash_sale_end'] < $nowDt);
                            $isNotStarted = (!$isExpired) && (
                                ($d['start_date'] && $d['start_date'] > $nowDate)
                                || ($isFlashSale && !empty($d['flash_sale_start']) && $d['flash_sale_start'] > $nowDt)
                            );
                            ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($d['name']) ?></strong>
                                    <?php if ($isFlashSale): ?>
                                        <div style="margin-top:4px;">
                                            <span class="badge" style="background:linear-gradient(135deg,#f97316,#ef4444); color:#fff; font-size:0.68rem; display:inline-flex; align-items:center; gap:4px;">
                                                ⚡ Flash Sale
                                            </span>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($d['variation_name'])): ?>
                                        <div style="font-size:0.8rem;color:var(--gray-500);"><?= htmlspecialchars($d['product_name'] ?? '') ?></div>
                                        <div><?= htmlspecialchars($d['variation_name'] ?? '') ?></div>
                                    <?php elseif (!empty($d['product_name'])): ?>
                                        <div><?= htmlspecialchars($d['product_name'] ?? '') ?></div>
                                        <div class="text-sm text-muted">Semua variasi</div>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--primary-bg);color:var(--primary);">Semua Produk</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($d['discount_type'] === 'percent'): ?>
                                        <span class="badge" style="background:var(--success-bg);color:var(--success);"><?= (float)$d['discount_value'] ?>%</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--warning-bg);color:var(--warning);"><?= formatRupiah($d['discount_value']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $d['min_qty'] ?>x</td>
                                <td>
                                    <?php if ($d['member_only']): ?>
                                        <span class="badge" style="background:var(--primary-bg);color:var(--primary);">Khusus Member</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-600);">Semua</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:0.8rem;">
                                    <?php if ($isFlashSale && (!empty($d['flash_sale_start']) || !empty($d['flash_sale_end']))): ?>
                                        <div style="font-weight:600; color:#ea580c;">
                                            <?= !empty($d['flash_sale_start']) ? formatTanggal($d['flash_sale_start'], true) : '-' ?>
                                            <br>s/d <?= !empty($d['flash_sale_end']) ? formatTanggal($d['flash_sale_end'], true) : '∞' ?>
                                        </div>
                                    <?php else: ?>
                                        <?= $d['start_date'] ? formatTanggal($d['start_date']) : '-' ?> —
                                        <?= $d['end_date'] ? formatTanggal($d['end_date']) : '∞' ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isExpired): ?>
                                        <span class="badge" style="background:var(--danger-bg);color:var(--danger);">Kadaluarsa</span>
                                    <?php elseif ($isNotStarted): ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-500);">Belum Mulai</span>
                                    <?php elseif ($d['is_active']): ?>
                                        <span class="badge" style="background:var(--success-bg);color:var(--success);">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-500);">Nonaktif</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;">
                                        <button type="button" class="btn btn-sm btn-outline" onclick="openDiscountModal(<?= htmlspecialchars(json_encode($d), ENT_QUOTES, 'UTF-8') ?>)">
                                            <i data-lucide="edit-2" style="width:14px;height:14px;"></i>
                                        </button>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline" title="<?= $d['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>">
                                                <i data-lucide="<?= $d['is_active'] ? 'toggle-right' : 'toggle-left' ?>" style="width:14px;height:14px;color:<?= $d['is_active'] ? 'var(--success)' : 'var(--gray-400)' ?>;"></i>
                                            </button>
                                        </form>
                                        <form method="POST" onsubmit="return confirm('Hapus diskon ini?');" style="display:inline;">
                                            <input type="hidden" name="action" value="delete_discount">
                                            <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                            <button type="submit" class="btn btn-sm" style="color:var(--danger);border-color:var(--danger);">
                                                <i data-lucide="trash-2" style="width:14px;height:14px;"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL DISKON -->
<div class="modal-overlay" id="discountModal">
    <div class="modal" style="max-width:520px;">
        <div class="modal-header">
            <h3 class="modal-title" id="discountModalTitle">Tambah Diskon Produk</h3>
            <button type="button" class="modal-close" onclick="closeModal('discountModal')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_discount">
            <input type="hidden" name="id" id="discountId" value="0">
            <div class="modal-body" style="display:flex; flex-direction:column; gap:16px;">
                <div class="form-group">
                    <label class="form-label">Nama Diskon <span style="color:var(--danger);">*</span></label>
                    <input type="text" name="name" id="discountName" class="form-control" placeholder="cth: Promo Ramadan Sarung A" required>
                </div>
                <div class="form-group">
                    <label class="form-label">Produk / Variasi</label>
                    <select name="target_item" id="discountTargetItem" class="form-control">
                        <option value="">-- Berlaku untuk Semua Produk --</option>
                        <optgroup label="Semua Variasi per Produk">
                            <?php foreach ($productsList as $p): ?>
                                <option value="prod_<?= $p['id'] ?>">Semua Variasi: <?= htmlspecialchars($p['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="Variasi Spesifik">
                            <?php foreach ($variations as $v): ?>
                                <option value="var_<?= $v['id'] ?>"><?= htmlspecialchars($v['prod_name'] ?? '') ?><?= !empty($v['var_name']) ? ' — ' . htmlspecialchars($v['var_name']) : '' ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Jenis Diskon</label>
                        <select name="discount_type" id="discountType" class="form-control">
                            <option value="percent">Persentase (%)</option>
                            <option value="fixed">Nominal Tetap (Rp)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nilai Diskon <span style="color:var(--danger);">*</span></label>
                        <input type="number" name="discount_value" id="discountValue" class="form-control" min="0" step="0.01" placeholder="0" required>
                    </div>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Tanggal Mulai</label>
                        <input type="date" name="start_date" id="discountStartDate" class="form-control">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Tanggal Berakhir</label>
                        <input type="date" name="end_date" id="discountEndDate" class="form-control">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Min. Qty Pembelian</label>
                    <input type="number" name="min_qty" id="discountMinQty" class="form-control" min="1" value="1">
                </div>
                <div style="display:flex; gap:20px; flex-wrap:wrap;">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="is_flash_sale" id="discountFlashSale" style="width:16px;height:16px;accent-color:#f97316;" onchange="toggleFlashSaleFields()">
                        <span class="text-sm" style="font-weight:600; color:#c2410c;">⚡ Jadikan Flash Sale</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="member_only" id="discountMemberOnly" style="width:16px;height:16px;accent-color:var(--primary);">
                        <span class="text-sm">Khusus Member</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="is_active" id="discountIsActive" checked style="width:16px;height:16px;accent-color:var(--primary);">
                        <span class="text-sm">Aktif</span>
                    </label>
                </div>

                <div id="flashSaleFields" style="display:none; background:#fff7ed; border:1px solid #fed7aa; border-radius:10px; padding:12px;">
                    <div style="font-size:0.8rem; font-weight:700; color:#c2410c; margin-bottom:10px; display:flex; align-items:center; gap:6px;">
                        ⚡ Pengaturan Waktu Flash Sale
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" style="font-size:0.75rem;">Waktu Mulai <span style="color:var(--danger);">*</span></label>
                            <input type="datetime-local" name="flash_sale_start" id="flashSaleStart" class="form-control">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label class="form-label" style="font-size:0.75rem;">Waktu Berakhir <span style="color:var(--danger);">*</span></label>
                            <input type="datetime-local" name="flash_sale_end" id="flashSaleEnd" class="form-control">
                        </div>
                    </div>
                    <div style="display:flex; gap:6px; flex-wrap:wrap; margin-top:10px; align-items:center;">
                        <span class="text-xs text-muted">Durasi cepat:</span>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:2px 8px; font-size:0.72rem;" onclick="setFlashDuration(1)">+1 Jam</button>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:2px 8px; font-size:0.72rem;" onclick="setFlashDuration(3)">+3 Jam</button>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:2px 8px; font-size:0.72rem;" onclick="setFlashDuration(6)">+6 Jam</button>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:2px 8px; font-size:0.72rem;" onclick="setFlashDuration(12)">+12 Jam</button>
                        <button type="button" class="btn btn-sm btn-outline" style="padding:2px 8px; font-size:0.72rem;" onclick="setFlashDuration(24)">+24 Jam</button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('discountModal')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Diskon</button>
            </div>
        </form>
    </div>
</div>

<script>
function toDateTimeLocalStr(dtStr) {
    if (!dtStr) return '';
    return String(dtStr).replace(' ', 'T').slice(0, 16);
}

function formatNowLocal(dateObj) {
    const pad = n => String(n).padStart(2, '0');
    return `${dateObj.getFullYear()}-${pad(dateObj.getMonth() + 1)}-${pad(dateObj.getDate())}T${pad(dateObj.getHours())}:${pad(dateObj.getMinutes())}`;
}

function toggleFlashSaleFields() {
    const isFlash = document.getElementById('discountFlashSale').checked;
    const box = document.getElementById('flashSaleFields');
    const startInp = document.getElementById('flashSaleStart');
    const endInp = document.getElementById('flashSaleEnd');

    box.style.display = isFlash ? 'block' : 'none';
    startInp.required = isFlash;
    endInp.required = isFlash;

    if (isFlash && !startInp.value) {
        const now = new Date();
        startInp.value = formatNowLocal(now);
        if (!endInp.value) {
            const later = new Date(now.getTime() + 6 * 3600 * 1000);
            endInp.value = formatNowLocal(later);
        }
    }
}

function setFlashDuration(hours) {
    const startInp = document.getElementById('flashSaleStart');
    const endInp = document.getElementById('flashSaleEnd');
    let baseDate = startInp.value ? new Date(startInp.value) : new Date();
    if (isNaN(baseDate.getTime())) baseDate = new Date();
    if (!startInp.value) startInp.value = formatNowLocal(baseDate);
    const endDate = new Date(baseDate.getTime() + hours * 3600 * 1000);
    endInp.value = formatNowLocal(endDate);
}

function openDiscountModal(data) {
    if (data) {
        document.getElementById('discountModalTitle').textContent = 'Edit Diskon: ' + data.name;
        document.getElementById('discountId').value = data.id;
        document.getElementById('discountName').value = data.name;
        if (data.product_variation_id) {
            document.getElementById('discountTargetItem').value = 'var_' + data.product_variation_id;
        } else if (data.product_id) {
            document.getElementById('discountTargetItem').value = 'prod_' + data.product_id;
        } else {
            document.getElementById('discountTargetItem').value = '';
        }
        document.getElementById('discountType').value = data.discount_type;
        document.getElementById('discountValue').value = parseFloat(data.discount_value) || '';
        document.getElementById('discountStartDate').value = data.start_date || '';
        document.getElementById('discountEndDate').value = data.end_date || '';
        document.getElementById('discountMinQty').value = data.min_qty || 1;
        document.getElementById('discountMemberOnly').checked = data.member_only == 1;
        document.getElementById('discountIsActive').checked = data.is_active == 1;
        document.getElementById('discountFlashSale').checked = data.is_flash_sale == 1;
        document.getElementById('flashSaleStart').value = toDateTimeLocalStr(data.flash_sale_start);
        document.getElementById('flashSaleEnd').value = toDateTimeLocalStr(data.flash_sale_end);
    } else {
        document.getElementById('discountModalTitle').textContent = 'Tambah Diskon Produk';
        document.getElementById('discountId').value = '0';
        document.getElementById('discountName').value = '';
        document.getElementById('discountTargetItem').value = '';
        document.getElementById('discountType').value = 'percent';
        document.getElementById('discountValue').value = '';
        document.getElementById('discountStartDate').value = '';
        document.getElementById('discountEndDate').value = '';
        document.getElementById('discountMinQty').value = 1;
        document.getElementById('discountMemberOnly').checked = false;
        document.getElementById('discountIsActive').checked = true;
        document.getElementById('discountFlashSale').checked = false;
        document.getElementById('flashSaleStart').value = '';
        document.getElementById('flashSaleEnd').value = '';
    }
    toggleFlashSaleFields();
    openModal('discountModal');
}
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>

