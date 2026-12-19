<?php
/**
 * Kasir Ibtidaiyah - Voucher & Membership Validation API
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/app.php';

$db = Database::conn();
$action = $_GET['action'] ?? $_POST['action'] ?? 'validate';

// =============================================
// ACTION: VALIDATE VOUCHER
// =============================================
if ($action === 'validate') {
    $code = strtoupper(trim($_POST['code'] ?? $_GET['code'] ?? ''));
    $customerId = (int)($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0);
    $subtotal = (float)($_POST['subtotal'] ?? $_GET['subtotal'] ?? 0);

    if (empty($code)) {
        echo json_encode(['success' => false, 'message' => 'Masukkan kode voucher.']);
        exit;
    }

    $stmt = $db->prepare("SELECT * FROM vouchers WHERE UPPER(code) = ?");
    $stmt->execute([$code]);
    $voucher = $stmt->fetch();

    if (!$voucher) {
        echo json_encode(['success' => false, 'message' => 'Kode voucher tidak ditemukan.']);
        exit;
    }

    if (!$voucher['is_active']) {
        echo json_encode(['success' => false, 'message' => 'Voucher sudah tidak aktif.']);
        exit;
    }

    $today = date('Y-m-d');
    if ($voucher['start_date'] && $voucher['start_date'] > $today) {
        echo json_encode(['success' => false, 'message' => 'Voucher belum dapat digunakan (mulai ' . formatTanggal($voucher['start_date']) . ').']);
        exit;
    }

    if ($voucher['end_date'] && $voucher['end_date'] < $today) {
        echo json_encode(['success' => false, 'message' => 'Masa berlaku voucher telah berakhir.']);
        exit;
    }

    if ($voucher['total_quota'] !== null && $voucher['used_count'] >= $voucher['total_quota']) {
        echo json_encode(['success' => false, 'message' => 'Kuota voucher telah habis.']);
        exit;
    }

    if ($subtotal < (float)$voucher['min_purchase']) {
        echo json_encode([
            'success' => false, 
            'message' => 'Minimal belanja untuk voucher ini adalah ' . formatRupiah($voucher['min_purchase']) . '.'
        ]);
        exit;
    }

    // Customer / Member checks
    $customer = null;
    if ($customerId > 0) {
        $cStmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
        $cStmt->execute([$customerId]);
        $customer = $cStmt->fetch();
    }

    if ($voucher['member_only']) {
        if (!$customer || !$customer['is_member']) {
            echo json_encode(['success' => false, 'message' => 'Voucher ini khusus untuk pelanggan member terdaftar.']);
            exit;
        }
    }

    // Check per-customer quota
    if ($customerId > 0) {
        $uStmt = $db->prepare("SELECT COUNT(*) FROM voucher_usages WHERE voucher_id = ? AND customer_id = ?");
        $uStmt->execute([$voucher['id'], $customerId]);
        $usedByCustomer = (int)$uStmt->fetchColumn();

        if ($usedByCustomer >= (int)$voucher['per_customer_quota']) {
            echo json_encode(['success' => false, 'message' => 'Anda sudah mencapai batas penggunaan voucher ini (' . $voucher['per_customer_quota'] . 'x).']);
            exit;
        }
    }

    // Calculate discount amount
    $discountAmount = 0;
    if ($voucher['discount_type'] === 'percent') {
        $discountAmount = ($subtotal * (float)$voucher['discount_value']) / 100;
        if ($voucher['max_discount'] !== null && (float)$voucher['max_discount'] > 0) {
            $discountAmount = min($discountAmount, (float)$voucher['max_discount']);
        }
    } else {
        $discountAmount = min((float)$voucher['discount_value'], $subtotal);
    }

    $discountAmount = round($discountAmount);

    echo json_encode([
        'success' => true,
        'message' => 'Voucher berhasil diterapkan!',
        'voucher' => [
            'id' => (int)$voucher['id'],
            'code' => $voucher['code'],
            'name' => $voucher['name'],
            'discount_type' => $voucher['discount_type'],
            'discount_value' => (float)$voucher['discount_value'],
            'max_discount' => $voucher['max_discount'] ? (float)$voucher['max_discount'] : null,
            'discount_amount' => $discountAmount
        ]
    ]);
    exit;
}

// =============================================
// ACTION: GET MEMBER DETAILS & TIER DISCOUNT
// =============================================
if ($action === 'member_info') {
    $customerId = (int)($_POST['customer_id'] ?? $_GET['customer_id'] ?? 0);
    $subtotal = (float)($_POST['subtotal'] ?? $_GET['subtotal'] ?? 0);

    if ($customerId <= 0) {
        echo json_encode(['success' => false, 'is_member' => false]);
        exit;
    }

    $cStmt = $db->prepare("
        SELECT c.*, mt.id as tier_id, mt.name as tier_name, mt.discount_percent, 
               mt.min_transaction, mt.color as tier_color, mt.is_active as tier_active
        FROM customers c
        LEFT JOIN membership_tiers mt ON c.membership_tier_id = mt.id
        WHERE c.id = ?
    ");
    $cStmt->execute([$customerId]);
    $customer = $cStmt->fetch();

    if (!$customer || !$customer['is_member']) {
        echo json_encode(['success' => true, 'is_member' => false]);
        exit;
    }

    $tier = null;
    $memberDiscount = 0;

    if ($customer['tier_name'] && $customer['tier_active']) {
        $tier = [
            'id' => (int)$customer['tier_id'],
            'name' => $customer['tier_name'],
            'discount_percent' => (float)$customer['discount_percent'],
            'min_transaction' => (float)$customer['min_transaction'],
            'color' => $customer['tier_color']
        ];

        // Check if subtotal meets min_transaction threshold
        if ($subtotal >= (float)$customer['min_transaction'] && (float)$customer['discount_percent'] > 0) {
            $memberDiscount = round(($subtotal * (float)$customer['discount_percent']) / 100);
        }
    }

    echo json_encode([
        'success' => true,
        'is_member' => true,
        'customer' => [
            'id' => (int)$customer['id'],
            'name' => $customer['name'],
            'phone' => $customer['phone'],
            'total_spending' => (float)$customer['total_spending']
        ],
        'tier' => $tier,
        'member_discount' => $memberDiscount
    ]);
    exit;
}

// =============================================
// ACTION: GET ACTIVE PRODUCT DISCOUNTS
// =============================================
if ($action === 'product_discounts') {
    ensureProductDiscountsFlashSaleColumns($db);
    $isMember = (int)($_GET['is_member'] ?? 0);
    $today = date('Y-m-d');
    $now   = date('Y-m-d H:i:s');

    $sql = "
        SELECT pd.* 
        FROM product_discounts pd
        WHERE pd.is_active = 1
          AND (pd.start_date IS NULL OR pd.start_date <= ?)
          AND (pd.end_date IS NULL OR pd.end_date >= ?)
          AND (
              pd.is_flash_sale = 0
              OR (
                  (pd.flash_sale_start IS NULL OR pd.flash_sale_start <= ?)
                  AND (pd.flash_sale_end IS NULL OR pd.flash_sale_end >= ?)
              )
          )
    ";
    if (!$isMember) {
        $sql .= " AND pd.member_only = 0";
    }

    $stmt = $db->prepare($sql);
    $stmt->execute([$today, $today, $now, $now]);
    $discounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'discounts' => $discounts
    ]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Aksi tidak valid.']);
