<?php
/**
 * Kasir Ibtidaiyah - Manajemen Voucher Promo
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);
if (!hasPermission('menu_voucher')) {
    die("Akses ditolak.");
}

$db = Database::conn();
$pageTitle = 'Voucher Promo';
$breadcrumbs = [['label' => 'Voucher Promo']];

// =============================================
// HANDLE POST ACTIONS
// =============================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_voucher') {
        $id = (int)($_POST['id'] ?? 0);
        $code = strtoupper(trim(sanitize($_POST['code'] ?? '')));
        $name = sanitize($_POST['name'] ?? '');
        $discount_type = in_array($_POST['discount_type'] ?? '', ['percent', 'fixed']) ? $_POST['discount_type'] : 'fixed';
        $discount_value = parseDecimalInput($_POST['discount_value'] ?? 0);
        if ($discount_type === 'percent') {
            $discount_value = max(0.01, min(100.0, $discount_value));
        } else {
            $discount_value = max(0.01, $discount_value);
        }
        $max_discount = !empty($_POST['max_discount']) ? parseDecimalInput($_POST['max_discount']) : null;
        $min_purchase = parseDecimalInput($_POST['min_purchase'] ?? 0);
        $total_quota = !empty($_POST['total_quota']) ? (int)$_POST['total_quota'] : null;
        $per_customer_quota = max(1, (int)($_POST['per_customer_quota'] ?? 1));
        $member_only = isset($_POST['member_only']) ? 1 : 0;
        $start_date = $_POST['start_date'] ?: null;
        $end_date = $_POST['end_date'] ?: null;
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if (empty($code) || empty($name)) {
            flashMessage('error', 'Kode voucher dan nama voucher wajib diisi.');
        } elseif ($discount_value <= 0) {
            flashMessage('error', 'Nilai diskon voucher harus lebih dari 0.');
        } else {
            // Check unique code
            $chkStmt = $db->prepare("SELECT id FROM vouchers WHERE code = ? AND id != ?");
            $chkStmt->execute([$code, $id]);
            if ($chkStmt->fetch()) {
                flashMessage('error', "Kode voucher '$code' sudah digunakan.");
            } else {
                try {
                    if ($id > 0) {
                        $stmt = $db->prepare("
                            UPDATE vouchers SET 
                                code=?, name=?, discount_type=?, discount_value=?, max_discount=?, 
                                min_purchase=?, total_quota=?, per_customer_quota=?, member_only=?, 
                                start_date=?, end_date=?, is_active=?
                            WHERE id=?
                        ");
                        $stmt->execute([
                            $code, $name, $discount_type, $discount_value, $max_discount,
                            $min_purchase, $total_quota, $per_customer_quota, $member_only,
                            $start_date, $end_date, $is_active, $id
                        ]);
                        flashMessage('success', "Voucher '$code' berhasil diperbarui.");
                        logActivity('Ubah', 'Voucher', "Voucher ID $id ($code) diperbarui");
                    } else {
                        $stmt = $db->prepare("
                            INSERT INTO vouchers (
                                code, name, discount_type, discount_value, max_discount,
                                min_purchase, total_quota, per_customer_quota, member_only,
                                start_date, end_date, is_active, created_by
                            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                        ");
                        $stmt->execute([
                            $code, $name, $discount_type, $discount_value, $max_discount,
                            $min_purchase, $total_quota, $per_customer_quota, $member_only,
                            $start_date, $end_date, $is_active, $_SESSION['user_id']
                        ]);
                        flashMessage('success', "Voucher '$code' berhasil dibuat.");
                        logActivity('Tambah', 'Voucher', "Voucher '$code' dibuat");
                    }
                } catch (Exception $e) {
                    flashMessage('error', 'Gagal menyimpan: ' . $e->getMessage());
                }
            }
        }
        redirect(BASE_URL . '/admin/vouchers.php');
    }

    if ($action === 'delete_voucher') {
        $id = (int)$_POST['id'];
        $db->prepare("DELETE FROM vouchers WHERE id = ?")->execute([$id]);
        flashMessage('success', 'Voucher berhasil dihapus.');
        logActivity('Hapus', 'Voucher', "ID $id dihapus");
        redirect(BASE_URL . '/admin/vouchers.php');
    }

    if ($action === 'toggle_active') {
        $id = (int)$_POST['id'];
        $db->prepare("UPDATE vouchers SET is_active = NOT is_active WHERE id = ?")->execute([$id]);
        redirect(BASE_URL . '/admin/vouchers.php');
    }
}

// =============================================
// DATA FETCH
// =============================================
$activeTab = $_GET['tab'] ?? 'list';

$totalActive = (int)$db->query("SELECT COUNT(*) FROM vouchers WHERE is_active = 1 AND (end_date IS NULL OR end_date >= CURDATE())")->fetchColumn();
$totalRedeemed = (int)$db->query("SELECT COUNT(*) FROM voucher_usages")->fetchColumn();
$totalDiscountGiven = (float)$db->query("SELECT SUM(discount_amount) FROM voucher_usages")->fetchColumn();

// Vouchers list
$vouchers = $db->query("SELECT * FROM vouchers ORDER BY is_active DESC, created_at DESC")->fetchAll();

// Usages history
$usages = [];
if ($activeTab === 'history') {
    $usages = $db->query("
        SELECT vu.*, v.code as voucher_code, v.name as voucher_name,
               s.invoice_number, c.name as customer_name
        FROM voucher_usages vu
        JOIN vouchers v ON vu.voucher_id = v.id
        LEFT JOIN sales s ON vu.sale_id = s.id
        LEFT JOIN customers c ON vu.customer_id = c.id
        ORDER BY vu.used_at DESC
        LIMIT 200
    ")->fetchAll();
}

include INCLUDES_PATH . '/header.php';
?>

<style>
@media (max-width: 768px) {
    /* Kartu Voucher jadi Persegi Panjang Horizontal seperti Arus Kas */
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

    /* Tabs & header actions */
    .voucher-tabs-nav {
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch !important;
        white-space: nowrap !important;
    }
    .voucher-header-row {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 12px !important;
    }
    .voucher-header-row .btn {
        width: 100% !important;
        justify-content: center !important;
    }
}
</style>

