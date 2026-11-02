<?php
/**
 * Kasir Ibtidaiyah - Setoran Marketplace (Shopee & TikTok)
 * Laporan rekap bulanan untuk transaksi dari marketplace.
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin', 'Kasir']);
if (!hasPermission('menu_setoran')) {
    die("Akses ditolak.");
}

$db = Database::conn();
$pageTitle = 'Setoran Marketplace';
$breadcrumbs = [['label' => 'Setoran Marketplace']];

$selectedMonth = isset($_GET['month']) ? str_pad($_GET['month'], 2, '0', STR_PAD_LEFT) : date('m');
$selectedYear = isset($_GET['year']) ? $_GET['year'] : date('Y');

$startDate = "$selectedYear-$selectedMonth-01 00:00:00";
$endDate = date('Y-m-t 23:59:59', strtotime($startDate));

// Ambil total per metode (Shopee / TikTok)
$stmt = $db->prepare("
    SELECT 
        CASE 
            WHEN LOWER(payment_method) LIKE '%shopee%' THEN 'Shopee'
            WHEN LOWER(payment_method) LIKE '%tiktok%' THEN 'TikTok'
            ELSE payment_method
        END as norm_method,
        SUM(amount) as total_amount
    FROM payments
    WHERE payment_type = 'Incoming'
      AND LOWER(payment_method) IN ('shopee', 'tiktok')
      AND payment_date BETWEEN ? AND ?
    GROUP BY norm_method
");
$stmt->execute([$startDate, $endDate]);
$platformTotals = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

$totalShopee = $platformTotals['Shopee'] ?? 0;
$totalTikTok = $platformTotals['TikTok'] ?? 0;
$grandTotal = $totalShopee + $totalTikTok;

// Ambil detail transaksi
$stmt = $db->prepare("
    SELECT p.*, s.invoice_number, u.full_name as cashier_name
    FROM payments p
    LEFT JOIN sales s ON p.sale_id = s.id
    LEFT JOIN users u ON p.created_by = u.id
    WHERE p.payment_type = 'Incoming'
      AND LOWER(p.payment_method) IN ('shopee', 'tiktok')
      AND p.payment_date BETWEEN ? AND ?
    ORDER BY p.payment_date DESC
");
$stmt->execute([$startDate, $endDate]);
$transactions = $stmt->fetchAll();

include INCLUDES_PATH . '/header.php';
?>

<style>
@media (max-width: 768px) {
    .stats-grid {
        grid-template-columns: 1fr !important;
    }
    .stats-grid .stat-card {
        flex-direction: row !important;
        align-items: center !important;
        justify-content: flex-start !important;
        padding: 20px !important;
        aspect-ratio: auto !important;
        min-height: auto !important;
    }
    .stats-grid .stat-icon {
        margin-bottom: 0 !important;
        margin-right: 0 !important;
        width: 48px !important;
        height: 48px !important;
    }
    .stats-grid .stat-icon svg,
    .stats-grid .stat-icon i {
        width: 24px !important;
        height: 24px !important;
    }
    .stats-grid .stat-info {
        text-align: left !important;
        display: flex;
        flex-direction: column;
        align-items: flex-start !important;
    }
    .stats-grid .stat-label,
    .stats-grid .stat-value,
    .stats-grid .stat-change {
        text-align: left !important;
        width: 100%;
    }
    .mp-filter-form {
        width: 100% !important;
    }
    .mp-filter-form select {
        flex: 1 !important;
    }
}
</style>

<!-- ACTIONS & FILTERS -->
<div class="card" style="margin-bottom: 24px;">
    <div class="card-body" style="padding: 16px; display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between;">
        <div>
            <div class="text-sm text-muted">Rekap transaksi bulanan khusus metode pembayaran Shopee dan TikTok.</div>
        </div>
        <form method="GET" class="mp-filter-form" style="display:flex; gap:8px; align-items:flex-end;">
            <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" style="font-size: 0.75rem;">Bulan</label>
                <select name="month" class="form-control" style="width: auto; padding: 8px;">
                    <?php for ($i = 1; $i <= 12; $i++): ?>
                        <?php $m = str_pad($i, 2, '0', STR_PAD_LEFT); ?>
                        <option value="<?= $m ?>" <?= $selectedMonth == $m ? 'selected' : '' ?>>
                            <?= date('F', mktime(0, 0, 0, $i, 10)) ?>
                        </option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" style="font-size: 0.75rem;">Tahun</label>
                <select name="year" class="form-control" style="width: auto; padding: 8px;">
                    <?php for ($i = date('Y'); $i >= date('Y') - 3; $i--): ?>
                        <option value="<?= $i ?>" <?= $selectedYear == $i ? 'selected' : '' ?>><?= $i ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary" style="font-weight: 600; padding: 10px 20px; background: linear-gradient(135deg, var(--primary-600), var(--primary-700)); border: none; box-shadow: 0 4px 12px rgba(144, 61, 18, 0.25); white-space: nowrap; margin-bottom: 1px;">
                <i data-lucide="search" style="width:20px;height:20px; margin-right:8px;"></i> Filter
            </button>
        </form>
    </div>
</div>

<!-- BALANCES CARDS -->
<div class="stats-grid" style="margin-bottom: 24px;">

    <!-- Total Shopee -->
    <div class="stat-card warning">
        <div class="stat-icon warning">
            <i data-lucide="shopping-bag" style="width:24px;height:24px; color: currentColor;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total Shopee</div>
            <div class="stat-value"><?= formatRupiah($totalShopee) ?></div>
            <div class="stat-change">Shopee Pay</div>
        </div>
    </div>

    <!-- Total TikTok -->
    <div class="stat-card primary">
        <div class="stat-icon primary">
            <i data-lucide="music" style="width:24px;height:24px; color: currentColor;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Total TikTok</div>
            <div class="stat-value"><?= formatRupiah($totalTikTok) ?></div>
            <div class="stat-change">TikTok Shop</div>
        </div>
    </div>

    <!-- Grand Total -->
    <div class="stat-card success">
        <div class="stat-icon success">
            <i data-lucide="wallet" style="width:24px;height:24px; color: currentColor;"></i>
        </div>
        <div class="stat-info">
            <div class="stat-label">Grand Total Bulan Ini</div>
            <div class="stat-value"><?= formatRupiah($grandTotal) ?></div>
            <div class="stat-change">Total Marketplace</div>
        </div>
    </div>

</div>

<!-- TRANSACTION TABLE -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>No Invoice</th>
                        <th>Metode</th>
                        <th>Nominal</th>
                        <th>Kasir</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr><td colspan="5" class="text-center text-muted" style="padding:40px;">Belum ada transaksi bulan ini</td></tr>
                    <?php else: ?>
                        <?php foreach ($transactions as $t): ?>
                            <tr>
                                <td><?= formatTanggal($t['payment_date'], true) ?></td>
                                <td>
                                    <?php if ($t['invoice_number']): ?>
                                        <a href="print_invoice.php?id=<?= $t['sale_id'] ?>" target="_blank"><?= htmlspecialchars($t['invoice_number']) ?></a>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (stripos($t['payment_method'], 'shopee') !== false): ?>
                                        <span class="badge" style="background:#ee4d2d; color:#fff;">Shopee</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:#000; color:#fff;">TikTok</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-bold"><?= formatRupiah($t['amount']) ?></td>
                                <td><?= htmlspecialchars($t['cashier_name']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include INCLUDES_PATH . '/footer.php'; ?>
