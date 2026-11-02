<?php
/**
 * Kasir Ibtidaiyah - Setoran Penjualan (Cash Settlement)
 * Rekap shift / tutup toko dengan blind close
 */
require_once __DIR__ . '/../config/app.php';
requireRole(['Pemilik', 'Admin', 'Kasir']);

$db = Database::conn();
$pageTitle = 'Setoran Penjualan';
$breadcrumbs = [['label' => 'Setoran Penjualan']];

$userId = $_SESSION['user_id'];

// =============================================
// HANDLE POST ACTIONS
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Open new shift
    if ($action === 'open_shift') {
        // Check if there's already an open shift
        $stmt = $db->prepare("SELECT id FROM cash_settlements WHERE cashier_id = ? AND status = 'Open'");
        $stmt->execute([$userId]);
        if ($stmt->fetch()) {
            flashMessage('warning', 'Anda masih memiliki shift yang belum ditutup.');
        } else {
            $stmt = $db->prepare("INSERT INTO cash_settlements (cashier_id, shift_start, status) VALUES (?, NOW(), 'Open')");
            $stmt->execute([$userId]);
            flashMessage('success', 'Shift berhasil dibuka.');
            logActivity('Buka Shift', 'Settlement', 'Shift dibuka');
        }
        redirect(BASE_URL . '/admin/cash_settlement.php');
    }
    
    // Close shift (blind close)
    if ($action === 'close_shift') {
        $settlementId = (int)$_POST['settlement_id'];
        $actualCash = (float)str_replace(['.', ','], '', $_POST['actual_cash']);
        $notes = sanitize($_POST['notes'] ?? '');
        
        $actualTransfer = 0;
        $actualEmaal = 0;
        $actualBmt = 0;
        
        if (isset($_POST['actual_noncash']) && is_array($_POST['actual_noncash'])) {
            $nonCashNotes = [];
            foreach ($_POST['actual_noncash'] as $method => $amountStr) {
                $amount = (float)str_replace(['.', ','], '', $amountStr);
                $nonCashNotes[] = "- $method: Rp " . number_format($amount, 0, ',', '.');
                
                if (strpos($method, 'E-Wallet') === 0 || in_array($method, ['Emaal', 'Bank Emaal'])) {
                    $actualEmaal += $amount;
                } elseif ($method === 'QRIS' || in_array($method, ['BSI', 'Bank BSI'])) {
                    $actualBmt += $amount;
                } else {
                    $actualTransfer += $amount;
                }
            }
            if (!empty($nonCashNotes)) {
                $notes .= "\n\nRincian Aktual Non-Tunai:\n" . implode("\n", $nonCashNotes);
            }
        }

        
        try {
            $db->beginTransaction();
            
            // Get settlement
            $stmt = $db->prepare("SELECT * FROM cash_settlements WHERE id = ? AND cashier_id = ? AND status = 'Open'");
            $stmt->execute([$settlementId, $userId]);
            $settlement = $stmt->fetch();
            
            if (!$settlement) {
                throw new Exception('Shift tidak ditemukan atau sudah ditutup.');
            }
            
            $shiftStart = $settlement['shift_start'];
            
            // Calculate expected amounts from transactions during this shift
            $stmt = $db->prepare("
                SELECT 
                    COALESCE(SUM(CASE WHEN p.payment_method = 'Tunai' THEN p.amount ELSE 0 END), 0) as cash_total,
                    COALESCE(SUM(CASE WHEN p.payment_method NOT IN ('Tunai', 'Emaal', 'Bank Emaal', 'BSI', 'Bank BSI') THEN p.amount ELSE 0 END), 0) as transfer_total,
                    COALESCE(SUM(CASE WHEN p.payment_method IN ('Emaal', 'Bank Emaal') THEN p.amount ELSE 0 END), 0) as emaal_total,
                    COALESCE(SUM(CASE WHEN p.payment_method IN ('BSI', 'Bank BSI') THEN p.amount ELSE 0 END), 0) as bsi_total,
                    COUNT(DISTINCT p.sale_id) as tx_count
                FROM payments p
                WHERE p.payment_type = 'Incoming' 
                  AND p.payment_date >= ?
                  AND p.created_by = ?
                  AND LOWER(p.payment_method) NOT IN ('shopee', 'tiktok')
            ");
            $stmt->execute([$shiftStart, $userId]);
            $totals = $stmt->fetch();
            
            // Calculate total refunds during shift
            $stmt = $db->prepare("
                SELECT COALESCE(SUM(p.amount), 0) as refund_total
                FROM payments p
                WHERE p.payment_type = 'Outgoing'
                  AND p.payment_date >= ?
                  AND p.created_by = ?
                  AND LOWER(p.payment_method) NOT IN ('shopee', 'tiktok')
            ");
            $stmt->execute([$shiftStart, $userId]);
            $refundTotal = (float)$stmt->fetchColumn();
            
            $expectedCash = (float)$totals['cash_total'];
            

            $stmt = $db->prepare("
                UPDATE cash_settlements SET 
                    shift_end = NOW(),
                    expected_cash = ?,
                    actual_cash = ?,
                    total_refund = ?,
                    total_transfer = ?,
                    actual_transfer = ?,
                    total_emaal = ?,
                    actual_emaal = ?,
                    total_bsi = ?,
                    actual_bsi = ?,
                    total_transactions = ?,
                    status = 'Closed',
                    notes = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $expectedCash,
                $actualCash,
                $refundTotal,
                (float)$totals['transfer_total'],
                $actualTransfer,
                (float)$totals['emaal_total'],
                $actualEmaal,
                (float)$totals['bsi_total'],
                $actualBmt,
                (int)$totals['tx_count'],
                $notes,
                $settlementId
            ]);
            
            $db->commit();
            
            $diff = $actualCash - ($expectedCash - $refundTotal);
            $diffLabel = $diff >= 0 ? "lebih Rp " . number_format(abs($diff), 0, ',', '.') : "kurang Rp " . number_format(abs($diff), 0, ',', '.');
            flashMessage('success', "Shift ditutup. Selisih kas: $diffLabel");
            logActivity('Tutup Shift', 'Settlement', "Settlement #$settlementId, Selisih: $diff");
            
        } catch (Exception $e) {
            $db->rollBack();
            flashMessage('error', $e->getMessage());
        }
        
        redirect(BASE_URL . '/admin/cash_settlement.php');
    }
}