<!-- Stats Grid -->
<div class="stats-grid" style="margin-bottom:24px;">
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="ticket" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Voucher Aktif</div>
            <div class="stat-value"><?= $totalActive ?></div>
            <div class="stat-change">siap digunakan</div>
        </div>
    </div>
    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="check-check" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Pemakaian</div>
            <div class="stat-value"><?= number_format($totalRedeemed) ?>x</div>
            <div class="stat-change">voucher terklaim</div>
        </div>
    </div>
    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="percent" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Potongan Diskon</div>
            <div class="stat-value"><?= formatRupiah($totalDiscountGiven) ?></div>
            <div class="stat-change">insentif diberikan</div>
        </div>
    </div>
</div>

<!-- Tabs -->
<div class="card" style="margin-bottom:24px;">
    <div class="card-body" style="padding:0;">
        <div class="voucher-tabs-nav" style="display:flex; border-bottom:1px solid var(--gray-200);">
            <a href="?tab=list" class="tab-link<?= $activeTab === 'list' ? ' active' : '' ?>"
               style="padding:14px 24px; font-weight:600; font-size:0.875rem; text-decoration:none; border-bottom:2px solid <?= $activeTab === 'list' ? 'var(--primary)' : 'transparent' ?>; color:<?= $activeTab === 'list' ? 'var(--primary)' : 'var(--gray-500)' ?>; display:flex; align-items:center; gap:8px;">
                <i data-lucide="ticket" style="width:16px;height:16px;"></i> Daftar Voucher
            </a>
            <a href="?tab=history" class="tab-link<?= $activeTab === 'history' ? ' active' : '' ?>"
               style="padding:14px 24px; font-weight:600; font-size:0.875rem; text-decoration:none; border-bottom:2px solid <?= $activeTab === 'history' ? 'var(--primary)' : 'transparent' ?>; color:<?= $activeTab === 'history' ? 'var(--primary)' : 'var(--gray-500)' ?>; display:flex; align-items:center; gap:8px;">
                <i data-lucide="history" style="width:16px;height:16px;"></i> Riwayat Pemakaian
            </a>
        </div>
    </div>
