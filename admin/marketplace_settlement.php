<?php
/**
 * Sarung Santri Store - Analisis & Validasi Marketplace (Shopee & TikTok)
 * Analisis penjualan kasir per pelanggan khusus Shopee & TikTok,
 * dilengkapi input realita penghasilan untuk mengetahui selisih.
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin', 'Kasir']);
if (!hasPermission('menu_setoran')) {
    die("Akses ditolak.");
}

$db = Database::conn();
$pageTitle = 'Analisis & Validasi Marketplace';
$breadcrumbs = [['label' => 'Marketplace']];

// =============================================
// AUTO-CREATE TABLE marketplace_validations
// =============================================
try {
    $db->exec("CREATE TABLE IF NOT EXISTS marketplace_validations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        platform VARCHAR(30) NOT NULL,
        customer_id INT NULL,
        customer_name VARCHAR(150) NOT NULL,
        period_start DATE NOT NULL,
        period_end DATE NOT NULL,
        kasir_total DECIMAL(15,2) NOT NULL DEFAULT 0,
        kasir_tx_count INT NOT NULL DEFAULT 0,
        actual_income DECIMAL(15,2) NOT NULL DEFAULT 0,
        difference_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        notes TEXT NULL,
        validated_by INT NULL,
        validated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uk_mp_val (platform, customer_name, period_start, period_end),
        INDEX idx_mp_period (period_start, period_end),
        INDEX idx_mp_customer (customer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (PDOException $e) {
    // Abaikan jika sudah ada
}

// =============================================
// PARSE FILTER PERIODE & PLATFORM
// =============================================
if (isset($_GET['month']) && isset($_GET['year']) && !isset($_GET['date_from'])) {
    $m = str_pad((int)$_GET['month'], 2, '0', STR_PAD_LEFT);
    $y = (int)$_GET['year'];
    $defaultFrom = "$y-$m-01";
    $defaultTo   = date('Y-m-t', strtotime($defaultFrom));
} else {
    $defaultFrom = date('Y-m-01');
    $defaultTo   = date('Y-m-t');
}

$dateFrom = $_GET['date_from'] ?? $defaultFrom;
$dateTo   = $_GET['date_to'] ?? $defaultTo;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = $defaultFrom;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = $defaultTo;
if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$platformFilter = $_GET['platform'] ?? 'all';
if (!in_array($platformFilter, ['all', 'Shopee', 'TikTok'], true)) {
    $platformFilter = 'all';
}
$search = sanitize($_GET['search'] ?? '');
$activeTab = $_GET['tab'] ?? 'analysis';
if (!in_array($activeTab, ['analysis', 'transactions', 'history'], true)) {
    $activeTab = 'analysis';
}

$startDateTime = $dateFrom . ' 00:00:00';
$endDateTime   = $dateTo . ' 23:59:59';

/**
 * Helper normalisasi angka rupiah dari input form
 */
function parseRupiahInput($val): float {
    $raw = trim((string)$val);
    if ($raw === '') return 0.0;
    // Hapus Rp, spasi, dan pemisah ribuan titik
    $clean = preg_replace('/[^0-9,\-]/', '', $raw);
    $clean = str_replace(',', '.', $clean);
    return max(0.0, (float)$clean);
}

