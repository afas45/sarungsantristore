<?php
/**
 * Kasir Ibtidaiyah - Manajemen Membership
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin']);
if (!hasPermission('menu_membership')) {
    die("Akses ditolak.");
}

$db = Database::conn();
$pageTitle = 'Membership';
$breadcrumbs = [['label' => 'Membership']];

// =============================================
// HANDLE POST ACTIONS
// =============================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';

    // --- TIER CRUD ---
    if ($action === 'save_tier') {
        $id = (int)($_POST['id'] ?? 0);
        $name = sanitize($_POST['name'] ?? '');
        $upgrade_basis = in_array($_POST['upgrade_basis'] ?? '', ['spending', 'transactions', 'both', 'either']) ? $_POST['upgrade_basis'] : 'spending';
        $min_spending = parseDecimalInput($_POST['min_spending'] ?? 0);
        $min_transactions = max(0, (int)($_POST['min_transactions'] ?? 0));
        $discount_percent = max(0, min(100, parseDecimalInput($_POST['discount_percent'] ?? 0)));
        $min_transaction = parseDecimalInput($_POST['min_transaction'] ?? 0);
        $color = sanitize($_POST['color'] ?? '#888888');
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        if (empty($name)) {
            flashMessage('error', 'Nama tier wajib diisi.');
        } else {
            try {
                if ($id > 0) {
                    $stmt = $db->prepare("UPDATE membership_tiers SET name=?, upgrade_basis=?, min_spending=?, min_transactions=?, discount_percent=?, min_transaction=?, color=?, is_active=? WHERE id=?");
                    $stmt->execute([$name, $upgrade_basis, $min_spending, $min_transactions, $discount_percent, $min_transaction, $color, $is_active, $id]);
                    flashMessage('success', "Tier '$name' berhasil diperbarui.");
                    logActivity('Ubah', 'Membership Tier', "Tier '$name' diperbarui");
                } else {
                    $stmt = $db->prepare("INSERT INTO membership_tiers (name, upgrade_basis, min_spending, min_transactions, discount_percent, min_transaction, color, is_active) VALUES (?,?,?,?,?,?,?,?)");
                    $stmt->execute([$name, $upgrade_basis, $min_spending, $min_transactions, $discount_percent, $min_transaction, $color, $is_active]);
                    flashMessage('success', "Tier '$name' berhasil ditambahkan.");
                    logActivity('Tambah', 'Membership Tier', "Tier '$name' ditambahkan");
                }
            } catch (Exception $e) {
                flashMessage('error', 'Gagal menyimpan tier: ' . $e->getMessage());
            }
        }
        redirect(BASE_URL . '/admin/membership.php?tab=tiers');
    }

    if ($action === 'delete_tier') {
        $id = (int)$_POST['id'];
        $stmt = $db->prepare("SELECT COUNT(*) FROM customers WHERE membership_tier_id = ?");
        $stmt->execute([$id]);
        $count = $stmt->fetchColumn();
        if ($count > 0) {
            flashMessage('error', "Tidak bisa menghapus tier yang masih memiliki $count member.");
        } else {
            $db->prepare("DELETE FROM membership_tiers WHERE id = ?")->execute([$id]);
            flashMessage('success', 'Tier berhasil dihapus.');
            logActivity('Hapus', 'Membership Tier', "ID $id dihapus");
        }
        redirect(BASE_URL . '/admin/membership.php?tab=tiers');
    }

    // --- MEMBER CRUD ---
    if ($action === 'save_member') {
        $id = (int)($_POST['customer_id'] ?? 0);
        $is_member = isset($_POST['is_member']) ? 1 : 0;
        $membership_tier_id = (int)($_POST['membership_tier_id'] ?? 0) ?: null;
        $birth_date = $_POST['birth_date'] ?: null;
        $member_since = $is_member ? (date('Y-m-d')) : null;

        if ($id > 0) {
            // Check if already a member (don't reset member_since)
            $existing = $db->prepare("SELECT is_member, member_since FROM customers WHERE id = ?");
            $existing->execute([$id]);
            $existingData = $existing->fetch();
            if ($existingData && $existingData['is_member'] && $is_member) {
                $member_since = $existingData['member_since'];
            }

            $stmt = $db->prepare("UPDATE customers SET is_member=?, membership_tier_id=?, birth_date=?, member_since=? WHERE id=?");
            $stmt->execute([$is_member, $membership_tier_id, $birth_date, $member_since, $id]);
            flashMessage('success', 'Data member berhasil diperbarui.');
            logActivity('Ubah', 'Member', "Customer ID $id diperbarui");
        }
        redirect(BASE_URL . '/admin/membership.php?tab=members');
    }

    // --- SINKRONISASI TIER SEMUA MEMBER ---
    if ($action === 'sync_all_tiers') {
        $members = $db->query("SELECT id FROM customers WHERE is_member = 1")->fetchAll(PDO::FETCH_COLUMN);
        $updated = 0;
        foreach ($members as $mId) {
            evaluateCustomerTierUpgrade($mId);
            $updated++;
        }
        flashMessage('success', "Berhasil mengevaluasi dan mensinkronisasi tier untuk $updated member.");
        logActivity('Sinkronisasi', 'Membership Tier', "Sinkronisasi $updated member");
        redirect(BASE_URL . '/admin/membership.php?tab=members');
    }
}

// =============================================
// DATA FETCH
// =============================================
$activeTab = $_GET['tab'] ?? 'members';

// Stats
$totalMembers = (int)$db->query("SELECT COUNT(*) FROM customers WHERE is_member = 1")->fetchColumn();
$totalCustomers = (int)$db->query("SELECT COUNT(*) FROM customers")->fetchColumn();
$tierCount = (int)$db->query("SELECT COUNT(*) FROM membership_tiers WHERE is_active = 1")->fetchColumn();
$totalSpendingMembers = (float)$db->query("SELECT SUM(total_spending) FROM customers WHERE is_member = 1")->fetchColumn();

// Tiers
$tiers = $db->query("SELECT * FROM membership_tiers ORDER BY min_spending ASC")->fetchAll();

// Members (customers with membership info)
$searchMember = sanitize($_GET['search'] ?? '');
$searchSql = $searchMember ? "AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)" : '';
$memberParams = $searchMember ? ["%$searchMember%", "%$searchMember%", "%$searchMember%"] : [];

$memberStmt = $db->prepare("
    SELECT c.*, mt.name as tier_name, mt.color as tier_color
    FROM customers c
    LEFT JOIN membership_tiers mt ON c.membership_tier_id = mt.id
    WHERE 1=1 $searchSql
    ORDER BY c.is_member DESC, c.name ASC
");
$memberStmt->execute($memberParams);
$customers = $memberStmt->fetchAll();

include INCLUDES_PATH . '/header.php';
?>

<style>
@media (max-width: 768px) {
    /* Kartu Membership jadi Persegi Panjang Horizontal seperti Arus Kas */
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

    /* Mobile header & actions responsive */
    .membership-header-row {
        flex-direction: column !important;
        align-items: stretch !important;
        gap: 12px !important;
    }
    .membership-header-row .btn {
        width: 100% !important;
        justify-content: center !important;
    }
    .membership-tabs-nav {
        overflow-x: auto !important;
        -webkit-overflow-scrolling: touch !important;
        white-space: nowrap !important;
    }
}
</style>