</div>

<?php if ($activeTab === 'history'): ?>
<!-- ============ RIWAYAT PEMAKAIAN ============ -->
<div class="card">
    <div class="card-body" style="padding:16px; border-bottom:1px solid var(--gray-100);">
        <div style="font-weight:700; font-size:1rem; color:var(--gray-800);">Riwayat Penggunaan Voucher</div>
        <div class="text-sm text-muted">Daftar transaksi kasir yang menggunakan voucher promo.</div>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Waktu Klaim</th>
                        <th>Kode Voucher</th>
                        <th>No Invoice</th>
                        <th>Pelanggan</th>
                        <th>Potongan Diskon</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($usages)): ?>
                        <tr><td colspan="5" class="text-center text-muted" style="padding:40px;">Belum ada riwayat pemakaian voucher</td></tr>
                    <?php else: ?>
                        <?php foreach ($usages as $u): ?>
                            <tr>
                                <td><?= formatTanggal($u['used_at'], true) ?></td>
                                <td><span class="badge" style="background:var(--primary-bg);color:var(--primary);font-family:monospace;"><?= htmlspecialchars($u['voucher_code']) ?></span></td>
                                <td>
                                    <?php if ($u['invoice_number']): ?>
                                        <a href="print_invoice.php?id=<?= $u['sale_id'] ?>" target="_blank"><?= htmlspecialchars($u['invoice_number']) ?></a>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($u['customer_name'] ?? 'Umum') ?></td>
                                <td style="font-weight:700;color:var(--success);"><?= formatRupiah($u['discount_amount']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php else: ?>
<!-- ============ DAFTAR VOUCHER ============ -->
<div class="card">
    <div class="card-body voucher-header-row" style="padding:16px; display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--gray-100);">
        <div>
            <div style="font-weight:700; font-size:1rem; color:var(--gray-800);">Daftar Voucher</div>
            <div class="text-sm text-muted">Kelola kode kupon promo belanja untuk kasir & online.</div>
        </div>
        <button type="button" class="btn btn-primary" onclick="openVoucherModal(null)">
            <i data-lucide="plus" style="width:16px;height:16px; margin-right:6px;"></i> Buat Voucher Baru
        </button>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Kode & Nama</th>
                        <th>Nilai Potongan</th>
                        <th>Min. Belanja</th>
                        <th>Pemakaian / Kuota</th>
                        <th>Target</th>
                        <th>Periode Berlaku</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($vouchers)): ?>
                        <tr><td colspan="8" class="text-center text-muted" style="padding:40px;">Belum ada voucher</td></tr>
                    <?php else: ?>
                        <?php foreach ($vouchers as $v): ?>
                            <?php
                            $now = date('Y-m-d');
                            $isExpired = $v['end_date'] && $v['end_date'] < $now;
                            $isQuotaExceeded = $v['total_quota'] !== null && $v['used_count'] >= $v['total_quota'];
                            ?>
                            <tr>
                                <td>
                                    <div style="display:flex;align-items:center;gap:8px;">
                                        <span class="badge" style="background:var(--primary-bg);color:var(--primary);font-family:monospace;font-size:0.85rem;letter-spacing:0.5px;">
                                            <?= htmlspecialchars($v['code']) ?>
                                        </span>
                                    </div>
                                    <div style="font-size:0.85rem;font-weight:600;margin-top:4px;color:var(--gray-700);"><?= htmlspecialchars($v['name']) ?></div>
                                </td>
                                <td>
                                    <?php if ($v['discount_type'] === 'percent'): ?>
                                        <span class="badge" style="background:var(--success-bg);color:var(--success);"><?= $v['discount_value'] ?>%</span>
                                        <?php if ($v['max_discount']): ?>
                                            <div style="font-size:0.75rem;color:var(--gray-500);margin-top:2px;">Maks: <?= formatRupiah($v['max_discount']) ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--warning-bg);color:var(--warning);"><?= formatRupiah($v['discount_value']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td><?= formatRupiah($v['min_purchase']) ?></td>
                                <td>
                                    <span style="font-weight:600;"><?= $v['used_count'] ?></span> / 
                                    <?= $v['total_quota'] !== null ? $v['total_quota'] : '∞' ?>
                                    <div style="font-size:0.75rem;color:var(--gray-500);"><?= $v['per_customer_quota'] ?>x per orang</div>
                                </td>
                                <td>
                                    <?php if ($v['member_only']): ?>
                                        <span class="badge" style="background:var(--primary-bg);color:var(--primary);">Khusus Member</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-600);">Umum</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:0.8rem;">
                                    <?= $v['start_date'] ? formatTanggal($v['start_date']) : '-' ?> —
                                    <?= $v['end_date'] ? formatTanggal($v['end_date']) : '∞' ?>
                                </td>
                                <td>
                                    <?php if ($isExpired): ?>
                                        <span class="badge" style="background:var(--danger-bg);color:var(--danger);">Kadaluarsa</span>
                                    <?php elseif ($isQuotaExceeded): ?>
                                        <span class="badge" style="background:var(--warning-bg);color:var(--warning);">Kuota Habis</span>
                                    <?php elseif ($v['is_active']): ?>
                                        <span class="badge" style="background:var(--success-bg);color:var(--success);">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-500);">Nonaktif</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;">
                                        <button type="button" class="btn btn-sm btn-outline" onclick="openVoucherModal(<?= htmlspecialchars(json_encode($v), ENT_QUOTES, 'UTF-8') ?>)">
                                            <i data-lucide="edit-2" style="width:14px;height:14px;"></i>
                                        </button>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action" value="toggle_active">
                                            <input type="hidden" name="id" value="<?= $v['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline" title="<?= $v['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?>">
                                                <i data-lucide="<?= $v['is_active'] ? 'toggle-right' : 'toggle-left' ?>" style="width:14px;height:14px;color:<?= $v['is_active'] ? 'var(--success)' : 'var(--gray-400)' ?>;"></i>
                                            </button>
                                        </form>
                                        <form method="POST" onsubmit="return confirm('Hapus voucher ini?');" style="display:inline;">
                                            <input type="hidden" name="action" value="delete_voucher">
                                            <input type="hidden" name="id" value="<?= $v['id'] ?>">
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
<?php endif; ?>