// =============================================
// QUERY HELPER: AMBIL TRANSAKSI SHOPEE & TIKTOK
// =============================================
function fetchMarketplaceSales(PDO $db, string $startDateTime, string $endDateTime): array {
    $sql = "
        SELECT
            s.id,
            s.invoice_number,
            s.created_at,
            s.customer_id,
            COALESCE(NULLIF(TRIM(c.name), ''), NULLIF(TRIM(s.customer_name), ''), 'Umum') AS resolved_customer_name,
            COALESCE(pt.name, '') AS customer_price_type,
            s.sale_source,
            s.status,
            s.grand_total,
            COALESCE(ret.refund_total, 0) AS refund_total,
            GREATEST(0, s.grand_total - COALESCE(ret.refund_total, 0)) AS net_total,
            COALESCE(sd_agg.total_qty, 0) AS total_qty,
            COALESCE(NULLIF(pm_agg.pay_methods, ''), NULLIF(s.payment_method, ''), '-') AS resolved_payment_method,
            u.full_name AS cashier_name,
            CASE
                WHEN LOWER(COALESCE(NULLIF(pm_agg.pay_methods, ''), s.payment_method, '')) LIKE '%shopee%'
                  OR LOWER(COALESCE(NULLIF(pm_agg.pay_methods, ''), s.payment_method, '')) LIKE '%shoppe%' THEN 'Shopee'
                WHEN LOWER(COALESCE(NULLIF(pm_agg.pay_methods, ''), s.payment_method, '')) LIKE '%tiktok%' THEN 'TikTok'
                WHEN LOWER(COALESCE(pt.name, '')) LIKE '%shopee%'
                  OR LOWER(COALESCE(pt.name, '')) LIKE '%shoppe%' THEN 'Shopee'
                WHEN LOWER(COALESCE(pt.name, '')) LIKE '%tiktok%' THEN 'TikTok'
                WHEN LOWER(COALESCE(c.name, s.customer_name, '')) LIKE '%shopee%'
                  OR LOWER(COALESCE(c.name, s.customer_name, '')) LIKE '%shoppe%' THEN 'Shopee'
                WHEN LOWER(COALESCE(c.name, s.customer_name, '')) LIKE '%tiktok%' THEN 'TikTok'
                ELSE NULL
            END AS mp_platform
        FROM sales s
        LEFT JOIN customers c ON s.customer_id = c.id
        LEFT JOIN price_types pt ON c.price_type_id = pt.id
        LEFT JOIN users u ON s.cashier_id = u.id
        LEFT JOIN (
            SELECT sale_id, SUM(refund_amount) AS refund_total
            FROM returns
            GROUP BY sale_id
        ) ret ON ret.sale_id = s.id
        LEFT JOIN (
            SELECT sale_id, SUM(qty) AS total_qty
            FROM sale_details
            GROUP BY sale_id
        ) sd_agg ON sd_agg.sale_id = s.id
        LEFT JOIN (
            SELECT sale_id, GROUP_CONCAT(DISTINCT payment_method SEPARATOR ', ') AS pay_methods
            FROM payments
            WHERE payment_type = 'Incoming' AND payment_method IS NOT NULL AND payment_method != ''
            GROUP BY sale_id
        ) pm_agg ON pm_agg.sale_id = s.id
        WHERE s.status IN ('Paid','Debt','Confirmed','Processing','Ready','Shipped','Completed')
          AND s.created_at BETWEEN ? AND ?
        HAVING mp_platform IS NOT NULL
        ORDER BY s.created_at DESC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([$startDateTime, $endDateTime]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// =============================================
// HANDLE POST ACTIONS (SIMPAN / HAPUS VALIDASI)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $redirectQuery = http_build_query(array_filter([
        'date_from' => $_POST['return_date_from'] ?? $dateFrom,
        'date_to'   => $_POST['return_date_to'] ?? $dateTo,
        'platform'  => $_POST['return_platform'] ?? $platformFilter,
        'search'    => $_POST['return_search'] ?? $search,
        'tab'       => $_POST['return_tab'] ?? 'analysis',
    ]));

    if ($action === 'save_validation') {
        $platform     = ($_POST['platform'] ?? '') === 'TikTok' ? 'TikTok' : 'Shopee';
        $customerId   = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
        $customerName = trim(sanitize($_POST['customer_name'] ?? ''));
        $pStart       = $_POST['period_start'] ?? $dateFrom;
        $pEnd         = $_POST['period_end'] ?? $dateTo;
        $actualIncome = parseRupiahInput($_POST['actual_income'] ?? '0');
        $notes        = trim(sanitize($_POST['notes'] ?? ''));

        if ($customerName === '' && $customerId) {
            $cStmt = $db->prepare("SELECT name FROM customers WHERE id = ?");
            $cStmt->execute([$customerId]);
            $customerName = trim((string)$cStmt->fetchColumn());
        }
        if ($customerName === '') {
            $customerName = 'Umum';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pStart)) $pStart = $dateFrom;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pEnd))   $pEnd   = $dateTo;

        // Hitung penjualan kasir live untuk pelanggan & platform tersebut pada periode terpilih
        $periodSales = fetchMarketplaceSales($db, $pStart . ' 00:00:00', $pEnd . ' 23:59:59');
        $kasirTotal = 0.0;
        $kasirTxCount = 0;
        $targetCustLower = mb_strtolower($customerName);
        foreach ($periodSales as $ps) {
            if ($ps['mp_platform'] !== $platform) continue;
            $psCustName = mb_strtolower(trim((string)$ps['resolved_customer_name']));
            $sameById = ($customerId && (int)$ps['customer_id'] === $customerId);
            $sameByName = ($psCustName === $targetCustLower);
            if ($sameById || $sameByName) {
                $kasirTotal += (float)$ps['net_total'];
                $kasirTxCount++;
                if (!$customerId && !empty($ps['customer_id'])) {
                    $customerId = (int)$ps['customer_id'];
                }
            }
        }

        $diffAmount = $actualIncome - $kasirTotal;

        try {
            $stmt = $db->prepare("
                INSERT INTO marketplace_validations
                    (platform, customer_id, customer_name, period_start, period_end, kasir_total, kasir_tx_count, actual_income, difference_amount, notes, validated_by, validated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    customer_id = VALUES(customer_id),
                    kasir_total = VALUES(kasir_total),
                    kasir_tx_count = VALUES(kasir_tx_count),
                    actual_income = VALUES(actual_income),
                    difference_amount = VALUES(difference_amount),
                    notes = VALUES(notes),
                    validated_by = VALUES(validated_by),
                    validated_at = NOW()
            ");
            $stmt->execute([
                $platform,
                $customerId,
                $customerName,
                $pStart,
                $pEnd,
                $kasirTotal,
                $kasirTxCount,
                $actualIncome,
                $diffAmount,
                $notes,
                $_SESSION['user_id'] ?? null,
            ]);

            logActivity('Validasi', 'Marketplace', "Validasi {$platform} - {$customerName} ({$pStart} s/d {$pEnd}): Kasir " . formatRupiah($kasirTotal) . ", Realita " . formatRupiah($actualIncome));
            flashMessage('success', "Validasi <strong>{$platform} - " . htmlspecialchars($customerName) . "</strong> berhasil disimpan.");
        } catch (PDOException $e) {
            flashMessage('error', 'Gagal menyimpan validasi: ' . $e->getMessage());
        }

        redirect(BASE_URL . '/admin/marketplace_settlement.php?' . $redirectQuery);
    }

    if ($action === 'delete_validation') {
        $valId = (int)($_POST['validation_id'] ?? 0);
        if ($valId > 0) {
            $db->prepare("DELETE FROM marketplace_validations WHERE id = ?")->execute([$valId]);
            logActivity('Hapus Validasi', 'Marketplace', "Hapus validasi ID: {$valId}");
            flashMessage('success', 'Data validasi berhasil dihapus.');
        }
        redirect(BASE_URL . '/admin/marketplace_settlement.php?' . $redirectQuery);
    }
}

// =============================================
// AMBIL DATA PENJUALAN & VALIDASI PERIODE INI
// =============================================
$allSales = fetchMarketplaceSales($db, $startDateTime, $endDateTime);

