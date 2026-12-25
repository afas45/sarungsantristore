<?php
/**
 * Kasir Ibtidaiyah - API Produk
 * Endpoint AJAX untuk POS & E-commerce
 */
require_once __DIR__ . '/../config/app.php';

$db = Database::conn();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// GET: Search / List products
if ($method === 'GET') {
    $action = $_GET['action'] ?? 'search';
    
    if ($action === 'search') {
        $q = sanitize($_GET['q'] ?? '');
        $category = (int)($_GET['category'] ?? 0);
        $limit = min(50, max(1, (int)($_GET['limit'] ?? 20)));
        
        $where = "WHERE p.is_active = 1 AND pv.is_active = 1";
        $params = [];
        
        if ($q) {
            $where .= " AND (p.name LIKE ? OR p.sku LIKE ? OR pv.sku LIKE ?)";
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }
        if ($category) {
            $stmtSub = $db->prepare("SELECT id FROM categories WHERE parent_id = ?");
            $stmtSub->execute([$category]);
            $subIds = $stmtSub->fetchAll(PDO::FETCH_COLUMN);
            $subIds[] = $category;
            $inPlaceholders = str_repeat('?,', count($subIds) - 1) . '?';
            $where .= " AND p.category_id IN ($inPlaceholders)";
            foreach ($subIds as $sId) {
                $params[] = $sId;
            }
        }
        
        ensureWarehouseSchema($db);
        $locMap  = getLocationMap($db);
        $whId    = (int)($locMap['WAREHOUSE'] ?? 0);
        $shelfId = (int)($locMap['STORE_SHELF'] ?? 0);

        $stmt = $db->prepare("
            SELECT 
                p.id as product_id,
                p.name as product_name,
                p.sku as product_sku,
                p.image,
                c.name as category_name,
                pv.id as variation_id,
                pv.sku as variation_sku,
                pv.variation_name,
                pv.image as variation_image,
                pv.stock_qty as cache_stock_qty,
                COALESCE(ib_s.quantity, 0) as shelf_qty,
                COALESCE(ib_s.reserved_ecommerce_qty, 0) as shelf_reserved,
                COALESCE(ib_w.quantity, 0) as warehouse_qty,
                COALESCE(ib_w.reserved_ecommerce_qty, 0) as warehouse_reserved,
                GREATEST(0, COALESCE(ib_s.quantity, 0) - COALESCE(ib_s.reserved_ecommerce_qty, 0)) as stock_qty,
                pv.base_price
            FROM products p
            JOIN product_variations pv ON pv.product_id = p.id
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN inventory_balances ib_s ON ib_s.product_variation_id = pv.id AND ib_s.location_id = $shelfId
            LEFT JOIN inventory_balances ib_w ON ib_w.product_variation_id = pv.id AND ib_w.location_id = $whId
            $where
            ORDER BY p.name, pv.variation_name
            LIMIT $limit
        ");
        $stmt->execute($params);
        $products = $stmt->fetchAll();
        
        // Check if cashier is allowed to view stock count
        $showStockVal = !isLoggedIn() || !isCashier() || hasPermission('action_view_stock');

        // Fetch active product discounts
        ensureProductDiscountsFlashSaleColumns($db);
        $today = date('Y-m-d');
        $now   = date('Y-m-d H:i:s');
        $activeDiscounts = $db->query("
            SELECT * FROM product_discounts 
            WHERE is_active = 1 
              AND (start_date IS NULL OR start_date <= '$today')
              AND (end_date IS NULL OR end_date >= '$today')
              AND (
                  is_flash_sale = 0
                  OR (
                      (flash_sale_start IS NULL OR flash_sale_start <= '$now')
                      AND (flash_sale_end IS NULL OR flash_sale_end >= '$now')
                  )
              )
            ORDER BY is_flash_sale DESC
        ")->fetchAll();

        // Attach tiered prices & promo discounts
        $priceType = sanitize($_GET['price_type'] ?? 'Umum');
        foreach ($products as &$prod) {
            $shelfQty = (int)($prod['shelf_qty'] ?? 0);
            $whQty    = (int)($prod['warehouse_qty'] ?? 0);
            $resQty   = (int)($prod['shelf_reserved'] ?? 0) + (int)($prod['warehouse_reserved'] ?? 0);
            $posAvail = max(0, $shelfQty - (int)($prod['shelf_reserved'] ?? 0));
            $ecomAvail = max(0, ($shelfQty + $whQty) - $resQty);

            $prod['shelf_qty'] = $shelfQty;
            $prod['warehouse_qty'] = $whQty;
            $prod['reserved_qty'] = $resQty;
            $prod['pos_available_qty'] = $posAvail;
            $prod['ecommerce_available_qty'] = $ecomAvail;
            // POS hanya boleh menjual stok Rak Toko (STORE_SHELF - reserved Rak)
            $prod['stock_qty'] = $posAvail;
            $prod['is_out_of_stock'] = $posAvail <= 0;
            if (!$showStockVal) {
                $prod['stock_qty'] = null;
                $prod['warehouse_qty'] = null;
            }
            $stmt2 = $db->prepare("SELECT pp.label, pt.name as price_type, pp.min_qty, pp.selling_price FROM product_prices pp JOIN price_types pt ON pp.price_type_id = pt.id WHERE pp.product_id = ? ORDER BY pt.name, pp.min_qty");
            $stmt2->execute([$prod['product_id']]);
            $prod['tiers'] = $stmt2->fetchAll();
            
            // Default selling price based on requested price_type
            $prod['selling_price'] = $prod['base_price'];
            foreach ($prod['tiers'] as $t) {
                if ($t['min_qty'] == 1 && $t['price_type'] === $priceType) {
                    $prod['selling_price'] = $t['selling_price'];
                    break;
                }
            }
            // Fallback to 'Eceran' or 'Umum' if no price_type match
            if ($prod['selling_price'] == $prod['base_price']) {
                foreach ($prod['tiers'] as $t) {
                    if ($t['min_qty'] == 1 && ($t['price_type'] === 'Eceran' || $t['price_type'] === 'Umum')) {
                        $prod['selling_price'] = $t['selling_price'];
                        break;
                    }
                }
            }

            // Check matching product discount
            $prod['promo'] = null;
            foreach ($activeDiscounts as $ad) {
                $matchVar = $ad['product_variation_id'] && $ad['product_variation_id'] == $prod['variation_id'];
                $matchProd = $ad['product_id'] && $ad['product_id'] == $prod['product_id'];
                $matchAll = empty($ad['product_variation_id']) && empty($ad['product_id']);

                if ($matchVar || $matchProd || $matchAll) {
                    $prod['promo'] = [
                        'id' => (int)$ad['id'],
                        'name' => $ad['name'],
                        'type' => $ad['discount_type'],
                        'value' => (float)$ad['discount_value'],
                        'member_only' => (int)$ad['member_only'],
                        'min_qty' => (int)$ad['min_qty'],
                        'is_flash_sale' => (int)($ad['is_flash_sale'] ?? 0),
                        'flash_sale_end' => $ad['flash_sale_end'] ?? null
                    ];
                    break;
                }
            }

            // Apply promo discount to selling_price for display (min_qty=1 only)
            if ($prod['promo'] && $prod['promo']['min_qty'] <= 1) {
                $prod['original_price'] = $prod['selling_price'];
                if ($prod['promo']['type'] === 'percent') {
                    $prod['selling_price'] = round($prod['selling_price'] - ($prod['selling_price'] * $prod['promo']['value'] / 100));
                } else {
                    $prod['selling_price'] = max(0, $prod['selling_price'] - $prod['promo']['value']);
                }
            }
        }
        unset($prod);
        
        jsonResponse(['success' => true, 'data' => $products]);
    }
    
    if ($action === 'categories') {
        $stmt = $db->query("
            SELECT c.id, c.name, c.parent_id, p.name as parent_name 
            FROM categories c 
            LEFT JOIN categories p ON c.parent_id = p.id
            ORDER BY COALESCE(c.parent_id, c.id) ASC, (c.parent_id IS NOT NULL) ASC, c.sort_order ASC, c.name ASC
        ");
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }
    
    if ($action === 'customers') {
        $q = sanitize($_GET['q'] ?? '');
        $stmt = $db->prepare("
            SELECT c.id, c.name, c.phone, c.credit_limit, c.is_member, c.membership_tier_id,
                   pt.name as price_type_name,
                   mt.name as tier_name, mt.color as tier_color,
                   mt.discount_percent as tier_discount_percent, mt.min_transaction as tier_min_transaction
            FROM customers c 
            LEFT JOIN price_types pt ON c.price_type_id = pt.id 
            LEFT JOIN membership_tiers mt ON c.membership_tier_id = mt.id
            WHERE c.name LIKE ? OR c.phone LIKE ? 
            ORDER BY c.name LIMIT 20
        ");
        $stmt->execute(["%$q%", "%$q%"]);
        jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);
    }
}

jsonResponse(['success' => false, 'message' => 'Invalid request'], 400);
