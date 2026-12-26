<?php
/**
 * Kasir Ibtidaiyah - Halaman Kategori / Semua Produk
 */
require_once __DIR__ . '/../config/app.php';

$db = Database::conn();
$storeName = 'SarungSantriStore';

$search = sanitize($_GET['search'] ?? '');
$catId = (int)($_GET['category'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$sort = sanitize($_GET['sort'] ?? 'price_asc');

// Determine price type based on login session
$priceType = $_SESSION['price_type_name'] ?? 'Umum';

$isMemberCustomer = false;
$custMemberInfo = null;
if (isLoggedIn() && isCustomer() && isset($_SESSION['customer_id'])) {
    $custMemberInfo = getCustomerMembership((int)$_SESSION['customer_id']);
    $isMemberCustomer = ($custMemberInfo && !empty($custMemberInfo['is_member']));
}

$where = "WHERE p.is_active = 1 AND p.online_visibility = 'show' AND (p.category_id IS NULL OR c.online_visibility = 1)";
$params = [];

if ($search) {
    $where .= " AND (p.name LIKE ? OR p.sku LIKE ? OR pv.sku LIKE ? OR pv.variation_name LIKE ? OR c.name LIKE ?)";
    $searchWild = "%$search%";
    $params[] = $searchWild;
    $params[] = $searchWild;
    $params[] = $searchWild;
    $params[] = $searchWild;
    $params[] = $searchWild;
}
if ($catId) {
    $stmtSub = $db->prepare("SELECT id FROM categories WHERE parent_id = ?");
    $stmtSub->execute([$catId]);
    $subIds = $stmtSub->fetchAll(PDO::FETCH_COLUMN);
    $subIds[] = $catId;
    $inPlaceholders = str_repeat('?,', count($subIds) - 1) . '?';
    $where .= " AND p.category_id IN ($inPlaceholders)";
    foreach ($subIds as $sId) {
        $params[] = $sId;
    }
}

$isDiscount  = isset($_GET['discount']) && $_GET['discount'] == '1';
$isFlashSale = isset($_GET['flash_sale']) && $_GET['flash_sale'] == '1';
if ($isFlashSale) {
    ensureProductDiscountsFlashSaleColumns($db);
    $today = date('Y-m-d');
    $now   = date('Y-m-d H:i:s');
    $where .= " AND EXISTS (
        SELECT 1 FROM product_discounts pd
        WHERE (pd.product_variation_id = pv.id OR (pd.product_id = p.id AND (pd.product_variation_id IS NULL OR pd.product_variation_id = 0)) OR ((pd.product_id IS NULL OR pd.product_id = 0) AND (pd.product_variation_id IS NULL OR pd.product_variation_id = 0)))
        AND pd.is_active = 1
        AND pd.is_flash_sale = 1
        AND (pd.start_date IS NULL OR pd.start_date <= '$today')
        AND (pd.end_date IS NULL OR pd.end_date >= '$today')
        AND (pd.flash_sale_start IS NULL OR pd.flash_sale_start <= '$now')
        AND (pd.flash_sale_end IS NULL OR pd.flash_sale_end >= '$now')
    )";
} elseif ($isDiscount && $priceType === 'Umum') {
    ensureProductDiscountsFlashSaleColumns($db);
    $today = date('Y-m-d');
    $now   = date('Y-m-d H:i:s');
    $where .= " AND (p.discount_percent > 0 OR EXISTS (
        SELECT 1 FROM product_discounts pd 
        WHERE (pd.product_id = p.id OR pd.product_id IS NULL) 
        AND pd.is_active = 1 
        AND (pd.start_date IS NULL OR pd.start_date <= '$today')
        AND (pd.end_date IS NULL OR pd.end_date >= '$today')
        AND (pd.is_flash_sale = 0 OR ((pd.flash_sale_start IS NULL OR pd.flash_sale_start <= '$now') AND (pd.flash_sale_end IS NULL OR pd.flash_sale_end >= '$now')))
    ))";
}