// =============================================
// GET CURRENT OPEN SHIFT
// =============================================
$stmt = $db->prepare("SELECT * FROM cash_settlements WHERE cashier_id = ? AND status = 'Open' LIMIT 1");
$stmt->execute([$userId]);
$openShift = $stmt->fetch();

// Live summary for open shift
$liveData = null;
if ($openShift) {
    $stmt = $db->prepare("
        SELECT 
            COALESCE(SUM(CASE WHEN p.payment_method = 'Tunai' AND p.payment_type = 'Incoming' THEN p.amount ELSE 0 END), 0) as cash_in,
            COALESCE(SUM(CASE WHEN p.payment_method NOT IN ('Tunai', 'QRIS', 'BSI', 'Bank BSI', 'Emaal', 'Bank Emaal') AND p.payment_method NOT LIKE 'E-Wallet%' AND p.payment_type = 'Incoming' THEN p.amount ELSE 0 END), 0) as transfer_in,
            COALESCE(SUM(CASE WHEN (p.payment_method LIKE 'E-Wallet%' OR p.payment_method IN ('Emaal', 'Bank Emaal')) AND p.payment_type = 'Incoming' THEN p.amount ELSE 0 END), 0) as emaal_in,
            COALESCE(SUM(CASE WHEN (p.payment_method = 'QRIS' OR p.payment_method IN ('BSI', 'Bank BSI')) AND p.payment_type = 'Incoming' THEN p.amount ELSE 0 END), 0) as bsi_in,
            COALESCE(SUM(CASE WHEN p.payment_type = 'Outgoing' THEN p.amount ELSE 0 END), 0) as refund_out,
            COUNT(DISTINCT CASE WHEN p.payment_type = 'Incoming' THEN p.sale_id END) as tx_count
        FROM payments p
        WHERE p.payment_date >= ?
          AND p.created_by = ?
          AND LOWER(p.payment_method) NOT IN ('shopee', 'tiktok')
    ");
    $stmt->execute([$openShift['shift_start'], $userId]);
    $liveData = $stmt->fetch();
    
    // Get breakdown by specific payment method
    $stmt = $db->prepare("
        SELECT payment_method, SUM(amount) as method_total
        FROM payments 
        WHERE payment_type = 'Incoming' 
          AND payment_date >= ?
          AND created_by = ?
          AND LOWER(payment_method) NOT IN ('shopee', 'tiktok')
        GROUP BY payment_method
    ");
    $stmt->execute([$openShift['shift_start'], $userId]);
    $methodTotals = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// History
$stmt = $db->prepare("
    SELECT cs.*, u.full_name as cashier_name
    FROM cash_settlements cs
    JOIN users u ON cs.cashier_id = u.id
    WHERE cs.status = 'Closed'
    ORDER BY cs.shift_end DESC
    LIMIT 30
");
$stmt->execute();
$history = $stmt->fetchAll();

include INCLUDES_PATH . '/header.php';
?>

<style>
/* Tab styles - serasi dengan tema admin */
.settlement-tabs {
    display: inline-flex;
    gap: 8px;
    background: #fff;
    padding: 6px;
    border-radius: 12px;
    border: 1px solid var(--border-color);
    margin-bottom: 24px;
    box-shadow: var(--shadow-sm);
}
.settlement-tab {
    padding: 10px 22px;
    cursor: pointer;
    font-weight: 700;
    font-size: 0.875rem;
    color: var(--gray-600);
    border-radius: 8px;
    border: 1px solid transparent;
    transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    display: flex;
    align-items: center;
    gap: 8px;
}
.settlement-tab:hover {
    color: var(--primary-800);
    background: var(--primary-50);
}
.settlement-tab.active {
    color: #ffffff;
    background: linear-gradient(135deg, var(--primary-600), var(--primary-700));
    box-shadow: 0 4px 14px rgba(144, 61, 18, 0.25);
    border-color: transparent;
}
.tab-content {
    display: none;
}
.tab-content.active {
    display: block;
}

/* =============================================
   PREMIUM SETTLEMENT INPUT STYLING (EARTH WARM)
   ============================================= */
.settle-close-shift-card {
    border-top: 2px solid var(--primary-100);
    padding-top: 24px;
    margin-top: 10px;
}
.settle-section-header {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 22px;
}
.settle-section-icon {
    width: 44px;
    height: 44px;
    border-radius: 12px;
    background: linear-gradient(135deg, var(--primary-100), var(--primary-50));
    color: var(--primary-800);
    border: 1px solid var(--primary-200);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    box-shadow: 0 2px 8px rgba(75, 36, 24, 0.05);
}
.settle-section-title {
    font-size: 1.15rem;
    font-weight: 800;
    color: var(--primary-900);
    margin: 0 0 3px 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.settle-section-desc {
    font-size: 0.85rem;
    color: var(--gray-600);
    margin: 0;
    line-height: 1.4;
}

/* Settle Hero Cards */
.settle-hero-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 22px;
    margin-bottom: 22px;
}
.settle-hero-card {
    background: #ffffff;
    border: 1.5px solid var(--primary-200);
    border-radius: 16px;
    padding: 20px 22px;
    box-shadow: 0 4px 18px rgba(75, 36, 24, 0.04);
    transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
    position: relative;
    display: flex;
    flex-direction: column;
}
.settle-hero-card:hover {
    border-color: var(--primary-400);
    box-shadow: 0 6px 20px rgba(75, 36, 24, 0.07);
}
.settle-hero-card:focus-within {
    border-color: var(--primary-500);
    box-shadow: 0 8px 24px rgba(231, 122, 29, 0.12), 0 0 0 3.5px rgba(231, 122, 29, 0.14);
    transform: translateY(-2px);
}
.settle-hero-card.readonly {
    background: linear-gradient(135deg, #fdfbf7 0%, #f6f0e6 100%);
    border-color: var(--primary-200);
}
.settle-hero-card.readonly:hover,
.settle-hero-card.readonly:focus-within {
    transform: none;
    box-shadow: 0 4px 18px rgba(75, 36, 24, 0.04);
    border-color: var(--primary-200);
}

.settle-hero-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 14px;
}
.settle-hero-title {
    display: flex;
    align-items: center;
    gap: 10px;
    font-size: 1rem;
    font-weight: 700;
    color: var(--primary-900);
}
.settle-hero-icon-badge {
    width: 32px;
    height: 32px;
    border-radius: 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.settle-hero-icon-badge.cash {
    background: var(--primary-100);
    color: var(--primary-800);
}
.settle-hero-icon-badge.noncash {
    background: var(--gold-100);
    color: var(--primary-800);
}
.settle-hero-pill {
    font-size: 0.72rem;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 20px;
    letter-spacing: 0.02em;
    text-transform: uppercase;
}
.settle-hero-pill.required {
    background: #fef2f2;
    color: #dc2626;
    border: 1px solid #fecaca;
}
.settle-hero-pill.auto {
    background: var(--primary-50);
    color: var(--primary-700);
    border: 1px solid var(--primary-200);
}

/* Settle Input Box */
.settle-hero-input-wrap {
    display: flex;
    align-items: stretch;
    border: 1.5px solid var(--primary-200);
    border-radius: 12px;
    overflow: hidden;
    background: #ffffff;
    transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
}
.settle-hero-card:focus-within .settle-hero-input-wrap:not(.readonly) {
    border-color: var(--primary-500);
    box-shadow: 0 0 0 2px rgba(231, 122, 29, 0.15);
}
.settle-hero-input-wrap.readonly {
    background: #faf5ee;
    border-color: var(--primary-200);
}
.settle-hero-addon {
    background: linear-gradient(135deg, var(--primary-100), var(--primary-50));
    color: var(--primary-900);
    font-size: 1.25rem;
    font-weight: 800;
    padding: 0 16px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-right: 1.5px solid var(--primary-200);
    user-select: none;
}
.settle-hero-input {
    border: none !important;
    outline: none !important;
    box-shadow: none !important;
    width: 100%;
    height: 52px;
    padding: 0 16px;
    font-size: 1.65rem;
    font-weight: 800;
    text-align: right;
    color: var(--primary-950);
    background: transparent;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    letter-spacing: -0.01em;
}
.settle-hero-input::placeholder {
    color: var(--gray-300);
}

.settle-hero-footer {
    margin-top: 12px;
    padding-top: 10px;
    border-top: 1px dashed var(--primary-100);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    font-size: 0.825rem;
}
.settle-hero-exp-wrap {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--gray-600);
}
.settle-hero-exp-badge {
    font-weight: 800;
    color: var(--primary-900);
    background: var(--primary-50);
    border: 1px solid var(--primary-200);
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 0.85rem;
}
.settle-hero-subhint {
    font-size: 0.775rem;
    color: var(--gray-500);
}

/* Verifikasi Mutasi Non-Tunai Panel */
.settle-noncash-panel {
    background: linear-gradient(180deg, #fdfbf7 0%, #f6f0e6 100%);
    border: 1.5px solid var(--primary-200);
    border-radius: 16px;
    padding: 22px;
    margin-bottom: 22px;
    box-shadow: 0 4px 16px rgba(75, 36, 24, 0.03);
}
.settle-noncash-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
    flex-wrap: wrap;
    gap: 10px;
}
.settle-noncash-title-box {
    display: flex;
    align-items: center;
    gap: 12px;
}
.settle-noncash-icon {
    width: 38px;
    height: 38px;
    border-radius: 10px;
    background: var(--primary-100);
    color: var(--primary-800);
    border: 1px solid var(--primary-200);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.settle-noncash-title {
    font-size: 1.05rem;
    font-weight: 800;
    color: var(--primary-900);
    margin: 0 0 2px 0;
}
.settle-noncash-subtitle {
    font-size: 0.8125rem;
    color: var(--gray-600);
    margin: 0;
}
.settle-channel-badge {
    background: var(--primary-100);
    color: var(--primary-800);
    border: 1px solid var(--primary-200);
    font-weight: 700;
    font-size: 0.78rem;
    padding: 5px 12px;
    border-radius: 20px;
}

/* Noncash Methods Grid & Card */
.settle-method-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(215px, 1fr));
    gap: 14px;
    margin-bottom: 16px;
}
.settle-method-card {
    background: #ffffff;
    border: 1.5px solid var(--primary-200);
    border-radius: 12px;
    padding: 12px 14px;
    box-shadow: 0 2px 8px rgba(75, 36, 24, 0.04);
    transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.settle-method-card:hover {
    border-color: var(--primary-400);
    transform: translateY(-2px);
    box-shadow: 0 6px 14px rgba(75, 36, 24, 0.08);
}
.settle-method-card:focus-within {
    border-color: var(--primary-500);
    box-shadow: 0 0 0 3px rgba(231, 122, 29, 0.15);
}
.settle-method-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}
.settle-method-name {
    font-weight: 700;
    font-size: 0.92rem;
    color: var(--primary-900);
    display: flex;
    align-items: center;
    gap: 6px;
}
.settle-method-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--primary-600);
    display: inline-block;
}
.settle-method-badge {
    font-size: 0.75rem;
    font-weight: 700;
    color: var(--primary-700);
    background: var(--primary-50);
    padding: 2px 7px;
    border-radius: 6px;
    border: 1px solid var(--primary-200);
    white-space: nowrap;
}
.settle-method-input-wrap {
    display: flex;
    align-items: stretch;
    border: 1.5px solid var(--primary-200);
    border-radius: 8px;
    overflow: hidden;
    background: #ffffff;
    transition: border-color 0.2s;
}
.settle-method-card:focus-within .settle-method-input-wrap {
    border-color: var(--primary-500);
}
.settle-method-addon {
    background: var(--primary-50);
    color: var(--primary-800);
    font-weight: 700;
    font-size: 0.85rem;
    padding: 0 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-right: 1.5px solid var(--primary-200);
}
.settle-method-input {
    border: none !important;
    outline: none !important;
    box-shadow: none !important;
    width: 100%;
    height: 38px;
    padding: 0 10px;
    font-size: 1.05rem;
    font-weight: 700;
    text-align: right;
    color: var(--primary-900);
    background: transparent;
    font-family: inherit;
}

/* Inactive Methods Accordion */
.settle-inactive-section {
    border-top: 1px dashed var(--primary-200);
    padding-top: 16px;
}
.settle-inactive-toggle-btn {
    background: #ffffff;
    border: 1.5px dashed var(--primary-300);
    color: var(--primary-800);
    font-weight: 600;
    font-size: 0.85rem;
    padding: 8px 16px;
    border-radius: 10px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    transition: all 0.2s;
}
.settle-inactive-toggle-btn:hover {
    border-color: var(--primary-500);
    background: var(--primary-50);
    color: var(--primary-900);
}

/* Catatan Card */
.settle-notes-card {
    background: #ffffff;
    border: 1.5px solid var(--primary-200);
    border-radius: 14px;
    padding: 16px 18px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(75, 36, 24, 0.03);
}
.settle-notes-label {
    font-size: 0.92rem;
    font-weight: 700;
    color: var(--primary-900);
    margin-bottom: 10px;
    display: flex;
    align-items: center;
    gap: 8px;
}
.settle-notes-textarea {
    width: 100%;
    border: 1.5px solid var(--primary-200);
    border-radius: 10px;
    padding: 12px 14px;
    font-size: 0.92rem;
    color: var(--primary-900);
    background: #fdfbf8;
    resize: vertical;
    outline: none;
    transition: all 0.2s;
    font-family: inherit;
    box-sizing: border-box;
}
.settle-notes-textarea:focus {
    background: #ffffff;
    border-color: var(--primary-500);
    box-shadow: 0 0 0 3px rgba(231, 122, 29, 0.12);
}

/* Actions Bar */
.settle-form-actions-bar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    padding-top: 16px;
    border-top: 1.5px dashed var(--primary-200);
}
.settle-action-hint {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--gray-600);
    font-size: 0.825rem;
}
.settle-action-hint svg {
    color: var(--primary-600);
    flex-shrink: 0;
}
.btn-close-shift {
    background: linear-gradient(135deg, #b91c1c 0%, #881337 100%);
    color: #ffffff;
    border: none;
    border-radius: 12px;
    padding: 13px 28px;
    font-size: 0.98rem;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    box-shadow: 0 4px 14px rgba(185, 28, 28, 0.3);
    cursor: pointer;
    transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    white-space: nowrap;
}
.btn-close-shift:hover {
    background: linear-gradient(135deg, #dc2626 0%, #9f1239 100%);
    transform: translateY(-1px);
    box-shadow: 0 6px 20px rgba(185, 28, 28, 0.4);
}
.btn-close-shift:active {
    transform: translateY(0);
    box-shadow: 0 2px 8px rgba(185, 28, 28, 0.3);
}

@media (max-width: 768px) {
    .settlement-tabs {
        display: flex;
        width: 100%;
    }
    .settlement-tab {
        flex: 1;
        justify-content: center;
        text-align: center;
        padding: 10px 12px;
        font-size: 0.8125rem;
    }
    /* Kartu Setoran saat mobile sama dengan menu Arus Kas (Persegi Panjang Horizontal 1 Kolom) */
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
        border-radius: 12px !important;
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
    .stats-grid .stat-label {
        font-size: 0.8125rem !important;
        line-height: 1.2 !important;
        margin-bottom: 4px !important;
        text-align: left !important;
        width: 100% !important;
        opacity: 0.9 !important;
    }
    .stats-grid .stat-value {
        font-size: 1.35rem !important;
        font-weight: 700 !important;
        line-height: 1.2 !important;
        text-align: left !important;
        width: 100% !important;
        word-break: normal !important;
    }
    .stats-grid .stat-change {
        font-size: 0.75rem !important;
        text-align: left !important;
        width: 100% !important;
        margin-top: 4px !important;
    }
    /* Rapikan input setoran di mobile */
    .settle-hero-grid,
    .settle-input-row {
        grid-template-columns: 1fr !important;
        gap: 14px !important;
    }
    .settle-hero-input {
        font-size: 1.45rem !important;
        height: 48px !important;
    }
    .settle-method-grid,
    .noncash-grid {
        grid-template-columns: 1fr !important;
        gap: 10px !important;
    }
    .noncash-inactive-grid {
        grid-template-columns: 1fr !important;
        gap: 10px !important;
    }
    .settle-form-actions-bar,
    .settlement-form-actions {
        flex-direction: column-reverse !important;
        align-items: stretch !important;
        gap: 12px !important;
    }
    .settle-action-hint {
        text-align: center;
        justify-content: center;
    }
    .btn-close-shift,
    .settlement-form-actions button {
        width: 100% !important;
        padding: 14px 20px !important;
    }
}
</style>

<!-- HEADER ACTIONS (GLOBAL) -->
<div style="display: flex; justify-content: <?= $openShift ? 'flex-end' : 'space-between' ?>; align-items: center; margin-bottom: 20px;">
    <?php if (!$openShift): ?>
    <form method="POST" style="margin: 0;">
        <input type="hidden" name="action" value="open_shift">
        <button type="submit" class="btn btn-primary" style="background: linear-gradient(135deg, var(--primary-600), var(--primary-700)); border: none; box-shadow: 0 4px 12px rgba(144, 61, 18, 0.25); font-weight:700;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-3px; margin-right:4px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            Buka Shift Sekarang
        </button>
    </form>
    <?php endif; ?>
</div>

<!-- TABS NAVIGATION -->
<div class="settlement-tabs">
    <div class="settlement-tab active" onclick="switchSettlementTab('tunai')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
        Setoran Tunai
    </div>
    <div class="settlement-tab" onclick="switchSettlementTab('nontunai')">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
        Setoran Non Tunai
    </div>
</div>

<!-- TAB: SETORAN TUNAI -->
<div id="tab-tunai" class="tab-content active">
    <?php if ($openShift): ?>
    <!-- ACTIVE SHIFT (TUNAI) -->
    <div class="card" style="border-top: 4px solid var(--primary-600); margin-bottom:24px;">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
            <h3 class="card-title" style="color:var(--primary-800); font-weight:700;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-3px;"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                Shift Aktif (Tunai)
            </h3>
            <span class="badge" style="background:var(--primary-100); color:var(--primary-800); font-weight:700;">Dibuka: <?= formatTanggal($openShift['shift_start'], true) ?></span>
        </div>
        <div class="card-body">
            <div class="stats-grid" style="margin-bottom:24px;">
                <div class="stat-card success">
                    <div class="stat-icon success">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Tunai Masuk</div>
                        <div class="stat-value"><?= formatRupiah($liveData['cash_in'] ?? 0) ?></div>
                        <div class="stat-change">Penerimaan kasir</div>
                    </div>
                </div>
                <div class="stat-card danger">
                    <div class="stat-icon danger">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Retur / Refund (Semua)</div>
                        <div class="stat-value">-<?= formatRupiah($liveData['refund_out'] ?? 0) ?></div>
                        <div class="stat-change">Pengembalian dana</div>
                    </div>
                </div>
                <div class="stat-card primary">
                    <div class="stat-icon primary">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Total Transaksi (Semua)</div>
                        <div class="stat-value"><?= $liveData['tx_count'] ?? 0 ?></div>
                        <div class="stat-change">Transaksi shift ini</div>
                    </div>
                </div>
            </div>
            
            <div class="settle-close-shift-card">
                <div class="settle-section-header">
                    <div class="settle-section-icon">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    </div>
                    <div>
                        <h4 class="settle-section-title">🔒 Tutup Shift & Rekonsiliasi Kas</h4>
                        <p class="settle-section-desc">
                            Masukkan jumlah uang fisik tunai di laci dan cocokkan verifikasi mutasi non-tunai sebelum menyetor.
                        </p>
                    </div>
                </div>

                <form method="POST" onsubmit="return confirm('Tutup shift ini? Aksi tidak bisa dibatalkan.')">
                    <input type="hidden" name="action" value="close_shift">
                    <input type="hidden" name="settlement_id" value="<?= $openShift['id'] ?>">
                    
                    <div class="settle-hero-grid settle-input-row">
                        <!-- Card 1: Uang Fisik di Laci -->
                        <div class="settle-hero-card">
                            <div class="settle-hero-header">
                                <div class="settle-hero-title">
                                    <span class="settle-hero-icon-badge cash">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
                                    </span>
                                    <span>Uang Fisik di Laci (Tunai)</span>
                                </div>
                                <span class="settle-hero-pill required">Wajib Kasir</span>
                            </div>
                            
                            <div class="settle-hero-input-wrap">
                                <span class="settle-hero-addon">Rp</span>
                                <input type="text" name="actual_cash" class="settle-hero-input" 
                                       placeholder="0" required autofocus autocomplete="off"
                                       oninput="this.value = this.value.replace(/[^\d]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')">
                            </div>

                            <div class="settle-hero-footer">
                                <div class="settle-hero-exp-wrap">
                                    <span>Ekspektasi Sistem:</span>
                                    <span class="settle-hero-exp-badge"><?= formatRupiah(($liveData['cash_in'] ?? 0) - ($liveData['refund_out'] ?? 0)) ?></span>
                                </div>
                                <span class="settle-hero-subhint">Kas masuk dikurangi retur</span>
                            </div>
                        </div>

                        <!-- Card 2: Total Nominal Non-Tunai -->
                        <div class="settle-hero-card readonly">
                            <div class="settle-hero-header">
                                <div class="settle-hero-title">
                                    <span class="settle-hero-icon-badge noncash">
                                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                                    </span>
                                    <span>Total Nominal Non-Tunai</span>
                                </div>
                                <span class="settle-hero-pill auto">Otomatis Terhitung</span>
                            </div>
                            
                            <div class="settle-hero-input-wrap readonly">
                                <span class="settle-hero-addon">Rp</span>
                                <input type="text" id="total_noncash" class="settle-hero-input" 
                                       placeholder="0" readonly>
                            </div>

                            <?php
                            $totalExpectedNonCash = 0;
                            foreach ($methodTotals as $amount) {
                                $totalExpectedNonCash += $amount;
                            }
                            ?>
                            <div class="settle-hero-footer">
                                <div class="settle-hero-exp-wrap">
                                    <span>Ekspektasi Sistem:</span>
                                    <span class="settle-hero-exp-badge"><?= formatRupiah($totalExpectedNonCash) ?></span>
                                </div>
                                <span class="settle-hero-subhint">Akumulasi seluruh saluran</span>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Panel Verifikasi Mutasi Non-Tunai -->
                    <div class="settle-noncash-panel">
                        <?php
                        $paymentBanks = [];
                        foreach (['bca'=>'BCA', 'mandiri'=>'Mandiri', 'bni'=>'BNI', 'bri'=>'BRI', 'bsi'=>'BSI', 'emaal'=>'Emaal'] as $code => $name) {
                            if (getSetting("payment_bank_{$code}_account")) $paymentBanks[] = $name;
                        }
                        $paymentEwallets = [];
                        foreach (['dana'=>'Dana', 'ovo'=>'OVO', 'shopeepay'=>'ShopeePay'] as $code => $name) {
                            if (getSetting("payment_ewallet_{$code}")) $paymentEwallets[] = $name;
                        }
                        $hasQris = getSetting('payment_qris_image') ? true : false;
                        
                        $methods = [];
                        foreach ($paymentBanks as $b) $methods[] = "Bank $b";
                        foreach ($paymentEwallets as $e) $methods[] = "E-Wallet $e";
                        if ($hasQris) $methods[] = "QRIS";
                        
                        $activeMethods = [];
                        $inactiveMethods = [];
                        
                        foreach ($methods as $methodName) {
                            $expected = $methodTotals[$methodName] ?? 0;
                            if ($expected > 0) {
                                $activeMethods[] = ['name' => $methodName, 'expected' => $expected];
                            } else {
                                $inactiveMethods[] = ['name' => $methodName, 'expected' => 0];
                            }
                        }
                        ?>
                        
                        <div class="settle-noncash-header">
                            <div class="settle-noncash-title-box">
                                <div class="settle-noncash-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2" ry="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                                </div>
                                <div>
                                    <h5 class="settle-noncash-title">Verifikasi Mutasi Non-Tunai</h5>
                                    <p class="settle-noncash-subtitle">Cocokkan saldo mutasi rekening bank, e-wallet, dan QRIS dengan transaksi shift.</p>
                                </div>
                            </div>
                            <?php if (!empty($activeMethods)): ?>
                            <span class="settle-channel-badge"><?= count($activeMethods) ?> Saluran Aktif</span>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (!empty($activeMethods)): ?>
                        <div class="settle-method-grid noncash-grid">
                            <?php foreach ($activeMethods as $m): ?>
                            <div class="settle-method-card">
                                <div class="settle-method-top">
                                    <span class="settle-method-name">
                                        <span class="settle-method-dot"></span>
                                        <?= htmlspecialchars($m['name']) ?>
                                    </span>
                                    <span class="settle-method-badge">Sistem: <?= formatRupiah($m['expected']) ?></span>
                                </div>
                                <div class="settle-method-input-wrap">
                                    <span class="settle-method-addon">Rp</span>
                                    <input type="text" name="actual_noncash[<?= $m['name'] ?>]" class="settle-method-input noncash-input" 
                                           value="<?= number_format($m['expected'], 0, '', '.') ?>"
                                           oninput="this.value = this.value.replace(/[^\d]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); calculateTotalNonCash();">
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <div style="background:#ffffff; border:1.5px dashed var(--primary-200); border-radius:12px; padding:20px; text-align:center; color:var(--gray-500); font-size:0.92rem; margin-bottom:14px;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" style="margin-bottom:6px; color:var(--primary-400);"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            <div>Belum ada transaksi non-tunai pada shift ini.</div>
                        </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($inactiveMethods)): ?>
                        <div class="settle-inactive-section">
                            <button type="button" class="settle-inactive-toggle-btn" onclick="document.getElementById('inactive-noncash-container').style.display='grid'; this.style.display='none';">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                                <span>Tampilkan Metode Lainnya (Nihil / 0)</span>
                            </button>
                            <div id="inactive-noncash-container" class="noncash-inactive-grid" style="display:none; grid-template-columns: repeat(auto-fill, minmax(215px, 1fr)); gap: 12px; margin-top: 14px;">
                                <?php foreach ($inactiveMethods as $m): ?>
                                <div class="settle-method-card" style="background:#fdfdfc; border-color:var(--gray-200);">
                                    <div class="settle-method-top">
                                        <span class="settle-method-name" style="font-size:0.875rem; color:var(--gray-700);">
                                            <span class="settle-method-dot" style="background:var(--gray-400);"></span>
                                            <?= htmlspecialchars($m['name']) ?>
                                        </span>
                                        <span class="settle-method-badge" style="background:var(--gray-100); color:var(--gray-600); border-color:var(--gray-200);">Nihil</span>
                                    </div>
                                    <div class="settle-method-input-wrap">
                                        <span class="settle-method-addon" style="background:var(--gray-100); color:var(--gray-600); font-size:0.8rem; padding:0 8px;">Rp</span>
                                        <input type="text" name="actual_noncash[<?= $m['name'] ?>]" class="settle-method-input noncash-input" 
                                               style="height:36px; font-size:0.98rem;"
                                               value="0"
                                               oninput="this.value = this.value.replace(/[^\d]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); calculateTotalNonCash();">
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Catatan Card -->
                    <div class="settle-notes-card">
                        <label class="settle-notes-label">
                            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                            <span>Catatan Rekonsiliasi (Opsional)</span>
                        </label>
                        <textarea name="notes" class="settle-notes-textarea" rows="2" placeholder="Tuliskan keterangan jika terdapat selisih kas fisik, perbedaan mutasi rekening, atau catatan khusus penutupan shift..."></textarea>
                    </div>
                    
                    <!-- Actions Bar -->
                    <div class="settle-form-actions-bar settlement-form-actions">
                        <div class="settle-action-hint">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            <span>Pastikan fisik uang di laci dan saldo mutasi telah diverifikasi dengan akurat.</span>
                        </div>
                        <button type="submit" class="btn-close-shift">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            <span>Tutup Shift & Setor</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- HISTORY (TUNAI) -->

    <div class="card">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
            <h3 class="card-title">Riwayat Setoran Tunai</h3>
            <div class="toolbar" style="margin-bottom: 0;">
                <?php 
                $importType = 'cash_settlement';
                $hasImport = false;
                $hasExport = true;
                $hasTemplate = false;
                include INCLUDES_PATH . '/import_export_toolbar.php'; 
                ?>
            </div>
        </div>
        <div class="card-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Kasir</th>
                            <th>Buka Shift</th>
                            <th>Tutup Shift</th>
                            <th>Ekspektasi Tunai</th>
                            <th>Uang Fisik</th>
                            <th>Retur</th>
                            <th>Selisih</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($history)): ?>
                            <tr><td colspan="8" class="text-center text-muted" style="padding:40px;">Belum ada riwayat setoran</td></tr>
                        <?php else: ?>
                            <?php foreach ($history as $h): 
                                $diff = isset($h['cash_difference']) ? (float)$h['cash_difference'] : ($h['actual_cash'] - ($h['expected_cash'] - $h['total_refund']));
                            ?>
                                <tr>
                                    <td class="text-bold"><?= htmlspecialchars($h['cashier_name']) ?></td>
                                    <td class="text-sm"><?= formatTanggal($h['shift_start'], true) ?></td>
                                    <td class="text-sm"><?= formatTanggal($h['shift_end'], true) ?></td>
                                    <td><?= formatRupiah($h['expected_cash']) ?></td>
                                    <td class="text-bold"><?= formatRupiah($h['actual_cash']) ?></td>
                                    <td style="color:var(--danger);"><?= formatRupiah($h['total_refund']) ?></td>
                                    <td>
                                        <?php if ($diff > 0): ?>
                                            <span class="badge badge-success">+<?= formatRupiah($diff) ?></span>
                                        <?php elseif ($diff < 0): ?>
                                            <span class="badge badge-danger">-<?= formatRupiah(abs($diff)) ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-primary">Pas</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'Pemilik'): ?>
                                        <a href="edit_settlement.php?id=<?= $h['id'] ?>" class="btn btn-sm btn-outline btn-icon" title="Edit Setoran">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                        </a>
                                        <?php endif; ?>
                                        <button class="btn btn-sm btn-outline btn-icon" title="Cetak Slip" 
                                                onclick="printSettlement(<?= $h['id'] ?>)">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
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
</div>