<!-- MODAL VOUCHER -->
<div class="modal-overlay" id="voucherModal">
    <div class="modal" style="max-width:540px;">
        <div class="modal-header">
            <h3 class="modal-title" id="voucherModalTitle">Buat Voucher Baru</h3>
            <button type="button" class="modal-close" onclick="closeModal('voucherModal')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_voucher">
            <input type="hidden" name="id" id="voucherId" value="0">
            <div class="modal-body" style="display:flex; flex-direction:column; gap:14px;">
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Kode Voucher <span style="color:var(--danger);">*</span></label>
                        <input type="text" name="code" id="voucherCode" class="form-control" placeholder="cth: HEMAT10" style="text-transform:uppercase;font-weight:700;" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nama Voucher <span style="color:var(--danger);">*</span></label>
                        <input type="text" name="name" id="voucherName" class="form-control" placeholder="cth: Promo Gajian" required>
                    </div>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Jenis Potongan</label>
                        <select name="discount_type" id="voucherDiscountType" class="form-control" onchange="toggleMaxDiscount()">
                            <option value="fixed">Nominal Tetap (Rp)</option>
                            <option value="percent">Persentase (%)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nilai Potongan <span style="color:var(--danger);">*</span></label>
                        <input type="text" name="discount_value" id="voucherDiscountValue" class="form-control format-number" placeholder="0" required>
                    </div>
                </div>
                <div id="maxDiscountRow" class="form-group" style="display:none;">
                    <label class="form-label">Maksimal Diskon (Rp)</label>
                    <input type="text" name="max_discount" id="voucherMaxDiscount" class="form-control format-number" placeholder="Kosongkan jika tidak ada batas">
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Min. Pembelian Transaksi (Rp)</label>
                        <input type="text" name="min_purchase" id="voucherMinPurchase" class="form-control format-number" placeholder="0" value="0">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Maks. Kuota Total</label>
                        <input type="number" name="total_quota" id="voucherTotalQuota" class="form-control" placeholder="Kosongkan jika unlimited" min="1">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label">Kuota Pemakaian per Pelanggan</label>
                    <input type="number" name="per_customer_quota" id="voucherPerCustomerQuota" class="form-control" min="1" value="1">
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label class="form-label">Mulai Berlaku</label>
                        <input type="date" name="start_date" id="voucherStartDate" class="form-control">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Berakhir Pada</label>
                        <input type="date" name="end_date" id="voucherEndDate" class="form-control">
                    </div>
                </div>
                <div style="display:flex; gap:24px;">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="member_only" id="voucherMemberOnly" style="width:16px;height:16px;accent-color:var(--primary);">
                        <span class="text-sm">Khusus Pelanggan Member</span>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="is_active" id="voucherIsActive" checked style="width:16px;height:16px;accent-color:var(--primary);">
                        <span class="text-sm">Voucher Aktif</span>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('voucherModal')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Voucher</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleMaxDiscount() {
    const type = document.getElementById('voucherDiscountType').value;
    document.getElementById('maxDiscountRow').style.display = (type === 'percent') ? 'block' : 'none';
}