// Filter out products that don't have a price for the current price type
// (fallback: show all with a price in product_prices)
$where .= " AND EXISTS (
    SELECT 1 FROM product_prices pp2
    WHERE pp2.product_id = p.id
)";

switch ($sort) {
    case 'price_desc':
        $orderBy = 'price DESC, p.created_at DESC';
        break;
    case 'name':
        $orderBy = 'p.name ASC, price ASC';
        break;
    case 'newest':
        $orderBy = 'p.created_at DESC';
        break;
    case 'price_asc':
    default:
        $orderBy = 'price ASC, p.created_at DESC';
        break;
}

// Ensure in-stock products appear first is removed, so out of stock still appears on top if newer
// $orderBy = "((SELECT COALESCE(SUM(stock_qty), 0) FROM product_variations WHERE product_id = p.id AND is_active = 1) > 0) DESC, " . $orderBy;

$stmt = $db->prepare("SELECT COUNT(*) FROM product_variations pv JOIN products p ON pv.product_id = p.id LEFT JOIN categories c ON p.category_id = c.id $where AND (pv.is_active = 1 OR pv.is_active IS NULL)");
$stmt->execute($params);
$totalItems = (int)$stmt->fetchColumn();

ensureWarehouseSchema($db);
$catLocMap = getLocationMap($db);
$catWhId = (int)($catLocMap['WAREHOUSE'] ?? 0);
$catShId = (int)($catLocMap['STORE_SHELF'] ?? 0);
$soldVarSql = shopSoldQtySubquery('variation');

$stmt = $db->prepare("
    SELECT
        p.id, p.name, p.image AS prod_image, p.image2 AS prod_image2, p.created_at, p.discount_percent,
        p.sku AS prod_sku,
        c.name AS category_name,
        pv.id AS var_id, pv.sku AS var_sku, pv.variation_name,
        GREATEST(0, COALESCE((SELECT SUM(ib.quantity - ib.reserved_ecommerce_qty) FROM inventory_balances ib WHERE ib.product_variation_id = pv.id AND ib.location_id IN ($catWhId, $catShId)), pv.stock_qty, 0)) AS stock_qty,
        pv.image AS var_image, pv.image2 AS var_image2,
        {$soldVarSql} AS sold_qty,
        COALESCE(
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = '$priceType' LIMIT 1),
            (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1),
            p.base_price
        ) AS price,
        (SELECT pp2.selling_price FROM product_prices pp2 JOIN price_types pt2 ON pp2.price_type_id = pt2.id WHERE pp2.product_id = p.id AND pp2.min_qty = 1 AND pt2.name = 'Umum' LIMIT 1) AS umum_price
    FROM product_variations pv
    JOIN products p ON pv.product_id = p.id
    LEFT JOIN categories c ON p.category_id = c.id
    $where AND (pv.is_active = 1 OR pv.is_active IS NULL)
    ORDER BY $orderBy
");
$stmt->execute($params);
$products = $stmt->fetchAll();
$totalItems = count($products);

