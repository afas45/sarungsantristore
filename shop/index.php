<?php
/**
 * Kasir Ibtidaiyah - E-Commerce: Halaman Utama Toko Online
 */
require_once __DIR__ . '/../config/app.php';

$db = Database::conn();

$priceType = $_SESSION['price_type_name'] ?? 'Umum';

$isMemberCustomer = false;
$custMemberInfo = null;
if (isLoggedIn() && isCustomer() && isset($_SESSION['customer_id'])) {
    $custMemberInfo = getCustomerMembership((int)$_SESSION['customer_id']);
    $isMemberCustomer = ($custMemberInfo && !empty($custMemberInfo['is_member']));
}

$activeBanners = [];
for ($i = 1; $i <= 7; $i++) {
    $b = getSetting('banner' . $i . '_image', '');
    if (!empty($b)) {
        $activeBanners[] = $b;
    }
}
if (empty($activeBanners)) {
    $activeBanners[] = 'assets/img/hero_sarung.jpg';
}

$stmtCat = $db->prepare("
    SELECT c.* 
    FROM categories c 
    WHERE c.online_visibility = 1 
    AND c.parent_id IS NULL
    AND (
        EXISTS (
            SELECT 1 FROM products p
            WHERE p.category_id = c.id 
            AND p.is_active = 1 
            AND p.online_visibility = 'show'
            AND EXISTS (
                SELECT 1 FROM product_prices pp
                JOIN price_types pt ON pp.price_type_id = pt.id
                WHERE pp.product_id = p.id AND pt.name = ?
            )
        )
        OR EXISTS (
            SELECT 1 FROM categories subc 
            JOIN products p2 ON p2.category_id = subc.id
            WHERE subc.parent_id = c.id
            AND p2.is_active = 1 
            AND p2.online_visibility = 'show'
            AND EXISTS (
                SELECT 1 FROM product_prices pp2
                JOIN price_types pt2 ON pp2.price_type_id = pt2.id
                WHERE pp2.product_id = p2.id AND pt2.name = ?
            )
        )
    )
    ORDER BY c.sort_order, c.name
");
$stmtCat->execute([$priceType, $priceType]);
$categories = $stmtCat->fetchAll();

// Determine price type based on login session
// $priceType already set above

$soldProductSql = shopSoldQtySubquery('product');
$soldVarSql     = shopSoldQtySubquery('variation');

// Fetch featured products
ensureWarehouseSchema($db);
$mpLocMap = getLocationMap($db);
$mpWhId = (int)($mpLocMap['WAREHOUSE'] ?? 0);
$mpShId = (int)($mpLocMap['STORE_SHELF'] ?? 0);

$featuredProducts = $db->query("
    SELECT
        p.id, p.name, p.image AS prod_image, p.image2 AS prod_image2, p.is_featured, p.created_at, p.discount_percent,
        c.name AS category_name,
        (SELECT GREATEST(0, COALESCE(SUM(ib.quantity - ib.reserved_ecommerce_qty), 0)) FROM inventory_balances ib JOIN product_variations pv_st ON pv_st.id = ib.product_variation_id WHERE pv_st.product_id = p.id AND (pv_st.is_active = 1 OR pv_st.is_active IS NULL) AND ib.location_id IN ($mpWhId, $mpShId)) AS stock_qty,
        {$soldProductSql} AS sold_qty,
        COALESCE(
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = '$priceType' LIMIT 1),
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1),
            p.base_price
        ) AS price,
        (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1) AS umum_price
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.is_active = 1 AND p.is_featured = 1 AND p.online_visibility = 'show'
    AND (p.category_id IS NULL OR c.online_visibility = 1)
    AND EXISTS (SELECT 1 FROM product_variations WHERE product_id = p.id AND (is_active = 1 OR is_active IS NULL))
    ORDER BY p.created_at DESC
    LIMIT 24
")->fetchAll();

// Fetch latest products
$latestProducts = $db->query("
    SELECT
        p.id, p.name, p.category_id, p.image AS prod_image, p.image2 AS prod_image2, p.created_at, p.discount_percent,
        c.name AS category_name,
        (SELECT GREATEST(0, COALESCE(SUM(ib.quantity - ib.reserved_ecommerce_qty), 0)) FROM inventory_balances ib JOIN product_variations pv_st ON pv_st.id = ib.product_variation_id WHERE pv_st.product_id = p.id AND (pv_st.is_active = 1 OR pv_st.is_active IS NULL) AND ib.location_id IN ($mpWhId, $mpShId)) AS stock_qty,
        {$soldProductSql} AS sold_qty,
        COALESCE(
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = '$priceType' LIMIT 1),
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1),
            p.base_price
        ) AS price,
        (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1) AS umum_price
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.is_active = 1 AND p.online_visibility = 'show'
    AND (p.category_id IS NULL OR c.online_visibility = 1)
    AND EXISTS (SELECT 1 FROM product_variations WHERE product_id = p.id AND (is_active = 1 OR is_active IS NULL))
    ORDER BY p.created_at DESC
    LIMIT 18
")->fetchAll();

// Fetch best selling products
$bestSellingProducts = $db->query("
    SELECT
        p.id, p.name, p.category_id, p.image AS prod_image, p.image2 AS prod_image2, p.created_at, p.discount_percent,
        c.name AS category_name,
        pv.id AS var_id, pv.variation_name,
        GREATEST(0, COALESCE((SELECT SUM(ib.quantity - ib.reserved_ecommerce_qty) FROM inventory_balances ib WHERE ib.product_variation_id = pv.id AND ib.location_id IN ($mpWhId, $mpShId)), pv.stock_qty, 0)) AS stock_qty,
        pv.image AS var_image, pv.image2 AS var_image2,
        COALESCE(
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = '$priceType' LIMIT 1),
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1),
            p.base_price
        ) AS price,
        (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1) AS umum_price,
        {$soldVarSql} AS sold_qty
    FROM product_variations pv
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    WHERE p.is_active = 1 AND (pv.is_active = 1 OR pv.is_active IS NULL) AND p.online_visibility = 'show' AND p.is_best_seller = 1
    AND (p.category_id IS NULL OR c.online_visibility = 1)
    AND GREATEST(0, COALESCE((SELECT SUM(ib.quantity - ib.reserved_ecommerce_qty) FROM inventory_balances ib WHERE ib.product_variation_id = pv.id AND ib.location_id IN ($mpWhId, $mpShId)), pv.stock_qty, 0)) > 0
    ORDER BY sold_qty DESC, p.created_at DESC
    LIMIT 10
")->fetchAll();


// Fetch active Flash Sale products
$flashSaleProducts = getActiveFlashSaleProducts($db, $priceType, $isMemberCustomer, 12);
$flashSaleEnds = array_values(array_filter(array_column($flashSaleProducts, 'flash_sale_end')));
$nearestFlashEnd = !empty($flashSaleEnds) ? min($flashSaleEnds) : null;