function openVoucherModal(data) {
    if (data) {
        document.getElementById('voucherModalTitle').textContent = 'Edit Voucher: ' + data.code;
        document.getElementById('voucherId').value = data.id;
        document.getElementById('voucherCode').value = data.code;
        document.getElementById('voucherName').value = data.name;
        document.getElementById('voucherDiscountType').value = data.discount_type;
        document.getElementById('voucherDiscountValue').value = parseFloat(data.discount_value) || '';
        document.getElementById('voucherMaxDiscount').value = data.max_discount ? parseFloat(data.max_discount) : '';
        document.getElementById('voucherMinPurchase').value = parseFloat(data.min_purchase) || 0;
        document.getElementById('voucherTotalQuota').value = data.total_quota || '';
        document.getElementById('voucherPerCustomerQuota').value = data.per_customer_quota || 1;
        document.getElementById('voucherStartDate').value = data.start_date || '';
        document.getElementById('voucherEndDate').value = data.end_date || '';
        document.getElementById('voucherMemberOnly').checked = data.member_only == 1;
        document.getElementById('voucherIsActive').checked = data.is_active == 1;
    } else {
        document.getElementById('voucherModalTitle').textContent = 'Buat Voucher Baru';
        document.getElementById('voucherId').value = '0';
        document.getElementById('voucherCode').value = '';
        document.getElementById('voucherName').value = '';
        document.getElementById('voucherDiscountType').value = 'fixed';
        document.getElementById('voucherDiscountValue').value = '';
        document.getElementById('voucherMaxDiscount').value = '';
        document.getElementById('voucherMinPurchase').value = '0';
        document.getElementById('voucherTotalQuota').value = '';
        document.getElementById('voucherPerCustomerQuota').value = 1;
        document.getElementById('voucherStartDate').value = '';
        document.getElementById('voucherEndDate').value = '';
        document.getElementById('voucherMemberOnly').checked = false;
        document.getElementById('voucherIsActive').checked = true;
    }
    toggleMaxDiscount();
    openModal('voucherModal');
}
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
