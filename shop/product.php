<?php
/**
 * Kasir Ibtidaiyah - Detail Produk
 */
require_once __DIR__ . '/../config/app.php';

$db = Database::conn();
$productId = (int)($_GET['id'] ?? 0);

if (!$productId) {
    redirect(BASE_URL . '/shop/index.php');
}

// Determine price type based on login session
$priceType = $_SESSION['price_type_name'] ?? 'Umum';

$isMemberCustomer = false;
$custMemberInfo = null;
if (isLoggedIn() && isCustomer() && isset($_SESSION['customer_id'])) {
    $custMemberInfo = getCustomerMembership((int)$_SESSION['customer_id']);
    $isMemberCustomer = ($custMemberInfo && !empty($custMemberInfo['is_member']));
}

$stmt = $db->prepare("
    SELECT p.*, c.name as category_name 
    FROM products p 
    LEFT JOIN categories c ON p.category_id = c.id 
    WHERE p.id = ? AND p.is_active = 1
    AND (p.category_id IS NULL OR c.online_visibility = 1)
");
$stmt->execute([$productId]);
$product = $stmt->fetch();

if (!$product || ($product['online_visibility'] ?? 'show') === 'hide') {
    flashMessage('error', 'Produk tidak ditemukan.');
    redirect(BASE_URL . '/shop/index.php');
}

// Fetch variations with sold qty and E-Commerce available stock (Rak Toko + Gudang - Reservasi)
ensureWarehouseSchema($db);
$soldVarSql = shopSoldQtySubquery('variation');
$stmt = $db->prepare("SELECT pv.*, {$soldVarSql} AS sold_qty FROM product_variations pv WHERE pv.product_id = ? AND (pv.is_active = 1 OR pv.is_active IS NULL) ORDER BY pv.id");
$stmt->execute([$productId]);
$variations = $stmt->fetchAll();
foreach ($variations as &$vItem) {
    $bd = getVariationStockBreakdown($db, (int)$vItem['id']);
    $vItem['stock_qty'] = $bd['ecommerce_available_qty'];
    $vItem['shelf_qty'] = $bd['shelf_qty'];
    $vItem['warehouse_qty'] = $bd['warehouse_qty'];
    $vItem['reserved_qty'] = $bd['reserved_qty'];
}
unset($vItem);

// Fetch price from product_prices table
$stmtPrice = $db->prepare("
    SELECT pp.*, pt.name as price_type 
    FROM product_prices pp
    JOIN price_types pt ON pp.price_type_id = pt.id
    WHERE pp.product_id = ?
    ORDER BY pp.min_qty
");
$stmtPrice->execute([$productId]);
$productPricesAll = $stmtPrice->fetchAll();

// Build tiers structure (compatible with existing display code)
// Group by price type, then by min_qty
$priceByType = [];
foreach ($productPricesAll as $pp) {
    if ((float)$pp['selling_price'] <= 0) continue;
    $priceByType[$pp['price_type']][] = [
        'label' => $pp['label'] ?? $pp['price_type'],
        'price_type' => $pp['price_type'],
        'min_qty' => (int)$pp['min_qty'],
        'selling_price' => (float)$pp['selling_price'],
    ];
}

// Use the price type matching the customer's type, fallback to Eceran / Umum
$tiersToUse = $priceByType[$priceType] ?? $priceByType['Eceran'] ?? $priceByType['Umum'] ?? [];
usort($tiersToUse, fn($a, $b) => (int)$a['min_qty'] <=> (int)$b['min_qty']);

// Attach tiers to each variation (product-level prices, not variation-level)
foreach ($variations as &$v) {
    $v['tiers'] = $tiersToUse;
}
unset($v);

// Add to cart / Buy now
$postAction = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($postAction, ['add_to_cart', 'buy_now'], true)) {
    $varId = (int)($_POST['variation_id'] ?? 0);
    $qty = max(1, (int)($_POST['qty'] ?? 1));

    if ($varId <= 0) {
        flashMessage('error', 'Varian produk tidak valid.');
        redirect(BASE_URL . '/shop/product.php?id=' . $productId);
        exit;
    }
    
    if (!isset($_SESSION['shop_cart'])) $_SESSION['shop_cart'] = [];
    
    $found = false;
    $existingQty = 0;
    foreach ($_SESSION['shop_cart'] as &$item) {
        if ($item['variation_id'] == $varId) {
            $existingQty = $item['qty'];
            $found = true;
            break;
        }
    }
    
    // Check E-Commerce available stock (Rak Toko + Gudang - Reservasi)
    $bd = getVariationStockBreakdown($db, $varId);
    $stockQty = $bd['ecommerce_available_qty'];

    if ($stockQty <= 0) {
        flashMessage('error', 'Stok produk sedang habis.');
        redirect(BASE_URL . '/shop/product.php?id=' . $productId . '&var_id=' . $varId);
        exit;
    }
    
    if (($existingQty + $qty) > $stockQty) {
        flashMessage('error', 'Stok tidak mencukupi! Sisa stok tersedia: ' . $stockQty);
        redirect(BASE_URL . '/shop/product.php?id=' . $productId . '&var_id=' . $varId);
        exit;
    }
    
    if ($found) {
        $item['qty'] += $qty;
    }
    unset($item);
    
    if (!$found) {
        $_SESSION['shop_cart'][] = [
            'variation_id' => $varId,
            'product_id' => $productId,
            'product_name' => $product['name'],
            'variation_name' => null,
            'qty' => $qty,
            'image' => $product['image'],
        ];
        
        // Find variation name and use variant image if available
        foreach ($variations as $v) {
            if ($v['id'] == $varId) {
                $lastIdx = count($_SESSION['shop_cart'])-1;
                $_SESSION['shop_cart'][$lastIdx]['variation_name'] = $v['variation_name'];
                if (!empty($v['image'])) {
                    $_SESSION['shop_cart'][$lastIdx]['image'] = $v['image'];
                }
                break;
            }
        }
    }

    if ($postAction === 'buy_now') {
        redirect(BASE_URL . '/shop/checkout.php');
    }
    
    flashMessage('success', 'Produk ditambahkan ke keranjang!');
    redirect(BASE_URL . '/shop/product.php?id=' . $productId . '&var_id=' . $varId);
}

$cartCount = 0;
if (isset($_SESSION['shop_cart'])) {
    $cartCount = array_sum(array_column($_SESSION['shop_cart'], 'qty'));
}

$storeName  = 'SarungSantriStore';
$searchVal  = '';    // Tidak ada search di halaman produk
$showSearch = false; // Sembunyikan search bar di navbar product page
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= htmlspecialchars($product['name']) ?> - <?= $storeName ?>">
    <title><?= htmlspecialchars($product['name']) ?> - <?= $storeName ?></title>
    <link rel="icon" type="image/png" href="<?= ASSETS_URL ?>/img/logo_header.png">
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/main.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/ecommerce.css?v=<?= APP_VERSION ?>">
    <style>
        .product-description-text { line-height: 1.7; }

        /* Tiered Price Checklist ("Beli lebih hemat") */
        .tier-checklist-section { margin: 14px 0 18px; }
        .tier-checklist-heading {
            font-size: 0.9375rem;
            font-weight: 700;
            color: var(--gray-900);
            margin-bottom: 10px;
        }
        .tier-checklist-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .tier-card {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            border: 1.5px solid #e5e7eb;
            border-radius: 12px;
            background: #ffffff;
            cursor: pointer;
            transition: border-color 0.18s ease, background-color 0.18s ease, box-shadow 0.18s ease;
            user-select: none;
        }
        .tier-card:hover:not(.disabled) {
            border-color: #f59e0b;
        }
        .tier-card.selected {
            border-color: #f59e0b;
            background: #fffbeb;
            box-shadow: 0 0 0 1px rgba(245, 158, 11, 0.25);
        }
        .tier-card.disabled {
            opacity: 0.55;
            cursor: not-allowed;
            background: #f9fafb;
        }
        .tier-card-radio {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }
        .tier-radio-dot {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            border: 2px solid #cbd5e1;
            flex-shrink: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #ffffff;
            transition: all 0.18s ease;
        }
        .tier-card.selected .tier-radio-dot {
            border-color: #f59e0b;
            background: #f59e0b;
        }
        .tier-card.selected .tier-radio-dot::after {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #ffffff;
        }
        .tier-card-info {
            flex: 1;
            min-width: 0;
        }
        .tier-card-title-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tier-card-title {
            font-size: 0.9375rem;
            font-weight: 700;
            color: var(--gray-900);
        }
        .tier-hemat-badge {
            display: inline-flex;
            align-items: center;
            background: #0d7490;
            color: #ffffff;
            font-size: 0.6875rem;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 999px;
            letter-spacing: 0.02em;
            text-transform: uppercase;
        }
        .tier-card-sub {
            font-size: 0.8125rem;
            font-weight: 600;
            color: #b45309;
            margin-top: 3px;
        }
        .tier-card-prices {
            text-align: right;
            flex-shrink: 0;
        }
        .tier-card-total {
            font-size: 1rem;
            font-weight: 800;
            color: #ea580c;
            white-space: nowrap;
        }
        .tier-card-strike {
            font-size: 0.78rem;
            font-weight: 500;
            color: #9ca3af;
            text-decoration: line-through;
            margin-top: 2px;
            white-space: nowrap;
        }
        .tier-checklist-note {
            font-size: 0.75rem;
            color: var(--gray-500);
            margin-top: 8px;
        }

        /* Stepper & Action Buttons */
        .qty-section { margin-bottom: 18px; }
        .qty-label {
            display: block;
            font-weight: 700;
            font-size: 0.9375rem;
            color: var(--gray-900);
            margin-bottom: 8px;
        }
        .qty-stepper {
            display: inline-flex;
            align-items: center;
            border: 1px solid #d1d5db;
            border-radius: 10px;
            background: #ffffff;
            overflow: hidden;
        }
        .qty-stepper button {
            width: 38px;
            height: 38px;
            border: none;
            background: transparent;
            font-size: 1.15rem;
            font-weight: 600;
            color: var(--gray-700);
            cursor: pointer;
            transition: background 0.15s ease;
        }
        .qty-stepper button:hover { background: var(--gray-50); }
        .qty-stepper input {
            width: 56px;
            height: 38px;
            text-align: center;
            border: none;
            border-left: 1px solid #e5e7eb;
            border-right: 1px solid #e5e7eb;
            font-weight: 700;
            font-size: 0.95rem;
            color: var(--gray-900);
            background: #ffffff;
            outline: none;
        }
        .qty-stepper input::-webkit-outer-spin-button,
        .qty-stepper input::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }

        .product-action-buttons {
            display: flex;
            flex-direction: row;
            gap: 10px;
        }
        .btn-shop-action {
            flex: 1;
            min-width: 0;
            min-height: 46px;
            padding: 0 14px;
            border: none;
            border-radius: 999px;
            font-size: 0.9375rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            white-space: nowrap;
            transition: transform 0.12s ease, filter 0.15s ease, box-shadow 0.15s ease;
            font-family: var(--font-primary);
        }
        .btn-shop-action:hover:not(:disabled) {
            filter: brightness(0.97);
            transform: translateY(-1px);
        }
        .btn-shop-action:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        .btn-shop-cart {
            background: linear-gradient(180deg, #fde047, #facc15);
            color: #1f2937;
            box-shadow: 0 2px 8px rgba(250, 204, 21, 0.35);
        }
        .btn-shop-buy {
            background: linear-gradient(180deg, #fba938, #f97316);
            color: #1f2937;
            box-shadow: 0 2px 8px rgba(249, 115, 22, 0.3);
        }

        /* Flash Sale Banner on Product Detail */
        .flash-sale-banner {
            background: linear-gradient(135deg, #ea580c, #dc2626);
            color: #ffffff;
            border-radius: 12px;
            padding: 10px 14px;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            box-shadow: 0 4px 12px rgba(220, 38, 38, 0.22);
        }
        .flash-sale-title {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 800;
            font-size: 0.9rem;
            letter-spacing: 0.03em;
        }
        .flash-sale-timer {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.78rem;
            font-weight: 700;
        }
        .flash-timer-box {
            background: #111827;
            color: #ffffff;
            padding: 3px 6px;
            border-radius: 6px;
            font-family: var(--font-mono, monospace);
            font-size: 0.8rem;
            min-width: 26px;
            text-align: center;
        }

        @media (max-width: 480px) {
            .tier-card { padding: 10px 12px; gap: 10px; }
            .tier-card-title { font-size: 0.875rem; }
            .tier-card-total { font-size: 0.92rem; }
            .tier-card-sub { font-size: 0.75rem; }
            .product-action-buttons { gap: 8px; }
            .btn-shop-action { font-size: 0.8125rem; padding: 0 10px; gap: 6px; }
            .btn-shop-action svg { width: 16px; height: 16px; flex-shrink: 0; }
        }
    </style>
</head>
<body>
    <div class="shop-layout">
        <?php include INCLUDES_PATH . '/shop_navbar.php'; ?>
        
        <div class="shop-content">
            <?= renderFlashMessage() ?>
            
            <!-- Breadcrumb -->
            <div style="font-size: 0.8125rem; color: var(--gray-500); margin-bottom: 20px; font-weight: 600;">
                <a href="<?= BASE_URL ?>/shop/index.php" style="color: var(--primary-600); text-decoration: none;">Beranda</a>
                <?php if ($product['category_name']): ?>
                    → <a href="<?= BASE_URL ?>/shop/category.php?category=<?= $product['category_id'] ?>" style="color: var(--primary-600); text-decoration: none;"><?= htmlspecialchars($product['category_name']) ?></a>
                <?php endif; ?>
                → <?= htmlspecialchars($product['name']) ?>
            </div>
            
            <!-- Product Detail -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 32px; margin-bottom: 40px;" class="product-detail-grid">
                <!-- Image -->
                <div>
                    <div id="productMainImage" style="position: relative; background: #efefef; border-radius: var(--border-radius-lg); overflow: hidden; aspect-ratio: 1; display:flex; align-items:center; justify-content:center;">
                        <?php if ($product['image']): ?>
                            <!-- fetchpriority=high karena ini LCP element (above the fold) -->
                            <img src="<?= BASE_URL . '/' . $product['image'] ?>"
                                 alt="<?= htmlspecialchars($product['name']) ?>"
                                 style="width:100%; height:100%; object-fit: contain;"
                                 id="productImg"
                                 loading="lazy"
                                 fetchpriority="high"
                                 decoding="async"
                                 width="600" height="600">
                        <?php else: ?>
                            <svg width="80" height="80" viewBox="0 0 24 24" fill="none" stroke="var(--gray-300)" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                        <?php endif; ?>
                    </div>
                    <?php 
                    // Collect images for main product and each variation
                    $galleries = [];
                    $prodImgs = array_values(array_filter([$product['image'], $product['image2'], $product['image3']]));
                    $galleries[0] = $prodImgs;
                    
                    foreach ($variations as $v) {
                        $varImgs = array_values(array_filter([$v['image'], $v['image2'], $v['image3']]));
                        $galleries[$v['id']] = !empty($varImgs) ? $varImgs : $prodImgs;
                    }
                    ?>
                    <script>
                        const productGalleries = <?= json_encode($galleries) ?>;
                        const siteBaseUrl = <?= json_encode(BASE_URL) ?>;
                    </script>
                    <div id="productGalleryContainer" style="display:none; gap:8px; margin-top:12px; overflow-x:auto; min-height: 68px;">
                        <!-- Diisi oleh JS -->
                    </div>
                </div>
                
                <!-- Info -->
                <div>
                    <?php if ($product['category_name']): ?>
                        <span class="badge badge-primary" style="margin-bottom: 8px;"><?= htmlspecialchars($product['category_name']) ?></span>
                    <?php endif; ?>
                    
                    <?php 
                    $targetVarId = isset($_GET['var_id']) ? (int)$_GET['var_id'] : 0;
                    $selectedIndex = 0;
                    if ($targetVarId > 0 && !empty($variations)) {
                        foreach ($variations as $i => $v) {
                            if ((int)$v['id'] === $targetVarId) {
                                $selectedIndex = $i;
                                break;
                            }
                        }
                    }
                    $selectedVarId = !empty($variations) ? $variations[$selectedIndex]['id'] : 0;
                    $selectedVarName = !empty($variations) ? $variations[$selectedIndex]['variation_name'] : '';
                    
                    $displayProductName = $product['name'];
                    if (!empty($selectedVarName) && !in_array(strtolower($selectedVarName), ['random', 'default', ''])) {
                        $displayProductName .= ' - ' . $selectedVarName;
                    }
                    ?>
                    <h1 style="font-size: 1.75rem; font-weight: 800; color: var(--gray-900); margin-bottom: 8px;"><?= htmlspecialchars($displayProductName) ?></h1>
                    <p style="display: none; color: var(--gray-500); font-size: 0.875rem; margin-bottom: 16px;">SKU: <?= htmlspecialchars($product['sku'] ?? '-') ?></p>
                    
                    <!-- Variations & Pricing -->
                    <form method="POST" id="productOrderForm">
                        <input type="hidden" name="variation_id" value="<?= $selectedVarId ?>">
                        
                        <!-- Tiered Pricing Display -->
                        <?php $variationTiersData = []; $variationStockData = []; ?>
                        <?php foreach ($variations as $v): ?>
                            <?php 
                            $baseTierPrice = (float)($v['tiers'][0]['selling_price'] ?? 0);
                            $activePromo = getActivePromoDiscount($v['id'], $productId, 1, $isMemberCustomer);
                            $effectivePrice = $baseTierPrice;
                            $hasPromo = false;
                            $promoBadge = '';

                            if ($activePromo) {
                                $hasPromo = true;
                                if ($activePromo['discount_type'] === 'percent') {
                                    $promoBadge = (float)$activePromo['discount_value'] . '% OFF';
                                    $effectivePrice = $baseTierPrice - ($baseTierPrice * (float)$activePromo['discount_value'] / 100);
                                } else {
                                    $promoBadge = '-' . formatRupiah($activePromo['discount_value']);
                                    $effectivePrice = max(0, $baseTierPrice - (float)$activePromo['discount_value']);
                                }
                            } elseif ($priceType === 'Umum' && !empty($product['discount_percent']) && $product['discount_percent'] > 0) {
                                $hasPromo = true;
                                $promoBadge = (int)$product['discount_percent'] . '% OFF';
                                $effectivePrice = $baseTierPrice - ($baseTierPrice * (int)$product['discount_percent'] / 100);
                            }

                            // Cek apakah ada promo eksklusif member yang belum aktif karena user bukan member
                            $memberPromoNotice = null;
                            if (!$isMemberCustomer && !$hasPromo) {
                                $mPromo = getActivePromoDiscount($v['id'], $productId, 1, true);
                                if ($mPromo && !empty($mPromo['member_only'])) {
                                    $memberPromoNotice = $mPromo;
                                }
                            }

                            // Siapkan daftar tier lengkap beserta perbandingan hemat vs harga Ecer
                            $tierItems = [];
                            if (!empty($v['tiers'])) {
                                $ecerTier = $v['tiers'][0];
                                foreach ($v['tiers'] as $t) {
                                    if ((int)$t['min_qty'] === 1 || in_array(strtolower(trim((string)$t['label'])), ['ecer', 'eceran'], true)) {
                                        $ecerTier = $t;
                                        break;
                                    }
                                }
                                $ecerEffectiveUnit = getSellingPrice($v['id'], max(1, (int)$ecerTier['min_qty']), $priceType, $isMemberCustomer);

                                foreach ($v['tiers'] as $t) {
                                    $tMinQty = max(1, (int)$t['min_qty']);
                                    $tEffectiveUnit = getSellingPrice($v['id'], $tMinQty, $priceType, $isMemberCustomer);
                                    $tTotal = $tEffectiveUnit * $tMinQty;
                                    $ecerRefTotal = $ecerEffectiveUnit * $tMinQty;
                                    $hematAmount = max(0, $ecerRefTotal - $tTotal);
                                    $hematPct = ($ecerEffectiveUnit > 0 && $tEffectiveUnit < $ecerEffectiveUnit)
                                        ? (($ecerEffectiveUnit - $tEffectiveUnit) / $ecerEffectiveUnit * 100)
                                        : 0;
                                    $hematPctLabel = '';
                                    if ($hematPct > 0) {
                                        $hematPctLabel = ($hematPct < 1)
                                            ? number_format($hematPct, 1, ',', '.') . '%'
                                            : round($hematPct) . '%';
                                    }
                                    $tierItems[] = [
                                        'label'           => $t['label'],
                                        'min_qty'         => $tMinQty,
                                        'raw_unit'        => (float)$t['selling_price'],
                                        'unit_price'      => $tEffectiveUnit,
                                        'total_price'     => $tTotal,
                                        'ecer_ref_total'  => $ecerRefTotal,
                                        'hemat_amount'    => $hematAmount,
                                        'hemat_pct'       => $hematPct,
                                        'hemat_pct_label' => $hematPctLabel,
                                    ];
                                }
                            }
                            $variationTiersData[(int)$v['id']] = $tierItems;
                            $variationStockData[(int)$v['id']] = (int)$v['stock_qty'];
                            ?>
                            <div class="tier-display" id="tiers-<?= $v['id'] ?>" style="<?= $v['id'] !== $selectedVarId ? 'display:none;' : '' ?> margin-bottom: 16px;">
                                <?php if (!empty($activePromo['is_flash_sale']) && !empty($activePromo['flash_sale_end'])): ?>
                                    <div class="flash-sale-banner">
                                        <div class="flash-sale-title">
                                            <span>⚡</span>
                                            <span>FLASH SALE</span>
                                        </div>
                                        <div class="flash-sale-timer" data-countdown-end="<?= htmlspecialchars(str_replace(' ', 'T', $activePromo['flash_sale_end'])) ?>">
                                            <span>Berakhir dalam</span>
                                            <span class="flash-timer-box js-cd-h">00</span>:
                                            <span class="flash-timer-box js-cd-m">00</span>:
                                            <span class="flash-timer-box js-cd-s">00</span>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($v['tiers'])): ?>
                                    <div style="font-size: 1.75rem; font-weight: 800; color: #ea580c; margin-bottom: 10px; display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px;">
                                        <?php if ($hasPromo): ?>
                                            <span style="font-size: 1.125rem; font-weight: 500; color: #9ca3af; text-decoration: line-through;" id="activeStrikePrice-<?= $v['id'] ?>">
                                                <?= formatRupiah($baseTierPrice) ?>
                                            </span>
                                            <span id="activeUnitPrice-<?= $v['id'] ?>"><?= formatRupiah($effectivePrice) ?></span>
                                            <span style="background: var(--danger); color: #fff; font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 4px; vertical-align: middle;">
                                                <?= $promoBadge ?>
                                            </span>
                                            <?php if ($activePromo && !empty($activePromo['member_only'])): ?>
                                                <span style="background: #4f46e5; color: #fff; font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 4px; vertical-align: middle;">
                                                    ⭐ Diskon Khusus Member
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span id="activeUnitPrice-<?= $v['id'] ?>"><?= formatRupiah($effectivePrice) ?></span>
                                        <?php endif; ?>
                                    </div>

                                    <?php if ($memberPromoNotice): ?>
                                        <div style="background: #eef2ff; border: 1px solid #c7d2fe; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.8125rem; color: #3730a3; display: flex; align-items: center; gap: 8px;">
                                            <span>⭐</span>
                                            <div>
                                                <strong>Diskon Khusus Member:</strong> Dapatkan potongan <?= $memberPromoNotice['discount_type'] === 'percent' ? (float)$memberPromoNotice['discount_value'] . '%' : formatRupiah($memberPromoNotice['discount_value']) ?> untuk produk ini dengan <a href="<?= BASE_URL ?>/login.php" style="color: #4f46e5; text-decoration: underline; font-weight: 600;">login sebagai Member</a>.
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; font-size: 0.875rem; margin-bottom: 14px;">
                                        <span style="color: <?= $v['stock_qty'] > 0 ? 'var(--success)' : 'var(--danger)' ?>; font-weight: 600;">
                                            Stok : <?= number_format((int)$v['stock_qty'], 0, ',', '.') ?>
                                        </span>
                                        <span style="color: var(--gray-400);">|</span>
                                        <span style="color: var(--gray-600); font-weight: 500;">
                                            <strong><?= number_format((int)($v['sold_qty'] ?? 0), 0, ',', '.') ?></strong> Terjual
                                        </span>
                                    </div>
                                    
                                    <?php if (count($tierItems) > 1): ?>
                                        <div class="tier-checklist-section">
                                            <div class="tier-checklist-heading">Beli lebih hemat</div>
                                            <div class="tier-checklist-list" data-var-id="<?= $v['id'] ?>">
                                                <?php foreach ($tierItems as $tIdx => $ti):
                                                    $isOutOfStockTier = ((int)$v['stock_qty'] <= 0 || $ti['min_qty'] > (int)$v['stock_qty']);
                                                    $isDefaultSelected = ($tIdx === 0);
                                                ?>
                                                    <label class="tier-card<?= $isDefaultSelected ? ' selected' : '' ?><?= $isOutOfStockTier ? ' disabled' : '' ?>"
                                                           data-min-qty="<?= $ti['min_qty'] ?>"
                                                           data-unit-price="<?= $ti['unit_price'] ?>"
                                                           data-var-id="<?= $v['id'] ?>"
                                                           onclick="if(event.target.classList.contains('tier-card-radio')) return; selectTierCard(<?= $v['id'] ?>, <?= $ti['min_qty'] ?>, <?= $isOutOfStockTier ? 'true' : 'false' ?>)">
                                                        <input type="radio"
                                                               class="tier-card-radio"
                                                               name="tier_choice_<?= $v['id'] ?>"
                                                               value="<?= $ti['min_qty'] ?>"
                                                               <?= $isDefaultSelected ? 'checked' : '' ?>
                                                               <?= $isOutOfStockTier ? 'disabled' : '' ?>>
                                                        <span class="tier-radio-dot" aria-hidden="true"></span>
                                                        <div class="tier-card-info">
                                                            <div class="tier-card-title-row">
                                                                <span class="tier-card-title"><?= number_format($ti['min_qty'], 0, ',', '.') ?> pcs</span>
                                                                <?php if ($ti['hemat_pct_label'] !== ''): ?>
                                                                    <span class="tier-hemat-badge">HEMAT <?= $ti['hemat_pct_label'] ?></span>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="tier-card-sub">
                                                                <?php if ($ti['hemat_amount'] > 0): ?>
                                                                    <?= formatRupiah($ti['unit_price']) ?> / pcs · Hemat <?= formatRupiah($ti['hemat_amount']) ?>
                                                                <?php elseif ($isOutOfStockTier && (int)$v['stock_qty'] > 0): ?>
                                                                    <?= formatRupiah($ti['unit_price']) ?> / pcs · Stok tersisa <?= number_format((int)$v['stock_qty'], 0, ',', '.') ?> pcs
                                                                <?php else: ?>
                                                                    <?= formatRupiah($ti['unit_price']) ?> / pcs · min. <?= number_format($ti['min_qty'], 0, ',', '.') ?> pcs
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                        <div class="tier-card-prices">
                                                            <div class="tier-card-total"><?= formatRupiah($ti['total_price']) ?></div>
                                                            <?php if ($ti['hemat_amount'] > 0): ?>
                                                                <div class="tier-card-strike"><?= formatRupiah($ti['ecer_ref_total']) ?></div>
                                                            <?php endif; ?>
                                                        </div>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="tier-checklist-note">Potongan otomatis diterapkan di keranjang.</div>
                                        </div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; font-size: 0.875rem; margin-bottom: 16px;">
                                        <span style="color: <?= $v['stock_qty'] > 0 ? 'var(--success)' : 'var(--danger)' ?>; font-weight: 600;">
                                            Stok : <?= number_format((int)$v['stock_qty'], 0, ',', '.') ?>
                                        </span>
                                        <span style="color: var(--gray-400);">|</span>
                                        <span style="color: var(--gray-600); font-weight: 500;">
                                            <strong><?= number_format((int)($v['sold_qty'] ?? 0), 0, ',', '.') ?></strong> Terjual
                                        </span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        
                        <!-- Quantity -->
                        <?php $selectedStockQty = (int)($variations[$selectedIndex]['stock_qty'] ?? 0); ?>
                        <div class="qty-section">
                            <label for="productQty" class="qty-label">Jumlah</label>
                            <div class="qty-stepper">
                                <button type="button" onclick="changeQty(-1)" aria-label="Kurangi jumlah">−</button>
                                <input type="number" name="qty" id="productQty" value="1" min="1" <?= $selectedStockQty > 0 ? 'max="' . $selectedStockQty . '"' : '' ?> oninput="syncTierFromQty()">
                                <button type="button" onclick="changeQty(1)" aria-label="Tambah jumlah">+</button>
                            </div>
                        </div>
                        
                        <div class="product-action-buttons">
                            <button type="submit" name="action" value="add_to_cart" id="btnAddToCart" class="btn-shop-action btn-shop-cart" <?= $selectedStockQty <= 0 ? 'disabled' : '' ?>>
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
                                Masukkan Keranjang
                            </button>
                            <button type="submit" name="action" value="buy_now" id="btnBuyNow" class="btn-shop-action btn-shop-buy" <?= $selectedStockQty <= 0 ? 'disabled' : '' ?>>
                                Beli Sekarang
                            </button>
                        </div>
                    </form>
                    
                    <?php if ($product['description']): ?>
                        <div style="margin-top: 32px; border-top: 1px solid var(--gray-200); padding-top: 24px;">
                            <h3 style="font-size: 1.125rem; font-weight: 700; color: var(--gray-900); margin-bottom: 12px;">Deskripsi Produk</h3>
                            <div class="product-description-text" style="color: var(--gray-700);">
                                <?= nl2br(htmlspecialchars($product['description'])) ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- Footer -->
        <footer class="shop-footer">
            <div class="shop-footer-inner" style="justify-content: flex-start;">
                <div class="footer-col-navs">
                    <div class="footer-col-nav">
                        <h4>Bantuan</h4>
                        <p><a href="https://chat.whatsapp.com/IbXnIRYyUBt5rcrWaGHopb">Join Reseller</a></p>
                        <p><a href="<?= BASE_URL ?>/shop/category.php">Semua Produk</a></p>
                        <p><a href="<?= BASE_URL ?>/shop/cart.php">Keranjang</a></p>
                    </div>
                    <div class="footer-col-nav">
                        <h4>Akun</h4>
                        <p><a href="<?= BASE_URL ?>/login.php">Login</a></p>
                        <p><a href="<?= BASE_URL ?>/shop/account/orders.php">Pesanan Saya</a></p>
                        <p><a href="<?= BASE_URL ?>/shop/account/profile.php">Profil</a></p>
                    </div>
                </div>
            </div>
            <div class="shop-footer-bottom footer-bottom-flex" style="display: flex; align-items: center; justify-content: space-between;">
                <div class="footer-copyright">
                    &copy; <?= date('Y') ?> v<?= APP_VERSION ?>
                </div>
                <div class="footer-socials" style="display: flex; gap: 10px;">
                    <a href="https://wa.me/6281511481192" target="_blank" class="social-icon social-wa">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>
                    </a>
                    <a href="https://www.instagram.com/sarungsantripasuruan?igsh=MW80OTd0dGdmd2F3MQ==" target="_blank" class="social-icon social-ig">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line></svg>
                    </a>
                    <a href="https://www.tiktok.com/@sarungsantristore?_r=1&_t=ZS-98sm4Pbr4Z2" target="_blank" class="social-icon social-tiktok">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 12a4 4 0 1 0 4 4V4a5 5 0 0 0 5 5"></path></svg>
                    </a>
                </div>
            </div>
        </footer>
    </div>
    
    <div class="toast-container" id="toastContainer"></div>
    <script src="<?= ASSETS_URL ?>/js/app.js"></script>
    <script>
    const variationTiersMap = <?= json_encode($variationTiersData ?? []) ?>;
    const variationStockMap = <?= json_encode($variationStockData ?? []) ?>;

    function formatIdr(num) {
        return 'Rp ' + Math.round(num).toLocaleString('id-ID');
    }

    function getActiveVarId() {
        const varInput = document.querySelector('input[name="variation_id"]');
        return varInput ? parseInt(varInput.value || '0', 10) : 0;
    }

    function selectTierCard(varId, minQty, isDisabled) {
        if (isDisabled) return;
        const input = document.getElementById('productQty');
        if (input) {
            input.value = Math.max(1, parseInt(minQty || 1, 10));
        }
        syncTierFromQty(varId);
    }

    function syncTierFromQty(overrideVarId) {
        const varId = overrideVarId || getActiveVarId();
        const input = document.getElementById('productQty');
        if (!input) return;

        let qty = parseInt(input.value || '1', 10);
        if (isNaN(qty) || qty < 1) qty = 1;

        const maxStock = parseInt(variationStockMap[varId] ?? 0, 10);
        if (maxStock > 0 && qty > maxStock) {
            qty = maxStock;
            input.value = qty;
        }

        const tiers = variationTiersMap[varId] || [];
        let activeTier = tiers[0] || null;
        for (const t of tiers) {
            if (qty >= parseInt(t.min_qty, 10)) {
                activeTier = t;
            }
        }

        const listEl = document.querySelector(`.tier-checklist-list[data-var-id="${varId}"]`);
        if (listEl && activeTier) {
            listEl.querySelectorAll('.tier-card').forEach(card => {
                const cardQty = parseInt(card.getAttribute('data-min-qty') || '1', 10);
                const isMatch = (cardQty === parseInt(activeTier.min_qty, 10));
                card.classList.toggle('selected', isMatch);
                const radio = card.querySelector('.tier-card-radio');
                if (radio) radio.checked = isMatch;
            });
        }

        const priceEl = document.getElementById('activeUnitPrice-' + varId);
        if (priceEl && activeTier) {
            priceEl.textContent = formatIdr(activeTier.unit_price);
        }
        const strikeEl = document.getElementById('activeStrikePrice-' + varId);
        if (strikeEl && activeTier) {
            if (activeTier.raw_unit > activeTier.unit_price) {
                strikeEl.textContent = formatIdr(activeTier.raw_unit);
                strikeEl.style.display = '';
            } else {
                strikeEl.style.display = 'none';
            }
        }
    }

    function changeQty(delta) {
        const input = document.getElementById('productQty');
        const varId = getActiveVarId();
        const maxStock = parseInt(variationStockMap[varId] ?? 0, 10);
        let nextVal = Math.max(1, parseInt(input.value || 1, 10) + delta);
        if (maxStock > 0 && nextVal > maxStock) {
            nextVal = maxStock;
        }
        input.value = nextVal;
        syncTierFromQty(varId);
    }
    
    function showTiers(varId) {
        document.querySelectorAll('.tier-display').forEach(el => el.style.display = 'none');
        const tierEl = document.getElementById('tiers-' + varId);
        if (tierEl) tierEl.style.display = '';
        
        // Highlight selected variant button
        document.querySelectorAll('.var-btn').forEach(btn => btn.style.borderColor = 'var(--border-color)');
        if (event && event.target && event.target.closest('label')) {
            event.target.closest('label').querySelector('.var-btn').style.borderColor = 'var(--primary-500)';
        }

        const stock = parseInt(variationStockMap[varId] ?? 0, 10);
        const qtyInput = document.getElementById('productQty');
        if (qtyInput) {
            if (stock > 0) qtyInput.setAttribute('max', stock);
            else qtyInput.removeAttribute('max');
        }
        ['btnAddToCart', 'btnBuyNow'].forEach(btnId => {
            const btn = document.getElementById(btnId);
            if (btn) btn.disabled = (stock <= 0);
        });
        syncTierFromQty(varId);
        
        // Update gallery
        renderGallery(varId);
    }
    
    let currentImgs = [];
    
    function renderGallery(varId) {
        const container = document.getElementById('productGalleryContainer');
        const mainImgDiv = document.getElementById('productMainImage');
        if (!container || typeof productGalleries === 'undefined') return;
        
        currentImgs = productGalleries[varId] || productGalleries[0] || [];
        
        if (currentImgs.length > 0) {
            let sliderHTML = `<img src="${siteBaseUrl}/${currentImgs[0]}" loading="lazy" decoding="async" style="width:100%; height:100%; object-fit: contain;" id="productImg" data-index="0">`;
            
            if (currentImgs.length > 1) {
                sliderHTML += `
                    <button type="button" onclick="slideImage(-1)" style="position:absolute; left:16px; top:50%; transform:translateY(-50%); background:rgba(255,255,255,0.8); border:none; width:40px; height:40px; border-radius:50%; cursor:pointer; display:flex; align-items:center; justify-content:center; box-shadow:0 2px 8px rgba(0,0,0,0.1); z-index:10; transition:background 0.2s;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--gray-700)" stroke-width="2"><polyline points="15 18 9 12 15 6"/></svg>
                    </button>
                    <button type="button" onclick="slideImage(1)" style="position:absolute; right:16px; top:50%; transform:translateY(-50%); background:rgba(255,255,255,0.8); border:none; width:40px; height:40px; border-radius:50%; cursor:pointer; display:flex; align-items:center; justify-content:center; box-shadow:0 2px 8px rgba(0,0,0,0.1); z-index:10; transition:background 0.2s;">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="var(--gray-700)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
                    </button>
                `;
            }
            mainImgDiv.innerHTML = sliderHTML;
            
            if (currentImgs.length > 1) {
                let html = '';
                currentImgs.forEach((img, index) => {
                    let border = index === 0 ? 'var(--primary-600)' : 'var(--border-color)';
                    html += `<img src="${siteBaseUrl}/${img}" class="thumb-img" loading="lazy" decoding="async" data-index="${index}" style="width:64px; height:64px; object-fit:cover; border-radius:8px; cursor:pointer; border:2px solid ${border}; transition:border-color 0.2s;" 
                        onclick="setMainImage(${index})" onmouseover="setMainImage(${index})">`;
                });
                container.innerHTML = html;
            } else {
                container.innerHTML = '';
            }
        }
    }

    function setMainImage(index) {
        if (index < 0) index = currentImgs.length - 1;
        if (index >= currentImgs.length) index = 0;
        
        const mainImg = document.getElementById('productImg');
        if (mainImg && currentImgs[index]) {
            mainImg.src = siteBaseUrl + '/' + currentImgs[index];
            mainImg.setAttribute('data-index', index);
            
            document.querySelectorAll('.thumb-img').forEach(el => {
                if (parseInt(el.getAttribute('data-index')) === index) {
                    el.style.borderColor = 'var(--primary-600)';
                } else {
                    el.style.borderColor = 'var(--border-color)';
                }
            });
        }
    }
    
    function slideImage(direction) {
        const mainImg = document.getElementById('productImg');
        if (mainImg) {
            let currentIndex = parseInt(mainImg.getAttribute('data-index') || 0);
            setMainImage(currentIndex + direction);
        }
    }
    
    let autoSlideInterval;
    
    function startAutoSlide() {
        if (!autoSlideInterval && currentImgs.length > 1) {
            autoSlideInterval = setInterval(() => {
                slideImage(1);
            }, 3000);
        }
    }
    
    function stopAutoSlide() {
        if (autoSlideInterval) {
            clearInterval(autoSlideInterval);
            autoSlideInterval = null;
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        let varInput = document.querySelector('input[name="variation_id"]');
        let activeVarId = varInput ? varInput.value : 0;
        
        renderGallery(activeVarId);
        
        // Show correct tier
        document.querySelectorAll('.tier-display').forEach(el => el.style.display = 'none');
        const tierEl = document.getElementById('tiers-' + activeVarId);
        if (tierEl) tierEl.style.display = '';
        
        // Auto-slide setup
        const galleryParent = document.querySelector('.product-detail-grid > div:first-child');
        if (galleryParent) {
            galleryParent.addEventListener('mouseenter', stopAutoSlide);
            galleryParent.addEventListener('mouseleave', startAutoSlide);
        }
        startAutoSlide();

        // Flash sale countdown timers
        function updateFlashCountdowns() {
            const now = Date.now();
            document.querySelectorAll('[data-countdown-end]').forEach(el => {
                const endStr = el.getAttribute('data-countdown-end');
                const endMs = new Date(endStr).getTime();
                if (isNaN(endMs)) return;
                let diff = Math.max(0, Math.floor((endMs - now) / 1000));
                const h = Math.floor(diff / 3600);
                diff %= 3600;
                const m = Math.floor(diff / 60);
                const s = diff % 60;
                const hEl = el.querySelector('.js-cd-h');
                const mEl = el.querySelector('.js-cd-m');
                const sEl = el.querySelector('.js-cd-s');
                if (hEl) hEl.textContent = String(h).padStart(2, '0');
                if (mEl) mEl.textContent = String(m).padStart(2, '0');
                if (sEl) sEl.textContent = String(s).padStart(2, '0');
            });
        }
        updateFlashCountdowns();
        setInterval(updateFlashCountdowns, 1000);
    });
    
    </script>
</body>
</html>