<!-- Stats Row -->
<div class="stats-grid" style="margin-bottom:24px;">
    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="users" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Member</div>
            <div class="stat-value"><?= number_format($totalMembers) ?></div>
            <div class="stat-change">dari <?= number_format($totalCustomers) ?> pelanggan</div>
        </div>
    </div>
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="award" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Tier Aktif</div>
            <div class="stat-value"><?= $tierCount ?></div>
            <div class="stat-change">program membership</div>
        </div>
    </div>
    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="trending-up" style="width:24px;height:24px;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Belanja Member</div>
            <div class="stat-value"><?= formatRupiah($totalSpendingMembers) ?></div>
            <div class="stat-change">kumulatif semua member</div>
        </div>
    </div>
</div>

<!-- Tabs -->
<div class="card" style="margin-bottom:24px;">
    <div class="card-body" style="padding:0;">
        <div class="membership-tabs-nav" style="display:flex; border-bottom:1px solid var(--gray-200);">
            <a href="?tab=members" class="tab-link<?= $activeTab === 'members' ? ' active' : '' ?>"
               style="padding:14px 24px; font-weight:600; font-size:0.875rem; text-decoration:none; border-bottom:2px solid <?= $activeTab === 'members' ? 'var(--primary)' : 'transparent' ?>; color:<?= $activeTab === 'members' ? 'var(--primary)' : 'var(--gray-500)' ?>; display:flex; align-items:center; gap:8px;">
                <i data-lucide="users" style="width:16px;height:16px;"></i> Daftar Member
            </a>
            <a href="?tab=tiers" class="tab-link<?= $activeTab === 'tiers' ? ' active' : '' ?>"
               style="padding:14px 24px; font-weight:600; font-size:0.875rem; text-decoration:none; border-bottom:2px solid <?= $activeTab === 'tiers' ? 'var(--primary)' : 'transparent' ?>; color:<?= $activeTab === 'tiers' ? 'var(--primary)' : 'var(--gray-500)' ?>; display:flex; align-items:center; gap:8px;">
                <i data-lucide="award" style="width:16px;height:16px;"></i> Kelola Tier
            </a>
        </div>
    </div>