$stmtCat = $db->prepare("
    SELECT c.id, c.name, c.parent_id, p.name as parent_name 
    FROM categories c 
    LEFT JOIN categories p ON c.parent_id = p.id
    WHERE c.online_visibility = 1 
    AND (
        EXISTS (
            SELECT 1 FROM products pr
            WHERE pr.category_id = c.id 
            AND pr.is_active = 1 
            AND pr.online_visibility = 'show'
        )
        OR EXISTS (
            SELECT 1 FROM categories subc 
            JOIN products pr2 ON pr2.category_id = subc.id
            WHERE subc.parent_id = c.id
            AND pr2.is_active = 1 
            AND pr2.online_visibility = 'show'
        )
    )
    ORDER BY COALESCE(c.parent_id, c.id) ASC, (c.parent_id IS NOT NULL) ASC, c.sort_order ASC, c.name ASC
");
$stmtCat->execute([]);
$categories = $stmtCat->fetchAll();

// Get current category name
$currentCatName = '';
if ($catId) {
    $stmt = $db->prepare("SELECT name FROM categories WHERE id = ?");
    $stmt->execute([$catId]);
    $currentCatName = $stmt->fetchColumn();
}

$cartCount   = isset($_SESSION['shop_cart']) ? array_sum(array_column($_SESSION['shop_cart'], 'qty')) : 0;

$pageTitle = 'Semua Produk';
if ($isFlashSale) {
    $pageTitle = '⚡ Flash Sale';
} elseif ($isDiscount) {
    $pageTitle = 'Produk Promo Diskon';
} elseif ($currentCatName) {
    $pageTitle = $currentCatName;
} elseif ($search) {
    $pageTitle = "Hasil Pencarian: $search";
}

// Variabel untuk shop_navbar.php
$searchVal   = $search;
$searchCatId = $catId;
$showSearch  = true;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - <?= $storeName ?></title>
    <link rel="icon" type="image/png" href="<?= ASSETS_URL ?>/img/logo_header.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/main.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/ecommerce.css?v=<?= APP_VERSION ?>">
</head>
<body>
    <div class="shop-layout">
        <?php include INCLUDES_PATH . '/shop_navbar.php'; ?>
        
        <div class="shop-content">
            <div class="category-header-wrap" style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 20px; gap:12px;">
                <div style="display: flex; align-items: center; gap: 12px; flex: 1;">
                    <a href="<?= BASE_URL ?>/shop/index.php" class="back-btn-cat" style="padding: 8px; border: 1px solid var(--border-color); border-radius: 8px; color: var(--gray-600); display: flex; align-items: center; justify-content: center; background: #fff; text-decoration: none; transition: 0.2s; flex-shrink: 0;" title="Kembali ke Beranda" onmouseover="this.style.background='var(--gray-50)'; this.style.color='var(--gray-900)'" onmouseout="this.style.background='#fff'; this.style.color='var(--gray-600)'">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
                    </a>
                    <div>
                        <h1 style="font-size: clamp(1.1rem, 3vw, 1.5rem); font-weight: 800; margin:0; line-height: 1.2;"><?= htmlspecialchars($pageTitle) ?></h1>
                        <p class="text-sm text-muted" style="margin: 4px 0 0 0;"><?= $totalItems ?> produk ditemukan</p>
                    </div>
                </div>
                <div style="flex-shrink: 0;">
                    <select onchange="window.location.href='?search=<?= urlencode($search) ?>&category=<?= $catId ?><?= $isDiscount ? '&discount=1' : '' ?>&sort='+this.value" style="padding:8px 12px;border:1px solid var(--border-color);border-radius:8px;font-size:0.8125rem;font-family:var(--font-primary);">
                        <option value="price_asc" <?= $sort==='price_asc'?'selected':'' ?>>Harga Terendah</option>
                        <option value="price_desc" <?= $sort==='price_desc'?'selected':'' ?>>Harga Tertinggi</option>
                        <option value="newest" <?= $sort==='newest'?'selected':'' ?>>Terbaru</option>
                        <option value="name" <?= $sort==='name'?'selected':'' ?>>Nama A-Z</option>
                    </select>
                </div>
            </div>
            
            <!-- Category filter chips -->
            <?php
            $groupedCats = [];
            foreach ($categories as $cat) {
                if (!$cat['parent_id']) {
                    $groupedCats[$cat['id']] = $cat;
                    $groupedCats[$cat['id']]['subs'] = [];
                }
            }
            foreach ($categories as $cat) {
                if ($cat['parent_id'] && isset($groupedCats[$cat['parent_id']])) {
                    $groupedCats[$cat['parent_id']]['subs'][] = $cat;
                }
            }
            ?>
            <style>
            .shop-cat-section {
                position: relative;
                z-index: 100;
                margin-bottom: 20px;
            }
            .shop-cat-filters {
                display: flex;
                gap: 8px;
                flex-wrap: wrap;
                overflow: visible;
                padding-bottom: 4px;
                position: relative;
                z-index: 100;
            }
            .shop-cat-filters .chip {
                padding: 8px 14px;
                border-radius: 999px;
                font-size: 0.8125rem;
                text-decoration: none;
                font-weight: 600;
                border: 1px solid var(--border-color);
                color: var(--gray-600);
                display: inline-flex;
                align-items: center;
                gap: 4px;
                flex: 0 0 auto;
                white-space: nowrap;
                background: #fff;
                transition: all 0.2s ease;
            }
            .shop-cat-filters .chip:hover {
                border-color: var(--primary-500);
                color: var(--primary-700);
            }
            .shop-cat-filters .chip.active {
                background: var(--primary-600);
                color: #fff;
                border-color: var(--primary-600);
                box-shadow: 0 2px 8px rgba(125, 60, 31, 0.18);
            }
            .cat-dropdown-wrapper {
                position: relative;
                display: inline-block;
                flex: 0 0 auto;
                z-index: 101;
            }
            .cat-dropdown-wrapper:hover,
            .cat-dropdown-wrapper.show-menu {
                z-index: 110;
            }
            .cat-dropdown-menu {
                display: none;
                position: absolute;
                top: calc(100% + 6px);
                left: 0;
                background: #fff;
                min-width: 190px;
                box-shadow: 0 10px 25px rgba(0,0,0,0.15);
                border-radius: 12px;
                padding: 6px 0;
                z-index: 120;
                border: 1px solid rgba(0,0,0,0.08);
            }
            .cat-dropdown-wrapper:hover .cat-dropdown-menu,
            .cat-dropdown-wrapper.show-menu .cat-dropdown-menu {
                display: block;
            }
            .cat-dropdown-menu a {
                display: block;
                padding: 9px 16px;
                font-size: 0.8125rem;
                color: var(--gray-700);
                text-decoration: none;
                transition: background 0.15s;
            }
            .cat-dropdown-menu a:hover {
                background: #f1f5f9;
                color: var(--primary-700);
            }
            .cat-dropdown-menu a.active-sub {
                font-weight: 700;
                color: var(--primary-600);
                background: #f8fafc;
            }
            /* Dropdown melayang di body (position: fixed) agar di mobile tidak terpotong overflow-x maupun tertindih produk */
            .floating-cat-dropdown {
                display: none;
                position: fixed !important;
                top: 0;
                left: 0;
                min-width: 190px;
                max-width: min(260px, calc(100vw - 16px));
                max-height: 60vh;
                overflow-y: auto;
                background: #fff;
                box-shadow: 0 12px 30px rgba(0,0,0,0.18);
                border-radius: 12px;
                padding: 6px 0;
                z-index: 9999 !important;
                border: 1px solid rgba(0,0,0,0.1);
            }
            .floating-cat-dropdown.open {
                display: block !important;
            }
            .shop-product-grid {
                position: relative;
                z-index: 1;
            }
            .shop-product-grid .shop-product-card .product-details {
                padding: 10px 10px 12px;
            }
            .shop-product-grid .shop-product-card .product-name {
                font-weight: 400;
                font-size: 0.72rem;
                letter-spacing: -0.015em;
                line-height: 1.3;
                margin-bottom: 5px;
                display: -webkit-box;
                -webkit-line-clamp: 2;
                -webkit-box-orient: vertical;
                overflow: hidden;
            }

            @media (max-width: 640px) {
                .shop-product-grid .shop-product-card .product-details {
                    padding: 9px 8px 11px;
                }
                .shop-product-grid .shop-product-card .product-name {
                    font-size: 0.67rem;
                    letter-spacing: -0.02em;
                }
                .shop-cat-section {
                    margin-bottom: 14px;
                }
                .shop-cat-filters {
                    flex-wrap: nowrap;
                    overflow-x: auto;
                    overflow-y: hidden;
                    -webkit-overflow-scrolling: touch;
                    scrollbar-width: none;
                    padding: 2px 0 6px;
                    gap: 6px;
                    scroll-snap-type: x proximity;
                }
                .shop-cat-filters::-webkit-scrollbar {
                    display: none;
                }
                .shop-cat-filters .chip {
                    padding: 7px 13px;
                    font-size: 0.78rem;
                    scroll-snap-align: start;
                }
                /* Nonaktifkan dropdown child di dalam baris scroll, diganti #floatingCatDropdown di body */
                .shop-cat-filters .cat-dropdown-menu {
                    display: none !important;
                }
                .cat-dropdown-wrapper.show-menu > a.chip {
                    border-color: var(--primary-500);
                    color: var(--primary-700);
                    background: var(--primary-50, #fff7ed);
                }
                .cat-dropdown-wrapper.show-menu > a.chip.active {
                    background: var(--primary-600);
                    color: #fff;
                    border-color: var(--primary-600);
                }
            }
            </style>
            <script>
            document.addEventListener('DOMContentLoaded', function() {
                const mobileMq = window.matchMedia('(max-width: 640px)');
                const filterBar = document.querySelector('.shop-cat-filters');

                // Buat 1 dropdown global di document.body agar tidak terpotong overflow-x & selalu di atas produk
                const floatingMenu = document.createElement('div');
                floatingMenu.id = 'floatingCatDropdown';
                floatingMenu.className = 'cat-dropdown-menu floating-cat-dropdown';
                document.body.appendChild(floatingMenu);

                let openWrapper = null;

                function closeFloatingMenu() {
                    floatingMenu.classList.remove('open');
                    floatingMenu.innerHTML = '';
                    if (openWrapper) {
                        openWrapper.classList.remove('show-menu');
                        openWrapper = null;
                    }
                }

                function openFloatingMenuFor(wrapper, chipEl) {
                    let subs = [];
                    try { subs = JSON.parse(wrapper.dataset.subs || '[]'); } catch (err) { subs = []; }
                    if (!subs.length) return;

                    const parentId = wrapper.dataset.catId;
                    const parentName = wrapper.dataset.catName;
                    const parentUrl = wrapper.dataset.catUrl;
                    const currentCatId = wrapper.dataset.currentCatId;

                    floatingMenu.innerHTML = '';

                    // Opsi lihat semua di kategori induk
                    const allLink = document.createElement('a');
                    allLink.href = parentUrl;
                    allLink.textContent = 'Semua ' + parentName;
                    allLink.style.borderBottom = '1px solid rgba(0,0,0,0.06)';
                    allLink.style.fontWeight = '600';
                    if (String(currentCatId) === String(parentId)) {
                        allLink.className = 'active-sub';
                    }
                    floatingMenu.appendChild(allLink);

                    subs.forEach(function(s) {
                        const a = document.createElement('a');
                        a.href = s.url;
                        a.textContent = s.name;
                        if (String(currentCatId) === String(s.id)) {
                            a.className = 'active-sub';
                        }
                        floatingMenu.appendChild(a);
                    });

                    // Tampilkan dulu agar lebar dapat diukur dengan akurat
                    floatingMenu.style.visibility = 'hidden';
                    floatingMenu.classList.add('open');

                    const rect = chipEl.getBoundingClientRect();
                    const menuW = floatingMenu.offsetWidth || 190;
                    const menuH = floatingMenu.offsetHeight || 160;
                    let left = rect.left;
                    if (left + menuW > window.innerWidth - 8) {
                        left = Math.max(8, window.innerWidth - menuW - 8);
                    }
                    if (left < 8) left = 8;

                    let top = rect.bottom + 6;
                    if (top + menuH > window.innerHeight - 12 && rect.top > menuH + 12) {
                        top = rect.top - menuH - 6;
                    }

                    floatingMenu.style.left = left + 'px';
                    floatingMenu.style.top = top + 'px';
                    floatingMenu.style.visibility = 'visible';

                    document.querySelectorAll('.cat-dropdown-wrapper').forEach(w => w.classList.remove('show-menu'));
                    wrapper.classList.add('show-menu');
                    openWrapper = wrapper;
                }

                document.querySelectorAll('.cat-dropdown-wrapper > a.chip').forEach(function(el) {
                    el.addEventListener('click', function(e) {
                        const wrapper = this.parentNode;
                        const hasSubs = wrapper.dataset.subs && wrapper.dataset.subs !== '[]';
                        if (!hasSubs) return;

                        if (mobileMq.matches) {
                            e.preventDefault();
                            if (openWrapper === wrapper) {
                                closeFloatingMenu();
                            } else {
                                openFloatingMenuFor(wrapper, this);
                            }
                            return;
                        }

                        // Tablet/desktop touch screen: dropdown melayang di atas produk
                        if (window.matchMedia('(hover: none)').matches || 'ontouchstart' in window) {
                            if (!wrapper.classList.contains('show-menu')) {
                                e.preventDefault();
                                document.querySelectorAll('.cat-dropdown-wrapper').forEach(w => w.classList.remove('show-menu'));
                                wrapper.classList.add('show-menu');
                            }
                        }
                    });
                });

                // Tutup saat klik di luar
                document.addEventListener('click', function(e) {
                    if (!e.target.closest('.cat-dropdown-wrapper') && !e.target.closest('#floatingCatDropdown')) {
                        closeFloatingMenu();
                        document.querySelectorAll('.cat-dropdown-wrapper').forEach(w => w.classList.remove('show-menu'));
                    }
                });

                // Tutup saat geser baris kategori atau scroll halaman agar posisi dropdown tidak melayang terlepas
                if (filterBar) {
                    filterBar.addEventListener('scroll', closeFloatingMenu, { passive: true });
                }
                window.addEventListener('scroll', function() {
                    if (openWrapper) closeFloatingMenu();
                }, { passive: true });
                window.addEventListener('resize', closeFloatingMenu);
            });
            </script>
            
            <div class="shop-cat-section">
                <div class="shop-cat-filters">
                    <a href="?search=<?= urlencode($search) ?>&sort=<?= $sort ?><?= $isDiscount ? '&discount=1' : '' ?><?= $isFlashSale ? '&flash_sale=1' : '' ?>" class="chip <?= !$catId ? 'active' : '' ?>">Semua</a>
                    <?php foreach ($groupedCats as $pCat): ?>
                        <?php
                        $subIdsList = array_column($pCat['subs'], 'id');
                        $isActive = ($catId == $pCat['id'] || in_array($catId, $subIdsList));
                        $qsBase = '&search=' . urlencode($search) . '&sort=' . $sort . ($isDiscount ? '&discount=1' : '') . ($isFlashSale ? '&flash_sale=1' : '');
                        $parentUrl = '?category=' . $pCat['id'] . $qsBase;
                        $subsJsonData = array_map(fn($s) => [
                            'id'   => (int)$s['id'],
                            'name' => $s['name'],
                            'url'  => '?category=' . $s['id'] . $qsBase,
                        ], $pCat['subs']);
                        ?>
                        <div class="cat-dropdown-wrapper"
                             data-cat-id="<?= (int)$pCat['id'] ?>"
                             data-cat-name="<?= htmlspecialchars($pCat['name']) ?>"
                             data-cat-url="<?= htmlspecialchars($parentUrl) ?>"
                             data-current-cat-id="<?= (int)$catId ?>"
                             data-subs="<?= htmlspecialchars(json_encode($subsJsonData), ENT_QUOTES, 'UTF-8') ?>">
                            <a href="<?= htmlspecialchars($parentUrl) ?>" class="chip <?= $isActive ? 'active' : '' ?>">
                                <?= htmlspecialchars($pCat['name']) ?><?= count($pCat['subs']) > 0 ? ' ▾' : '' ?>
                            </a>
                            <?php if (count($pCat['subs']) > 0): ?>
                            <div class="cat-dropdown-menu">
                                <?php foreach ($pCat['subs'] as $sub): ?>
                                    <a href="?category=<?= $sub['id'] . $qsBase ?>" class="<?= $catId == $sub['id'] ? 'active-sub' : '' ?>">
                                        <?= htmlspecialchars($sub['name']) ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            
            <!-- Product Grid -->
            <div class="shop-product-grid">
                <?php if (empty($products)): ?>
                    <div style="grid-column:1/-1; text-align:center; padding:60px; color: var(--gray-400);">
                        <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="margin:0 auto 12px;"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        <h3>Produk Tidak Ditemukan</h3>
                        <p>Coba kata kunci lain atau kategori yang berbeda</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($products as $prod): 
                        $prodName = $prod['name'];
                        if (!empty($prod['variation_name']) && !in_array(strtolower($prod['variation_name']), ['random', 'default', ''])) {
                            $prodName .= ' - ' . $prod['variation_name'];
                        }
                    ?>
                        <a href="<?= BASE_URL ?>/shop/product.php?id=<?= $prod['id'] ?>&var_id=<?= $prod['var_id'] ?>" class="shop-product-card">
                            <div class="product-image">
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
                                <?php if (isset($prod['stock_qty']) && $prod['stock_qty'] <= 0): ?>
                                    <div class="out-of-stock-overlay"><span>Sold Out</span></div>
                                <?php endif; ?>
                                <div class="buy-now-btn">Buy now</div>
                            </div>
                            <div class="product-details">
                                <?php 
                                $displaySku = !empty($prod['var_sku']) ? $prod['var_sku'] : ($prod['prod_sku'] ?? '');
                                if ($displaySku): ?>
                                    <span class="product-category" style="letter-spacing:0.04em; font-weight:700; font-family:monospace;"><?= htmlspecialchars($displaySku) ?></span>
                                <?php endif; ?>
                                <h3 class="product-name"><?= htmlspecialchars($prodName) ?></h3>
                                <div class="product-price">
                                    <?php 
                                    $finalPrice = $prod['price'] ?? 0;
                                    $hasDiscount = false;
                                    $discountBadgeText = '';

                                    $activePromo = getActivePromoDiscount($prod['var_id'] ?? null, $prod['id'] ?? null, 1, $isMemberCustomer);
                                    if ($activePromo) {
                                        $hasDiscount = true;
                                        if ($activePromo['discount_type'] === 'percent') {
                                            $discountBadgeText = '-' . (float)$activePromo['discount_value'] . '%';
                                            $finalPrice = $finalPrice - ($finalPrice * (float)$activePromo['discount_value'] / 100);
                                        } else {
                                            $discountBadgeText = '-' . formatRupiah($activePromo['discount_value']);
                                            $finalPrice = max(0, $finalPrice - (float)$activePromo['discount_value']);
                                        }
                                    } elseif ($priceType === 'Umum' && !empty($prod['discount_percent']) && $prod['discount_percent'] > 0) {
                                        $hasDiscount = true;
                                        $discountBadgeText = '-' . (int)$prod['discount_percent'] . '%';
                                        $finalPrice = $finalPrice - ($finalPrice * $prod['discount_percent'] / 100);
                                    }
                                    
                                    if ($hasDiscount): ?>
                                        <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through; margin-bottom: 2px;">
                                            <?= formatRupiah($prod['price']) ?>
                                            <span class="badge" style="background:var(--danger);color:#fff;margin-left:4px;font-size:0.6rem;"><?= $discountBadgeText ?></span>
                                            <?php if ($activePromo && !empty($activePromo['is_flash_sale'])): ?>
                                                <span class="badge" style="background:linear-gradient(135deg,#f97316,#dc2626);color:#fff;margin-left:2px;font-size:0.6rem;">⚡ Flash Sale</span>
                                            <?php endif; ?>
                                            <?php if ($activePromo && !empty($activePromo['member_only'])): ?>
                                                <span class="badge" style="background:#4f46e5;color:#fff;margin-left:2px;font-size:0.6rem;">Member</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif (isset($prod['umum_price']) && $prod['umum_price'] > $prod['price']): ?>
                                        <div style="font-size: 0.8rem; color: #9ca3af; text-decoration: line-through;"><?= formatRupiah($prod['umum_price']) ?></div>
                                    <?php endif; ?>
                                    <span style="<?= $hasDiscount ? 'color:#ea580c; font-weight:800;' : '' ?>">
                                        <?= formatRupiah($finalPrice) ?>
                                    </span>
                                </div>
                                <?= renderShopStockSoldHtml($prod['stock_qty'] ?? 0, $prod['sold_qty'] ?? 0) ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            
            <!-- Pagination removed to allow infinite scroll visually -->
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
    <script src="<?= ASSETS_URL ?>/js/app.js"></script>
</body>
</html>