<!-- TAB: SETORAN NON TUNAI -->
<div id="tab-nontunai" class="tab-content">
    <?php if ($openShift): ?>
    <!-- ACTIVE SHIFT (NON TUNAI) -->
    <div class="card" style="border-top: 4px solid var(--primary-600); margin-bottom:24px;">
        <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
            <h3 class="card-title" style="color:var(--primary-800); font-weight:700;">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-3px;"><rect x="2" y="5" width="20" height="14" rx="2" ry="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                Shift Aktif (Non Tunai)
            </h3>
            <span class="badge" style="background:var(--primary-100); color:var(--primary-800); font-weight:700;">Dibuka: <?= formatTanggal($openShift['shift_start'], true) ?></span>
        </div>
        <div class="card-body">
            <div class="stats-grid" style="margin-bottom:0;">
                <?php foreach ($methodTotals as $method => $amount): ?>
                <div class="stat-card gold">
                    <div class="stat-icon gold">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label"><?= htmlspecialchars($method) ?></div>
                        <div class="stat-value"><?= formatRupiah($amount) ?></div>
                        <div class="stat-change">Non-tunai terverifikasi</div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php if (empty($methodTotals)): ?>
                <div class="stat-card gold" style="grid-column:1/-1;">
                    <div class="stat-icon gold">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    </div>
                    <div class="stat-info">
                        <div class="stat-label">Non Tunai</div>
                        <div class="stat-value" style="font-size:1.1rem;">Belum ada transaksi non tunai</div>
                        <div class="stat-change">Shift aktif saat ini</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- HISTORY (NON TUNAI) -->
    <div class="card">
        <div class="card-header">
            <h3 class="card-title">Riwayat Setoran Non Tunai</h3>
        </div>
        <div class="card-body" style="padding:0;">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Kasir</th>
                            <th>Buka Shift</th>
                            <th>Tutup Shift</th>
                            <th>Transfer Bank<br><span style="font-size:0.75rem; font-weight:normal;">Ekspektasi / Aktual</span></th>
                            <th>E-Wallet<br><span style="font-size:0.75rem; font-weight:normal;">Ekspektasi / Aktual</span></th>
                            <th>QRIS<br><span style="font-size:0.75rem; font-weight:normal;">Ekspektasi / Aktual</span></th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($history)): ?>
                            <tr><td colspan="7" class="text-center text-muted" style="padding:40px;">Belum ada riwayat setoran non tunai</td></tr>
                        <?php else: ?>
                            <?php foreach ($history as $h): ?>
                                <tr>
                                    <td class="text-bold"><?= htmlspecialchars($h['cashier_name']) ?></td>
                                    <td class="text-sm"><?= formatTanggal($h['shift_start'], true) ?></td>
                                    <td class="text-sm"><?= formatTanggal($h['shift_end'], true) ?></td>
                                    <td>
                                        <div style="font-size:0.875rem; color:var(--gray-500);"><?= formatRupiah($h['total_transfer']) ?></div>
                                        <div class="text-bold"><?= formatRupiah($h['actual_transfer'] ?? $h['total_transfer']) ?></div>
                                        <?php $diffT = ($h['actual_transfer'] ?? $h['total_transfer']) - $h['total_transfer']; ?>
                                        <?php if ($diffT != 0): ?>
                                            <span class="badge badge-<?= $diffT > 0 ? 'success' : 'danger' ?>" style="font-size:0.7rem; padding:2px 4px;"><?= $diffT > 0 ? '+' : '' ?><?= formatRupiah($diffT) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size:0.875rem; color:var(--gray-500);"><?= formatRupiah($h['total_emaal']) ?></div>
                                        <div class="text-bold"><?= formatRupiah($h['actual_emaal'] ?? $h['total_emaal']) ?></div>
                                        <?php $diffE = ($h['actual_emaal'] ?? $h['total_emaal']) - $h['total_emaal']; ?>
                                        <?php if ($diffE != 0): ?>
                                            <span class="badge badge-<?= $diffE > 0 ? 'success' : 'danger' ?>" style="font-size:0.7rem; padding:2px 4px;"><?= $diffE > 0 ? '+' : '' ?><?= formatRupiah($diffE) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-size:0.875rem; color:var(--gray-500);"><?= formatRupiah($h['total_bsi']) ?></div>
                                        <div class="text-bold"><?= formatRupiah($h['actual_bsi'] ?? $h['total_bsi']) ?></div>
                                        <?php $diffB = ($h['actual_bsi'] ?? $h['total_bsi']) - $h['total_bsi']; ?>
                                        <?php if ($diffB != 0): ?>
                                            <span class="badge badge-<?= $diffB > 0 ? 'success' : 'danger' ?>" style="font-size:0.7rem; padding:2px 4px;"><?= $diffB > 0 ? '+' : '' ?><?= formatRupiah($diffB) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-outline btn-icon" title="Cetak Slip" 
                                                onclick="printSettlement(<?= $h['id'] ?>)">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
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
</div>

<script>
function switchSettlementTab(tabId) {
    document.querySelectorAll('.settlement-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab-content').forEach(p => p.classList.remove('active'));
    
    event.currentTarget.classList.add('active');
    document.getElementById('tab-' + tabId).classList.add('active');
}

function printSettlement(id) {
    window.open('print_settlement.php?id=' + id, '_blank', 'width=400,height=600');
}

function calculateTotalNonCash() {
    let total = 0;
    document.querySelectorAll('.noncash-input').forEach(function(input) {
        let val = input.value.replace(/[^\d]/g, '');
        if (val) {
            total += parseInt(val, 10);
        }
    });
    
    let totalFormatted = total.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    let totalField = document.getElementById('total_noncash');
    if (totalField) {
        totalField.value = totalFormatted;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    calculateTotalNonCash();
});
</script>

<?php include INCLUDES_PATH . '/footer.php'; ?>