</div>

<?php if ($activeTab === 'tiers'): ?>
<!-- ============ TIER TAB ============ -->
<div class="card">
    <div class="card-body membership-header-row" style="padding:16px; display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--gray-100);">
        <div>
            <div style="font-weight:700; font-size:1rem; color:var(--gray-800);">Level Membership</div>
            <div class="text-sm text-muted">Atur tingkatan member beserta syarat dan diskon yang diberikan.</div>
        </div>
        <button class="btn btn-primary" onclick="openTierModal()">
            <i data-lucide="plus" style="width:16px;height:16px; margin-right:6px;"></i> Tambah Tier
        </button>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Nama Tier</th>
                        <th>Syarat Kenaikan Tier</th>
                        <th>Diskon (%)</th>
                        <th>Min. Belanja Diskon</th>
                        <th>Jumlah Member</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tiers)): ?>
                        <tr><td colspan="7" class="text-center text-muted" style="padding:40px;">Belum ada tier membership</td></tr>
                    <?php else: ?>
                        <?php foreach ($tiers as $tier): ?>
                            <?php
                            $tcStmt = $db->prepare("SELECT COUNT(*) FROM customers WHERE membership_tier_id = ?");
                            $tcStmt->execute([$tier['id']]);
                            $tierMemberCount = (int)$tcStmt->fetchColumn();
                            ?>
                            <tr>
                                <td>
                                    <span style="display:inline-flex; align-items:center; gap:8px;">
                                        <span style="width:14px;height:14px;border-radius:50%;background:<?= htmlspecialchars($tier['color']) ?>;display:inline-block;flex-shrink:0;"></span>
                                        <strong><?= htmlspecialchars($tier['name']) ?></strong>
                                    </span>
                                </td>
                                <td>
                                    <?php
                                    $basis = $tier['upgrade_basis'] ?? 'spending';
                                    if ($basis === 'spending') {
                                        echo '<span>Belanja &ge; ' . formatRupiah($tier['min_spending']) . '</span>';
                                    } elseif ($basis === 'transactions') {
                                        echo '<span class="badge" style="background:#e0e7ff;color:#4338ca;font-weight:600;">&ge; ' . (int)$tier['min_transactions'] . 'x Transaksi</span>';
                                    } elseif ($basis === 'both') {
                                        echo '<div>Belanja &ge; ' . formatRupiah($tier['min_spending']) . '</div>';
                                        echo '<div class="text-xs" style="font-weight:600;color:#059669;">DAN &ge; ' . (int)$tier['min_transactions'] . 'x Transaksi</div>';
                                    } elseif ($basis === 'either') {
                                        echo '<div>Belanja &ge; ' . formatRupiah($tier['min_spending']) . '</div>';
                                        echo '<div class="text-xs" style="font-weight:600;color:#d97706;">ATAU &ge; ' . (int)$tier['min_transactions'] . 'x Transaksi</div>';
                                    }
                                    ?>
                                </td>
                                <td><span class="badge" style="background:var(--success-bg);color:var(--success);"><?= $tier['discount_percent'] ?>%</span></td>
                                <td><?= formatRupiah($tier['min_transaction']) ?></td>
                                <td><?= number_format($tierMemberCount) ?> member</td>
                                <td>
                                    <?php if ($tier['is_active']): ?>
                                        <span class="badge" style="background:var(--success-bg);color:var(--success);">Aktif</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-500);">Nonaktif</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:6px;">
                                        <button type="button" class="btn btn-sm btn-outline" onclick="editTier(<?= htmlspecialchars(json_encode($tier), ENT_QUOTES, 'UTF-8') ?>)">
                                            <i data-lucide="edit-2" style="width:14px;height:14px;"></i>
                                        </button>
                                        <form method="POST" onsubmit="return confirm('Hapus tier ini?');" style="display:inline;">
                                            <input type="hidden" name="action" value="delete_tier">
                                            <input type="hidden" name="id" value="<?= $tier['id'] ?>">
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

