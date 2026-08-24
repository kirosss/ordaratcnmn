<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
if (!ordarat_installed()) { http_response_code(503); exit; }
ordarat_ensure_branch_schema();
ordarat_ensure_admin_schema();
if (!is_admin()) { http_response_code(401); header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>false,'message'=>'غير مصرح.'], JSON_UNESCAPED_UNICODE); exit; }
require_permission('orders_view', true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $mode=(string)($_GET['mode']??'');
    if($mode==='internal_order_data'){
        require_permission('orders_manage',true);
        $branches=admin_visible_branches(false);
        $menus=db()->query("SELECT m.id,m.name,m.base_price,m.image_path,m.is_available,c.name category_name FROM menu_items m JOIN categories c ON c.id=m.category_id WHERE c.is_active=1 AND m.is_available=1 ORDER BY c.sort_order,c.name,m.sort_order,m.name")->fetchAll();
        $menuIds=array_map('intval',array_column($menus,'id'));$sizes=[];$addons=[];
        if($menuIds){$ph=implode(',',array_fill(0,count($menuIds),'?'));$st=db()->prepare("SELECT id,menu_item_id,name,price,sort_order FROM menu_sizes WHERE menu_item_id IN ($ph) ORDER BY sort_order,id");$st->execute($menuIds);foreach($st->fetchAll() as $r)$sizes[(int)$r['menu_item_id']][]=['id'=>(int)$r['id'],'name'=>(string)$r['name'],'price'=>(float)$r['price']];$st=db()->prepare("SELECT mia.menu_item_id,a.id,a.name,a.price,a.sort_order FROM menu_item_addons mia JOIN addons a ON a.id=mia.addon_id WHERE mia.menu_item_id IN ($ph) AND a.is_active=1 ORDER BY a.sort_order,a.id");$st->execute($menuIds);foreach($st->fetchAll() as $r)$addons[(int)$r['menu_item_id']][]=['id'=>(int)$r['id'],'name'=>(string)$r['name'],'price'=>(float)$r['price']];}
        foreach($menus as &$m){$m['id']=(int)$m['id'];$m['base_price']=(float)$m['base_price'];$m['sizes']=$sizes[$m['id']]??[];$m['addons']=$addons[$m['id']]??[];}unset($m);
        echo json_encode(['ok'=>true,'branches'=>array_map(function($b){$zones=branch_delivery_zones((int)$b['id'],true);return ['id'=>(int)$b['id'],'name'=>$b['name'],'delivery_fee'=>(float)$b['delivery_fee'],'min_order_amount'=>(float)$b['min_order_amount'],'estimated_delivery_time'=>$b['estimated_delivery_time'],'accepting_orders'=>(bool)$b['accepting_orders'],'zones'=>array_map(fn($z)=>['id'=>(int)$z['id'],'name'=>(string)($z['sub_district']?:$z['district']?:'منطقة'),'district'=>(string)$z['district'],'delivery_fee'=>(float)$z['delivery_fee']],$zones)];},$branches),'menu'=>$menus],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }
    if($mode==='customer_search'){
        require_permission('orders_manage',true);ordarat_ensure_customer_schema();$q=trim((string)($_GET['q']??''));$phone=normalize_phone($q);if($q===''||strlen($q)<2){echo json_encode(['ok'=>true,'customers'=>[]],JSON_UNESCAPED_UNICODE);exit;}
        $like='%'.$q.'%';$params=[$like,$like];$sql='SELECT id,phone,name,email FROM customers WHERE name LIKE ? OR phone LIKE ?';if($phone!==''&&$phone!==$q){$sql.=' OR phone LIKE ?';$params[]='%'.$phone.'%';}$sql.=' ORDER BY updated_at DESC LIMIT 8';$st=db()->prepare($sql);$st->execute($params);$rows=$st->fetchAll();foreach($rows as &$c){$as=db()->prepare('SELECT id,label,address,building_floor,notes,branch_id,zone_id,zone_name,latitude,longitude,is_default FROM customer_addresses WHERE customer_id=? ORDER BY is_default DESC,updated_at DESC LIMIT 10');$as->execute([(int)$c['id']]);$c['addresses']=$as->fetchAll();}unset($c);echo json_encode(['ok'=>true,'customers'=>$rows],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }

    if($mode==='order_alert'){
        $since=max(0,(int)($_GET['since']??0));
        $bootstrap=!empty($_GET['bootstrap']);
        $params=[];
        $scopeSql=admin_branch_scope_sql('o.branch_id',$params);
        $latestStmt=db()->prepare("SELECT COALESCE(MAX(o.id),0) FROM orders o WHERE 1=1{$scopeSql}");
        $latestStmt->execute($params);
        $latestId=(int)$latestStmt->fetchColumn();
        if($bootstrap || $since<=0){
            echo json_encode(['ok'=>true,'latest_id'=>$latestId,'new_orders'=>[],'count'=>0],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
        }
        if($latestId<=$since){
            echo json_encode(['ok'=>true,'latest_id'=>$latestId,'new_orders'=>[],'count'=>0],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
        }
        $params=[];
        $scopeSql=admin_branch_scope_sql('o.branch_id',$params);
        $params[]=$since;
        $st=db()->prepare("SELECT o.id,o.order_number,o.customer_name,o.total,o.status,o.branch_id,COALESCE(NULLIF(o.branch_name,''),b.name,'') branch_name,o.created_at FROM orders o LEFT JOIN branches b ON b.id=o.branch_id WHERE 1=1{$scopeSql} AND o.id>? ORDER BY o.id ASC LIMIT 12");
        $st->execute($params);
        $rows=[];
        foreach($st->fetchAll() as $r){$rows[]=['id'=>(int)$r['id'],'order_number'=>(string)$r['order_number'],'customer_name'=>(string)$r['customer_name'],'total'=>(float)$r['total'],'status'=>(string)$r['status'],'branch_id'=>(int)$r['branch_id'],'branch_name'=>(string)$r['branch_name'],'created_at'=>(string)$r['created_at']];}
        echo json_encode(['ok'=>true,'latest_id'=>$latestId,'new_orders'=>$rows,'count'=>count($rows)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
    }

    $statusFilter = (string)($_GET['status'] ?? 'all');
    $search = trim((string)($_GET['search'] ?? ''));
    $branchFilter = max(0, (int)($_GET['branch_id'] ?? 0));
    $ordersPage = max(1, (int)($_GET['page'] ?? 1));
    $ordersPerPage = 10;

    if (!in_array($statusFilter, ['all','pending','preparing','delivering','completed','cancelled'], true)) {
        $statusFilter = 'all';
    }

    // Only branches that actually have at least one order appear in the filter.
    $branchParams=[];
    $branchSql="SELECT b.id, b.name, COUNT(o.id) AS order_count FROM branches b INNER JOIN orders o ON o.branch_id = b.id WHERE 1=1".admin_branch_scope_sql('b.id',$branchParams)." GROUP BY b.id, b.name, b.sort_order HAVING COUNT(o.id) > 0 ORDER BY b.sort_order ASC, b.name ASC";
    $branchStmt=db()->prepare($branchSql);$branchStmt->execute($branchParams);$branchRows=$branchStmt->fetchAll();

    $where = ' WHERE 1=1';
    $params = [];
    $where .= admin_branch_scope_sql('branch_id', $params);
    if ($branchFilter > 0) { $where .= ' AND branch_id=?'; $params[] = $branchFilter; }
    if (in_array($statusFilter, ['pending','preparing','delivering','completed','cancelled'], true)) { $where .= ' AND status=?'; $params[] = $statusFilter; }
    if ($search !== '') {
        $where .= ' AND (order_number LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)';
        $like = '%'.$search.'%';
        array_push($params, $like, $like, $like);
    }
    $countStmt = db()->prepare('SELECT COUNT(*) FROM orders'.$where);
    $countStmt->execute($params);
    $ordersTotal = (int)$countStmt->fetchColumn();
    $ordersPages = max(1, (int)ceil($ordersTotal / $ordersPerPage));
    if ($ordersPage > $ordersPages) { $ordersPage = $ordersPages; }
    $sql = 'SELECT * FROM orders'.$where.' ORDER BY id DESC LIMIT ? OFFSET ?';
    $pageParams = $params;
    $pageParams[] = $ordersPerPage;
    $pageParams[] = ($ordersPage - 1) * $ordersPerPage;
    $stmt = db()->prepare($sql);
    $stmt->execute($pageParams);
    $orders = $stmt->fetchAll();

    // Hydrate order items in bulk for AJAX rendering.
    // This deliberately avoids calling order_with_items() once per order because
    // the latter also loads branch contact fields and can make an otherwise valid
    // admin filter request fail if an older installation has incomplete branch data.
    $orderIds = array_values(array_unique(array_map(static fn($row) => (int)$row['id'], $orders)));
    $itemsByOrder = [];
    if ($orderIds) {
        $ph = implode(',', array_fill(0, count($orderIds), '?'));
        $itemStmt = db()->prepare("SELECT * FROM order_items WHERE order_id IN ($ph) ORDER BY order_id, id");
        $itemStmt->execute($orderIds);
        $itemRows = $itemStmt->fetchAll();
        $itemIds = [];
        $itemIndex = [];
        foreach ($itemRows as &$itemRow) {
            $itemRow['id'] = (int)($itemRow['id'] ?? 0);
            $itemRow['quantity'] = (int)($itemRow['quantity'] ?? 1);
            $itemRow['unit_price'] = (float)($itemRow['unit_price'] ?? 0);
            $itemRow['line_total'] = (float)($itemRow['line_total'] ?? 0);
            foreach (['item_name','size_name','notes'] as $field) {
                $itemRow[$field] = isset($itemRow[$field]) && $itemRow[$field] !== null ? (string)$itemRow[$field] : '';
            }
            $itemRow['_addons'] = [];
            $itemIds[] = $itemRow['id'];
            $itemsByOrder[(int)$itemRow['order_id']][] = $itemRow;
            $itemIndex[$itemRow['id']] = [(int)$itemRow['order_id'], count($itemsByOrder[(int)$itemRow['order_id']]) - 1];
        }
        unset($itemRow);
        if ($itemIds) {
            $aph = implode(',', array_fill(0, count($itemIds), '?'));
            $addonStmt = db()->prepare("SELECT * FROM order_item_addons WHERE order_item_id IN ($aph) ORDER BY id");
            $addonStmt->execute($itemIds);
            foreach ($addonStmt->fetchAll() as $addonRow) {
                $oid = (int)$addonRow['order_item_id'];
                if (isset($itemIndex[$oid])) {
                    [$orderIdForItem, $itemOffset] = $itemIndex[$oid];
                    $itemsByOrder[$orderIdForItem][$itemOffset]['_addons'][] = $addonRow;
                }
            }
        }
    }
    // Normalize legacy/nullable order values before rendering. Older databases may
    // contain NULLs in fields that are NOT NULL in the current schema; strict PHP
    // type declarations must never turn one malformed legacy row into an HTTP 500.
    foreach ($orders as &$orderRow) {
        $orderRow['id'] = (int)($orderRow['id'] ?? 0);
        foreach (['order_number','branch_name','customer_name','customer_phone','customer_address','building_floor','customer_notes','order_type','payment_method','status','coupon_code','created_at'] as $field) {
            $orderRow[$field] = isset($orderRow[$field]) && $orderRow[$field] !== null ? (string)$orderRow[$field] : '';
        }
        foreach (['subtotal','delivery_fee','discount','total'] as $field) {
            $orderRow[$field] = isset($orderRow[$field]) && $orderRow[$field] !== null && $orderRow[$field] !== '' ? (float)$orderRow[$field] : 0.0;
        }
        $orderRow['_items'] = $itemsByOrder[$orderRow['id']] ?? [];
    }
    unset($orderRow);

    $cfg = settings();
    $csrf = csrf_token();
    if (!defined('ORDARAT_ADMIN_CONTEXT')) define('ORDARAT_ADMIN_CONTEXT', true);
    ob_start();
    require __DIR__ . '/order-list.php';
    $html = ob_get_clean();

    echo json_encode([
        'ok' => true,
        'count' => $ordersTotal,
        'page' => $ordersPage,
        'total_pages' => $ordersPages,
        'pagination' => admin_pagination($ordersPage, $ordersTotal, $ordersPerPage, 'orders'),
        'html' => $html,
        'branches' => array_map(static function(array $row): array {
            return ['id'=>(int)$row['id'], 'name'=>(string)$row['name'], 'count'=>(int)$row['order_count']];
        }, $branchRows),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    while (ob_get_level() > 0) { ob_end_clean(); }
    error_log(sprintf('Ordarat admin AJAX orders error: %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
    http_response_code(500);
    echo json_encode(['ok'=>false,'message'=>'تعذر تحديث الطلبات الآن.'], JSON_UNESCAPED_UNICODE);
}