$valStmt = $db->prepare("
    SELECT mv.*, u.full_name AS validator_name
    FROM marketplace_validations mv
    LEFT JOIN users u ON mv.validated_by = u.id
    WHERE mv.period_start = ? AND mv.period_end = ?
    ORDER BY mv.validated_at DESC
");
$valStmt->execute([$dateFrom, $dateTo]);
$periodValidations = $valStmt->fetchAll(PDO::FETCH_ASSOC);

// Index validasi berdasarkan platform + nama pelanggan (dan customer_id)
$valMap = [];
foreach ($periodValidations as $v) {
    $vKey = $v['platform'] . '||' . mb_strtolower(trim($v['customer_name']));
    $valMap[$vKey] = $v;
}

// Kelompokkan analisis per pelanggan & platform
$customerGroups = [];
foreach ($allSales as $sale) {
    $plat = $sale['mp_platform'];
    $cName = trim((string)$sale['resolved_customer_name']);
    $key = $plat . '||' . mb_strtolower($cName);

    if (!isset($customerGroups[$key])) {
        $customerGroups[$key] = [
            'key'           => $key,
            'platform'      => $plat,
            'customer_id'   => $sale['customer_id'] ? (int)$sale['customer_id'] : null,
            'customer_name' => $cName,
            'price_type'    => $sale['customer_price_type'],
            'tx_count'      => 0,
            'total_qty'     => 0,
            'gross_total'   => 0.0,
            'refund_total'  => 0.0,
            'kasir_total'   => 0.0,
            'transactions'  => [],
            'validation'    => $valMap[$key] ?? null,
        ];
    }

    $customerGroups[$key]['tx_count']++;
    $customerGroups[$key]['total_qty']    += (int)$sale['total_qty'];
    $customerGroups[$key]['gross_total']  += (float)$sale['grand_total'];
    $customerGroups[$key]['refund_total'] += (float)$sale['refund_total'];
    $customerGroups[$key]['kasir_total']  += (float)$sale['net_total'];
    $customerGroups[$key]['transactions'][] = $sale;
}

// Sertakan juga data validasi di periode ini yang penjualannya 0 di kasir
foreach ($periodValidations as $v) {
    $key = $v['platform'] . '||' . mb_strtolower(trim($v['customer_name']));
    if (!isset($customerGroups[$key])) {
        $customerGroups[$key] = [
            'key'           => $key,
            'platform'      => $v['platform'],
            'customer_id'   => $v['customer_id'] ? (int)$v['customer_id'] : null,
            'customer_name' => $v['customer_name'],
            'price_type'    => '',
            'tx_count'      => 0,
            'total_qty'     => 0,
            'gross_total'   => 0.0,
            'refund_total'  => 0.0,
            'kasir_total'   => 0.0,
            'transactions'  => [],
            'validation'    => $v,
        ];
    }
}

// Terapkan filter platform & pencarian nama pelanggan
$filteredGroups = [];
$filteredSales  = [];

foreach ($customerGroups as $grp) {
    if ($platformFilter !== 'all' && $grp['platform'] !== $platformFilter) continue;
    if ($search !== '' && mb_stripos($grp['customer_name'], $search) === false) continue;
    $filteredGroups[] = $grp;
}

foreach ($allSales as $sale) {
    if ($platformFilter !== 'all' && $sale['mp_platform'] !== $platformFilter) continue;
    if ($search !== '' && mb_stripos($sale['resolved_customer_name'], $search) === false && mb_stripos($sale['invoice_number'], $search) === false) continue;
    $filteredSales[] = $sale;
}

// Urutkan: penjualan kasir tertinggi dulu, lalu nama pelanggan
usort($filteredGroups, function($a, $b) {
    if ($b['kasir_total'] != $a['kasir_total']) {
        return $b['kasir_total'] <=> $a['kasir_total'];
    }
    return strcasecmp($a['customer_name'], $b['customer_name']);
});

// Hitung Ringkasan KPI (berdasarkan data terfilter)
$summary = [
    'kasir_total'     => 0.0,
    'shopee_kasir'    => 0.0,
    'tiktok_kasir'    => 0.0,
    'realita_total'   => 0.0,
    'shopee_realita'  => 0.0,
    'tiktok_realita'  => 0.0,
    'kasir_validated' => 0.0,
    'shopee_kasir_val'=> 0.0,
    'tiktok_kasir_val'=> 0.0,
    'tx_count'        => 0,
    'total_qty'       => 0,
    'customer_count'  => count($filteredGroups),
    'validated_count' => 0,
];

foreach ($filteredGroups as $grp) {
    $summary['kasir_total'] += $grp['kasir_total'];
    $summary['tx_count']    += $grp['tx_count'];
    $summary['total_qty']   += $grp['total_qty'];

    if ($grp['platform'] === 'Shopee') {
        $summary['shopee_kasir'] += $grp['kasir_total'];
    } else {
        $summary['tiktok_kasir'] += $grp['kasir_total'];
    }

    if ($grp['validation']) {
        $act = (float)$grp['validation']['actual_income'];
        $summary['validated_count']++;
        $summary['realita_total']   += $act;
        $summary['kasir_validated'] += $grp['kasir_total'];
        if ($grp['platform'] === 'Shopee') {
            $summary['shopee_realita']   += $act;
            $summary['shopee_kasir_val'] += $grp['kasir_total'];
        } else {
            $summary['tiktok_realita']   += $act;
            $summary['tiktok_kasir_val'] += $grp['kasir_total'];
        }
    }
}

$totalSelisihAll = $summary['realita_total'] - $summary['kasir_total'];
$totalSelisihValidated = $summary['realita_total'] - $summary['kasir_validated'];
$shopeeSelisih = $summary['shopee_realita'] - $summary['shopee_kasir'];
$tiktokSelisih = $summary['tiktok_realita'] - $summary['tiktok_kasir'];

// Export Excel (CSV) untuk analisis per pelanggan
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=analisis_marketplace_' . $dateFrom . '_' . $dateTo . '.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Periode', 'Platform', 'Nama Pelanggan', 'Tipe Harga', 'Jumlah Transaksi', 'Total Qty', 'Penjualan Kasir', 'Realita Penghasilan', 'Selisih (Realita - Kasir)', 'Status Validasi', 'Catatan']);
    foreach ($filteredGroups as $grp) {
        $val = $grp['validation'];
        $actual = $val ? (float)$val['actual_income'] : '';
        $diff   = $val ? ((float)$val['actual_income'] - $grp['kasir_total']) : '';
        $statusTxt = !$val ? 'Belum Divalidasi' : (abs($diff) < 0.01 ? 'Sesuai' : ($diff < 0 ? 'Selisih Kurang' : 'Selisih Lebih'));
        fputcsv($out, [
            $dateFrom . ' s/d ' . $dateTo,
            $grp['platform'],
            $grp['customer_name'],
            $grp['price_type'] ?: '-',
            $grp['tx_count'],
            $grp['total_qty'],
            $grp['kasir_total'],
            $actual,
            $diff,
            $statusTxt,
            $val['notes'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// Ambil daftar pelanggan terdaftar untuk opsi Input Validasi Manual
$mpCustomers = $db->query("
    SELECT c.id, c.name, pt.name AS price_type
    FROM customers c
    LEFT JOIN price_types pt ON c.price_type_id = pt.id
    ORDER BY
        CASE
            WHEN LOWER(COALESCE(pt.name,'')) LIKE '%shopee%' OR LOWER(COALESCE(pt.name,'')) LIKE '%shoppe%' OR LOWER(COALESCE(pt.name,'')) LIKE '%tiktok%' THEN 0
            ELSE 1
        END ASC,
        c.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Riwayat validasi terbaru across semua periode
$historyRows = $db->query("
    SELECT mv.*, u.full_name AS validator_name
    FROM marketplace_validations mv
    LEFT JOIN users u ON mv.validated_by = u.id
    ORDER BY mv.validated_at DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

include INCLUDES_PATH . '/header.php';
?>

<style>
.mp-filter-card { margin-bottom: 20px; }
.mp-filter-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: flex-end;
    justify-content: space-between;
}
.mp-filter-fields {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
    flex: 1;
}
.mp-presets {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
.mp-preset-btn {
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 0.75rem;
    font-weight: 600;
    border: 1px solid var(--border-color);
    background: var(--gray-50);
    color: var(--gray-700);
    cursor: pointer;
    text-decoration: none;
    transition: all 0.15s;
}
.mp-preset-btn:hover, .mp-preset-btn.active {
    background: var(--primary-600);
    color: #fff;
    border-color: var(--primary-600);
}
.mp-kpi-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 16px;
    margin-bottom: 20px;
}
.mp-kpi-card {
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: var(--border-radius);
    padding: 16px 18px;
    box-shadow: var(--shadow-xs);
}
.mp-kpi-label {
    font-size: 0.75rem;
    font-weight: 600;
    color: var(--gray-500);
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: 6px;
}
.mp-kpi-value {
    font-size: 1.35rem;
    font-weight: 800;
    color: var(--gray-900);
    margin-bottom: 4px;
}
.mp-kpi-sub {
    font-size: 0.75rem;
    color: var(--gray-500);
}
.mp-platform-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 16px;
    margin-bottom: 20px;
}
.mp-platform-card {
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: var(--border-radius);
    padding: 16px 18px;
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.mp-platform-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.mp-platform-stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
}
.mp-platform-stat-box {
    background: var(--gray-50);
    padding: 10px 12px;
    border-radius: 8px;
}
.mp-platform-stat-box small {
    display: block;
    font-size: 0.7rem;
    color: var(--gray-500);
    margin-bottom: 2px;
}
.mp-platform-stat-box strong {
    font-size: 0.92rem;
    color: var(--gray-900);
}
.mp-tabs {
    display: flex;
    gap: 6px;
    border-bottom: 2px solid var(--border-color);
    margin-bottom: 16px;
    overflow-x: auto;
}
.mp-tab-btn {
    padding: 10px 16px;
    font-size: 0.875rem;
    font-weight: 600;
    color: var(--gray-500);
    background: none;
    border: none;
    border-bottom: 2px solid transparent;
    margin-bottom: -2px;
    cursor: pointer;
    text-decoration: none;
    white-space: nowrap;
}
.mp-tab-btn.active {
    color: var(--primary-700);
    border-bottom-color: var(--primary-600);
}
.badge-shopee { background: #ee4d2d; color: #fff; }
.badge-tiktok { background: #111827; color: #fff; }
.diff-pos { color: #15803d; font-weight: 700; }
.diff-neg { color: #dc2626; font-weight: 700; }
.diff-zero { color: #0f766e; font-weight: 700; }

@media (max-width: 1024px) {
    .mp-kpi-grid { grid-template-columns: repeat(2, 1fr); }
}
@media (max-width: 768px) {
    .mp-kpi-grid, .mp-platform-grid { grid-template-columns: 1fr; }
    .mp-platform-stats { grid-template-columns: 1fr; }
    .mp-filter-fields .form-group { flex: 1 1 140px; }
}
</style>

<!-- FILTER & ACTIONS -->
<div class="card mp-filter-card">
    <div class="card-body" style="padding: 16px;">
        <div class="mp-presets">
            <?php
            $today = date('Y-m-d');
            $thisMonthStart = date('Y-m-01');
            $thisMonthEnd   = date('Y-m-t');
            $lastMonthStart = date('Y-m-01', strtotime('first day of last month'));
            $lastMonthEnd   = date('Y-m-t', strtotime('last day of last month'));
            $last7Start     = date('Y-m-d', strtotime('-6 days'));
            $baseLink = '?platform=' . urlencode($platformFilter) . '&search=' . urlencode($search) . '&tab=' . urlencode($activeTab);
            ?>
            <a href="<?= $baseLink ?>&date_from=<?= $today ?>&date_to=<?= $today ?>" class="mp-preset-btn <?= ($dateFrom === $today && $dateTo === $today) ? 'active' : '' ?>">Hari Ini</a>
            <a href="<?= $baseLink ?>&date_from=<?= $last7Start ?>&date_to=<?= $today ?>" class="mp-preset-btn <?= ($dateFrom === $last7Start && $dateTo === $today) ? 'active' : '' ?>">7 Hari Terakhir</a>
            <a href="<?= $baseLink ?>&date_from=<?= $thisMonthStart ?>&date_to=<?= $thisMonthEnd ?>" class="mp-preset-btn <?= ($dateFrom === $thisMonthStart && $dateTo === $thisMonthEnd) ? 'active' : '' ?>">Bulan Ini</a>
            <a href="<?= $baseLink ?>&date_from=<?= $lastMonthStart ?>&date_to=<?= $lastMonthEnd ?>" class="mp-preset-btn <?= ($dateFrom === $lastMonthStart && $dateTo === $lastMonthEnd) ? 'active' : '' ?>">Bulan Lalu</a>
        </div>

        <form method="GET" class="mp-filter-grid">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
            <div class="mp-filter-fields">
                <div class="form-group" style="margin-bottom:0;">
                    <label class="form-label" style="font-size:0.75rem;">Dari Tanggal</label>
                    <input type="date" name="date_from" class="form-control" value="<?= htmlspecialchars($dateFrom) ?>">
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <label class="form-label" style="font-size:0.75rem;">Sampai Tanggal</label>
                    <input type="date" name="date_to" class="form-control" value="<?= htmlspecialchars($dateTo) ?>">
                </div>
                <div class="form-group" style="margin-bottom:0;">
                    <label class="form-label" style="font-size:0.75rem;">Platform</label>
                    <select name="platform" class="form-control">
                        <option value="all" <?= $platformFilter === 'all' ? 'selected' : '' ?>>Semua (Shopee &amp; TikTok)</option>
                        <option value="Shopee" <?= $platformFilter === 'Shopee' ? 'selected' : '' ?>>Shopee</option>
                        <option value="TikTok" <?= $platformFilter === 'TikTok' ? 'selected' : '' ?>>TikTok</option>
                    </select>
                </div>
                <div class="form-group" style="margin-bottom:0; min-width:190px; flex:1; max-width:280px;">
                    <label class="form-label" style="font-size:0.75rem;">Cari Pelanggan</label>
                    <input type="text" name="search" class="form-control" placeholder="Nama pelanggan / toko..." value="<?= htmlspecialchars($search) ?>">
                </div>
                <button type="submit" class="btn btn-primary" style="gap:6px;">
                    <i data-lucide="search" style="width:16px;height:16px;"></i> Filter
                </button>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <button type="button" class="btn btn-outline" onclick="openManualValidationModal()" style="gap:6px; border-color:var(--primary-600); color:var(--primary-700);">
                    <i data-lucide="check-circle-2" style="width:16px;height:16px;"></i> Input Realita Manual
                </button>
                <a href="?date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&platform=<?= urlencode($platformFilter) ?>&search=<?= urlencode($search) ?>&export=csv" class="btn btn-outline" style="gap:6px; color:darkred; border-color:darkred;">
                    <i data-lucide="download" style="width:16px;height:16px;"></i> Ekspor CSV
                </a>
            </div>
        </form>
    </div>
</div>

<!-- SUMMARY KPI CARDS -->
<div class="mp-kpi-grid">
    <div class="mp-kpi-card">
        <div class="mp-kpi-label">Penjualan via Kasir</div>
        <div class="mp-kpi-value"><?= formatRupiah($summary['kasir_total']) ?></div>
        <div class="mp-kpi-sub"><?= number_format($summary['tx_count']) ?> transaksi · <?= number_format($summary['total_qty']) ?> pcs</div>
    </div>
    <div class="mp-kpi-card">
        <div class="mp-kpi-label">Realita Penghasilan</div>
        <div class="mp-kpi-value" style="color:var(--primary-700);"><?= formatRupiah($summary['realita_total']) ?></div>
        <div class="mp-kpi-sub"><?= $summary['validated_count'] ?> dari <?= $summary['customer_count'] ?> pelanggan tervalidasi</div>
    </div>
    <div class="mp-kpi-card">
        <div class="mp-kpi-label">Selisih (Realita − Kasir)</div>
        <?php
        $selisihDisplay = $summary['validated_count'] > 0 ? $totalSelisihValidated : 0;
        $selisihClass = $selisihDisplay < -0.01 ? 'diff-neg' : ($selisihDisplay > 0.01 ? 'diff-pos' : 'diff-zero');
        $selisihPrefix = $selisihDisplay > 0 ? '+' : ($selisihDisplay < 0 ? '-' : '');
        ?>
        <div class="mp-kpi-value <?= $selisihClass ?>">
            <?= $summary['validated_count'] > 0 ? ($selisihPrefix . formatRupiah(abs($selisihDisplay))) : '—' ?>
        </div>
        <div class="mp-kpi-sub">
            <?php if ($summary['validated_count'] > 0): ?>
                Dihitung dari pelanggan tervalidasi (Kasir: <?= formatRupiah($summary['kasir_validated']) ?>)
            <?php else: ?>
                Belum ada pelanggan yang divalidasi
            <?php endif; ?>
        </div>
    </div>
    <div class="mp-kpi-card">
        <div class="mp-kpi-label">Selisih Total Keseluruhan</div>
        <?php
        $allDiffClass = $totalSelisihAll < -0.01 ? 'diff-neg' : ($totalSelisihAll > 0.01 ? 'diff-pos' : 'diff-zero');
        $allDiffPrefix = $totalSelisihAll > 0 ? '+' : ($totalSelisihAll < 0 ? '-' : '');
        ?>
        <div class="mp-kpi-value <?= $allDiffClass ?>"><?= $allDiffPrefix . formatRupiah(abs($totalSelisihAll)) ?></div>
        <div class="mp-kpi-sub">Total Realita − Seluruh Penjualan Kasir</div>
    </div>
</div>

<!-- SHOPEE VS TIKTOK BREAKDOWN -->
<div class="mp-platform-grid">
    <div class="mp-platform-card">
        <div class="mp-platform-header">
            <span class="badge badge-shopee" style="font-size:0.8rem; padding:4px 10px;">Shopee</span>
            <span class="text-xs text-muted">Periode <?= formatTanggal($dateFrom) ?> – <?= formatTanggal($dateTo) ?></span>
        </div>
        <div class="mp-platform-stats">
            <div class="mp-platform-stat-box">
                <small>Penjualan Kasir</small>
                <strong><?= formatRupiah($summary['shopee_kasir']) ?></strong>
            </div>
            <div class="mp-platform-stat-box">
                <small>Realita Penghasilan</small>
                <strong style="color:var(--primary-700);"><?= formatRupiah($summary['shopee_realita']) ?></strong>
            </div>
            <div class="mp-platform-stat-box">
                <small>Selisih</small>
                <strong class="<?= $shopeeSelisih < -0.01 ? 'diff-neg' : ($shopeeSelisih > 0.01 ? 'diff-pos' : 'diff-zero') ?>">
                    <?= ($shopeeSelisih > 0 ? '+' : ($shopeeSelisih < 0 ? '-' : '')) . formatRupiah(abs($shopeeSelisih)) ?>
                </strong>
            </div>
        </div>
    </div>
    <div class="mp-platform-card">
        <div class="mp-platform-header">
            <span class="badge badge-tiktok" style="font-size:0.8rem; padding:4px 10px;">TikTok</span>
            <span class="text-xs text-muted">Periode <?= formatTanggal($dateFrom) ?> – <?= formatTanggal($dateTo) ?></span>
        </div>
        <div class="mp-platform-stats">
            <div class="mp-platform-stat-box">
                <small>Penjualan Kasir</small>
                <strong><?= formatRupiah($summary['tiktok_kasir']) ?></strong>
            </div>
            <div class="mp-platform-stat-box">
                <small>Realita Penghasilan</small>
                <strong style="color:var(--primary-700);"><?= formatRupiah($summary['tiktok_realita']) ?></strong>
            </div>
            <div class="mp-platform-stat-box">
                <small>Selisih</small>
                <strong class="<?= $tiktokSelisih < -0.01 ? 'diff-neg' : ($tiktokSelisih > 0.01 ? 'diff-pos' : 'diff-zero') ?>">
                    <?= ($tiktokSelisih > 0 ? '+' : ($tiktokSelisih < 0 ? '-' : '')) . formatRupiah(abs($tiktokSelisih)) ?>
                </strong>
            </div>
        </div>
    </div>
</div>

<!-- TABS -->
<?php $tabBase = '?date_from=' . urlencode($dateFrom) . '&date_to=' . urlencode($dateTo) . '&platform=' . urlencode($platformFilter) . '&search=' . urlencode($search); ?>
<div class="mp-tabs">
    <a href="<?= $tabBase ?>&tab=analysis" class="mp-tab-btn <?= $activeTab === 'analysis' ? 'active' : '' ?>">
        Analisis Per Pelanggan (<?= count($filteredGroups) ?>)
    </a>
    <a href="<?= $tabBase ?>&tab=transactions" class="mp-tab-btn <?= $activeTab === 'transactions' ? 'active' : '' ?>">
        Detail Transaksi Kasir (<?= count($filteredSales) ?>)
    </a>
    <a href="<?= $tabBase ?>&tab=history" class="mp-tab-btn <?= $activeTab === 'history' ? 'active' : '' ?>">
        Riwayat Validasi (<?= count($historyRows) ?>)
    </a>
</div>

<?php if ($activeTab === 'analysis'): ?>
<!-- TAB 1: ANALISIS PER PELANGGAN -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Pelanggan</th>
                        <th>Platform</th>
                        <th style="text-align:center;">Transaksi</th>
                        <th style="text-align:right;">Penjualan Kasir</th>
                        <th style="text-align:right;">Realita Penghasilan</th>
                        <th style="text-align:right;">Selisih (Realita − Kasir)</th>
                        <th style="text-align:center;">Status</th>
                        <th style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredGroups)): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted" style="padding:40px;">
                                Belum ada transaksi pelanggan Shopee / TikTok pada periode ini.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filteredGroups as $idx => $grp):
                            $val = $grp['validation'];
                            $kasirAmt = (float)$grp['kasir_total'];
                            $actualAmt = $val ? (float)$val['actual_income'] : null;
                            $diffAmt = $val ? ($actualAmt - $kasirAmt) : null;
                            $diffPct = ($val && $kasirAmt > 0) ? round(($diffAmt / $kasirAmt) * 100, 1) : null;
                        ?>
                            <tr>
                                <td>
                                    <div class="text-bold"><?= htmlspecialchars($grp['customer_name']) ?></div>
                                    <?php if ($grp['price_type']): ?>
                                        <span class="badge badge-info" style="font-size:0.68rem; margin-top:2px;">Tipe: <?= htmlspecialchars($grp['price_type']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($val && !empty($val['notes'])): ?>
                                        <div class="text-xs text-muted" style="margin-top:3px;">Catatan: <?= htmlspecialchars($val['notes']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $grp['platform'] === 'Shopee' ? 'badge-shopee' : 'badge-tiktok' ?>">
                                        <?= htmlspecialchars($grp['platform']) ?>
                                    </span>
                                </td>
                                <td style="text-align:center;">
                                    <strong><?= number_format($grp['tx_count']) ?></strong> trx
                                    <div class="text-xs text-muted"><?= number_format($grp['total_qty']) ?> pcs</div>
                                </td>
                                <td style="text-align:right;">
                                    <div class="text-bold"><?= formatRupiah($kasirAmt) ?></div>
                                    <?php if ($grp['refund_total'] > 0): ?>
                                        <div class="text-xs text-danger">Retur: -<?= formatRupiah($grp['refund_total']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right;">
                                    <?php if ($val): ?>
                                        <div class="text-bold" style="color:var(--primary-700);"><?= formatRupiah($actualAmt) ?></div>
                                        <div class="text-xs text-muted"><?= formatTanggal($val['validated_at'], true) ?></div>
                                    <?php else: ?>
                                        <span class="text-muted text-sm">Belum diinput</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right;">
                                    <?php if ($val): ?>
                                        <?php
                                        $dClass = $diffAmt < -0.01 ? 'diff-neg' : ($diffAmt > 0.01 ? 'diff-pos' : 'diff-zero');
                                        $dSign  = $diffAmt > 0 ? '+' : ($diffAmt < 0 ? '-' : '');
                                        ?>
                                        <div class="<?= $dClass ?>"><?= $dSign . formatRupiah(abs($diffAmt)) ?></div>
                                        <?php if ($diffPct !== null): ?>
                                            <div class="text-xs <?= $dClass ?>">(<?= $diffPct > 0 ? '+' : '' ?><?= $diffPct ?>%)</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php if (!$val): ?>
                                        <span class="badge" style="background:var(--gray-100); color:var(--gray-600);">Belum Validasi</span>
                                    <?php elseif (abs($diffAmt) < 0.01): ?>
                                        <span class="badge badge-success">Sesuai</span>
                                    <?php elseif ($diffAmt < 0): ?>
                                        <span class="badge badge-danger">Kurang</span>
                                    <?php else: ?>
                                        <span class="badge" style="background:#dbeafe; color:#1d4ed8;">Lebih</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center; white-space:nowrap;">
                                    <button type="button" class="btn btn-sm btn-primary"
                                        onclick='openValidationModal(<?= htmlspecialchars(json_encode([
                                            "platform"      => $grp["platform"],
                                            "customer_id"   => $grp["customer_id"],
                                            "customer_name" => $grp["customer_name"],
                                            "kasir_total"   => $kasirAmt,
                                            "actual_income" => $val ? (float)$val["actual_income"] : $kasirAmt,
                                            "notes"         => $val ? ($val["notes"] ?? "") : "",
                                        ]), ENT_QUOTES) ?>)'>
                                        <?= $val ? 'Edit Realita' : 'Validasi' ?>
                                    </button>
                                    <?php if (!empty($grp['transactions'])): ?>
                                    <button type="button" class="btn btn-sm btn-outline"
                                        onclick='openDetailModal(<?= htmlspecialchars(json_encode([
                                            "platform"      => $grp["platform"],
                                            "customer_name" => $grp["customer_name"],
                                            "transactions"  => array_map(fn($t) => [
                                                "id"             => $t["id"],
                                                "invoice_number" => $t["invoice_number"],
                                                "created_at"     => formatTanggal($t["created_at"], true),
                                                "payment_method" => $t["resolved_payment_method"],
                                                "qty"            => (int)$t["total_qty"],
                                                "net_total"      => (float)$t["net_total"],
                                                "status"         => $t["status"],
                                                "cashier_name"   => $t["cashier_name"] ?? "-",
                                            ], $grp["transactions"]),
                                        ]), ENT_QUOTES) ?>)'>
                                        Detail
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($val): ?>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus data validasi ini?')">
                                        <input type="hidden" name="action" value="delete_validation">
                                        <input type="hidden" name="validation_id" value="<?= (int)$val['id'] ?>">
                                        <input type="hidden" name="return_date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                                        <input type="hidden" name="return_date_to" value="<?= htmlspecialchars($dateTo) ?>">
                                        <input type="hidden" name="return_platform" value="<?= htmlspecialchars($platformFilter) ?>">
                                        <input type="hidden" name="return_search" value="<?= htmlspecialchars($search) ?>">
                                        <input type="hidden" name="return_tab" value="analysis">
                                        <button type="submit" class="btn btn-sm btn-outline" style="color:var(--danger); border-color:var(--danger);" title="Hapus Validasi">✕</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php elseif ($activeTab === 'transactions'): ?>
<!-- TAB 2: DETAIL TRANSAKSI KASIR -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>No Invoice</th>
                        <th>Pelanggan</th>
                        <th>Platform</th>
                        <th>Metode Bayar</th>
                        <th style="text-align:center;">Qty</th>
                        <th style="text-align:right;">Total Kasir</th>
                        <th>Kasir</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredSales)): ?>
                        <tr><td colspan="8" class="text-center text-muted" style="padding:40px;">Belum ada transaksi Shopee / TikTok pada periode ini.</td></tr>
                    <?php else: ?>
                        <?php foreach ($filteredSales as $t): ?>
                            <tr>
                                <td><?= formatTanggal($t['created_at'], true) ?></td>
                                <td>
                                    <a href="print_invoice.php?id=<?= (int)$t['id'] ?>" target="_blank" class="text-bold">
                                        <?= htmlspecialchars($t['invoice_number']) ?>
                                    </a>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($t['resolved_customer_name']) ?></strong>
                                    <?php if ($t['customer_price_type']): ?>
                                        <span class="badge badge-info" style="font-size:0.68rem;"><?= htmlspecialchars($t['customer_price_type']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $t['mp_platform'] === 'Shopee' ? 'badge-shopee' : 'badge-tiktok' ?>">
                                        <?= htmlspecialchars($t['mp_platform']) ?>
                                    </span>
                                </td>
                                <td><?= htmlspecialchars($t['resolved_payment_method']) ?></td>
                                <td style="text-align:center;"><?= number_format((int)$t['total_qty']) ?></td>
                                <td style="text-align:right;" class="text-bold"><?= formatRupiah($t['net_total']) ?></td>
                                <td><?= htmlspecialchars($t['cashier_name'] ?? '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php else: ?>
<!-- TAB 3: RIWAYAT VALIDASI -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Periode</th>
                        <th>Pelanggan</th>
                        <th>Platform</th>
                        <th style="text-align:right;">Kasir (Snapshot)</th>
                        <th style="text-align:right;">Realita Penghasilan</th>
                        <th style="text-align:right;">Selisih</th>
                        <th>Catatan</th>
                        <th>Divalidasi</th>
                        <th style="text-align:center;">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($historyRows)): ?>
                        <tr><td colspan="9" class="text-center text-muted" style="padding:40px;">Belum ada riwayat validasi marketplace.</td></tr>
                    <?php else: ?>
                        <?php foreach ($historyRows as $hr):
                            $d = (float)$hr['difference_amount'];
                            $dClass = $d < -0.01 ? 'diff-neg' : ($d > 0.01 ? 'diff-pos' : 'diff-zero');
                            $dSign  = $d > 0 ? '+' : ($d < 0 ? '-' : '');
                        ?>
                            <tr>
                                <td style="white-space:nowrap;"><?= formatTanggal($hr['period_start']) ?> – <?= formatTanggal($hr['period_end']) ?></td>
                                <td class="text-bold"><?= htmlspecialchars($hr['customer_name']) ?></td>
                                <td>
                                    <span class="badge <?= $hr['platform'] === 'Shopee' ? 'badge-shopee' : 'badge-tiktok' ?>">
                                        <?= htmlspecialchars($hr['platform']) ?>
                                    </span>
                                </td>
                                <td style="text-align:right;"><?= formatRupiah($hr['kasir_total']) ?></td>
                                <td style="text-align:right;" class="text-bold"><?= formatRupiah($hr['actual_income']) ?></td>
                                <td style="text-align:right;" class="<?= $dClass ?>"><?= $dSign . formatRupiah(abs($d)) ?></td>
                                <td><?= htmlspecialchars($hr['notes'] ?: '-') ?></td>
                                <td>
                                    <div class="text-sm"><?= htmlspecialchars($hr['validator_name'] ?: '-') ?></div>
                                    <div class="text-xs text-muted"><?= formatTanggal($hr['validated_at'], true) ?></div>
                                </td>
                                <td style="text-align:center; white-space:nowrap;">
                                    <a href="?date_from=<?= urlencode($hr['period_start']) ?>&date_to=<?= urlencode($hr['period_end']) ?>&platform=<?= urlencode($hr['platform']) ?>&search=<?= urlencode($hr['customer_name']) ?>&tab=analysis" class="btn btn-sm btn-outline">Lihat</a>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus riwayat validasi ini?')">
                                        <input type="hidden" name="action" value="delete_validation">
                                        <input type="hidden" name="validation_id" value="<?= (int)$hr['id'] ?>">
                                        <input type="hidden" name="return_date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                                        <input type="hidden" name="return_date_to" value="<?= htmlspecialchars($dateTo) ?>">
                                        <input type="hidden" name="return_platform" value="<?= htmlspecialchars($platformFilter) ?>">
                                        <input type="hidden" name="return_search" value="<?= htmlspecialchars($search) ?>">
                                        <input type="hidden" name="return_tab" value="history">
                                        <button type="submit" class="btn btn-sm btn-outline" style="color:var(--danger); border-color:var(--danger);">Hapus</button>
                                    </form>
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

<!-- MODAL INPUT / EDIT VALIDASI REALITA -->
<div class="modal-overlay" id="modalValidation">
    <div class="modal">
        <div class="modal-header">
            <h3 class="modal-title" id="valModalTitle">Validasi Realita Penghasilan</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalValidation')">&times;</button>
        </div>
        <form method="POST" id="formValidation">
            <input type="hidden" name="action" value="save_validation">
            <input type="hidden" name="period_start" value="<?= htmlspecialchars($dateFrom) ?>">
            <input type="hidden" name="period_end" value="<?= htmlspecialchars($dateTo) ?>">
            <input type="hidden" name="return_date_from" value="<?= htmlspecialchars($dateFrom) ?>">
            <input type="hidden" name="return_date_to" value="<?= htmlspecialchars($dateTo) ?>">
            <input type="hidden" name="return_platform" value="<?= htmlspecialchars($platformFilter) ?>">
            <input type="hidden" name="return_search" value="<?= htmlspecialchars($search) ?>">
            <input type="hidden" name="return_tab" value="analysis">
            <input type="hidden" name="customer_id" id="valCustomerId">

            <div class="modal-body">
                <div style="background:var(--gray-50); border:1px solid var(--border-color); border-radius:8px; padding:12px; margin-bottom:14px;">
                    <div class="text-xs text-muted">Periode Validasi</div>
                    <div class="text-bold"><?= formatTanggal($dateFrom) ?> s/d <?= formatTanggal($dateTo) ?></div>
                </div>

                <div class="form-group" id="valPlatformRow">
                    <label class="form-label">Platform Marketplace</label>
                    <select name="platform" id="valPlatform" class="form-control">
                        <option value="Shopee">Shopee</option>
                        <option value="TikTok">TikTok</option>
                    </select>
                </div>

                <div class="form-group">
                    <label class="form-label">Nama Pelanggan / Akun Toko <span class="required">*</span></label>
                    <input type="text" name="customer_name" id="valCustomerName" class="form-control" list="mpCustomerList" required placeholder="Contoh: Shopee Toko Utama">
                    <datalist id="mpCustomerList">
                        <?php foreach ($mpCustomers as $mc): ?>
                            <option value="<?= htmlspecialchars($mc['name']) ?>"><?= htmlspecialchars($mc['price_type'] ?: 'Umum') ?></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:14px;">
                    <div style="background:#f8fafc; border:1px solid var(--border-color); border-radius:8px; padding:12px;">
                        <div class="text-xs text-muted">Penjualan via Kasir</div>
                        <div id="valKasirDisplay" style="font-size:1.1rem; font-weight:800; color:var(--gray-900); margin-top:2px;">Rp 0</div>
                    </div>
                    <div style="background:#f8fafc; border:1px solid var(--border-color); border-radius:8px; padding:12px;">
                        <div class="text-xs text-muted">Preview Selisih</div>
                        <div id="valDiffPreview" style="font-size:1.1rem; font-weight:800; margin-top:2px;">Rp 0</div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label">Realita Penghasilan (Rp) <span class="required">*</span></label>
                    <input type="text" name="actual_income" id="valActualIncome" class="form-control" required placeholder="0" style="font-size:1.1rem; font-weight:700;" oninput="onActualIncomeInput(this)">
                    <span class="form-hint">Masukkan total penghasilan bersih / dana cair aktual dari Shopee atau TikTok.</span>
                </div>

                <div class="form-group" style="margin-bottom:0;">
                    <label class="form-label">Catatan / Keterangan Selisih</label>
                    <textarea name="notes" id="valNotes" class="form-control" rows="2" placeholder="Contoh: Potongan admin marketplace, biaya layanan, atau retur"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('modalValidation')">Batal</button>
                <button type="submit" class="btn btn-primary">Simpan Validasi</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL DETAIL TRANSAKSI PELANGGAN -->
<div class="modal-overlay" id="modalMpDetail">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h3 class="modal-title" id="mpDetailTitle">Detail Transaksi</h3>
            <button type="button" class="modal-close" onclick="closeModal('modalMpDetail')">&times;</button>
        </div>
        <div class="modal-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table" style="margin:0;">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Invoice</th>
                            <th>Metode</th>
                            <th style="text-align:center;">Qty</th>
                            <th style="text-align:right;">Nominal</th>
                            <th>Kasir</th>
                        </tr>
                    </thead>
                    <tbody id="mpDetailBody"></tbody>
                </table>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('modalMpDetail')">Tutup</button>
        </div>
    </div>
</div>

<script>
const mpCustomersList = <?= json_encode($mpCustomers) ?>;
const customerKasirMap = <?= json_encode(array_reduce($customerGroups, function($carry, $g) {
    $carry[$g['key']] = (float)$g['kasir_total'];
    return $carry;
}, [])) ?>;
let currentModalKasirTotal = 0;

function formatRp(n) {
    return 'Rp ' + Math.round(n || 0).toLocaleString('id-ID');
}

function parseRpInput(str) {
    const clean = String(str || '').replace(/\./g, '').replace(/[^0-9]/g, '');
    return parseFloat(clean || '0') || 0;
}

function updateDiffPreview() {
    const actual = parseRpInput(document.getElementById('valActualIncome').value);
    const diff = actual - currentModalKasirTotal;
    const el = document.getElementById('valDiffPreview');
    if (!el) return;

    if (Math.abs(diff) < 0.01) {
        el.textContent = 'Sesuai (Rp 0)';
        el.className = 'diff-zero';
    } else if (diff < 0) {
        const pct = currentModalKasirTotal > 0 ? ' (' + ((diff / currentModalKasirTotal) * 100).toFixed(1) + '%)' : '';
        el.textContent = '-' + formatRp(Math.abs(diff)) + pct;
        el.className = 'diff-neg';
    } else {
        const pct = currentModalKasirTotal > 0 ? ' (+' + ((diff / currentModalKasirTotal) * 100).toFixed(1) + '%)' : '';
        el.textContent = '+' + formatRp(diff) + pct;
        el.className = 'diff-pos';
    }
}

function onActualIncomeInput(inp) {
    const raw = inp.value.replace(/\./g, '').replace(/\D/g, '');
    inp.value = raw ? parseInt(raw, 10).toLocaleString('id-ID') : '';
    updateDiffPreview();
}

function openValidationModal(data) {
    document.getElementById('valModalTitle').textContent = 'Validasi ' + data.platform + ' — ' + data.customer_name;
    document.getElementById('valPlatform').value = data.platform;
    document.getElementById('valCustomerId').value = data.customer_id || '';
    document.getElementById('valCustomerName').value = data.customer_name || '';
    document.getElementById('valCustomerName').readOnly = true;
    document.getElementById('valPlatform').style.pointerEvents = 'none';
    document.getElementById('valPlatform').style.background = 'var(--gray-100)';

    currentModalKasirTotal = parseFloat(data.kasir_total || 0);
    document.getElementById('valKasirDisplay').textContent = formatRp(currentModalKasirTotal);

    const actual = Math.round(parseFloat(data.actual_income || 0));
    document.getElementById('valActualIncome').value = actual > 0 ? actual.toLocaleString('id-ID') : '0';
    document.getElementById('valNotes').value = data.notes || '';

    updateDiffPreview();
    openModal('modalValidation');
    setTimeout(() => {
        const inp = document.getElementById('valActualIncome');
        inp.focus();
        inp.select();
    }, 150);
}

function openManualValidationModal() {
    document.getElementById('valModalTitle').textContent = 'Input Realita Penghasilan Manual';
    document.getElementById('valPlatform').value = '<?= $platformFilter !== "all" ? $platformFilter : "Shopee" ?>';
    document.getElementById('valPlatform').style.pointerEvents = '';
    document.getElementById('valPlatform').style.background = '';
    document.getElementById('valCustomerId').value = '';
    document.getElementById('valCustomerName').value = '';
    document.getElementById('valCustomerName').readOnly = false;
    currentModalKasirTotal = 0;
    document.getElementById('valKasirDisplay').textContent = 'Rp 0';
    document.getElementById('valActualIncome').value = '';
    document.getElementById('valNotes').value = '';
    updateDiffPreview();
    openModal('modalValidation');
}

function syncManualCustomerLookup() {
    const plat = document.getElementById('valPlatform').value;
    const val = document.getElementById('valCustomerName').value.trim().toLowerCase();
    const match = mpCustomersList.find(c => String(c.name || '').trim().toLowerCase() === val);
    document.getElementById('valCustomerId').value = match ? match.id : '';

    if (!document.getElementById('valCustomerName').readOnly) {
        const key = plat + '||' + val;
        currentModalKasirTotal = parseFloat(customerKasirMap[key] || 0);
        document.getElementById('valKasirDisplay').textContent = formatRp(currentModalKasirTotal);
        updateDiffPreview();
    }
}

document.getElementById('valCustomerName').addEventListener('input', syncManualCustomerLookup);
document.getElementById('valCustomerName').addEventListener('change', syncManualCustomerLookup);
document.getElementById('valPlatform').addEventListener('change', syncManualCustomerLookup);

function escHtml(str) {
    return String(str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function openDetailModal(data) {
    document.getElementById('mpDetailTitle').textContent = 'Detail Transaksi ' + data.platform + ' — ' + data.customer_name;
    const tbody = document.getElementById('mpDetailBody');
    tbody.innerHTML = (data.transactions || []).map(t => `
        <tr>
            <td>${escHtml(t.created_at)}</td>
            <td><a href="print_invoice.php?id=${t.id}" target="_blank" class="text-bold">${escHtml(t.invoice_number)}</a></td>
            <td>${escHtml(t.payment_method)}</td>
            <td style="text-align:center;">${t.qty}</td>
            <td style="text-align:right;" class="text-bold">${formatRp(t.net_total)}</td>
            <td>${escHtml(t.cashier_name)}</td>
        </tr>
    `).join('');
    openModal('modalMpDetail');
}
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