<?php else: ?>
<!-- ============ MEMBERS TAB ============ -->
<div class="card">
    <div class="card-body" style="padding:16px; display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; border-bottom:1px solid var(--gray-100);">
        <div>
            <div style="font-weight:700; font-size:1rem; color:var(--gray-800);">Daftar Pelanggan</div>
            <div class="text-sm text-muted">Kelola status membership untuk setiap pelanggan.</div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <form method="POST" style="margin:0;" onsubmit="return confirm('Evaluasi ulang level tier semua member berdasarkan aturan terbaru?');">
                <input type="hidden" name="action" value="sync_all_tiers">
                <button type="submit" class="btn btn-outline" style="display:inline-flex;align-items:center;gap:6px;font-size:0.875rem;">
                    <i data-lucide="refresh-cw" style="width:14px;height:14px;"></i> Sinkronkan Tier
                </button>
            </form>
            <form method="GET" style="display:flex;gap:8px;align-items:center;margin:0;">
                <input type="hidden" name="tab" value="members">
                <input type="text" name="search" class="form-control" placeholder="Cari nama / HP..." value="<?= htmlspecialchars($searchMember) ?>" style="width:200px;">
                <button type="submit" class="btn btn-primary"><i data-lucide="search" style="width:16px;height:16px;"></i></button>
            </form>
        </div>
    </div>
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Nama</th>
                        <th>No. HP</th>
                        <th>Status Member</th>
                        <th>Tier</th>
                        <th>Belanja &amp; Transaksi</th>
                        <th>Member Sejak</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($customers)): ?>
                        <tr><td colspan="7" class="text-center text-muted" style="padding:40px;">Tidak ada data pelanggan</td></tr>
                    <?php else: ?>
                        <?php foreach ($customers as $cust): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($cust['name']) ?></strong></td>
                                <td><?= htmlspecialchars($cust['phone'] ?? '-') ?></td>
                                <td>
                                    <?php if ($cust['is_member']): ?>
                                        <span class="badge" style="background:var(--primary-bg);color:var(--primary);">
                                            <i data-lucide="check-circle" style="width:12px;height:12px;margin-right:4px;"></i>Member
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background:var(--gray-100);color:var(--gray-500);">Non-Member</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($cust['tier_name']): ?>
                                        <span style="display:inline-flex;align-items:center;gap:6px;">
                                            <span style="width:10px;height:10px;border-radius:50%;background:<?= htmlspecialchars($cust['tier_color'] ?? '#888') ?>;display:inline-block;"></span>
                                            <?= htmlspecialchars($cust['tier_name']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><strong><?= formatRupiah($cust['total_spending'] ?? 0) ?></strong></div>
                                    <div class="text-xs text-muted"><?= (int)($cust['total_transactions'] ?? 0) ?>x transaksi</div>
                                </td>
                                <td><?= $cust['member_since'] ? formatTanggal($cust['member_since']) : '-' ?></td>
                                <td>
                                    <button type="button" class="btn btn-sm btn-outline" onclick="editMember(<?= htmlspecialchars(json_encode($cust), ENT_QUOTES, 'UTF-8') ?>)">
                                        <i data-lucide="edit-2" style="width:14px;height:14px;"></i> Edit
                                    </button>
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

<!-- ===== MODAL: TIER ===== -->
<div class="modal-overlay" id="tierModal">
    <div class="modal" style="max-width:520px;">
        <div class="modal-header">
            <h3 class="modal-title" id="tierModalTitle">Tambah Tier Membership</h3>
            <button type="button" class="modal-close" onclick="closeModal('tierModal')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_tier">
            <input type="hidden" name="id" id="tierId" value="0">
            <div class="modal-body">
                <div class="form-group mb-16">
                    <label class="form-label">Nama Tier <span style="color:var(--danger);">*</span></label>
                    <input type="text" name="name" id="tierName" class="form-control" placeholder="cth: Bronze, Silver, Gold" required>
                </div>
                <div class="form-group mb-16">
                    <label class="form-label">Warna Tier</label>
                    <div style="display:flex;gap:10px;align-items:center;">
                        <input type="color" name="color" id="tierColor" value="#888888" style="width:44px;height:36px;border-radius:8px;border:1px solid var(--gray-200);cursor:pointer;padding:2px;">
                        <span class="text-sm text-muted">Pilih warna penanda tier</span>
                    </div>
                </div>
                <div class="form-group mb-16">
                    <label class="form-label">Syarat Kenaikan Tier Berdasarkan <span style="color:var(--danger);">*</span></label>
                    <select name="upgrade_basis" id="tierUpgradeBasis" class="form-control" onchange="toggleUpgradeBasisFields()">
                        <option value="spending">Akumulasi Total Belanja Saja (Rp)</option>
                        <option value="transactions">Jumlah Frekuensi Transaksi Saja (Kali)</option>
                        <option value="both">Kombinasi: Keduanya Harus Terpenuhi (Belanja &amp; Transaksi)</option>
                        <option value="either">Kombinasi: Salah Satu Terpenuhi (Belanja ATAU Transaksi)</option>
                    </select>
                </div>
                <div class="form-group mb-16" id="groupMinSpending">
                    <label class="form-label">Min. Total Belanja Kumulatif (Rp)</label>
                    <input type="text" name="min_spending" id="tierMinSpending" class="form-control format-number" placeholder="0" value="0">
                    <div class="text-sm text-muted" style="margin-top:4px;">Jumlah total belanja kumulatif agar masuk tier ini.</div>
                </div>
                <div class="form-group mb-16" id="groupMinTransactions">
                    <label class="form-label">Min. Frekuensi Transaksi (Kali)</label>
                    <input type="number" name="min_transactions" id="tierMinTransactions" class="form-control" min="0" placeholder="0" value="0">
                    <div class="text-sm text-muted" style="margin-top:4px;">Jumlah transaksi belanja sukses agar masuk tier ini.</div>
                </div>
                <div class="form-group mb-16">
                    <label class="form-label">Diskon Member (%)</label>
                    <input type="number" name="discount_percent" id="tierDiscountPercent" class="form-control" min="0" max="100" step="0.01" value="0">
                    <div class="text-sm text-muted" style="margin-top:4px;">Potongan % dari subtotal untuk setiap transaksi member di tier ini.</div>
                </div>
                <div class="form-group mb-16">
                    <label class="form-label">Min. Transaksi untuk Dapat Diskon (Rp)</label>
                    <input type="text" name="min_transaction" id="tierMinTransaction" class="form-control format-number" placeholder="0" value="0">
                    <div class="text-sm text-muted" style="margin-top:4px;">Nominal transaksi minimum agar diskon berlaku.</div>
                </div>
                <div class="form-group">
                    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
                        <input type="checkbox" name="is_active" id="tierIsActive" checked style="width:18px;height:18px;accent-color:var(--primary);">
                        <span class="form-label" style="margin:0;">Tier Aktif</span>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('tierModal')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Tier</button>
            </div>
        </form>
    </div>
</div>

<!-- ===== MODAL: MEMBER EDIT ===== -->
<div class="modal-overlay" id="memberModal">
    <div class="modal" style="max-width:480px;">
        <div class="modal-header">
            <h3 class="modal-title">Edit Status Member</h3>
            <button type="button" class="modal-close" onclick="closeModal('memberModal')">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_member">
            <input type="hidden" name="customer_id" id="memberCustomerId">
            <div class="modal-body">
                <div style="padding:12px; background:var(--gray-50); border-radius:8px; margin-bottom:16px;">
                    <div style="font-weight:700; font-size:0.9rem;" id="memberName"></div>
                    <div class="text-sm text-muted" id="memberPhone"></div>
                </div>
                <div class="form-group mb-16">
                    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
                        <input type="checkbox" name="is_member" id="memberIsMember" style="width:18px;height:18px;accent-color:var(--primary);">
                        <span class="form-label" style="margin:0;">Aktifkan sebagai Member</span>
                    </label>
                </div>
                <div class="form-group mb-16">
                    <label class="form-label">Level Tier</label>
                    <select name="membership_tier_id" id="memberTierId" class="form-control">
                        <option value="">-- Tanpa Tier --</option>
                        <?php foreach ($tiers as $t): ?>
                            <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?> (diskon <?= $t['discount_percent'] ?>%)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label">Tanggal Lahir</label>
                    <input type="date" name="birth_date" id="memberBirthDate" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('memberModal')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleUpgradeBasisFields() {
    var basisEl = document.getElementById('tierUpgradeBasis');
    var basis = basisEl ? basisEl.value : 'spending';
    var gSpend = document.getElementById('groupMinSpending');
    var gTx = document.getElementById('groupMinTransactions');
    if (gSpend && gTx) {
        if (basis === 'spending') {
            gSpend.style.display = 'block';
            gTx.style.display = 'none';
        } else if (basis === 'transactions') {
            gSpend.style.display = 'none';
            gTx.style.display = 'block';
        } else {
            gSpend.style.display = 'block';
            gTx.style.display = 'block';
        }
    }
}

function openTierModal() {
    document.getElementById('tierModalTitle').textContent = 'Tambah Tier Membership';
    document.getElementById('tierId').value = '0';
    document.getElementById('tierName').value = '';
    document.getElementById('tierColor').value = '#888888';
    document.getElementById('tierUpgradeBasis').value = 'spending';
    document.getElementById('tierMinSpending').value = '0';
    document.getElementById('tierMinTransactions').value = '0';
    document.getElementById('tierDiscountPercent').value = '0';
    document.getElementById('tierMinTransaction').value = '0';
    document.getElementById('tierIsActive').checked = true;
    toggleUpgradeBasisFields();
    openModal('tierModal');
}

function editTier(tier) {
    document.getElementById('tierModalTitle').textContent = 'Edit Tier: ' + tier.name;
    document.getElementById('tierId').value = tier.id;
    document.getElementById('tierName').value = tier.name;
    document.getElementById('tierColor').value = tier.color || '#888888';
    document.getElementById('tierUpgradeBasis').value = tier.upgrade_basis || 'spending';
    document.getElementById('tierMinSpending').value = Math.round(tier.min_spending);
    document.getElementById('tierMinTransactions').value = tier.min_transactions || 0;
    document.getElementById('tierDiscountPercent').value = tier.discount_percent;
    document.getElementById('tierMinTransaction').value = Math.round(tier.min_transaction);
    document.getElementById('tierIsActive').checked = (tier.is_active == 1);
    toggleUpgradeBasisFields();
    openModal('tierModal');
}

function editMember(cust) {
    document.getElementById('memberCustomerId').value = cust.id;
    document.getElementById('memberName').textContent = cust.name;
    document.getElementById('memberPhone').textContent = cust.phone || '-';
    document.getElementById('memberIsMember').checked = (cust.is_member == 1);
    document.getElementById('memberTierId').value = cust.membership_tier_id || '';
    document.getElementById('memberBirthDate').value = cust.birth_date || '';
    openModal('memberModal');
}
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>