// Active vouchers for homepage display
$todayDate = date('Y-m-d');
$activeVouchers = $db->query("
    SELECT * FROM vouchers 
    WHERE is_active = 1 
      AND (start_date IS NULL OR start_date <= '$todayDate')
      AND (end_date IS NULL OR end_date >= '$todayDate')
      AND (total_quota IS NULL OR total_quota = 0 OR used_count < total_quota)
    ORDER BY member_only ASC, discount_value DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

// Cart count from session
$cartCount = 0;
if (isset($_SESSION['shop_cart'])) {
    $cartCount = array_sum(array_column($_SESSION['shop_cart'], 'qty'));
}

$storeName = APP_NAME;

// Function to get better category icons based on name
function getCategoryIcon($name) {
    $lower = strtolower(trim($name));
    $icons = [
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.38 3.46L16 2a8.59 8.59 0 0 1-8 0L3.62 3.46a2 2 0 0 0-1.34 2.23l.58 3.47a1 1 0 0 0 .99.84H6v10c0 1.1.9 2 2 2h8a2 2 0 0 0 2-2V10h2.15a1 1 0 0 0 .99-.84l.58-3.47a2 2 0 0 0-1.34-2.23z"/></svg>',
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>',
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>',
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><line x1="20" y1="4" x2="8.12" y2="15.88"/><line x1="14.47" y1="14.48" x2="20" y2="20"/><line x1="8.12" y1="8.12" x2="12" y2="12"/></svg>',
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="7"/><polyline points="12 9 12 12 13.5 13.5"/><path d="M16.51 17.35l-.35 3.83a2 2 0 0 1-2 1.82H9.83a2 2 0 0 1-2-1.82l-.35-3.83m.01-10.7l.35-3.83A2 2 0 0 1 9.83 1h4.35a2 2 0 0 1 2 1.82l.35 3.83"/></svg>',
        '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 3h12l4 6-10 13L2 9Z"/><path d="M11 3 8 9l4 13"/><path d="M13 3l3 6-4 13"/></svg>'
    ];
    // Pastikan icon statis berdasarkan nama
    return $icons[abs(crc32($lower)) % count($icons)];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?= $storeName ?> - Belanja online mudah dan terpercaya">
    <meta name="base-url" content="<?= BASE_URL ?>">
    <title><?= $storeName ?> - Toko Online</title>
    
    <?php
    $favicon = ASSETS_URL . '/img/logo_header.png';
    ?>
    <link rel="icon" type="image/png" href="<?= $favicon ?>">
    
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/main.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/ecommerce.css?v=<?= APP_VERSION ?>">
</head>
<body>
    <div class="shop-layout">
        <!-- Navbar Mobile-First -->
        <?php include INCLUDES_PATH . '/shop_navbar.php'; ?>
        
        <!-- Main Content -->
        <div class="shop-content">
            <?= renderFlashMessage() ?>
            
            <style>
                /* === Premium E-Commerce Layout & Components === */
                .shop-layout {
                    background: #f8fafc !important;
                }

                /* Hero Slider Wrapper */
                .hero-slider-wrapper {
                    border-radius: 16px;
                    overflow: hidden;
                    margin-bottom: 0;
                    box-shadow: 0 4px 20px rgba(0,0,0,0.06);
                }

                /* Feature Bar - Clean Elevated 1-Row Slide */
                .feature-bar {
                    display: flex;
                    flex-wrap: nowrap;
                    gap: 12px;
                    margin: 20px 0 28px;
                    background: transparent;
                    border: none;
                    padding: 2px 2px 6px;
                    overflow-x: auto;
                    scrollbar-width: none;
                    scroll-snap-type: x mandatory;
                    -webkit-overflow-scrolling: touch;
                }
                .feature-bar::-webkit-scrollbar {
                    display: none;
                }
                .feature-bar-item {
                    flex: 1 1 0;
                    min-width: 215px;
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    padding: 16px;
                    background: #ffffff;
                    border: 1px solid rgba(226, 232, 240, 0.85);
                    border-radius: 14px;
                    box-shadow: 0 2px 10px rgba(0,0,0,0.03);
                    transition: all 0.25s ease;
                    scroll-snap-align: start;
                }
                .feature-bar-item:hover {
                    transform: translateY(-2px);
                    box-shadow: 0 8px 20px rgba(0,0,0,0.06);
                    border-color: #cbd5e1;
                }
                .feature-bar-icon-wrap {
                    width: 44px;
                    height: 44px;
                    border-radius: 12px;
                    background: linear-gradient(135deg, #f0fdf4, #dcfce7);
                    color: #15803d;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                }
                .feature-bar-item:nth-child(2) .feature-bar-icon-wrap {
                    background: linear-gradient(135deg, #eff6ff, #dbeafe);
                    color: #2563eb;
                }
                .feature-bar-item:nth-child(3) .feature-bar-icon-wrap {
                    background: linear-gradient(135deg, #fefce8, #fef08a);
                    color: #ca8a04;
                }
                .feature-bar-item:nth-child(4) .feature-bar-icon-wrap {
                    background: linear-gradient(135deg, #faf5ff, #f3e8ff);
                    color: #9333ea;
                }
                .feature-bar-item strong {
                    display: block;
                    font-size: 0.8125rem;
                    color: #0f172a;
                    font-weight: 700;
                    line-height: 1.3;
                }
                .feature-bar-item span {
                    font-size: 0.72rem;
                    color: #64748b;
                    line-height: 1.3;
                }

                /* Section Header */
                .section-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    margin: 28px 0 16px;
                }
                .section-header h2 {
                    font-size: 1.0625rem;
                    font-weight: 800;
                    letter-spacing: -0.01em;
                    color: #0f172a;
                    display: flex;
                    align-items: center;
                    gap: 10px;
                    margin: 0;
                }
                .section-header-icon {
                    width: 32px;
                    height: 32px;
                    border-radius: 8px;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                }
                .section-header .see-all-link {
                    font-size: 0.78rem;
                    font-weight: 700;
                    color: #0f766e;
                    background: #f1f5f9;
                    padding: 6px 14px;
                    border-radius: 20px;
                    text-decoration: none;
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    transition: all 0.2s;
                }
                .section-header .see-all-link:hover {
                    background: #e2e8f0;
                    color: #115e59;
                    transform: translateX(2px);
                }

                /* Circular Category */
                .cat-circle-grid {
                    display: flex;
                    gap: 16px;
                    overflow-x: auto;
                    padding: 4px 2px 14px;
                    scrollbar-width: none;
                    margin-bottom: 24px;
                    scroll-snap-type: x mandatory;
                    -webkit-overflow-scrolling: touch;
                }
                .cat-circle-grid::-webkit-scrollbar { display: none; }
                .cat-circle-item {
                    flex: 0 0 auto;
                    display: flex;
                    flex-direction: column;
                    align-items: center;
                    gap: 8px;
                    text-decoration: none;
                    color: #334155;
                    min-width: 84px;
                    scroll-snap-align: start;
                    transition: transform 0.2s ease;
                }
                .cat-circle-item:hover {
                    transform: translateY(-3px);
                }
                .cat-circle-img {
                    width: 76px;
                    height: 76px;
                    border-radius: 50%;
                    overflow: hidden;
                    background: #ffffff;
                    border: 2px solid #e2e8f0;
                    box-shadow: 0 4px 14px rgba(0,0,0,0.05);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    transition: all 0.25s ease;
                }
                .cat-circle-img img {
                    width: 100%;
                    height: 100%;
                    object-fit: cover;
                    transition: transform 0.3s;
                }
                .cat-circle-item:hover .cat-circle-img {
                    border-color: #0f766e;
                    box-shadow: 0 6px 20px rgba(15, 118, 110, 0.2);
                }
                .cat-circle-item:hover .cat-circle-img img {
                    transform: scale(1.08);
                }
                .cat-circle-name {
                    font-size: 0.72rem;
                    font-weight: 700;
                    text-align: center;
                    text-transform: uppercase;
                    letter-spacing: 0.04em;
                    white-space: nowrap;
                    color: #1e293b;
                }

                /* Promo Banners */
                .promo-banners { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin: 28px 0; }
                .promo-banner { border-radius: 14px; overflow: hidden; position: relative; min-height: 180px; background-size: cover; background-position: center; box-shadow: 0 4px 16px rgba(0,0,0,0.06); transition: transform 0.25s ease; }
                .promo-banner:hover { transform: translateY(-2px); }
                .promo-banner a { display: block; width: 100%; height: 100%; min-height: 180px; }

                /* Voucher Cards - Luxury Ticket Style */
                .voucher-grid {
                    display: grid;
                    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
                    gap: 16px;
                    margin-bottom: 28px;
                }
                .voucher-card {
                    display: flex;
                    border-radius: 14px;
                    overflow: hidden;
                    background: #fff;
                    box-shadow: 0 4px 16px rgba(0,0,0,0.05);
                    border: 1px solid #e2e8f0;
                    position: relative;
                    transition: all 0.22s ease;
                }
                .voucher-card:hover {
                    transform: translateY(-3px);
                    box-shadow: 0 10px 24px rgba(0,0,0,0.09);
                    border-color: #cbd5e1;
                }
                .voucher-left {
                    background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
                    color: #fff;
                    display: flex;
                    flex-direction: column;
                    align-items: center;
                    justify-content: center;
                    padding: 16px 18px;
                    min-width: 105px;
                    text-align: center;
                    position: relative;
                }
                .voucher-left::after {
                    content: '';
                    position: absolute;
                    right: -8px;
                    top: 50%;
                    transform: translateY(-50%);
                    width: 16px;
                    height: 16px;
                    background: #fff;
                    border-radius: 50%;
                    box-shadow: inset 2px 0 4px rgba(0,0,0,0.08);
                    z-index: 2;
                }
                .voucher-left::before {
                    content: '';
                    position: absolute;
                    right: -1px;
                    top: 8px;
                    bottom: 8px;
                    border-right: 1.5px dashed rgba(255,255,255,0.4);
                }
                .voucher-member .voucher-left {
                    background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%);
                }
                .voucher-discount-label {
                    font-size: 0.625rem;
                    font-weight: 800;
                    letter-spacing: 1.5px;
                    text-transform: uppercase;
                    opacity: 0.9;
                    margin-bottom: 2px;
                }
                .voucher-discount-value {
                    font-size: 1.35rem;
                    font-weight: 800;
                    line-height: 1.1;
                    text-shadow: 0 1px 2px rgba(0,0,0,0.15);
                }
                .voucher-member-badge {
                    display: inline-block;
                    margin-top: 6px;
                    background: rgba(255,255,255,0.25);
                    backdrop-filter: blur(4px);
                    padding: 2px 8px;
                    border-radius: 20px;
                    font-size: 0.6rem;
                    font-weight: 700;
                    letter-spacing: 0.5px;
                    text-transform: uppercase;
                }
                .voucher-right {
                    flex: 1;
                    padding: 14px 16px 14px 22px;
                    display: flex;
                    flex-direction: column;
                    justify-content: center;
                    min-width: 0;
                }
                .voucher-name {
                    font-size: 0.875rem;
                    font-weight: 700;
                    color: #0f172a;
                    margin-bottom: 4px;
                    line-height: 1.3;
                    white-space: nowrap;
                    overflow: hidden;
                    text-overflow: ellipsis;
                }
                .voucher-info {
                    font-size: 0.72rem;
                    color: #64748b;
                    line-height: 1.4;
                }
                .voucher-expiry {
                    color: #e11d48;
                    font-weight: 600;
                }
                .voucher-code-row {
                    display: flex;
                    align-items: center;
                    gap: 8px;
                    margin-top: 10px;
                }
                .voucher-code-text {
                    background: #f8fafc;
                    border: 1.5px dashed #cbd5e1;
                    border-radius: 8px;
                    padding: 4px 10px;
                    font-size: 0.8rem;
                    font-weight: 800;
                    color: #0f172a;
                    letter-spacing: 1px;
                    font-family: monospace;
                }
                .voucher-copy-btn {
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    background: #f0fdf4;
                    border: 1.5px solid #86efac;
                    color: #15803d;
                    padding: 4px 12px;
                    border-radius: 8px;
                    font-size: 0.72rem;
                    font-weight: 700;
                    cursor: pointer;
                    transition: all 0.15s ease;
                    white-space: nowrap;
                }
                .voucher-copy-btn:hover {
                    background: #dcfce7;
                    border-color: #22c55e;
                    transform: translateY(-1px);
                }
                .voucher-copy-btn.copied {
                    background: #15803d;
                    border-color: #15803d;
                    color: #fff;
                }

                /* Product Cards - Elevated Boutique Standard */
                .shop-product-card {
                    background: #ffffff;
                    border-radius: 16px;
                    border: 1px solid rgba(226, 232, 240, 0.85);
                    box-shadow: 0 2px 8px rgba(0,0,0,0.03);
                    overflow: hidden;
                    transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
                    text-decoration: none;
                    color: inherit;
                    display: flex;
                    flex-direction: column;
                }
                .shop-product-card:hover {
                    box-shadow: 0 12px 28px -4px rgba(0,0,0,0.1), 0 4px 10px -2px rgba(0,0,0,0.04);
                    transform: translateY(-4px);
                    border-color: #cbd5e1;
                }
                .shop-product-card .product-image {
                    aspect-ratio: 1 / 1;
                    background: #f8fafc;
                    overflow: hidden;
                    position: relative;
                }
                .shop-product-card .product-image img {
                    width: 100%;
                    height: 100%;
                    object-fit: cover;
                    transition: transform 0.4s cubic-bezier(0.16, 1, 0.3, 1);
                }
                .shop-product-card:hover .product-image img {
                    transform: scale(1.05);
                }
                .shop-product-card .discount-badge {
                    position: absolute;
                    top: 10px;
                    left: 10px;
                    background: linear-gradient(135deg, #e11d48, #be123c);
                    color: #fff;
                    padding: 3px 8px;
                    font-weight: 800;
                    font-size: 0.6875rem;
                    border-radius: 6px;
                    z-index: 10;
                    box-shadow: 0 2px 8px rgba(225, 29, 72, 0.35);
                    letter-spacing: 0.5px;
                }
                .shop-product-card .product-image .out-of-stock-overlay {
                    position: absolute;
                    inset: 0;
                    background: rgba(0, 0, 0, 0.28);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    z-index: 10;
                }
                .shop-product-card .product-image .out-of-stock-overlay span {
                    background: rgba(15, 23, 42, 0.82);
                    color: #ffffff;
                    font-weight: 800;
                    font-size: 0.75rem;
                    padding: 5px 12px;
                    border-radius: 999px;
                    text-transform: uppercase;
                    letter-spacing: 0.08em;
                    border: 1px solid rgba(255, 255, 255, 0.35);
                    box-shadow: 0 4px 12px rgba(0,0,0,0.25);
                }
                .shop-product-card .buy-now-btn {
                    position: absolute;
                    bottom: 12px;
                    left: 50%;
                    transform: translateX(-50%) translateY(20px);
                    opacity: 0;
                    background: linear-gradient(135deg, #f97316, #ea580c);
                    color: #ffffff;
                    padding: 7px 18px;
                    border-radius: 24px;
                    font-size: 0.78rem;
                    font-weight: 700;
                    white-space: nowrap;
                    box-shadow: 0 4px 14px rgba(234, 88, 12, 0.38);
                    transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
                    z-index: 10;
                }
                .shop-product-card:hover .buy-now-btn {
                    transform: translateX(-50%) translateY(0);
                    opacity: 1;
                }
                .shop-product-card .buy-now-btn:hover {
                    background: linear-gradient(135deg, #ea580c, #c2410c);
                    box-shadow: 0 6px 18px rgba(234, 88, 12, 0.45);
                }
                .shop-product-card .product-details {
                    padding: 12px 14px 14px;
                    display: flex;
                    flex-direction: column;
                    flex: 1;
                }
                .shop-product-card .product-category {
                    font-size: 0.65rem;
                    font-weight: 700;
                    text-transform: uppercase;
                    letter-spacing: 0.05em;
                    color: #64748b;
                    margin-bottom: 4px;
                }
                .shop-product-card .product-name {
                    font-size: 0.875rem;
                    font-weight: 600;
                    color: #0f172a;
                    line-height: 1.35;
                    margin: 0 0 8px;
                    display: -webkit-box;
                    -webkit-line-clamp: 2;
                    -webkit-box-orient: vertical;
                    overflow: hidden;
                }
                .shop-product-card .product-price {
                    margin-top: auto;
                    display: flex;
                    flex-direction: column;
                    gap: 2px;
                }
                .shop-product-card .product-price span {
                    font-size: 1.05rem;
                    font-weight: 800;
                    color: #ea580c !important;
                }
                .shop-product-card .product-stock {
                    font-size: 0.6875rem;
                    color: #64748b;
                    margin-top: 4px;
                }

                /* Horizontal product row */
                .shop-product-row {
                    display: flex;
                    gap: 16px;
                    overflow-x: auto;
                    padding-bottom: 12px;
                    scrollbar-width: thin;
                    scrollbar-color: #cbd5e1 transparent;
                    -webkit-overflow-scrolling: touch;
                    scroll-snap-type: x mandatory;
                    margin-bottom: 24px;
                }
                .shop-product-row::-webkit-scrollbar { height: 4px; }
                .shop-product-row::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }

                /* Flash Sale Section */
                .flash-sale-section {
                    background: linear-gradient(135deg, #fff7ed 0%, #fef2f2 100%);
                    border: 1.5px solid #fed7aa;
                    border-radius: 18px;
                    padding: 18px 18px 10px;
                    margin: 24px 0 28px;
                }
                .flash-sale-header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    gap: 12px;
                    flex-wrap: wrap;
                    margin-bottom: 14px;
                }
                .flash-sale-brand {
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    flex-wrap: wrap;
                }
                .flash-sale-badge-title {
                    display: inline-flex;
                    align-items: center;
                    gap: 6px;
                    font-size: 1.125rem;
                    font-weight: 900;
                    color: #dc2626;
                    letter-spacing: -0.01em;
                }
                .flash-countdown-wrap {
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    font-size: 0.78rem;
                    font-weight: 700;
                    color: #7c2d12;
                }
                .flash-cd-box {
                    background: #111827;
                    color: #ffffff;
                    padding: 3px 7px;
                    border-radius: 6px;
                    font-family: monospace;
                    font-size: 0.82rem;
                    min-width: 28px;
                    text-align: center;
                }
                .flash-badge-pill {
                    position: absolute;
                    bottom: 8px;
                    left: 8px;
                    z-index: 3;
                    background: linear-gradient(135deg, #f97316, #dc2626);
                    color: #fff;
                    font-size: 0.65rem;
                    font-weight: 800;
                    padding: 3px 8px;
                    border-radius: 999px;
                    box-shadow: 0 2px 6px rgba(220, 38, 38, 0.35);
                }

                /* Responsive Mobile Rules */
                @media (max-width: 640px) {
                    .feature-bar {
                        display: flex !important;
                        flex-wrap: nowrap !important;
                        overflow-x: auto !important;
                        gap: 10px !important;
                        margin: 14px 0 20px !important;
                        padding: 2px 2px 6px !important;
                        scroll-snap-type: x mandatory;
                        -webkit-overflow-scrolling: touch;
                    }
                    .feature-bar-item {
                        flex: 0 0 74% !important;
                        min-width: 210px !important;
                        max-width: 260px !important;
                        padding: 11px 13px !important;
                        border-radius: 12px !important;
                        gap: 10px !important;
                        scroll-snap-align: start;
                    }
                    .feature-bar-icon-wrap {
                        width: 36px !important;
                        height: 36px !important;
                        border-radius: 9px !important;
                    }
                    .feature-bar-icon-wrap svg {
                        width: 18px !important;
                        height: 18px !important;
                    }
                    .feature-bar-item strong {
                        font-size: 0.78rem !important;
                    }
                    .feature-bar-item span {
                        font-size: 0.68rem !important;
                    }
                    .promo-banners { grid-template-columns: 1fr; gap: 12px; }
                    .cat-circle-img { width: 60px; height: 60px; }
                    .cat-circle-item { min-width: 60px; }
                    .cat-circle-name { font-size: 0.65rem; }
                    .shop-product-row .shop-product-card {
                        flex: 0 0 150px !important;
                        min-width: 150px !important;
                        scroll-snap-align: start;
                    }
                    .voucher-grid {
                        grid-template-columns: 1fr;
                        gap: 12px;
                    }
                    .voucher-left {
                        min-width: 85px;
                        padding: 12px 14px;
                    }
                    .voucher-discount-value {
                        font-size: 1.15rem;
                    }
                    .voucher-right {
                        padding: 10px 12px 10px 18px;
                    }
                    .section-header h2 {
                        font-size: 0.95rem;
                    }

                    /* Mobile Banner Text Adjustments */
                    .banner-text-content { max-width: 85% !important; padding-left: 4% !important; text-align: left !important; }
                    .banner-text-content > span { font-size: 0.5rem !important; margin-bottom: 2px !important; text-align: left !important; }
                    .banner-text-content > h1 { font-size: 0.85rem !important; margin-bottom: 4px !important; line-height: 1.2 !important; text-align: left !important; }
                    .banner-text-content > p { font-size: 0.55rem !important; margin-bottom: 8px !important; line-height: 1.3 !important; text-align: left !important; }
                    .banner-text-content .hero-buttons { gap: 4px !important; justify-content: flex-start !important; }
                    .banner-text-content .hero-buttons a { padding: 4px 8px !important; font-size: 0.55rem !important; border-radius: 3px !important; }
                }
            </style>

            <!-- Hero Banner Slider -->
            <div class="hero-slider-wrapper" style="position: relative; overflow: hidden; border-radius: 12px; margin-bottom: 0; max-width: 100%; touch-action: pan-y; cursor: grab; aspect-ratio: 2 / 1;">
                <div class="hero-slider" id="heroSlider" style="display: flex; transition: transform 0.5s ease-in-out; width: 300%; height: 100%; transform: translateX(0);">
                    
                    <!-- Slide 1 (With Text) -->
                    <div class="hero-banner" style="width: 100%; flex: 0 0 100%; margin-bottom: 0; border-radius: 0; background-color: transparent; background: linear-gradient(90deg, rgba(34, 9, 1, 1) 0%, rgba(34, 9, 1, 1) 45%, rgba(34, 9, 1, 0.7) 65%, transparent 85%) left center / 100% 100% no-repeat, url('<?= BASE_URL ?>/<?= htmlspecialchars($activeBanners[0]) ?>') right center / contain no-repeat; display: flex; align-items: center; padding: 0 5% 0 0%;">
                        <div class="banner-text-content" style="max-width: 48%; position: relative; z-index: 2; padding-left: 4%;">
                            <span style="font-size: clamp(1rem, 1.6vw, 1.3rem); font-weight: 600; color: #fff; display: block; margin-bottom: 6px;">Selamat Datang di</span>
                            <h1 style="line-height: 1.2; margin-bottom: 12px; font-weight: 800; font-size: clamp(1.4rem, 3.8vw, 2.6rem); background: linear-gradient(to right, #ff9800, #ffeb3b); -webkit-background-clip: text; color: transparent; text-shadow: none;"><?= $storeName ?></h1>
                            <p style="font-size: clamp(0.75rem, 1.1vw, 0.92rem); line-height: 1.6; margin-bottom: 20px; color: rgba(255,255,255,0.9); text-shadow: 1px 1px 2px rgba(0,0,0,0.4);">Temukan berbagai koleksi sarung, peci, baju koko, dan fashion muslim lainnya. Dapatkan harga spesial untuk pembelian grosir!</p>
                            <div class="hero-buttons" style="display: flex; gap: 10px; flex-wrap: wrap;">
                                <a href="<?= BASE_URL ?>/shop/category.php" style="padding: 9px 22px; background: linear-gradient(135deg, #ff9800, #e65c00); color: #fff; font-weight: 700; font-size: 0.82rem; border-radius: 6px; text-decoration: none;">Semua Produk</a>
                                <?php if ($priceType === 'Umum'): ?>
                                <a href="<?= BASE_URL ?>/shop/category.php?discount=1" style="padding: 9px 22px; background: linear-gradient(135deg, #ff9800, #e65c00); color: #fff; font-weight: 700; font-size: 0.82rem; border-radius: 6px; text-decoration: none;">Sedang Diskon</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php for ($i = 1; $i < count($activeBanners); $i++): ?>
                    <!-- Additional Slides -->
                    <div class="hero-banner" style="width: 100%; flex: 0 0 100%; margin-bottom: 0; border-radius: 0; background: url('<?= BASE_URL ?>/<?= htmlspecialchars($activeBanners[$i]) ?>') center center / cover no-repeat;">
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <!-- Feature Bar -->
            <div class="feature-bar" id="featureBarSlider">
                <div class="feature-bar-item">
                    <div class="feature-bar-icon-wrap">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="1" y="3" width="15" height="13" rx="1"/><path d="m16 8 4 1 3 3v5h-7"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                    </div>
                    <div><strong>Gratis Ongkos Kirim</strong><span>Pembelian di atas Rp500rb</span></div>
                </div>
                <div class="feature-bar-item">
                    <div class="feature-bar-icon-wrap">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    </div>
                    <div><strong>Pembayaran Aman</strong><span>100% Transaksi Terlindungi</span></div>
                </div>
                <div class="feature-bar-item">
                    <div class="feature-bar-icon-wrap">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M9 12l2 2 4-4"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2z"/></svg>
                    </div>
                    <div><strong>Kualitas Original</strong><span>Produk Pilihan &amp; Terjamin</span></div>
                </div>
                <div class="feature-bar-item">
                    <div class="feature-bar-icon-wrap">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                    </div>
                    <div><strong>Jaminan Uang Kembali</strong><span>Garansi 3 Hari</span></div>
                </div>
            </div>

            <!-- Flash Sale Section -->
            <?php if (!empty($flashSaleProducts)): ?>
            <div class="flash-sale-section">
                <div class="flash-sale-header">
                    <div class="flash-sale-brand">
                        <span class="flash-sale-badge-title">⚡ FLASH SALE</span>
                        <?php if ($nearestFlashEnd): ?>
                            <div class="flash-countdown-wrap" data-flash-end="<?= htmlspecialchars(str_replace(' ', 'T', $nearestFlashEnd)) ?>">
                                <span>Berakhir dalam</span>
                                <span class="flash-cd-box js-fs-h">00</span>:
                                <span class="flash-cd-box js-fs-m">00</span>:
                                <span class="flash-cd-box js-fs-s">00</span>
                            </div>
                        <?php endif; ?>
                    </div>
                    <a href="<?= BASE_URL ?>/shop/category.php?flash_sale=1" class="see-all-link" style="background:#fee2e2; color:#b91c1c;">Lihat Semua &rarr;</a>
                </div>
                <div class="shop-product-row" style="margin-bottom: 4px;">
                    <?php foreach ($flashSaleProducts as $prod):
                        $prodName = $prod['name'];
                        if (!empty($prod['variation_name']) && !in_array(strtolower($prod['variation_name']), ['random', 'default', ''])) {
                            $prodName .= ' - ' . $prod['variation_name'];
                        }
                        $origPrice = (float)($prod['price'] ?? 0);
                        $finalPrice = $origPrice;
                        if ($prod['flash_discount_type'] === 'percent') {
                            $discountBadgeText = (float)$prod['flash_discount_value'] . '% OFF';
                            $finalPrice = $origPrice - ($origPrice * (float)$prod['flash_discount_value'] / 100);
                        } else {
                            $discountBadgeText = '-' . formatRupiah($prod['flash_discount_value']);
                            $finalPrice = max(0, $origPrice - (float)$prod['flash_discount_value']);
                        }
                        $mainImage = $prod['var_image'] ?: $prod['prod_image'];
                        $hoverImage = $prod['var_image2'] ?: $prod['prod_image2'];
                    ?>
                    <a href="<?= BASE_URL ?>/shop/product.php?id=<?= $prod['id'] ?>&var_id=<?= $prod['var_id'] ?>" class="shop-product-card">
                        <div class="product-image">
                            <div class="discount-badge"><?= $discountBadgeText ?></div>
                            <div class="flash-badge-pill">⚡ Flash Sale</div>
                            <?php if ($mainImage): ?>
                                <img src="<?= BASE_URL . '/' . $mainImage ?>" alt="<?= htmlspecialchars($prod['name']) ?>" loading="lazy" decoding="async" width="300" height="300">
                                <?php if ($hoverImage): ?>
                                    <img src="<?= BASE_URL . '/' . $hoverImage ?>" class="hover-img" loading="lazy" decoding="async" width="300" height="300" alt="">
                                <?php endif; ?>
                            <?php else: ?>
                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                            <?php endif; ?>
                            <div class="buy-now-btn">Buy now</div>
                        </div>
                        <div class="product-details">
                            <?php if ($prod['category_name']): ?>
                                <span class="product-category"><?= htmlspecialchars($prod['category_name']) ?></span>
                            <?php endif; ?>
                            <h3 class="product-name"><?= htmlspecialchars($prodName) ?></h3>
                            <div class="product-price">
                                <div style="font-size: 0.75rem; color: #9ca3af; text-decoration: line-through;">
                                    <?= formatRupiah($origPrice) ?>
                                </div>
                                <span style="color:#ea580c; font-weight:800;"><?= formatRupiah($finalPrice) ?></span>
                            </div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Voucher Promo Section -->
            <?php if (!empty($activeVouchers)): ?>
                <div class="section-header" style="margin-top: 28px;">
                    <h2>
                        <span class="section-header-icon" style="background: #ffe4e6; color: #e11d48;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 12v-2a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v2"/><path d="M4 12v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/><path d="M12 8v8"/><path d="M2 12h20"/></svg>
                        </span>
                        Voucher Promo Belanja
                    </h2>
                </div>
                <div class="voucher-grid">
                    <?php foreach ($activeVouchers as $v):
                        $isPercent = $v['discount_type'] === 'percent';
                        $discLabel = $isPercent 
                            ? ((float)$v['discount_value']) . '%' 
                            : 'Rp ' . number_format((float)$v['discount_value'], 0, ',', '.');
                        $minLabel = (float)$v['min_purchase'] > 0 
                            ? 'Min. belanja Rp ' . number_format((float)$v['min_purchase'], 0, ',', '.') 
                            : 'Tanpa minimum belanja';
                        $maxLabel = '';
                        if ($isPercent && !empty($v['max_discount']) && (float)$v['max_discount'] > 0) {
                            $maxLabel = 'Maks. Rp ' . number_format((float)$v['max_discount'], 0, ',', '.');
                        }
                        $endLabel = '';
                        if (!empty($v['end_date'])) {
                            $endLabel = 's/d ' . date('d M Y', strtotime($v['end_date']));
                        }
                        $isMemberOnly = (int)$v['member_only'] === 1;
                    ?>
                    <div class="voucher-card<?= $isMemberOnly ? ' voucher-member' : '' ?>">
                        <div class="voucher-left">
                            <div class="voucher-discount-label">DISKON</div>
                            <div class="voucher-discount-value"><?= $discLabel ?></div>
                            <?php if ($isMemberOnly): ?>
                                <span class="voucher-member-badge">Member Only</span>
                            <?php endif; ?>
                        </div>
                        <div class="voucher-right">
                            <div class="voucher-name"><?= htmlspecialchars($v['name']) ?></div>
                            <div class="voucher-info"><?= $minLabel ?></div>
                            <?php if ($maxLabel): ?>
                                <div class="voucher-info"><?= $maxLabel ?></div>
                            <?php endif; ?>
                            <?php if ($endLabel): ?>
                                <div class="voucher-info voucher-expiry"><?= $endLabel ?></div>
                            <?php endif; ?>
                            <div class="voucher-code-row">
                                <code class="voucher-code-text"><?= htmlspecialchars($v['code']) ?></code>
                                <button type="button" class="voucher-copy-btn" onclick="copyVoucherCode('<?= htmlspecialchars($v['code']) ?>', this)">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                    Salin
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            
            <!-- Shop by Category (Circular) -->
            <?php if (!empty($categories)): ?>
                <div class="section-header">
                    <h2>
                        <span class="section-header-icon" style="background: #ecfdf5; color: #059669;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
                        </span>
                        Kategori Pilihan
                    </h2>
                    <a href="<?= BASE_URL ?>/shop/category.php" class="see-all-link">Lihat Semua &rarr;</a>
                </div>
                <div class="cat-circle-grid">
                    <?php foreach ($categories as $cat): ?>
                        <a href="<?= BASE_URL ?>/shop/category.php?category=<?= $cat['id'] ?>" class="cat-circle-item">
                            <div class="cat-circle-img">
                                <?php $catIconUrl = getCategoryIconUrl($cat['icon'] ?? ''); ?>
                                <?php if ($catIconUrl !== ''): ?>
                                    <img src="<?= htmlspecialchars($catIconUrl) ?>" 
                                         alt="<?= htmlspecialchars($cat['name']) ?>" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="1.5"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg>
                                <?php endif; ?>
                            </div>
                            <span class="cat-circle-name"><?= htmlspecialchars($cat['name']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Best Sellers -->
            <?php if (!empty($bestSellingProducts)): ?>
                <div class="section-header">
                    <h2>
                        <span class="section-header-icon" style="background: #fef3c7; color: #d97706;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                        </span>
                        Best Sellers
                    </h2>
                    <a href="<?= BASE_URL ?>/shop/category.php" class="see-all-link">Lihat Semua &rarr;</a>
                </div>
                <div class="shop-product-row" style="margin-bottom: 8px;">
                    <?php foreach ($bestSellingProducts as $prod): 
                        $prodName = $prod['name'];
                        if (!empty($prod['variation_name']) && !in_array(strtolower($prod['variation_name']), ['random', 'default', ''])) {
                            $prodName .= ' - ' . $prod['variation_name'];
                        }
                        $finalPrice = $prod['price'] ?? 0;
                        $hasDiscount = false;
                        $discountBadgeText = '';

                        $activePromo = getActivePromoDiscount($prod['var_id'] ?? null, $prod['id'] ?? null, 1, $isMemberCustomer);
                        if ($activePromo) {
                            $hasDiscount = true;
                            if ($activePromo['discount_type'] === 'percent') {
                                $discountBadgeText = (float)$activePromo['discount_value'] . '% OFF';
                                $finalPrice = $finalPrice - ($finalPrice * (float)$activePromo['discount_value'] / 100);
                            } else {
                                $discountBadgeText = '-' . formatRupiah($activePromo['discount_value']);
                                $finalPrice = max(0, $finalPrice - (float)$activePromo['discount_value']);
                            }
                        } elseif ($priceType === 'Umum' && !empty($prod['discount_percent']) && $prod['discount_percent'] > 0) {
                            $hasDiscount = true;
                            $discountBadgeText = $prod['discount_percent'] . '% OFF';
                            $finalPrice = $finalPrice - ($finalPrice * $prod['discount_percent'] / 100);
                        }
                    ?>
                        <a href="<?= BASE_URL ?>/shop/product.php?id=<?= $prod['id'] ?>&var_id=<?= $prod['var_id'] ?>" class="shop-product-card">
                            <div class="product-image">
                                <?php if ($hasDiscount): ?>
                                    <div class="discount-badge"><?= $discountBadgeText ?></div>
                                <?php endif; ?>
                                <?php 
                                $mainImage = $prod['var_image'] ?: $prod['prod_image'];
                                $hoverImage = $prod['var_image2'] ?: $prod['prod_image2'];
                                if ($mainImage): ?>
                                    <img src="<?= BASE_URL . '/' . $mainImage ?>"
                                         alt="<?= htmlspecialchars($prod['name']) ?>"
                                         loading="lazy"
                                         decoding="async"
                                         width="300" height="300">
                                    <?php if ($hoverImage): ?>
                                        <img src="<?= BASE_URL . '/' . $hoverImage ?>" class="hover-img" loading="lazy" decoding="async" width="300" height="300" alt="">
                                    <?php endif; ?>
                                <?php else: ?>
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                <?php endif; ?>
                                <?php if ($prod['stock_qty'] <= 0): ?>
                                    <div class="out-of-stock-overlay"><span>Sold Out</span></div>
                                <?php endif; ?>
                                <div class="buy-now-btn">Buy now</div>
                            </div>
                            <div class="product-details">
                                <?php if ($prod['category_name']): ?>
                                    <span class="product-category"><?= htmlspecialchars($prod['category_name']) ?></span>
                                <?php endif; ?>
                                <h3 class="product-name"><?= htmlspecialchars($prodName) ?></h3>
                                <div class="product-price">
                                    <?php if ($hasDiscount): ?>
                                        <div style="font-size: 0.75rem; color: #9ca3af; text-decoration: line-through;">
                                            <?= formatRupiah($prod['price']) ?>
                                        </div>
                                    <?php elseif (isset($prod['umum_price']) && $prod['umum_price'] > $prod['price']): ?>
                                        <div style="font-size: 0.75rem; color: #9ca3af; text-decoration: line-through;"><?= formatRupiah($prod['umum_price']) ?></div>
                                    <?php endif; ?>
                                    <span><?= formatRupiah($finalPrice) ?></span>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Promo Banners 2 -->
                <?php 
                $promoBanner6 = $activeBanners[5] ?? null;
                $promoBanner7 = $activeBanners[6] ?? null;
                if ($promoBanner6 || $promoBanner7): 
                ?>
                <div class="promo-banners" style="margin-top: 28px;">
                    <?php if ($promoBanner6): ?>
                    <div class="promo-banner" style="min-height: 200px; background-image: url('<?= BASE_URL ?>/<?= htmlspecialchars($promoBanner6) ?>');">
                        <a href="<?= BASE_URL ?>/shop/category.php?discount=1"></a>
                    </div>
                    <?php endif; ?>
                    <?php if ($promoBanner7): ?>
                    <div class="promo-banner" style="min-height: 200px; background-image: url('<?= BASE_URL ?>/<?= htmlspecialchars($promoBanner7) ?>');">
                        <a href="<?= BASE_URL ?>/shop/category.php"></a>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            <?php endif; ?>


            
            <!-- Featured Products -->
            <?php if (!empty($featuredProducts)): ?>
                <div class="section-header">
                    <h2>
                        <span class="section-header-icon" style="background: #fef9c3; color: #ca8a04;">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                        </span>
                        Produk Unggulan
                    </h2>
                    <a href="<?= BASE_URL ?>/shop/category.php" class="see-all-link">Lihat Semua &rarr;</a>
                </div>
                <div class="shop-product-row">
                    <?php foreach ($featuredProducts as $prod): 
                        $prodName = $prod['name'];
                        $finalPrice = $prod['price'] ?? 0;
                        $hasDiscount = false;
                        $discountBadgeText = '';

                        $activePromo = getActivePromoDiscount($prod['var_id'] ?? null, $prod['id'] ?? null, 1, $isMemberCustomer);
                        if ($activePromo) {
                            $hasDiscount = true;
                            if ($activePromo['discount_type'] === 'percent') {
                                $discountBadgeText = (float)$activePromo['discount_value'] . '% OFF';
                                $finalPrice = $finalPrice - ($finalPrice * (float)$activePromo['discount_value'] / 100);
                            } else {
                                $discountBadgeText = '-' . formatRupiah($activePromo['discount_value']);
                                $finalPrice = max(0, $finalPrice - (float)$activePromo['discount_value']);
                            }
                        } elseif ($priceType === 'Umum' && !empty($prod['discount_percent']) && $prod['discount_percent'] > 0) {
                            $hasDiscount = true;
                            $discountBadgeText = $prod['discount_percent'] . '% OFF';
                            $finalPrice = $finalPrice - ($finalPrice * $prod['discount_percent'] / 100);
                        }
                    ?>
                        <a href="<?= BASE_URL ?>/shop/product.php?id=<?= $prod['id'] ?>" class="shop-product-card">
                            <div class="product-image">
                                <?php if ($hasDiscount): ?>
                                    <div class="discount-badge"><?= $discountBadgeText ?></div>
                                <?php endif; ?>
                                <?php 
                                $mainImage = $prod['prod_image'];
                                $hoverImage = $prod['prod_image2'];
                                if ($mainImage): ?>
                                    <img src="<?= BASE_URL . '/' . $mainImage ?>"
                                         alt="<?= htmlspecialchars($prod['name']) ?>"
                                         loading="lazy"
                                         decoding="async"
                                         width="300" height="300">
                                    <?php if ($hoverImage): ?>
                                        <img src="<?= BASE_URL . '/' . $hoverImage ?>" class="hover-img" loading="lazy" decoding="async" width="300" height="300" alt="">
                                    <?php endif; ?>
                                <?php else: ?>
                                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                <?php endif; ?>
                                <?php if ($prod['stock_qty'] <= 0): ?>
                                    <div class="out-of-stock-overlay"><span>Sold Out</span></div>
                                <?php endif; ?>
                                <div class="buy-now-btn">Buy now</div>
                            </div>
                            <div class="product-details">
                                <?php if ($prod['category_name']): ?>
                                    <span class="product-category"><?= htmlspecialchars($prod['category_name']) ?></span>
                                <?php endif; ?>
                                <h3 class="product-name"><?= htmlspecialchars($prodName) ?></h3>
                                <div class="product-price">
                                    <?php 
                                    if ($hasDiscount): ?>
                                        <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through; margin-bottom: 2px;">
                                            <?= formatRupiah($prod['price']) ?>
                                        </div>
                                    <?php elseif (isset($prod['umum_price']) && $prod['umum_price'] > $prod['price']): ?>
                                        <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through;"><?= formatRupiah($prod['umum_price']) ?></div>
                                    <?php endif; ?>
                                    <span style="<?= $hasDiscount ? 'color:#ea580c; font-weight:800;' : '' ?>">
                                        <?= formatRupiah($finalPrice) ?>
                                    </span>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            
            <!-- Latest Products -->
            <div class="section-header">
                <h2>
                    <span class="section-header-icon" style="background: #e0e7ff; color: #4338ca;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                    </span>
                    Produk Terbaru
                </h2>
                <a href="<?= BASE_URL ?>/shop/category.php" class="see-all-link">Lihat Semua &rarr;</a>
            </div>
            <div class="shop-product-grid">
                <?php if (empty($latestProducts)): ?>
                    <div style="grid-column:1/-1; text-align:center; padding:40px; color: var(--gray-400);">
                        Belum ada produk tersedia
                    </div>
                <?php endif; ?>
                <?php foreach ($latestProducts as $prod): 
                    $prodName = $prod['name'];
                    $finalPrice = $prod['price'] ?? 0;
                    $hasDiscount = false;
                    $discountBadgeText = '';

                    $activePromo = getActivePromoDiscount($prod['var_id'] ?? null, $prod['id'] ?? null, 1, $isMemberCustomer);
                    if ($activePromo) {
                        $hasDiscount = true;
                        if ($activePromo['discount_type'] === 'percent') {
                            $discountBadgeText = (float)$activePromo['discount_value'] . '% OFF';
                            $finalPrice = $finalPrice - ($finalPrice * (float)$activePromo['discount_value'] / 100);
                        } else {
                            $discountBadgeText = '-' . formatRupiah($activePromo['discount_value']);
                            $finalPrice = max(0, $finalPrice - (float)$activePromo['discount_value']);
                        }
                    } elseif ($priceType === 'Umum' && !empty($prod['discount_percent']) && $prod['discount_percent'] > 0) {
                        $hasDiscount = true;
                        $discountBadgeText = $prod['discount_percent'] . '% OFF';
                        $finalPrice = $finalPrice - ($finalPrice * $prod['discount_percent'] / 100);
                    }
                    $latestTargetUrl = !empty($prod['category_id']) 
                        ? BASE_URL . '/shop/category.php?category=' . $prod['category_id'] 
                        : BASE_URL . '/shop/category.php?search=' . urlencode($prod['name']);
                ?>
                    <a href="<?= $latestTargetUrl ?>" class="shop-product-card">
                        <div class="product-image">
                            <?php if ($hasDiscount): ?>
                                <div class="discount-badge"><?= $discountBadgeText ?></div>
                            <?php endif; ?>
                            <?php 
                            $mainImage = $prod['prod_image'];
                            $hoverImage = $prod['prod_image2'];
                            if ($mainImage): ?>
                                <img src="<?= BASE_URL . '/' . $mainImage ?>"
                                     alt="<?= htmlspecialchars($prod['name']) ?>"
                                     loading="lazy"
                                     decoding="async"
                                     width="300" height="300">
                                <?php if ($hoverImage): ?>
                                    <img src="<?= BASE_URL . '/' . $hoverImage ?>" class="hover-img" loading="lazy" decoding="async" width="300" height="300" alt="">
                                <?php endif; ?>
                            <?php else: ?>
                                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                            <?php endif; ?>
                            <?php if ($prod['stock_qty'] <= 0): ?>
                                <div class="out-of-stock-overlay"><span>Sold Out</span></div>
                            <?php endif; ?>
                            <div class="buy-now-btn">Buy now</div>
                        </div>
                        <div class="product-details">
                            <?php if ($prod['category_name']): ?>
                                <span class="product-category"><?= htmlspecialchars($prod['category_name']) ?></span>
                            <?php endif; ?>
                            <h3 class="product-name"><?= htmlspecialchars($prodName) ?></h3>
                            <div class="product-price">
                                <?php if ($hasDiscount): ?>
                                    <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through; margin-bottom: 2px;">
                                        <?= formatRupiah($prod['price']) ?>
                                    </div>
                                <?php elseif (isset($prod['umum_price']) && $prod['umum_price'] > $prod['price']): ?>
                                    <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through;"><?= formatRupiah($prod['umum_price']) ?></div>
                                <?php endif; ?>
                                <span style="<?= $hasDiscount ? 'color:#ea580c; font-weight:800;' : '' ?>">
                                    <?= formatRupiah($finalPrice) ?>
                                </span>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        
        <!-- Footer -->
        <footer class="shop-footer">
            <div class="shop-footer-inner">
                <div class="footer-col-brand">
                    <h4 style="display: flex; align-items: center; gap: 10px;" class="footer-brand-title">
                        <img src="<?= ASSETS_URL ?>/img/logo_header.png" alt="Logo" loading="lazy" decoding="async" style="width: 36px; height: 36px; object-fit: contain; border-radius: 4px;">
                        <?= $storeName ?>
                    </h4>
                    <p style="margin-top: -10px; margin-bottom: 2px; font-size: 0.85rem; color: #a1a1aa;">Pusat Sarung & Fashion Santri</p>
                    <p class="footer-address">Kanigoro Rembang Pasuruan</p>
                </div>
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
            <div class="shop-footer-bottom footer-bottom-flex">
                <div class="footer-copyright">
                    &copy; <?= date('Y') ?> <?= $storeName ?>. Toko Online Resmi Milik SarungSantriStore v<?= APP_VERSION ?>
                </div>
                <div class="footer-socials">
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
        document.addEventListener('DOMContentLoaded', function() {
            const slider = document.getElementById('heroSlider');
            if (!slider) return;
            
            const originalSlides = document.querySelectorAll('.hero-banner');
            const slideCount = originalSlides.length;
            
            if (slideCount <= 1) {
                // No slider logic needed for single slide
                return;
            }
            
            // Create clones for infinite loop
            const firstClone = originalSlides[0].cloneNode(true);
            const lastClone = originalSlides[slideCount - 1].cloneNode(true);
            
            slider.appendChild(firstClone);
            slider.insertBefore(lastClone, originalSlides[0]);
            
            const allSlides = document.querySelectorAll('.hero-banner');
            const totalSlides = allSlides.length;
            
            slider.style.width = `${totalSlides * 100}%`;
            const slideWidthPercent = 100 / totalSlides;
            
            allSlides.forEach(slide => {
                slide.style.width = `${slideWidthPercent}%`;
                slide.style.flex = `0 0 ${slideWidthPercent}%`;
            });
            
            let currentSlide = 1; // Start at the first real slide (index 1)
            let isTransitioning = false;
            let slideInterval;
            
            // Initial position (skip the lastClone)
            slider.style.transition = 'none';
            slider.style.transform = `translateX(-${currentSlide * slideWidthPercent}%)`;
            
            function goToSlide(index) {
                if (isTransitioning) return;
                currentSlide = index;
                slider.style.transition = 'transform 0.5s ease-in-out';
                slider.style.transform = `translateX(-${currentSlide * slideWidthPercent}%)`;
                
                isTransitioning = true;
            }
            
            slider.addEventListener('transitionend', () => {
                isTransitioning = false;
                if (currentSlide === 0) {
                    // Jump to last real slide
                    slider.style.transition = 'none';
                    currentSlide = slideCount;
                    slider.style.transform = `translateX(-${currentSlide * slideWidthPercent}%)`;
                }
                if (currentSlide === slideCount + 1) {
                    // Jump to first real slide
                    slider.style.transition = 'none';
                    currentSlide = 1;
                    slider.style.transform = `translateX(-${currentSlide * slideWidthPercent}%)`;
                }
            });
            
            function nextSlide() {
                if (isTransitioning) return;
                goToSlide(currentSlide + 1);
            }
            
            function startSlideShow() {
                stopSlideShow();
                slideInterval = setInterval(nextSlide, 7000);
            }
            
            function stopSlideShow() {
                if (slideInterval) clearInterval(slideInterval);
            }
            
            // Touch / Drag events
            let startX = 0;
            let currentX = 0;
            let isDragging = false;
            
            const handleDragStart = (clientX) => {
                if (isTransitioning) return;
                startX = clientX;
                isDragging = true;
                stopSlideShow();
                slider.style.transition = 'none';
            };
            
            const handleDragMove = (clientX) => {
                if (!isDragging) return;
                currentX = clientX;
                const diff = currentX - startX;
                // Calculate percentage relative to the slider's parent wrapper width (which is slider.offsetWidth / totalSlides)
                const wrapperWidth = slider.offsetWidth / totalSlides;
                const percentDiff = (diff / wrapperWidth) * slideWidthPercent;
                const baseTranslate = -(currentSlide * slideWidthPercent);
                slider.style.transform = `translateX(${baseTranslate + percentDiff}%)`;
            };
            
            const handleDragEnd = () => {
                if (!isDragging) return;
                isDragging = false;
                const diff = currentX - startX;
                
                if (Math.abs(diff) > 50 && currentX !== 0) { // minimum threshold for swipe
                    if (diff > 0) goToSlide(currentSlide - 1); // swiped right
                    else goToSlide(currentSlide + 1); // swiped left
                } else {
                    goToSlide(currentSlide); // snap back
                }
                
                currentX = 0;
                startSlideShow();
            };
            
            slider.addEventListener('touchstart', (e) => {
                handleDragStart(e.touches[0].clientX);
            }, {passive: true});
            
            slider.addEventListener('touchmove', (e) => {
                handleDragMove(e.touches[0].clientX);
            }, {passive: true});
            
            slider.addEventListener('touchend', () => {
                handleDragEnd();
            });
            
            // Mouse Drag Events
            const wrapper = document.querySelector('.hero-slider-wrapper');
            wrapper.addEventListener('mousedown', (e) => {
                handleDragStart(e.clientX);
                wrapper.style.cursor = 'grabbing';
            });
            
            window.addEventListener('mousemove', (e) => {
                handleDragMove(e.clientX);
            });
            
            window.addEventListener('mouseup', () => {
                if (isDragging) {
                    handleDragEnd();
                    wrapper.style.cursor = 'grab';
                }
            });
            
            startSlideShow();
        });

        // Auto-slide horizontal 1 baris untuk Feature Bar (Gratis Ongkos Kirim, dll) saat overflow
        document.addEventListener('DOMContentLoaded', function() {
            const featureBar = document.getElementById('featureBarSlider');
            if (!featureBar) return;

            let featureTimer = null;
            let isPaused = false;

            const stepSlide = () => {
                if (isPaused) return;
                if (featureBar.scrollWidth <= featureBar.clientWidth + 4) return;

                const firstCard = featureBar.querySelector('.feature-bar-item');
                const stepWidth = firstCard ? (firstCard.offsetWidth + 10) : 220;
                const maxScroll = featureBar.scrollWidth - featureBar.clientWidth;

                if (featureBar.scrollLeft >= maxScroll - 8) {
                    featureBar.scrollTo({ left: 0, behavior: 'smooth' });
                } else {
                    featureBar.scrollBy({ left: stepWidth, behavior: 'smooth' });
                }
            };

            const startAuto = () => {
                if (featureTimer) clearInterval(featureTimer);
                featureTimer = setInterval(stepSlide, 3500);
            };
            const pauseAuto = () => { isPaused = true; };
            const resumeAuto = () => {
                isPaused = false;
                startAuto();
            };

            featureBar.addEventListener('touchstart', pauseAuto, { passive: true });
            featureBar.addEventListener('touchend', () => setTimeout(resumeAuto, 2500), { passive: true });
            featureBar.addEventListener('mouseenter', pauseAuto);
            featureBar.addEventListener('mouseleave', resumeAuto);

            startAuto();
        });
    </script>
    <script>
    (function() {
        function tickFlashSale() {
            const now = Date.now();
            document.querySelectorAll('[data-flash-end]').forEach(el => {
                const endMs = new Date(el.getAttribute('data-flash-end')).getTime();
                if (isNaN(endMs)) return;
                let diff = Math.max(0, Math.floor((endMs - now) / 1000));
                const h = Math.floor(diff / 3600);
                diff %= 3600;
                const m = Math.floor(diff / 60);
                const s = diff % 60;
                const hEl = el.querySelector('.js-fs-h');
                const mEl = el.querySelector('.js-fs-m');
                const sEl = el.querySelector('.js-fs-s');
                if (hEl) hEl.textContent = String(h).padStart(2, '0');
                if (mEl) mEl.textContent = String(m).padStart(2, '0');
                if (sEl) sEl.textContent = String(s).padStart(2, '0');
            });
        }
        tickFlashSale();
        setInterval(tickFlashSale, 1000);
    })();
    function copyVoucherCode(code, btn) {
        navigator.clipboard.writeText(code).then(function() {
            var origHTML = btn.innerHTML;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Tersalin!';
            btn.classList.add('copied');
            setTimeout(function() {
                btn.innerHTML = origHTML;
                btn.classList.remove('copied');
            }, 2000);
        }).catch(function() {
            // Fallback
            var ta = document.createElement('textarea');
            ta.value = code;
            ta.style.position = 'fixed';
            ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            var origHTML = btn.innerHTML;
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Tersalin!';
            btn.classList.add('copied');
            setTimeout(function() {
                btn.innerHTML = origHTML;
                btn.classList.remove('copied');
            }, 2000);
        });
    }
    </script>
</body>
</html>
