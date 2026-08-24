<?php

declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/pdf_menu_import.php';
if (!ordarat_installed()) { header('Location: ../install.php'); exit; }
ordarat_ensure_admin_schema();
$csrf = csrf_token();
$loginError = '';

if (!is_admin() && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    require_csrf_or_fail($_POST['csrf'] ?? null);
    if (!rate_limit('admin_login', 5, 300)) {
        $loginError = 'محاولات تسجيل دخول كثيرة. انتظر 5 دقائق ثم حاول مرة أخرى.';
    } else {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $stmt = db()->prepare('SELECT id,username,password_hash,role,is_active,branch_scope_all FROM admins WHERE username=? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    if ($admin && (int)$admin['is_active'] === 1 && password_verify($password, $admin['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_username'] = $admin['username'];
        $_SESSION['admin_role'] = $admin['role'];
        header('Location: index.php'); exit;
    }
    $loginError = 'اسم المستخدم أو كلمة المرور غير صحيحة.';
    }
}

if (!is_admin()):
?>
<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&display=swap" rel="stylesheet"><title>دخول الإدارة</title><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.4/css/bulma.min.css"><link rel="stylesheet" href="../assets/css/admin.css?v=2.11.6"><link rel="stylesheet" href="../assets/css/admin-bulma.css?v=2.11.6"></head>
<body class="login-body"><main class="login-card"><div class="admin-logo">🔐</div><h1>لوحة إدارة Ordarat</h1><p>تسجيل دخول Server-side آمن لإدارة المنيو والطلبات.</p><?php if($loginError):?><div class="flash error"><?=e($loginError)?></div><?php endif;?><form method="post" class="stack"><input type="hidden" name="action" value="login"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><label>اسم المستخدم<input name="username" required autofocus autocomplete="username"></label><label>كلمة المرور<input name="password" type="password" required autocomplete="current-password"></label><button class="button is-primary btn primary" type="submit">تسجيل الدخول</button></form><a class="back-link" href="../index.php">← العودة للمنيو</a></main></body></html>
<?php exit; endif;

$cfg = settings();
$permissionTabs = ['overview'=>'dashboard_view','orders'=>'orders_view','menu'=>'menu_view','reports'=>'reports_view','branches'=>'branches_view','customers'=>'customers_view','notifications'=>'customers_manage','settings'=>'settings_view','users'=>'users_manage'];
$tab = (string)($_GET['tab'] ?? 'overview');
$allowedTabs = array_keys(array_filter($permissionTabs, static fn($perm) => admin_has_permission($perm)));
if (!$allowedTabs) { http_response_code(403); exit('لا توجد صلاحيات مفعلة لهذا الحساب.'); }
if (!in_array($tab, $allowedTabs, true)) $tab=$allowedTabs[0];
$flash = flash_message();
$tabLabels=['overview'=>'لوحة التحكم','orders'=>'الطلبات','menu'=>'المنيو','reports'=>'التقارير','branches'=>'الفروع والتوصيل','customers'=>'العملاء','notifications'=>'الإشعارات','settings'=>'الإعدادات','users'=>'المستخدمون'];
$tabLabel=$tabLabels[$tab]??'لوحة التحكم';
$statParams=[];$statScope=admin_branch_scope_sql('branch_id',$statParams);
$st=db()->prepare("SELECT COALESCE(SUM(CASE WHEN status <> 'cancelled' THEN total ELSE 0 END),0) total_revenue, COUNT(*) total_orders, SUM(status IN ('pending','preparing','delivering')) active_orders, SUM(status='completed') completed_orders FROM orders WHERE 1=1{$statScope}");
$st->execute($statParams);$statsRow=$st->fetch() ?: [];
$totalRevenue=(float)($statsRow['total_revenue']??0);$totalOrders=(int)($statsRow['total_orders']??0);$activeOrders=(int)($statsRow['active_orders']??0);$completedOrders=(int)($statsRow['completed_orders']??0);$avgOrder=$totalOrders?$totalRevenue/$totalOrders:0;

?>
<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&display=swap" rel="stylesheet"><title>لوحة إدارة <?=e($cfg['site_name'])?></title><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bulma@1.0.4/css/bulma.min.css"><link rel="stylesheet" href="../assets/css/admin.css?v=2.11.6"><link rel="stylesheet" href="../assets/css/admin-bulma.css?v=2.11.6"></head>
<body class="admin-body">
<div class="admin-app">
<aside class="modern-sidebar" id="modernSidebar" aria-label="التنقل الإداري">
  <div class="sidebar-brand"><div class="sidebar-brand-mark">🍽</div><div><strong><?=e($cfg['site_name'])?></strong><small>ORDARAT ADMIN</small></div></div>
  <button class="sidebar-close" id="sidebarClose" type="button" aria-label="إغلاق القائمة">×</button>
  <nav class="sidebar-nav menu">
    <div class="sidebar-section-title">الرئيسية</div>
    <?php if(admin_has_permission('dashboard_view')):?><a class="sidebar-link <?=$tab==='overview'?'active':''?>" href="?tab=overview"><span class="nav-ico">⌂</span><span>لوحة التحكم</span></a><?php endif;?>
    <div class="sidebar-section-title">المبيعات</div>
    <?php if(admin_has_permission('orders_view')):?><a class="sidebar-link <?=$tab==='orders'?'active':''?>" href="?tab=orders"><span class="nav-ico">▤</span><span>الطلبات</span><?php if($activeOrders>0):?><em><?=$activeOrders?></em><?php endif;?></a><?php endif;?>
    <?php if(admin_has_permission('menu_view')):?><a class="sidebar-link <?=$tab==='menu'?'active':''?>" href="?tab=menu"><span class="nav-ico">◫</span><span>المنيو</span></a><?php endif;?>
    <?php if(admin_has_permission('customers_view')):?><a class="sidebar-link <?=$tab==='customers'?'active':''?>" href="?tab=customers"><span class="nav-ico">♙</span><span>العملاء</span></a><?php endif;?>
    <div class="sidebar-section-title">التشغيل</div>
    <?php if(admin_has_permission('branches_view')):?><a class="sidebar-link <?=$tab==='branches'?'active':''?>" href="?tab=branches"><span class="nav-ico">⌂</span><span>الفروع والتوصيل</span></a><?php endif;?>
    <?php if(admin_has_permission('reports_view')):?><a class="sidebar-link <?=$tab==='reports'?'active':''?>" href="?tab=reports"><span class="nav-ico">⌁</span><span>التقارير</span></a><?php endif;?>
    <div class="sidebar-section-title">التسويق</div>
    <?php if(admin_has_permission('settings_view')):?><a class="sidebar-link <?=$tab==='settings'?'active':''?>" href="?tab=settings#settings-coupons"><span class="nav-ico">%</span><span>الكوبونات</span></a><?php endif;?>
    <?php if(admin_has_permission('customers_manage')):?><a class="sidebar-link <?=$tab==='notifications'?'active':''?>" href="?tab=notifications"><span class="nav-ico">◉</span><span>الإشعارات</span></a><?php endif;?>
    <div class="sidebar-section-title">النظام</div>
    <?php if(admin_has_permission('settings_view')):?><a class="sidebar-link <?=$tab==='settings'?'active':''?>" href="?tab=settings"><span class="nav-ico">⚙</span><span>الإعدادات</span></a><?php endif;?>
    <?php if(admin_has_permission('users_manage')):?><a class="sidebar-link <?=$tab==='users'?'active':''?>" href="?tab=users"><span class="nav-ico">♟</span><span>المستخدمون</span></a><?php endif;?>
  </nav>
  <div class="sidebar-bottom"><a href="../index.php" target="_blank" class="store-mini"><span>↗</span><div><b>معاينة المتجر</b><small>فتح الواجهة</small></div></a><form method="post" action="action.php"><?=admin_post_hidden('logout',$tab,$csrf)?><button class="logout-mini" type="submit"><span>↪</span> خروج</button></form></div>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="admin-main">
<header class="modern-topbar">
  <div class="topbar-start"><button class="mobile-menu-btn" id="mobileMenuBtn" type="button" aria-label="فتح القائمة">☰</button><div class="breadcrumbs"><a href="?tab=overview">الرئيسية</a><span>/</span><b><?=e($tabLabel)?></b></div></div>
  <div class="topbar-actions"><label class="global-search"><span>⌕</span><input id="adminGlobalSearch" type="search" placeholder="ابحث في الطلبات..." aria-label="بحث سريع في الطلبات"><kbd>Ctrl K</kbd></label><?php if(admin_has_permission('orders_view')):?><button class="icon-btn order-sound-toggle" id="orderSoundToggle" type="button" title="تفعيل صوت الطلبات" aria-label="تفعيل صوت الطلبات"><span id="orderSoundIcon">🔕</span><em id="orderAlertBadge" hidden>0</em></button><?php endif;?><button class="icon-btn" id="adminThemeToggle" type="button" title="الوضع الداكن">☾</button><a class="top-profile" href="?tab=users"><span class="avatar"><?=e(mb_strtoupper(mb_substr((string)($_SESSION['admin_username']??'A'),0,1,'UTF-8')))?></span><span><b><?=e($_SESSION['admin_username']??'Admin')?></b><small>مدير النظام</small></span></a></div>
</header>
<main class="admin-container page-wrap">
<?php if($flash):?><div class="flash <?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif;?>

<?php if($tab==='overview'):
$p=[];$sc=admin_branch_scope_sql('branch_id',$p);$st=db()->prepare('SELECT * FROM orders WHERE 1=1'.$sc.' ORDER BY id DESC LIMIT 8');$st->execute($p);$latest=$st->fetchAll();
$p=[];$sc=admin_branch_scope_sql('branch_id',$p);$st=db()->prepare("SELECT DATE(created_at) d, COUNT(*) c, COALESCE(SUM(CASE WHEN status<>'cancelled' THEN total ELSE 0 END),0) r FROM orders WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)".$sc." GROUP BY DATE(created_at) ORDER BY d");$st->execute($p);$daily=$st->fetchAll();
$maxDaily=1;foreach($daily as $d)$maxDaily=max($maxDaily,(int)$d['c']);
?>
<section class="welcome"><div><span class="pill <?=$cfg['is_open']?'open':'closed'?>">● <?=$cfg['is_open']?'المطعم مفتوح':'المطعم مغلق'?></span><h1>أهلاً، <?=e($_SESSION['admin_username']??'مدير')?></h1><p>متابعة سريعة لأداء المطعم والطلبات الحالية.</p></div><?php if(admin_has_permission('orders_view')):?><a class="button is-primary btn primary" href="?tab=orders">إدارة الطلبات</a><?php endif;?></section>
<div class="stats"><div class="stat"><small>إجمالي المبيعات</small><b><?=money($totalRevenue)?> <?=e($cfg['currency'])?></b><span>باستثناء الملغي</span></div><div class="stat"><small>إجمالي الطلبات</small><b><?=$totalOrders?></b><span><?=$activeOrders?> طلب نشط</span></div><div class="stat"><small>متوسط الطلب</small><b><?=money($avgOrder)?> <?=e($cfg['currency'])?></b><span>متوسط القيمة</span></div><div class="stat"><small>طلبات مكتملة</small><b><?=$completedOrders?></b><span>تم التسليم</span></div></div>
<div class="two-col"><section class="card"><div class="card-head"><h2>الطلبات خلال آخر 7 أيام</h2></div><div class="bars"><?php if(!$daily):?><div class="empty">لا توجد بيانات بعد.</div><?php else:foreach($daily as $d):?><div class="bar-item"><div class="bar" style="height:<?=max(8,round(((int)$d['c']/$maxDaily)*130))?>px"><span><?=$d['c']?></span></div><small><?=e(date('d/m',strtotime($d['d'])))?></small></div><?php endforeach;endif;?></div></section><section class="card"><div class="card-head"><h2>أحدث الطلبات</h2><a href="?tab=orders">عرض الكل</a></div><div class="mini-orders"><?php if(!$latest):?><div class="empty">لا توجد طلبات بعد.</div><?php else:foreach($latest as $o):?><a href="?tab=orders&search=<?=urlencode($o['order_number'])?>"><span><b>#<?=e($o['order_number'])?></b><small><?=e($o['customer_name'])?> • <?=e(date('H:i',strtotime($o['created_at'])))?></small></span><span class="status <?=order_status_class($o['status'])?>"><?=e(order_status_label($o['status']))?></span><strong><?=money($o['total'])?> <?=e($cfg['currency'])?></strong></a><?php endforeach;endif;?></div></section></div>

<?php elseif($tab==='orders'):
$statusFilter=(string)($_GET['status']??'all');$search=trim((string)($_GET['search']??''));$branchFilter=max(0,(int)($_GET['branch_id']??0));$ordersPage=max(1,(int)($_GET['page']??1));$ordersPerPage=10;
if(!in_array($statusFilter,['all','pending','preparing','delivering','completed','cancelled'],true))$statusFilter='all';
$bp=[];$bq="SELECT b.id,b.name,COUNT(o.id) order_count FROM branches b INNER JOIN orders o ON o.branch_id=b.id WHERE 1=1".admin_branch_scope_sql('b.id',$bp)." GROUP BY b.id,b.name,b.sort_order HAVING COUNT(o.id)>0 ORDER BY b.sort_order ASC,b.name ASC";$st=db()->prepare($bq);$st->execute($bp);$branchOptions=$st->fetchAll();
$where=' WHERE 1=1';$params=[];$where.=admin_branch_scope_sql('branch_id',$params);
if($branchFilter>0){$where.=' AND branch_id=?';$params[]=$branchFilter;}
if(in_array($statusFilter,['pending','preparing','delivering','completed','cancelled'],true)){$where.=' AND status=?';$params[]=$statusFilter;}
if($search!==''){$where.=' AND (order_number LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)';$like='%'.$search.'%';array_push($params,$like,$like,$like);}
$countStmt=db()->prepare('SELECT COUNT(*) FROM orders'.$where);$countStmt->execute($params);$ordersTotal=(int)$countStmt->fetchColumn();$ordersPages=max(1,(int)ceil($ordersTotal/$ordersPerPage));if($ordersPage>$ordersPages)$ordersPage=$ordersPages;
$sql='SELECT * FROM orders'.$where.' ORDER BY id DESC LIMIT ? OFFSET ?';$pageParams=$params;array_push($pageParams,$ordersPerPage,($ordersPage-1)*$ordersPerPage);$stmt=db()->prepare($sql);$stmt->execute($pageParams);$orders=$stmt->fetchAll();
?>
<section class="page-head"><div><h1>إدارة الطلبات</h1><p>بحث، متابعة، تغيير الحالة وطباعة بيانات الطلب.</p></div><div class="page-head-actions"><span class="counter" id="ordersCount"><?=count($orders)?> طلب</span><?php if(!empty($_SESSION['internal_order_whatsapp'])):?><a class="btn light" href="<?=e($_SESSION['internal_order_whatsapp'])?>" target="_blank" rel="noopener" onclick="this.remove();">💬 إرسال عبر واتساب</a><?php unset($_SESSION['internal_order_whatsapp']); endif;?><?php if(admin_has_permission('orders_manage')):?><button type="button" class="btn primary" id="openInternalOrder">＋ إنشاء طلب داخلي</button><?php endif;?></div></section>

<?php if(admin_has_permission('orders_manage')): ?>
<div class="internal-order-modal" id="internalOrderModal" aria-hidden="true">
  <div class="internal-order-backdrop" data-close-internal-order></div>
  <section class="internal-order-dialog" role="dialog" aria-modal="true" aria-labelledby="internalOrderTitle">
    <div class="internal-order-head"><div><span class="eyebrow">☎️ CALL CENTER</span><h2 id="internalOrderTitle">إنشاء طلب داخلي</h2><p>أنشئ الطلب من داخل الإدارة بنفس محرك الطلبات والتسعير المستخدم في الواجهة.</p></div><button type="button" class="internal-order-close" data-close-internal-order>×</button></div>
    <form method="post" action="action.php" id="internalOrderForm" data-no-lock>
      <?=admin_post_hidden('create_internal_order','orders',$csrf)?>
      <input type="hidden" name="cart_json" id="internalCartJson" value="[]"><input type="hidden" name="latitude" id="internalLat"><input type="hidden" name="longitude" id="internalLng">
      <div class="internal-order-grid">
        <div class="internal-order-main">
          <section class="internal-panel"><div class="internal-panel-head"><div><b>👤 بيانات العميل</b><small>اكتب رقم الهاتف للبحث عن عميل موجود.</small></div></div>
            <div class="internal-customer-search"><input id="internalCustomerSearch" autocomplete="off" placeholder="🔎 رقم الهاتف أو اسم العميل"><div id="internalCustomerResults"></div></div>
            <div class="internal-fields"><label>اسم العميل<input required name="customer_name" id="internalCustomerName"></label><label>رقم الهاتف<input required name="customer_phone" id="internalCustomerPhone" inputmode="tel"></label><label>البريد الإلكتروني<input name="customer_email" id="internalCustomerEmail" type="email"></label><label>العنوان<input name="customer_address" id="internalCustomerAddress" required></label><label>الدور / الشقة<input name="building_floor" id="internalFloor"></label><label>ملاحظات العميل<input name="customer_notes" id="internalCustomerNotes"></label></div>
            <div class="internal-address-picker"><label>العنوان المحفوظ<select id="internalSavedAddress"><option value="">اختر عنوانًا محفوظًا</option></select></label><button type="button" class="btn light" id="internalUseLocation">📍 استخدام موقع العنوان</button></div>
          </section>
          <section class="internal-panel"><div class="internal-panel-head"><div><b>🏢 الفرع والتوصيل</b><small>المنطقة والرسوم يتم التحقق منهما Server-Side عند إنشاء الطلب.</small></div></div>
            <div class="internal-fields"><label>الفرع<select required name="branch_id" id="internalBranch"></select></label><label>منطقة التوصيل<select name="zone_id" id="internalZone"><option value="0">سيتم تحديدها تلقائيًا من الموقع</option></select></label><label>نوع الطلب<select name="order_type" id="internalOrderType"><option value="delivery">توصيل</option><option value="pickup">استلام من الفرع</option><option value="dinein">داخل المطعم</option></select></label><label>طريقة الدفع<select name="payment_method"><option value="cash">كاش</option><option value="vodafone_cash">فودافون كاش</option><option value="card">كارت</option></select></label></div>
          </section>
          <section class="internal-panel"><div class="internal-panel-head"><div><b>🍔 إضافة الأصناف</b><small>الأسعار والأحجام والإضافات يتم التحقق منها على السيرفر.</small></div></div><input id="internalMenuSearch" class="internal-menu-search" placeholder="🔎 ابحث عن صنف..."><div id="internalMenuResults" class="internal-menu-results"></div></section>
        </div>
        <aside class="internal-order-summary"><div class="internal-summary-head"><b>🛒 الطلب الحالي</b><span id="internalCartCount">0 صنف</span></div><div id="internalCartItems" class="internal-cart-items"><div class="internal-empty">لم تتم إضافة أصناف بعد.</div></div><div class="internal-coupon"><input name="coupon_code" id="internalCoupon" placeholder="كود الخصم"><button type="button" class="btn light" id="internalApplyCoupon">تطبيق</button></div><div class="internal-totals"><span>المجموع <b id="internalSubtotal">0</b></span><span>التوصيل <b id="internalDelivery">0</b></span><span>الخصم <b id="internalDiscount">0</b></span><strong>الإجمالي <b id="internalTotal">0</b> <?=e($cfg['currency'])?></strong></div><label class="internal-status">حالة الطلب<select name="status"><option value="pending">جديد</option><option value="preparing">قيد التحضير</option><option value="delivering">خرج للتوصيل</option><option value="completed">مكتمل</option></select></label><button class="btn primary internal-submit" type="submit">💾 إنشاء الطلب</button><a id="internalWhatsAppPreview" class="btn light is-hidden" target="_blank" rel="noopener">فتح واتساب</a></aside>
      </div>
    </form>
  </section>
</div>
<?php endif; ?>
<form class="filters" method="get" id="ordersFilters"><input type="hidden" name="tab" value="orders"><input type="hidden" name="page" id="ordersPage" value="<?= (int)$ordersPage ?>"><input name="search" value="<?=e($search)?>" placeholder="رقم الطلب، اسم العميل أو الهاتف"><select name="branch_id" id="ordersBranchFilter"><option value="0">كل الفروع</option><?php foreach($branchOptions as $br): ?><option value="<?= (int)$br['id'] ?>" <?= $branchFilter===(int)$br['id']?'selected':'' ?>><?=e($br['name'])?> (<?= (int)$br['order_count']?>)</option><?php endforeach; ?></select><select name="status" id="ordersStatusFilter"><option value="all">كل الحالات</option><?php foreach(['pending','preparing','delivering','completed','cancelled'] as $s):?><option value="<?=$s?>" <?=$statusFilter===$s?'selected':''?>><?=e(order_status_label($s))?></option><?php endforeach;?></select><button class="btn dark" type="submit">بحث</button></form>
<div class="orders-list" id="ordersList"><?php define('ORDARAT_ADMIN_CONTEXT', true); require __DIR__ . '/order-list.php'; ?></div><div id="ordersPagination"><?=admin_pagination($ordersPage,$ordersTotal,$ordersPerPage,'orders')?></div>

<?php elseif($tab==='menu'):
$cats=categories(false);
$menuPage=max(1,(int)($_GET['menu_page']??1));$menuPerPage=20;
$menuCategory=trim((string)($_GET['menu_category']??''));$menuItemId=max(0,(int)($_GET['menu_item_id']??0));$menuSearch=trim((string)($_GET['menu_search']??''));
$menuAvailability=(string)($_GET['menu_availability']??'all');if(!in_array($menuAvailability,['all','available','unavailable'],true))$menuAvailability='all';
$showNewItem=isset($_GET['add_item']) && admin_has_permission('menu_manage');
$menuTotal=0;$items=menu_items_page($menuPage,$menuPerPage,$menuTotal,false,$menuCategory,$menuSearch,$menuAvailability,$menuItemId);
$menuPages=max(1,(int)ceil($menuTotal/$menuPerPage));if($menuPage>$menuPages){$menuPage=$menuPages;$items=menu_items_page($menuPage,$menuPerPage,$menuTotal,false,$menuCategory,$menuSearch,$menuAvailability,$menuItemId);}
$allAddons=addons(false);$allMenuNames=db()->query('SELECT id,name FROM menu_items ORDER BY name')->fetchAll();
$pdfPreview=$_SESSION['ordarat_pdf_menu_preview']??null;
?>
<section class="page-head"><div><h1>🍜 إدارة المنيو</h1><p>إدارة الأصناف، التصنيفات، الإضافات، الصور والعروض من مكان واحد.</p></div><div class="page-head-actions"><span class="counter"><?=number_format($menuTotal)?> صنف</span><?php if(admin_has_permission('menu_manage')):?><a class="btn primary" href="?tab=menu&add_item=1">➕ إضافة منتج جديد</a><?php endif;?></div></section>

<?php if($pdfPreview && admin_has_permission('menu_manage')): ?>
<section class="card pdf-preview-card">
  <div class="card-head"><div><h2>📄 معاينة ملف PDF قبل الاستيراد</h2><p>تمت قراءة الملف بدون تعديل قاعدة البيانات. راجع النتائج ثم اعتمد الاستيراد.</p></div><form method="post" action="action.php"><?=admin_post_hidden('clear_pdf_preview','menu',$csrf)?><button class="btn light">إلغاء المعاينة</button></form></div>
  <div class="pdf-preview-stats"><span><?=count($pdfPreview['categories'])?> تصنيف</span><span><?php $pc=0;foreach($pdfPreview['categories'] as $pcat)$pc+=count($pcat['items']); echo $pc;?> صنف</span><span><?=count($pdfPreview['addons'])?> إضافة</span></div>
  <div class="pdf-preview-grid">
  <?php foreach($pdfPreview['categories'] as $pcat): ?><details class="pdf-preview-category" open><summary><b><?=e($pcat['name'])?></b><span><?=count($pcat['items'])?> صنف</span></summary><div><?php foreach($pcat['items'] as $pi): ?><p><span><?=e($pi['name'])?></span><strong><?=money($pi['base_price'])?> <?=e($cfg['currency'])?></strong><?php if(!empty($pi['sizes'])):?><small><?php foreach($pi['sizes'] as $sz):?><?=e($sz['name'])?>: <?=money($sz['price'])?> <?=e($cfg['currency'])?> &nbsp; <?php endforeach;?></small><?php endif;?></p><?php endforeach;?></div></details><?php endforeach; ?>
  </div>
  <div class="pdf-preview-addons"><b>الإضافات المكتشفة:</b><?php foreach($pdfPreview['addons'] as $pa): ?><span><?=e($pa['name'])?> (+<?=money($pa['price'])?>)</span><?php endforeach; ?></div>
  <form method="post" action="action.php" class="pdf-import-confirm"><?=admin_post_hidden('import_menu_pdf','menu',$csrf)?><button class="btn primary">🚀 اعتماد واستيراد المنيو بالكامل</button></form>
</section>
<?php endif; ?>

<?php if($showNewItem): ?>
<section class="card item-create-card">
  <div class="card-head"><div><h2>➕ إضافة منتج جديد</h2><p>أضف صنفًا جديدًا بالكامل من نفس شاشة إدارة المنيو.</p></div><a class="btn light" href="?tab=menu">إغلاق</a></div>
  <?php $edit=null; include __DIR__.'/item-form.php'; ?>
</section>
<?php endif; ?>

<?php if(admin_has_permission('menu_manage')):?><section class="card excel-import-card">
    <div class="card-head"><div><h2>📄 قارئ PDF + 📊 استيراد Excel</h2><p class="excel-import-sub">يمكنك قراءة PDF وعمل معاينة للتصنيفات والأصناف والإضافات قبل الاستيراد، أو استخدام Excel للاستيراد الجماعي.</p></div><a class="btn light" href="../assets/ordarat-menu-import-template.xlsx" download>⬇️ نموذج Excel</a></div>
    <div class="import-split">
      <form method="post" action="action.php" enctype="multipart/form-data" class="import-mini-card"><?=admin_post_hidden('preview_menu_pdf','menu',$csrf)?><b>📄 قراءة قائمة PDF</b><input type="file" name="menu_pdf" accept="application/pdf" required><small>الملف يتم تحليله أولاً ولا يتم إدخال أي بيانات حتى تضغط اعتماد.</small><button class="btn primary">🔎 تحليل PDF ومعاينة النتائج</button></form>
      <form method="post" action="action.php" enctype="multipart/form-data" class="import-mini-card"><?=admin_post_hidden('import_menu_excel','menu',$csrf)?><b>📊 استيراد Excel</b><input type="file" name="menu_excel" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required><select name="import_mode"><option value="upsert">إضافة جديد + تحديث الموجود</option><option value="insert">إضافة جديد فقط</option></select><div class="excel-checks"><label><input type="checkbox" name="create_categories" checked> إنشاء الأقسام</label><label><input type="checkbox" name="create_addons" checked> إنشاء الإضافات</label></div><button class="btn dark">🚀 استيراد Excel</button></form>
    </div>
    <div class="excel-columns"><b>Excel:</b> الاسم • القسم • الوصف • السعر • رابط الصورة • الأحجام • الإضافات • متوفر • الأكثر طلباً • حار • جديد • الترتيب</div>
</section><?php endif;?>


<?php if(admin_has_permission('menu_manage')):?><div class="menu-management-grid">
<section class="card"><div class="card-head"><div><h2>🏷️ التصنيفات</h2><p>إضافة وتعديل وحذف التصنيفات.</p></div></div>
<form method="post" action="action.php" class="compact-management-form"><?=admin_post_hidden('save_category','menu',$csrf)?><input type="hidden" name="id" value=""><input name="name" placeholder="اسم التصنيف" required><input name="icon" value="🍽️" placeholder="أيقونة"><input type="number" name="sort_order" value="0" placeholder="الترتيب"><button class="btn primary">إضافة</button></form>
<div class="management-list"><?php foreach($cats as $c):?><div class="management-row"><form method="post" action="action.php" class="management-edit"><?=admin_post_hidden('save_category','menu',$csrf)?><input type="hidden" name="id" value="<?=e($c['id'])?>"><input name="name" value="<?=e($c['name'])?>" required><input name="icon" value="<?=e($c['icon'])?>"><input type="number" name="sort_order" value="<?=e((string)$c['sort_order'])?>"><button class="btn light">حفظ</button></form><form method="post" action="action.php" onsubmit="return confirm('حذف التصنيف؟ يجب ألا يحتوي على أصناف.')"><?=admin_post_hidden('delete_category','menu',$csrf)?><input type="hidden" name="id" value="<?=e($c['id'])?>"><button class="btn danger">حذف</button></form></div><?php endforeach;?></div></section>
<section class="card"><div class="card-head"><div><h2>➕ الإضافات</h2><p>كل إضافة لها سعر مستقل ويمكن ربطها بأي صنف.</p></div><?php if(admin_has_permission('menu_manage')): ?><form method="post" action="action.php" onsubmit="return confirm('سيتم تطبيق جميع الإضافات الفعالة على كل الأصناف ماعدا المشروبات، واستبدال روابط الإضافات الحالية للأصناف غير المشروبات. هل تريد المتابعة؟')"><?=admin_post_hidden('bulk_assign_addons_except_drinks','menu',$csrf)?><button class="btn primary" type="submit">⚡ تطبيق كل الإضافات على الأصناف (عدا المشروبات)</button></form><?php endif; ?></div>
<form method="post" action="action.php" class="compact-management-form"><?=admin_post_hidden('save_addon','menu',$csrf)?><input type="hidden" name="id" value="0"><input name="name" placeholder="اسم الإضافة" required><input type="number" step="0.01" min="0" name="price" placeholder="السعر" required><button class="btn primary">إضافة</button></form>
<div class="management-list"><?php foreach($allAddons as $a):?><div class="management-row"><form method="post" action="action.php" class="management-edit"><?=admin_post_hidden('save_addon','menu',$csrf)?><input type="hidden" name="id" value="<?=$a['id']?>"><input name="name" value="<?=e($a['name'])?>" required><input type="number" step="0.01" min="0" name="price" value="<?=e((string)$a['price'])?>"><label class="mini-check"><input type="checkbox" name="is_active" <?=$a['is_active']?'checked':''?>> فعال</label><button class="btn light">حفظ</button></form><form method="post" action="action.php" onsubmit="return confirm('حذف الإضافة؟ ستزال روابطها من الأصناف فقط ولن تتأثر الطلبات القديمة.')"><?=admin_post_hidden('delete_addon','menu',$csrf)?><input type="hidden" name="id" value="<?=$a['id']?>"><button class="btn danger">حذف</button></form></div><?php endforeach;?></div></section>
</div><?php endif;?>


<?php if(admin_has_permission('menu_manage')):?><section class="card bulk-image-upload-card">
  <div class="card-head">
    <div><h2>🖼️ رفع صور المنيو دفعة واحدة</h2><p>اختر حتى 120 صورة. النظام يطابق اسم الملف مع اسم الصنف تلقائياً، ويفضل الاسم المطابق تماماً.</p></div>
    <span class="counter">JPG • PNG • WEBP</span>
  </div>
  <form method="post" action="action.php" enctype="multipart/form-data" class="bulk-image-upload-form">
    <?=admin_post_hidden('bulk_upload_menu_images','menu',$csrf)?>
    <div class="bulk-image-inputs">
      <label><b>رفع الصور مباشرة</b><input type="file" name="menu_images[]" accept="image/jpeg,image/png,image/webp" multiple></label>
      <label><b>أو ارفع ZIP — المفضل لـ73 صورة</b><input type="file" name="menu_images_zip" accept=".zip,application/zip"></label>
    </div>
    <small>لـ73 صورة استخدم ZIP واحد لتجنب حد PHP الشائع 20 ملفًا في الرفع المتعدد. أسماء الملفات تطابق أسماء الأصناف تلقائياً، مع مطابقة عربية مرنة عند وجود اختلاف بسيط.</small>
    <button class="btn primary" type="submit">📤 رفع الصور ومطابقتها تلقائياً</button>
  </form>
</section><?php endif;?>

<section class="card menu-toolbar">
<form class="menu-filters" method="get"><input type="hidden" name="tab" value="menu"><input type="hidden" name="menu_page" value="1"><select name="menu_category"><option value="">كل التصنيفات</option><?php foreach($cats as $c):?><option value="<?=e($c['id'])?>" <?=$menuCategory===$c['id']?'selected':''?>><?=e($c['icon'].' '.$c['name'])?></option><?php endforeach;?></select><select name="menu_item_id"><option value="0">كل الأصناف</option><?php foreach($allMenuNames as $mn):?><option value="<?=$mn['id']?>" <?=$menuItemId===(int)$mn['id']?'selected':''?>><?=e($mn['name'])?></option><?php endforeach;?></select><select name="menu_availability"><option value="all" <?=$menuAvailability==='all'?'selected':''?>>كل الحالات</option><option value="available" <?=$menuAvailability==='available'?'selected':''?>>متوفر فقط</option><option value="unavailable" <?=$menuAvailability==='unavailable'?'selected':''?>>غير متوفر</option></select><input name="menu_search" value="<?=e($menuSearch)?>" placeholder="بحث باسم المنتج أو الصنف"><button class="btn dark">تطبيق الفلترة</button><a class="btn light" href="?tab=menu">إلغاء الفلاتر</a></form>
<?php if(admin_has_permission('menu_manage')):?><div class="bulk-toolbar"><label class="select-all"><input type="checkbox" id="menuSelectAll"> تحديد الكل</label><span id="menuSelectedCount">0 محدد</span><form method="post" action="action.php" id="bulkDeleteForm"><?=admin_post_hidden('bulk_delete_items','menu',$csrf)?><div id="bulkSelectedInputs"></div><button class="btn danger" type="submit" onclick="return confirm('حذف الأصناف المحددة نهائياً؟')">🗑️ حذف المحدد</button></form><form method="post" action="action.php" onsubmit="return confirm('تحذير قوي: سيتم حذف جميع الأصناف من المنيو نهائياً. هل أنت متأكد؟')"><?=admin_post_hidden('delete_all_items','menu',$csrf)?><button class="btn danger">⚠️ حذف جميع الأصناف</button></form></div><?php endif;?>
</section>

<?php if(admin_has_permission('menu_manage')): ?>
<section class="card menu-sheet-card" data-menu-sheet>
  <form id="menuSpreadsheetForm" class="menu-sheet-form" method="post" action="action.php">
    <?=admin_post_hidden('bulk_save_items','menu',$csrf)?><input type="hidden" name="items_json" id="menuSheetPayload" value="">
    <div class="menu-sheet-head">
      <div><h2>📊 محرر المنيو السريع</h2><p>عدّل أكثر من صنف مباشرة داخل الجدول ثم اضغط حفظ. لا يتم إرسال إلا الصفوف التي تغيرت.</p></div>
      <div class="menu-sheet-actions"><span id="menuSheetDirtyCount" class="sheet-dirty-count">0 تعديل غير محفوظ</span><button type="submit" class="btn primary" id="menuSheetSave">💾 حفظ التعديلات</button></div>
    </div>
    <div class="menu-sheet-wrap">
      <table class="menu-sheet-table">
        <thead><tr><th class="sticky-check">✓</th><th>الصورة</th><th>اسم الصنف</th><th>التصنيف</th><th>السعر</th><th>الوصف</th><th>الأحجام</th><th>الإضافات</th><th>متوفر</th><th>الأكثر طلباً</th><th>حار</th><th>جديد</th><th>⭐ السلايدر</th><th>الترتيب</th></tr></thead>
        <tbody>
        <?php foreach($items as $item):
          $sheetSizes=implode("\n",array_map(fn($z)=>$z['name'].'|'.money($z['price']),$item['sizes']??[]));
          $sheetAddonIds=array_map(fn($a)=>(int)$a['id'],$item['addons']??[]);
        ?>
          <tr class="menu-sheet-row" data-item-id="<?=$item['id']?>">
            <td class="sticky-check"><input type="checkbox" class="menu-item-check" value="<?=$item['id']?>" aria-label="تحديد <?=e($item['name'])?>"></td>
            <td class="sheet-image-cell">
  <div class="sheet-image-box" data-image-box="<?=$item['id']?>"><?php if(!empty($item['image_path'])):?><img data-item-image src="<?=e(str_starts_with((string)$item['image_path'],'uploads/') ? '../'.$item['image_path'] : $item['image_path'])?>" alt="<?=e($item['name'])?>"><?php else:?><span data-image-placeholder>—</span><?php endif;?></div>
  <button type="button" class="sheet-image-btn" data-image-upload-btn="<?=$item['id']?>">📷 تغيير</button>
  <input type="file" class="sheet-image-input" data-image-input="<?=$item['id']?>" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
</td>
            <td><input class="sheet-input sheet-name" data-field="name" value="<?=e($item['name'])?>"></td>
            <td><select class="sheet-input" data-field="category_id"><?php foreach($cats as $c):?><option value="<?=e($c['id'])?>" <?=$item['category_id']===$c['id']?'selected':''?>><?=e($c['icon'].' '.$c['name'])?></option><?php endforeach;?></select></td>
            <td><input class="sheet-input sheet-price" data-field="base_price" type="number" min="0" step="0.01" value="<?=e((string)$item['base_price'])?>"></td>
            <td><textarea class="sheet-input sheet-description" data-field="description"><?=e($item['description'])?></textarea></td>
            <td><textarea class="sheet-input sheet-sizes" data-field="size_lines" placeholder="وسط|35&#10;كبير|45"><?=e($sheetSizes)?></textarea></td>
            <td><select class="sheet-input sheet-addons" data-field="addon_ids" multiple size="3"><?php foreach($allAddons as $a):?><option value="<?=$a['id']?>" <?=in_array((int)$a['id'],$sheetAddonIds,true)?'selected':''?>><?=e($a['name'].' (+'.money($a['price']).')')?></option><?php endforeach;?></select></td>
            <td><label class="sheet-flag"><input type="checkbox" data-field="is_available" <?=$item['is_available']?'checked':''?>><span>نعم</span></label></td>
            <td><label class="sheet-flag"><input type="checkbox" data-field="is_popular" <?=$item['is_popular']?'checked':''?>><span>نعم</span></label></td>
            <td><label class="sheet-flag"><input type="checkbox" data-field="is_spicy" <?=$item['is_spicy']?'checked':''?>><span>نعم</span></label></td>
            <td><label class="sheet-flag sheet-slider-flag"><input type="checkbox" data-field="is_slider" <?=$item['is_slider']?'checked':''?>><span>عرض</span></label></td>
            <td><input class="sheet-input sheet-sort" data-field="sort_order" type="number" value="<?=e((string)$item['sort_order'])?>"></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="menu-sheet-foot"><span>💡 اضغط داخل أي خلية وعدّل مباشرة. استخدم Ctrl/Cmd + S للحفظ.</span><button type="submit" class="btn primary">💾 حفظ التعديلات</button></div>
  </form>
</section>
<?php else: ?>
<div class="card empty">ليس لديك صلاحية تعديل المنيو.</div>
<?php endif; ?>

<div id="menuPagination"><?=admin_pagination($menuPage,$menuTotal,$menuPerPage,'menu_page','صنف')?></div>
<?php if(!$items):?><div class="card empty">لا توجد أصناف تطابق الفلاتر الحالية.</div><?php endif;?>

<?php elseif($tab==='branches'):
$allBranches=admin_visible_branches(false);$editBranch=isset($_GET['edit_branch'])?branch_by_id((int)$_GET['edit_branch'],false):null;if($editBranch && !admin_branch_scope_all() && !in_array((int)$editBranch['id'],admin_allowed_branch_ids(),true))$editBranch=null;
?>
<section class="page-head"><div><h1>إدارة الفروع</h1><p>أضف فروع المطعم وحدد رقم واتساب ورسوم التوصيل ووقت الخدمة لكل فرع.</p></div></section>
<div class="two-col settings-grid"><?php if(admin_has_permission('branches_manage')):?><section class="card"><div class="card-head"><h2>➕ <?= $editBranch ? 'تعديل الفرع' : 'إضافة فرع' ?></h2></div><form method="post" action="action.php" class="form-grid"><?=admin_post_hidden('save_branch','branches',$csrf)?><input type="hidden" name="id" value="<?= (int)($editBranch['id']??0) ?>"><label>اسم الفرع<input name="name" required value="<?=e($editBranch['name']??'')?>" placeholder="مثال: فرع مصر الجديدة"></label><label>رقم الهاتف<input name="phone" value="<?=e($editBranch['phone']??'')?>" placeholder="010..."></label><label>واتساب الفرع<input name="whatsapp_number" value="<?=e($editBranch['whatsapp_number']??'')?>" placeholder="2010..."></label><label class="wide">العنوان<input name="address" required value="<?=e($editBranch['address']??'')?>" placeholder="العنوان بالتفصيل"></label><label>رسوم التوصيل<input type="number" step="0.01" min="0" name="delivery_fee" value="<?=e((string)($editBranch['delivery_fee']??0))?>"></label><label>الحد الأدنى للطلب<input type="number" step="0.01" min="0" name="min_order_amount" value="<?=e((string)($editBranch['min_order_amount']??0))?>"></label><label>وقت التوصيل<input name="estimated_delivery_time" value="<?=e($editBranch['estimated_delivery_time']??'30 دقيقة')?>"></label><label>الترتيب<input type="number" name="sort_order" value="<?=e((string)($editBranch['sort_order']??0))?>"></label><label class="check"><input type="checkbox" name="is_active" <?=(!$editBranch || $editBranch['is_active'])?'checked':''?>> الفرع ظاهر للعملاء</label><label class="check"><input type="checkbox" name="accepting_orders" <?=(!$editBranch || $editBranch['accepting_orders'])?'checked':''?>> يستقبل طلبات</label><div class="wide"><button class="btn primary"><?= $editBranch ? 'تحديث الفرع' : 'حفظ الفرع' ?></button></div></form></section><?php endif;?>
<?php if($editBranch && admin_has_permission('branches_manage')): ?>
<?php $mapZones=branch_delivery_zones((int)$editBranch['id'],false); ?>
<section class="card branch-zones-admin">
  <div class="card-head"><div><h2>🗺️ مناطق التوصيل الذكية — <?=e($editBranch['name'])?></h2><small>رسم وتعديل مناطق التوصيل على خريطة OpenStreetMap مجانية بدون Google Billing. يحدد النظام الـZone ورسومها تلقائيًا عند توفر موقع العميل.</small></div><span class="counter"><?=count($mapZones)?> منطقة</span></div>
  <div class="smart-zone-layout">
    <div class="smart-zone-map-wrap">
      <div class="zone-map-toolbar"><input id="zoneMapSearch" type="text" placeholder="ابحث عن عنوان أو منطقة..." autocomplete="off"><button type="button" class="btn light" id="zoneMapSearchBtn">🔎 بحث</button><button type="button" class="btn primary" id="zoneStartDraw">✏️ رسم Polygon</button><button type="button" class="btn light" id="zoneClearDraw">🗑️ مسح الرسم</button></div>
      <div id="branchZoneMap" class="branch-zone-map" aria-label="خريطة رسم مناطق التوصيل"></div>
      <div class="zone-map-help" id="zoneMapHelp">ابحث عن مكان، ثم استخدم أداة Polygon على الخريطة لرسم المنطقة. لتعديل منطقة موجودة اضغط «تعديل» من القائمة.</div>
      <div class="zone-map-provider">🆓 OpenStreetMap + Leaflet • لا يحتاج Google API Key أو Billing</div>
    </div>
    <div class="smart-zone-form-wrap">
      <form method="post" action="action.php" id="branchZoneForm" class="form-grid">
        <?=admin_post_hidden('save_branch_zone','branches',$csrf)?><input type="hidden" name="branch_id" value="<?= (int)$editBranch['id'] ?>"><input type="hidden" name="zone_id" id="zoneFormId" value="0"><input type="hidden" name="polygon_json" id="zonePolygonJson"><input type="hidden" name="area_m2" id="zoneAreaM2" value="0">
        <label>المنطقة الرئيسية<input name="district" id="zoneDistrict" placeholder="مثال: الهرم"></label>
        <label>اسم المنطقة<input name="sub_district" id="zoneSubDistrict" placeholder="مثال: حدائق الأهرام" required></label>
        <label>رسوم التوصيل<input type="number" step="0.01" min="0" name="delivery_fee" id="zoneDeliveryFee" value="0" required></label>
        <label>الأولوية<input type="number" name="sort_order" id="zoneSortOrder" value="0"><small class="form-help">الأقل أولاً عند وجود تداخل.</small></label>
        <label class="check wide"><input type="checkbox" name="is_active" id="zoneActive" checked> المنطقة متاحة للطلبات</label>
        <div class="zone-draw-summary wide" id="zoneDrawSummary">لم يتم رسم حدود بعد.</div>
        <div class="wide"><button class="btn primary" type="submit" id="zoneSaveBtn">💾 إضافة المنطقة</button><button class="btn light" type="button" id="zoneResetBtn">↩️ منطقة جديدة</button></div>
      </form>
    </div>
  </div>
  <div class="zone-management-table"><div class="zone-management-head"><b>المناطق الحالية</b><span>تعديل الحدود أو الرسوم أو حذف المنطقة</span></div>
    <?php if(!$mapZones): ?><div class="empty">لا توجد مناطق مرسومة لهذا الفرع حتى الآن.</div><?php else: ?>
    <?php foreach($mapZones as $z): ?><div class="zone-management-row" data-zone-id="<?=$z['id']?>"><div><b><?=e($z['sub_district'])?></b><small><?=e($z['district'] ?: 'بدون منطقة رئيسية')?> • <?=money($z['delivery_fee'])?> ج.م<?=!empty($z['area_m2'])?' • '.number_format((float)$z['area_m2'],0).' م²':''?></small></div><span class="status <?=!empty($z['is_active'])?'ok':'cancelled'?>"><?=!empty($z['is_active'])?'مفعلة':'متوقفة'?></span><div class="row-actions"><button type="button" class="btn light zone-edit-btn" data-zone='<?=e(json_encode($z,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))?>'>✏️ تعديل</button><form method="post" action="action.php" onsubmit="return confirm('حذف منطقة التوصيل هذه نهائيًا؟')"><?=admin_post_hidden('delete_branch_zone','branches',$csrf)?><input type="hidden" name="branch_id" value="<?=$editBranch['id']?>"><input type="hidden" name="zone_id" value="<?=$z['id']?>"><button class="btn danger" type="submit">🗑️ حذف</button></form></div></div><?php endforeach; ?><?php endif; ?>
  </div>
  <details class="zone-excel-fallback"><summary>📊 استيراد المناطق القديمة من Excel</summary><form method="post" action="action.php" enctype="multipart/form-data" class="form-grid">
  <?=admin_post_hidden('import_branch_zones','branches',$csrf)?><input type="hidden" name="branch_id" value="<?= (int)$editBranch['id'] ?>"><label class="wide">ملف مناطق التوصيل (.xlsx)<input type="file" name="zones_file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required><small class="form-help">District + Sub District + Delivery Fees. المناطق المستوردة بدون Polygon حتى ترسم حدودها لاحقًا.</small></label><label class="check wide"><input type="checkbox" name="replace_existing"> استبدال المناطق الحالية (سيحذف الحدود المرسومة)</label><div class="wide"><button class="btn primary">📥 استيراد Excel</button></div></form></details>
</section>
<script>
window.ORDARAT_ZONE_MAP_DATA = <?=json_encode($mapZones,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
window.ORDARAT_ZONE_BRANCH_ADDRESS = <?=json_encode((string)$editBranch['address'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
window.ORDARAT_ZONE_MAP_PROVIDER = 'openstreetmap';
</script>
<?php endif;?><section class="card"><div class="card-head"><h2>الفروع الحالية</h2></div>
<div class="list-simple"><?php foreach($allBranches as $br): $zst=db()->prepare('SELECT COUNT(*) FROM branch_delivery_zones WHERE branch_id=? AND is_active=1'); $zst->execute([(int)$br['id']]); $zoneCount=(int)$zst->fetchColumn(); ?><div><span><b>🏪 <?=e($br['name'])?></b><small><?=e($br['address'])?> • واتساب: <?=e($br['whatsapp_number'] ?: $br['phone'] ?: '-')?></small><small><?= $br['is_active'] ? 'ظاهر للعملاء' : 'مخفي' ?> • <?= $br['accepting_orders'] ? 'يستقبل طلبات' : 'متوقف' ?> • مناطق التوصيل: <?= $zoneCount ?></small></span><?php if(admin_has_permission('branches_manage')):?><span class="row-actions"><form method="post" action="action.php"><?=admin_post_hidden('toggle_branch_status','branches',$csrf)?><input type="hidden" name="id" value="<?=$br['id']?>"><button class="btn light"><?= $br['is_active'] ? 'إخفاء' : 'إظهار' ?></button></form><a class="btn light" href="?tab=branches&edit_branch=<?=$br['id']?>">تعديل</a></span><?php endif;?></div><?php endforeach; ?></div></section></div>

<?php elseif($tab==='reports'):
$reportBranch=max(0,(int)($_GET['report_branch_id']??0));
$rbp=[];$rbq="SELECT b.id,b.name,COUNT(o.id) order_count FROM branches b INNER JOIN orders o ON o.branch_id=b.id WHERE 1=1".admin_branch_scope_sql('b.id',$rbp)." GROUP BY b.id,b.name,b.sort_order HAVING COUNT(o.id)>0 ORDER BY b.sort_order ASC,b.name ASC";$st=db()->prepare($rbq);$st->execute($rbp);$reportBranches=$st->fetchAll();
$reportWhere=' WHERE 1=1';$reportParams=[];$reportWhere.=admin_branch_scope_sql('branch_id',$reportParams);
if($reportBranch>0){$reportWhere.=' AND branch_id=?';$reportParams[]=$reportBranch;}
$revWhere=$reportWhere." AND status<>'cancelled'";
$st=db()->prepare('SELECT COALESCE(SUM(total),0) FROM orders'.$revWhere);$st->execute($reportParams);$reportRevenue=(float)$st->fetchColumn();
$st=db()->prepare('SELECT COUNT(*) FROM orders'.$reportWhere);$st->execute($reportParams);$reportOrders=(int)$st->fetchColumn();
$st=db()->prepare("SELECT COUNT(*) FROM orders".$revWhere." AND status='completed'");$st->execute($reportParams);$reportCompleted=(int)$st->fetchColumn();
$reportAvg=$reportOrders?$reportRevenue/$reportOrders:0;
$topParams=[];$topWhere=' WHERE o.status<>\'cancelled\'';$topWhere.=admin_branch_scope_sql('o.branch_id',$topParams);if($reportBranch>0){$topWhere.=' AND o.branch_id=?';$topParams[]=$reportBranch;}$topSql="SELECT oi.item_name,SUM(oi.quantity) qty,SUM(oi.line_total) sales FROM order_items oi JOIN orders o ON o.id=oi.order_id".$topWhere." GROUP BY oi.item_name ORDER BY qty DESC LIMIT 10";$st=db()->prepare($topSql);$st->execute($topParams);$top=$st->fetchAll();
$typesSql="SELECT order_type,COUNT(*) c,SUM(total) r FROM orders".$revWhere." GROUP BY order_type";$st=db()->prepare($typesSql);$st->execute($reportParams);$types=$st->fetchAll();
?>
<section class="page-head"><div><h1>تقارير المبيعات والأداء</h1><p>تحليل التقارير حسب الفرع مع تحديث مباشر عند اختيار الفرع.</p></div><button class="btn light" onclick="window.print()">🖨️ طباعة التقرير</button></section>
<form class="filters report-filters" method="get" id="reportsFilters"><input type="hidden" name="tab" value="reports"><select name="report_branch_id" id="reportBranchFilter"><option value="0">كل الفروع</option><?php foreach($reportBranches as $br):?><option value="<?= (int)$br['id']?>" <?=$reportBranch===(int)$br['id']?'selected':''?>><?=e($br['name'])?> (<?= (int)$br['order_count']?>)</option><?php endforeach;?></select><button class="btn dark" type="submit">تطبيق الفلتر</button></form>
<div class="stats"><div class="stat"><small>الإيراد</small><b><?=money($reportRevenue)?> <?=e($cfg['currency'])?></b></div><div class="stat"><small>الطلبات</small><b><?=$reportOrders?></b></div><div class="stat"><small>متوسط الطلب</small><b><?=money($reportAvg)?> <?=e($cfg['currency'])?></b></div><div class="stat"><small>مكتمل</small><b><?=$reportCompleted?></b></div></div><div class="two-col"><section class="card"><div class="card-head"><h2>الأصناف الأكثر طلباً</h2></div><div class="ranking"><?php if(!$top):?><div class="empty">لا توجد بيانات.</div><?php else:foreach($top as $i=>$r):?><div><em><?=$i+1?></em><span><b><?=e($r['item_name'])?></b><small><?=$r['qty']?> قطعة</small></span><strong><?=money($r['sales'])?> <?=e($cfg['currency'])?></strong></div><?php endforeach;endif;?></div></section><section class="card"><div class="card-head"><h2>حسب طريقة الاستلام</h2></div><div class="ranking"><?php if(!$types):?><div class="empty">لا توجد بيانات.</div><?php else:foreach($types as $i=>$r):?><div><em><?=order_type_label($r['order_type'])==='توصيل'?'🛵':'🏪'?></em><span><b><?=e(order_type_label($r['order_type']))?></b><small><?=$r['c']?> طلب</small></span><strong><?=money($r['r'])?> <?=e($cfg['currency'])?></strong></div><?php endforeach;endif;?></div></section></div>


<?php elseif($tab==='users'):
require_permission('users_manage');
$editUserId=(int)($_GET['edit_user']??0);$editUser=$editUserId?admin_user($editUserId):null;
$allUsers=db()->query("SELECT id,username,role,is_active,branch_scope_all,created_at,updated_at FROM admins ORDER BY CASE WHEN role='superadmin' THEN 0 ELSE 1 END,id")->fetchAll();
$allBranchesForUsers=branches(false);
$userPerms=[];$userBranchIds=[];
if($editUser){$st=db()->prepare('SELECT permission FROM admin_permissions WHERE admin_id=?');$st->execute([(int)$editUser['id']]);$userPerms=array_flip($st->fetchAll(PDO::FETCH_COLUMN));$st=db()->prepare('SELECT branch_id FROM admin_branches WHERE admin_id=?');$st->execute([(int)$editUser['id']]);$userBranchIds=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));}
?>
<section class="page-head"><div><h1>👥 المستخدمون والصلاحيات</h1><p>أنشئ Staff وحدد ما يمكنه رؤيته وإدارته، مع إمكانية تقييده بفروع محددة.</p></div><span class="counter"><?=count($allUsers)?> مستخدم</span></section>
<div class="two-col settings-grid"><section class="card"><div class="card-head"><h2><?= $editUser ? 'تعديل المستخدم' : 'إضافة مستخدم' ?></h2></div>
<form method="post" action="action.php" class="form-grid"><?=admin_post_hidden('save_admin_user','users',$csrf)?><input type="hidden" name="id" value="<?= (int)($editUser['id']??0) ?>">
<label>اسم المستخدم<input name="username" required value="<?=e($editUser['username']??'')?>" autocomplete="off"></label>
<label>نوع الحساب<select name="role"><option value="staff" <?=(!$editUser||$editUser['role']==='staff')?'selected':''?>>Staff</option><option value="superadmin" <?=($editUser&&$editUser['role']==='superadmin')?'selected':''?>>Super Admin</option></select></label>
<label class="wide">كلمة المرور<input name="password" type="password" minlength="8" autocomplete="new-password" <?= $editUser?'placeholder="اتركها فارغة للإبقاء على الحالية"':'required' ?>></label>
<label class="check"><input type="checkbox" name="is_active" <?=(!$editUser || $editUser['is_active'])?'checked':''?>> الحساب نشط</label>
<label class="check"><input type="checkbox" name="branch_scope_all" <?=($editUser ? $editUser['branch_scope_all'] : false)?'checked':''?>> يستطيع الوصول إلى كل الفروع</label>
<div class="wide"><div class="field-title">صلاحيات Staff <small style="color:#94a3b8">(Super Admin يتجاوز كل الصلاحيات تلقائياً)</small></div><div class="checks user-permissions"><?php foreach(ORDARAT_PERMISSIONS as $perm=>$label):?><label><input type="checkbox" name="permissions[]" value="<?=e($perm)?>" <?=isset($userPerms[$perm])?'checked':''?>> <?=e($label)?></label><?php endforeach;?></div></div>
<div class="wide"><div class="field-title">الفروع المسموح بها عند إلغاء «كل الفروع»</div><div class="checks user-branches"><?php foreach($allBranchesForUsers as $br):?><label><input type="checkbox" name="branch_ids[]" value="<?=$br['id']?>" <?=in_array((int)$br['id'],$userBranchIds,true)?'checked':''?>> <?=e($br['name'])?></label><?php endforeach;?></div></div>
<div class="wide"><button class="btn primary">حفظ المستخدم والصلاحيات</button><?php if($editUser):?> <a class="btn light" href="?tab=users">مستخدم جديد</a><?php endif;?></div></form></section>
<section class="card"><div class="card-head"><h2>الحسابات الحالية</h2></div><div class="list-simple"><?php foreach($allUsers as $u):?><div><span><b><?=e($u['username'])?> <small style="display:inline">• <?=$u['role']==='superadmin'?'Super Admin':'Staff'?></small></b><small><?=$u['is_active']?'نشط':'متوقف'?> • <?=$u['branch_scope_all']?'كل الفروع':'فروع محددة'?></small></span><span class="row-actions"><a class="btn light" href="?tab=users&edit_user=<?=$u['id']?>">تعديل</a><?php if((int)$u['id']!==(int)$_SESSION['admin_id']):?><form method="post" action="action.php"><?=admin_post_hidden('toggle_admin_user','users',$csrf)?><input type="hidden" name="id" value="<?=$u['id']?>"><button class="btn <?=$u['is_active']?'danger':'light'?>"><?=$u['is_active']?'تعطيل':'تفعيل'?></button></form><?php endif;?></span></div><?php endforeach;?></div></section></div>

<?php elseif($tab==='customers'):
require_permission('customers_view');
ordarat_ensure_customer_analytics_indexes();
$customerSearch=trim((string)($_GET['customer_search']??''));$customerPage=max(1,(int)($_GET['page']??1));$customerPerPage=20;$cp=[];
$cwhere=' WHERE 1=1';
if($customerSearch!==''){ $cwhere.=' AND (c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)';$like='%'.$customerSearch.'%';array_push($cp,$like,$like,$like); }
if(!admin_branch_scope_all()) { $ids=admin_allowed_branch_ids(); if(!$ids){$cwhere.=' AND 1=0';} else {$ph=implode(',',array_fill(0,count($ids),'?'));$cwhere.=" AND EXISTS (SELECT 1 FROM orders os WHERE os.customer_id=c.id AND os.branch_id IN ($ph))";foreach($ids as $id)$cp[]=$id;} }
$cs=db()->prepare('SELECT COUNT(*) FROM customers c'.$cwhere);$cs->execute($cp);$customersTotal=(int)$cs->fetchColumn();$customerPages=max(1,(int)ceil($customersTotal/$customerPerPage));if($customerPage>$customerPages)$customerPage=$customerPages;
$cq=db()->prepare('SELECT c.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id=c.id) order_count, (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.customer_id=c.id AND o.status<>\'cancelled\') total_spent, (SELECT MAX(o.created_at) FROM orders o WHERE o.customer_id=c.id) last_order_at FROM customers c'.$cwhere.' ORDER BY c.updated_at DESC,c.id DESC LIMIT ? OFFSET ?');$cqParams=$cp; $cqParams[]=$customerPerPage;$cqParams[]=($customerPage-1)*$customerPerPage;$cq->execute($cqParams);$customers=$cq->fetchAll();
$editCustomerId=(int)($_GET['edit_customer']??0);$editCustomer=null;if($editCustomerId>0){$st=db()->prepare('SELECT * FROM customers WHERE id=? LIMIT 1');$st->execute([$editCustomerId]);$editCustomer=$st->fetch()?:null;}
$customerReportId=max(0,(int)($_GET['customer_report']??0));$customerReport=null;
if($customerReportId>0){
  $rp=[];$rwhere=' AND o.customer_id=?';$rp[]=$customerReportId;$rwhere.=admin_branch_scope_sql('o.branch_id',$rp);
  $st=db()->prepare('SELECT c.* FROM customers c WHERE c.id=? LIMIT 1');$st->execute([$customerReportId]);$customerReport=$st->fetch()?:null;
  if($customerReport){
    $scopeCheck=[];$scopeSql=admin_branch_scope_sql('o.branch_id',$scopeCheck);$check=db()->prepare('SELECT COUNT(*) FROM orders o WHERE o.customer_id=?'.$scopeSql);$checkParams=array_merge([$customerReportId],$scopeCheck);$check->execute($checkParams);if((int)$check->fetchColumn()===0 && !admin_branch_scope_all()){$customerReport=null;}
  }
  if($customerReport){
    $st=db()->prepare("SELECT COUNT(*) total_orders, SUM(o.status='completed') completed_orders, SUM(o.status='cancelled') cancelled_orders, SUM(o.status IN ('pending','preparing','delivering')) active_orders, COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.total ELSE 0 END),0) total_spent, COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.discount ELSE 0 END),0) total_discount, COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.delivery_fee ELSE 0 END),0) total_delivery, COALESCE(AVG(CASE WHEN o.status<>'cancelled' THEN o.total END),0) avg_order, MIN(o.created_at) first_order_at, MAX(o.created_at) last_order_at FROM orders o WHERE 1=1{$rwhere}");$st->execute($rp);$customerReport['summary']=$st->fetch()?:[];
    $st=db()->prepare("SELECT o.branch_id,COALESCE(NULLIF(o.branch_name,''),b.name,'غير محدد') branch_name,COUNT(*) order_count,COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.total ELSE 0 END),0) total_spent FROM orders o LEFT JOIN branches b ON b.id=o.branch_id WHERE 1=1{$rwhere} GROUP BY o.branch_id,branch_name ORDER BY order_count DESC,total_spent DESC");$st->execute($rp);$customerReport['branches']=$st->fetchAll();
    $itemScope=[];$itemScopeSql=admin_branch_scope_sql('o.branch_id',$itemScope);$st=db()->prepare("SELECT COALESCE(oi.menu_item_id,0) menu_item_id,oi.item_name,SUM(oi.quantity) qty,COUNT(DISTINCT o.id) order_count,COALESCE(SUM(oi.line_total),0) total_value FROM order_items oi INNER JOIN orders o ON o.id=oi.order_id WHERE o.customer_id=? AND o.status<>'cancelled'{$itemScopeSql} GROUP BY oi.menu_item_id,oi.item_name ORDER BY qty DESC,total_value DESC LIMIT 12");$itemParams=array_merge([$customerReportId],$itemScope);$st->execute($itemParams);$customerReport['items']=$st->fetchAll();
    $st=db()->prepare("SELECT o.payment_method,COUNT(*) order_count,COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.total ELSE 0 END),0) total_value FROM orders o WHERE 1=1{$rwhere} GROUP BY o.payment_method ORDER BY order_count DESC");$st->execute($rp);$customerReport['payments']=$st->fetchAll();
    $st=db()->prepare("SELECT o.zone_name,COUNT(*) order_count,COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.total ELSE 0 END),0) total_value FROM orders o WHERE 1=1{$rwhere} AND o.zone_name<>'' GROUP BY o.zone_name ORDER BY order_count DESC LIMIT 10");$st->execute($rp);$customerReport['zones']=$st->fetchAll();
    $st=db()->prepare("SELECT DATE_FORMAT(o.created_at,'%Y-%m') month_key,COUNT(*) order_count,COALESCE(SUM(CASE WHEN o.status<>'cancelled' THEN o.total ELSE 0 END),0) total_value FROM orders o WHERE 1=1{$rwhere} GROUP BY month_key ORDER BY month_key DESC LIMIT 12");$st->execute($rp);$customerReport['months']=$st->fetchAll();
    $st=db()->prepare("SELECT o.coupon_code,COUNT(*) usage_count,COALESCE(SUM(o.discount),0) discount_value FROM orders o WHERE 1=1{$rwhere} AND o.coupon_code IS NOT NULL AND o.coupon_code<>'' GROUP BY o.coupon_code ORDER BY usage_count DESC");$st->execute($rp);$customerReport['coupons']=$st->fetchAll();
    $st=db()->prepare("SELECT ca.* FROM customer_addresses ca WHERE ca.customer_id=? ORDER BY ca.is_default DESC,ca.updated_at DESC");$st->execute([$customerReportId]);$customerReport['addresses']=$st->fetchAll();
  }
}
?>
<section class="page-head"><div><h1>👤 نظام العملاء</h1><p>حسابات العملاء، الطلبات السابقة، العناوين، والكوبونات المتاحة وتقارير الأداء التفصيلية.</p></div><span class="counter"><?=$customersTotal?> عميل</span></section>
<section class="card customer-admin-tools"><div class="customer-tools-row"><form method="get" class="filter-grid"><input type="hidden" name="tab" value="customers"><input name="customer_search" value="<?=e($customerSearch)?>" placeholder="ابحث بالاسم أو رقم الهاتف أو البريد الإلكتروني"><button class="btn dark">بحث</button></form><?php if(admin_has_permission('customers_view')):?><form method="post" action="action.php" class="customer-export-form"><?=admin_post_hidden('export_customers_xlsx','customers',$csrf)?><button class="btn primary" type="submit">📊 تصدير العملاء XLSX</button></form><?php endif;?></div></section>
<?php if($customerReport): $rs=$customerReport['summary']; $currency=e($cfg['currency']); ?>
<section class="card customer-report-card" id="customer-report">
  <div class="customer-report-head"><div><span class="settings-panel-eyebrow">CUSTOMER INTELLIGENCE</span><h2>📊 تقرير العميل: <?=e($customerReport['name']?:'بدون اسم')?></h2><p><?=e($customerReport['phone'])?><?=!empty($customerReport['email'])?' • '.e($customerReport['email']):''?></p></div><a class="btn light" href="?tab=customers&customer_search=<?=urlencode($customerSearch)?>#customer-report">إغلاق التقرير</a></div>
  <div class="customer-kpi-grid"><div class="customer-kpi"><small>إجمالي الطلبات</small><b><?=number_format((int)$rs['total_orders'])?></b></div><div class="customer-kpi"><small>الطلبات المكتملة</small><b><?=number_format((int)$rs['completed_orders'])?></b></div><div class="customer-kpi"><small>إجمالي الإنفاق</small><b><?=money((float)$rs['total_spent'])?> <?=$currency?></b></div><div class="customer-kpi"><small>متوسط الطلب</small><b><?=money((float)$rs['avg_order'])?> <?=$currency?></b></div><div class="customer-kpi"><small>إجمالي الخصومات</small><b><?=money((float)$rs['total_discount'])?> <?=$currency?></b></div><div class="customer-kpi"><small>رسوم التوصيل المدفوعة</small><b><?=money((float)$rs['total_delivery'])?> <?=$currency?></b></div><div class="customer-kpi"><small>الطلبات النشطة</small><b><?=number_format((int)$rs['active_orders'])?></b></div><div class="customer-kpi"><small>الطلبات الملغاة</small><b><?=number_format((int)$rs['cancelled_orders'])?></b></div></div>
  <div class="customer-report-meta"><span>أول طلب: <b><?=!empty($rs['first_order_at'])?e(date('Y-m-d H:i',strtotime($rs['first_order_at']))):'—'?></b></span><span>آخر طلب: <b><?=!empty($rs['last_order_at'])?e(date('Y-m-d H:i',strtotime($rs['last_order_at']))):'—'?></b></span></div>
  <div class="customer-report-grid">
    <div class="customer-report-panel"><div class="card-head"><h3>🏢 الفروع الأكثر استخدامًا</h3></div><?php if(!$customerReport['branches']):?><div class="empty">لا توجد طلبات.</div><?php else:foreach($customerReport['branches'] as $r):?><div class="report-row"><span><b><?=e($r['branch_name'])?></b><small><?=$r['order_count']?> طلب</small></span><strong><?=money($r['total_spent'])?> <?=$currency?></strong></div><?php endforeach;endif;?></div>
    <div class="customer-report-panel"><div class="card-head"><h3>🍔 الأصناف الأكثر طلبًا</h3></div><?php if(!$customerReport['items']):?><div class="empty">لا توجد أصناف.</div><?php else:foreach($customerReport['items'] as $i):?><div class="report-row"><span><b><?=e($i['item_name'])?></b><small><?=number_format((int)$i['qty'])?> وحدة • <?=$i['order_count']?> طلب</small></span><strong><?=money($i['total_value'])?> <?=$currency?></strong></div><?php endforeach;endif;?></div>
    <div class="customer-report-panel"><div class="card-head"><h3>📍 مناطق التوصيل</h3></div><?php if(!$customerReport['zones']):?><div class="empty">لا توجد مناطق مسجلة.</div><?php else:foreach($customerReport['zones'] as $z):?><div class="report-row"><span><b><?=e($z['zone_name'])?></b><small><?=$z['order_count']?> طلب</small></span><strong><?=money($z['total_value'])?> <?=$currency?></strong></div><?php endforeach;endif;?></div>
    <div class="customer-report-panel"><div class="card-head"><h3>💳 طرق الدفع</h3></div><?php foreach($customerReport['payments'] as $pm):?><div class="report-row"><span><b><?=e(['cash'=>'كاش','vodafone_cash'=>'Vodafone Cash','card'=>'دفع إلكتروني — Geidea'][$pm['payment_method']]??$pm['payment_method'])?></b><small><?=$pm['order_count']?> طلب</small></span><strong><?=money($pm['total_value'])?> <?=$currency?></strong></div><?php endforeach;?></div>
    <div class="customer-report-panel"><div class="card-head"><h3>🎟️ استخدام الكوبونات</h3></div><?php if(!$customerReport['coupons']):?><div class="empty">لم يستخدم كوبونات.</div><?php else:foreach($customerReport['coupons'] as $cpn):?><div class="report-row"><span><b><?=e($cpn['coupon_code'])?></b><small><?=$cpn['usage_count']?> استخدام</small></span><strong>خصم <?=money($cpn['discount_value'])?> <?=$currency?></strong></div><?php endforeach;endif;?></div>
    <div class="customer-report-panel"><div class="card-head"><h3>📈 نشاط شهري</h3></div><?php if(!$customerReport['months']):?><div class="empty">لا توجد بيانات كافية.</div><?php else:foreach($customerReport['months'] as $m):?><div class="report-row"><span><b><?=e($m['month_key'])?></b><small><?=$m['order_count']?> طلب</small></span><strong><?=money($m['total_value'])?> <?=$currency?></strong></div><?php endforeach;endif;?></div>
  </div>
  <div class="customer-address-report"><div class="card-head"><h3>📍 عناوين العميل</h3></div><?php if(!$customerReport['addresses']):?><div class="empty">لا توجد عناوين محفوظة.</div><?php else:foreach($customerReport['addresses'] as $a):?><div class="report-address"><b><?=e($a['label'])?><?=$a['is_default']?' • الافتراضي':''?></b><span><?=e($a['address'])?><?=!empty($a['zone_name'])?' • '.e($a['zone_name']):''?></span><?php if($a['latitude']!==null&&$a['longitude']!==null):?><small>📍 <?=e((string)$a['latitude'])?>, <?=e((string)$a['longitude'])?></small><?php endif;?></div><?php endforeach;endif;?></div>
</section>
<?php elseif($customerReportId>0):?><section class="card flash error">لا يمكن عرض تقرير هذا العميل ضمن نطاق الفروع المسموح به لهذا الحساب الإداري.</section><?php endif;?>
<?php if($editCustomer && admin_has_permission('customers_manage')):?><section class="card"><div class="card-head"><h2>تعديل بيانات العميل</h2><a class="btn light" href="?tab=customers">إلغاء</a></div><form method="post" action="action.php" class="form-grid"><?=admin_post_hidden('save_customer','customers',$csrf)?><input type="hidden" name="id" value="<?=$editCustomer['id']?>"><label>الاسم<input name="name" value="<?=e($editCustomer['name'])?>" required></label><label>رقم الهاتف<input value="<?=e($editCustomer['phone'])?>" disabled></label><label>البريد الإلكتروني<input type="email" name="email" value="<?=e($editCustomer['email']??'')?>"></label><label class="check"><input type="checkbox" name="is_active" <?=$editCustomer['is_active']?'checked':''?>> الحساب نشط</label><div class="wide"><button class="btn primary">حفظ بيانات العميل</button></div></form></section><?php endif;?>
<section class="card"><div class="card-head"><h2>قائمة العملاء</h2><small>اختر «تقرير» لمشاهدة سلوك العميل وفروعه وأصنافه ومبيعاته وكوبوناته.</small></div><div class="customer-admin-list"><?php if(!$customers):?><div class="empty">لا يوجد عملاء مطابقون للبحث.</div><?php else:foreach($customers as $c):?><div class="customer-admin-row"><div class="customer-avatar">👤</div><div class="customer-main"><b><?=e($c['name']?:'بدون اسم')?></b><small><?=e($c['phone'])?><?=!empty($c['email'])?' • '.e($c['email']):''?></small><span><?= (int)$c['order_count'] ?> طلب • <?=money($c['total_spent'])?> <?=e($cfg['currency'])?><?=!empty($c['last_order_at'])?' • آخر طلب '.e(date('Y-m-d H:i',strtotime($c['last_order_at']))):'' ?></span></div><div class="row-actions"><a class="btn primary" href="?tab=customers&customer_search=<?=urlencode($customerSearch)?>&customer_report=<?=$c['id']?>#customer-report">📊 تقرير</a><?php if(admin_has_permission('customers_manage')):?><a class="btn light" href="?tab=customers&edit_customer=<?=$c['id']?>">تعديل</a><?php endif;?><?php if(admin_has_permission('customers_manage')):?><a class="btn push-mini" href="?tab=notifications&customer_id=<?=$c['id']?>">🔔 إشعار</a><?php endif;?><span class="status <?=$c['is_active']?'ok':'cancelled'?>"><?=$c['is_active']?'نشط':'متوقف'?></span></div></div><?php endforeach;endif;?></div></section>
<?php if($customerPages>1):?><div class="admin-pagination"><?php for($i=1;$i<=$customerPages;$i++):?><a class="<?=($i===$customerPage?'active':'')?>" href="?tab=customers&customer_search=<?=urlencode($customerSearch)?>&page=<?=$i?>"><?=$i?></a><?php endfor;?></div><?php endif;?>

<?php elseif($tab==='notifications'):
require_permission('customers_manage');
$notificationCustomerId=max(0,(int)($_GET['customer_id']??0));
$notificationCustomers=[];
$np=[];$nwhere=' WHERE c.is_active=1';
if(!admin_branch_scope_all()){$ids=admin_allowed_branch_ids();if(!$ids)$nwhere.=' AND 1=0';else{$ph=implode(',',array_fill(0,count($ids),'?'));$nwhere.=" AND EXISTS (SELECT 1 FROM orders os WHERE os.customer_id=c.id AND os.branch_id IN ($ph))";$np=$ids;}}
$nst=db()->prepare("SELECT c.id,c.name,c.phone FROM customers c{$nwhere} ORDER BY c.name ASC,c.id DESC LIMIT 500");$nst->execute($np);$notificationCustomers=$nst->fetchAll();
$notificationBranches=branches(true);
$notificationHistory=db()->query('SELECT pn.*,a.username FROM push_notifications pn LEFT JOIN admins a ON a.id=pn.created_by ORDER BY pn.id DESC LIMIT 30')->fetchAll();
$pushCfg=push_settings();
?>
<section class="page-head"><div><h1>🔔 إشعارات العملاء</h1><p>أرسل عروضًا وتنبيهات مباشرة إلى أجهزة العملاء التي وافقت على الإشعارات.</p></div><span class="counter"><?=count($notificationCustomers)?> عميل متاح</span></section>
<section class="card notification-compose"><div class="card-head"><h2>🚀 إرسال إشعار جديد</h2><small>الإشعار يظهر على الهاتف حتى لو كان الموقع مغلقًا طالما أن العميل سمح بالإشعارات.</small></div>
<form method="post" action="action.php" class="form-grid" id="pushNotificationForm" onsubmit="return confirm('إرسال الإشعار الآن؟')">
<?=admin_post_hidden('send_push_notification','notifications',$csrf)?><label>عنوان الإشعار<input name="title" maxlength="190" placeholder="🎁 عرض خاص اليوم" required></label><label>رابط عند الضغط<input name="target_url" maxlength="1000" placeholder="/index.php أو /offer/123"></label><label class="wide">نص الإشعار<textarea name="body" maxlength="500" placeholder="خصم 20% على طلبك اليوم..." required></textarea></label><label class="wide">رابط صورة اختيارية<input name="image" maxlength="1000" placeholder="uploads/offer.jpg أو رابط HTTPS"></label>
<label>الجمهور<select name="audience_type" id="pushAudienceType"><option value="all">كل العملاء المشتركين</option><option value="has_orders">العملاء أصحاب الطلبات</option><option value="new_customers">العملاء الجدد (آخر 30 يومًا)</option><option value="branch">عملاء فرع معين</option><option value="selected" <?=$notificationCustomerId>0?'selected':''?>>عملاء محددون</option></select></label>
<label id="pushBranchWrap" class="hidden">الفرع<select id="pushBranchSelect"><option value="">اختر الفرع</option><?php foreach($notificationBranches as $br):?><option value="<?=$br['id']?>"><?=e($br['name'])?></option><?php endforeach;?></select></label>
<label id="pushCustomerWrap" class="wide hidden">العملاء المحددون<select id="pushCustomerSelect" multiple size="8"><?php foreach($notificationCustomers as $nc):?><option value="<?=$nc['id']?>" <?=($notificationCustomerId===(int)$nc['id'])?'selected':''?>><?=e($nc['name']?:'بدون اسم')?> — <?=e($nc['phone'])?></option><?php endforeach;?></select><small class="form-help">يمكنك اختيار أكثر من عميل باستخدام Ctrl / ⌘.</small></label>
<input type="hidden" name="audience_value" id="pushAudienceValue" value="<?=$notificationCustomerId>0?(int)$notificationCustomerId:''?>"><div class="wide"><button class="btn primary" type="submit">🚀 إرسال الإشعار الآن</button></div>
</form></section>
<section class="card"><div class="card-head"><h2>📜 سجل الإشعارات</h2><small>آخر 30 إشعارًا.</small></div><div class="list-simple notification-history"><?php if(!$notificationHistory):?><div class="empty">لا توجد إشعارات مرسلة بعد.</div><?php else:foreach($notificationHistory as $n):?><div><span><b><?=e($n['title'])?></b><small><?=e($n['body'])?> — الجمهور: <?=e(['all'=>'كل العملاء','has_orders'=>'أصحاب الطلبات','new_customers'=>'عملاء جدد','branch'=>'فرع','selected'=>'عملاء محددون'][$n['audience_type']]??$n['audience_type'])?></small></span><span class="push-history-stats">✅ <?=$n['sent_count']?> &nbsp; ❌ <?=$n['failed_count']?><?php if($n['sent_at']):?><small><?=e(date('Y-m-d H:i',strtotime($n['sent_at'])))?></small><?php endif;?></span></div><?php endforeach;endif;?></div></section>
<?php elseif($tab==='settings'):
$coupons=db()->query('SELECT * FROM coupons ORDER BY id DESC')->fetchAll();$editCouponId=max(0,(int)($_GET['edit_coupon']??0));$editCoupon=null;if($editCouponId>0){$st=db()->prepare('SELECT * FROM coupons WHERE id=? LIMIT 1');$st->execute([$editCouponId]);$editCoupon=$st->fetch()?:null;}$allAddons=addons(false);$pushCfg=push_settings();
?>
<section class="page-head"><div><h1>إعدادات المطعم</h1><p>الهوية، حالة الطلبات، التوصيل، الهيرو والكوبونات.</p></div></section>
<?php if(admin_has_permission('settings_manage')):?><section class="status-banner <?=$cfg['is_open']?'on':'off'?>"><div><b><?=$cfg['is_open']?'🟢 المطعم مفتوح الآن':'🔴 المطعم مغلق حالياً'?></b><small>يمكنك التحكم الفوري في استقبال الطلبات.</small></div><form method="post" action="action.php"><?=admin_post_hidden('toggle_branch','settings',$csrf)?><button class="btn <?=$cfg['is_open']?'danger':'primary'?>"><?=$cfg['is_open']?'إغلاق مؤقت':'فتح المطعم'?></button></form></section><?php endif;?>
<div class="settings-workspace">
  <aside class="settings-sidebar" aria-label="أقسام إعدادات المطعم">
    <div class="settings-sidebar-head">
      <span class="settings-kicker">CONTROL CENTER</span>
      <h2>إعدادات النظام</h2>
      <p>إدارة كل إعدادات Ordarat من مكان واحد.</p>
    </div>
    <nav class="settings-tabs" id="settingsTabs">
      <button type="button" class="settings-tab is-active" data-settings-target="restaurant" aria-selected="true">
        <span class="settings-tab-icon">🏪</span><span><b>بيانات المطعم والواجهة</b><small>الهوية، التواصل والواجهة</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="pwa" aria-selected="false">
        <span class="settings-tab-icon">📱</span><span><b>إدارة تطبيق PWA</b><small>التثبيت، الأيقونة والكاش</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="coupons" aria-selected="false">
        <span class="settings-tab-icon">🎟️</span><span><b>نظام الكوبونات الذكي</b><small>الخصم، الاستخدام والانتهاء</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="wawp" aria-selected="false">
        <span class="settings-tab-icon">💬</span><span><b>WhatsApp OTP — Wawp</b><small>تسجيل دخول العملاء</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="payments" aria-selected="false">
        <span class="settings-tab-icon">💳</span><span><b>الدفع الإلكتروني — Geidea</b><small>الدفع الآمن أونلاين</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="push" aria-selected="false">
        <span class="settings-tab-icon">🔔</span><span><b>Web Push Notifications</b><small>إشعارات العملاء والـPWA</small></span>
      </button>
      <button type="button" class="settings-tab" data-settings-target="security" aria-selected="false">
        <span class="settings-tab-icon">🔐</span><span><b>أمان لوحة التحكم</b><small>كلمة المرور وإجراءات الحماية</small></span>
      </button>
    </nav>
  </aside>

  <div class="settings-panels" id="settingsPanels">
    <section class="settings-panel is-active" data-settings-panel="restaurant">
      <div class="settings-panel-head">
        <div><span class="settings-panel-eyebrow">GENERAL SETTINGS</span><h2>🏪 بيانات المطعم والواجهة</h2><p>تحكم في هوية المطعم، بيانات التواصل، استقبال الطلبات، والـHero.</p></div>
        <span class="settings-status-dot">● متاح للتعديل</span>
      </div>
      <?php if(admin_has_permission('settings_manage')):?>
      <form id="restaurantSettingsForm" method="post" action="action.php" enctype="multipart/form-data" class="form-grid settings-form"><?=admin_post_hidden('save_settings','settings',$csrf)?><label>اسم المتجر<input name="site_name" value="<?=e($cfg['site_name'])?>" required></label><label>جملة الهيرو<input name="hero_heading_prefix" value="<?=e($cfg['hero_heading_prefix'] ?? 'اطلب أكلك المفضل من')?>" placeholder="مثال: اطلب وجبتك المفضلة من"></label><label class="wide">لوجو المطعم<input type="file" name="brand_logo_file" accept="image/jpeg,image/png,image/webp,image/gif"><small class="form-help">سيظهر اللوجو في الهيدر والـFooter والواجهة بدلاً من الأيقونة الافتراضية.</small></label><label>اسم الفرع<input name="branch_name" value="<?=e($cfg['branch_name'])?>" required></label><label>الخط الساخن<input name="phone" value="<?=e($cfg['phone'])?>"></label><label>رقم واتساب<input name="whatsapp_number" value="<?=e($cfg['whatsapp_number'])?>"></label><label class="wide">العنوان<input name="address" value="<?=e($cfg['address'])?>"></label><label>رسوم التوصيل<input type="number" step="0.01" name="delivery_fee" value="<?=e((string)$cfg['delivery_fee'])?>"></label><label>الحد الأدنى<input type="number" step="0.01" name="min_order_amount" value="<?=e((string)$cfg['min_order_amount'])?>"></label><label>وقت التوصيل<input name="estimated_delivery_time" value="<?=e($cfg['estimated_delivery_time'])?>"></label><label>العملة<input name="currency" value="<?=e($cfg['currency'])?>"></label><label>Prefix الطلب<input name="order_prefix" value="<?=e($cfg['order_prefix'])?>"></label><label class="check"><input type="checkbox" name="accepting_orders" <?=$cfg['accepting_orders']?'checked':''?>> قبول طلبات أونلاين</label><label class="wide">رسالة الإغلاق<textarea name="closing_message"><?=e($cfg['closing_message'])?></textarea></label><label class="wide">رابط صورة Hero<input name="hero_card_image" value="<?=e($cfg['hero_card_image'])?>"></label><label class="wide">أو ارفع صورة Hero<input type="file" name="hero_image_file" accept="image/jpeg,image/png,image/webp,image/gif"></label><label>Badge<input name="hero_card_badge" value="<?=e($cfg['hero_card_badge'])?>"></label><label>العنوان البارز<input name="hero_card_title" value="<?=e($cfg['hero_card_title'])?>"></label><label class="wide">الوصف البارز<input name="hero_card_desc" value="<?=e($cfg['hero_card_desc'])?>"></label><label>السعر البارز<input name="hero_card_price" value="<?=e($cfg['hero_card_price'])?>"></label><div class="wide settings-save-row"><button class="btn primary">💾 حفظ بيانات المطعم</button></div></form>
      <?php else:?><p class="empty">صلاحية العرض فقط — لا يمكنك تعديل إعدادات المطعم.</p><?php endif;?>
    </section>

    <section class="settings-panel" data-settings-panel="pwa">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">PROGRESSIVE WEB APP</span><h2>📱 إدارة تطبيق PWA</h2><p>تحكم كامل في اسم التطبيق، رسالة التثبيت، الأيقونات، شاشة البداية والكاش.</p></div><span class="settings-feature-badge">PWA</span></div>
      <?php if(admin_has_permission('settings_manage')):?><div class="pwa-admin-grid settings-form"><label class="check wide"><input type="checkbox" form="restaurantSettingsForm" name="pwa_enabled" <?=$cfg['pwa_enabled']??true?'checked':''?>> تفعيل PWA للعملاء</label><label>اسم التطبيق<input form="restaurantSettingsForm" name="pwa_app_name" value="<?=e($cfg['pwa_app_name']??$cfg['site_name'].' — طلبات أونلاين')?>"></label><label>الاسم المختصر<input form="restaurantSettingsForm" name="pwa_short_name" value="<?=e($cfg['pwa_short_name']??$cfg['site_name'])?>"></label><label class="wide">وصف التطبيق<input form="restaurantSettingsForm" name="pwa_description" value="<?=e($cfg['pwa_description']??'')?>"></label><label>عنوان رسالة التثبيت<input form="restaurantSettingsForm" name="pwa_install_title" value="<?=e($cfg['pwa_install_title']??'ثبّت التطبيق على هاتفك 📱')?>"></label><label>زر التثبيت<input form="restaurantSettingsForm" name="pwa_install_button" value="<?=e($cfg['pwa_install_button']??'تثبيت التطبيق')?>"></label><label class="wide">نص رسالة التثبيت<textarea form="restaurantSettingsForm" name="pwa_install_text"><?=e($cfg['pwa_install_text']??'')?></textarea></label><label>أيقونة PWA (192/512)<input form="restaurantSettingsForm" type="file" name="pwa_icon_file" accept="image/png,image/jpeg,image/webp"></label><label>لوجو شاشة البداية<input form="restaurantSettingsForm" type="file" name="pwa_splash_logo_file" accept="image/png,image/jpeg,image/webp,image/gif"></label><label class="wide">عنوان شاشة البداية<input form="restaurantSettingsForm" name="pwa_splash_title" value="<?=e($cfg['pwa_splash_title']??$cfg['site_name'])?>"></label><label class="check"><input form="restaurantSettingsForm" type="checkbox" name="pwa_splash_enabled" <?=$cfg['pwa_splash_enabled']??true?'checked':''?>> شاشة بداية داخل التطبيق</label><label>لون التطبيق<input form="restaurantSettingsForm" type="color" name="pwa_theme_color" value="<?=e($cfg['pwa_theme_color']??'#0f172a')?>"></label><label>لون خلفية شاشة البداية<input form="restaurantSettingsForm" type="color" name="pwa_background_color" value="<?=e($cfg['pwa_background_color']??'#f8fafc')?>"></label></div><div class="settings-note">ملاحظة: شاشة البداية الأصلية التي يعرضها نظام التشغيل يتحكم فيها المتصفح/النظام. هذه الإعدادات تتحكم في الـManifest والألوان والأيقونات، بالإضافة إلى شاشة بداية داخل التطبيق.</div><div class="settings-action-card"><div><b>🧹 تنظيف كاش PWA</b><small>إصدار Cache جديد لإجبار العملاء على تحميل النسخة المحدثة عند الزيارة القادمة.</small></div><form method="post" action="action.php" onsubmit="return confirm('سيتم إصدار نسخة كاش جديدة لـPWA. هل تريد المتابعة؟')"><?=admin_post_hidden('clear_pwa_cache','settings',$csrf)?><button type="submit" class="btn dark">تنظيف الكاش وتحميل النسخة الجديدة</button></form></div><?php else:?><p class="empty">صلاحية العرض فقط — لا يمكنك تعديل إعدادات PWA.</p><?php endif;?>
    </section>

    <section class="settings-panel" data-settings-panel="coupons">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">SMART PROMOTIONS</span><h2>🎟️ نظام الكوبونات الذكي</h2><p>إنشاء وتعديل وتعطيل الكوبونات مع التحكم في الاستخدام والانتهاء وأول طلب.</p></div><span class="settings-feature-badge">COUPONS</span></div>
      <?php if(admin_has_permission('settings_manage')):?>
      <?php $couponForm=$editCoupon?:['id'=>0,'code'=>'','discount_percent'=>10,'min_order_amount'=>0,'usage_limit'=>0,'usage_count'=>0,'expires_at'=>'','first_order_only'=>0,'is_active'=>1]; ?>
      <div class="coupon-editor-card">
        <div class="coupon-editor-head"><div><b><?=$editCoupon?'✏️ تعديل الكوبون':'➕ إنشاء كوبون جديد'?></b><small><?=$editCoupon?'يمكن تعديل الخصم والحد الأدنى والانتهاء والحالة دون تصفير الاستخدامات الحالية.':'أنشئ كوبونًا جديدًا مع قواعد استخدام واضحة.'?></small></div><?php if($editCoupon):?><a class="btn light" href="?tab=settings#settings-coupons">إلغاء التعديل</a><?php endif;?></div>
        <form method="post" action="action.php" class="form-grid settings-form coupon-form-modern"><?=admin_post_hidden('save_coupon','settings',$csrf)?><input type="hidden" name="id" value="<?=e((string)$couponForm['id'])?>">
          <label>كود الكوبون<input name="code" value="<?=e((string)$couponForm['code'])?>" placeholder="WELCOME15" required></label>
          <label>نسبة الخصم %<input type="number" step="0.01" min="0.01" max="100" name="discount_percent" value="<?=e((string)$couponForm['discount_percent'])?>" required></label>
          <label>الحد الأدنى للطلب<input type="number" step="0.01" min="0" name="min_order_amount" value="<?=e((string)$couponForm['min_order_amount'])?>"></label>
          <label>أقصى عدد استخدامات<input type="number" min="0" name="usage_limit" value="<?=e((string)$couponForm['usage_limit'])?>"><small class="form-help">0 = غير محدود<?=($editCoupon&&((int)$couponForm['usage_count']>0))?' • المستخدم: '.(int)$couponForm['usage_count']:''?></small></label>
          <label>تاريخ ووقت الانتهاء<input type="datetime-local" name="expires_at" value="<?=!empty($couponForm['expires_at'])?e(date('Y-m-d\\TH:i',strtotime((string)$couponForm['expires_at']))):''?>"></label>
          <label class="check"><input type="checkbox" name="first_order_only" <?=$couponForm['first_order_only']?'checked':''?>> أول طلب للعميل فقط</label>
          <label class="check"><input type="checkbox" name="is_active" <?=$couponForm['is_active']?'checked':''?>> الكوبون فعال</label>
          <div class="wide settings-save-row"><button class="btn dark">💾 <?=$editCoupon?'تحديث الكوبون':'حفظ الكوبون'?></button></div>
        </form>
      </div>
      <?php endif;?>
      <div class="list-simple settings-list coupon-list">
        <?php foreach($coupons as $c): $limit=(int)($c['usage_limit']??0); $used=(int)($c['usage_count']??0); $expired=!empty($c['expires_at']) && strtotime($c['expires_at'])<time(); $remaining=$limit>0?max(0,$limit-$used):null; ?>
        <div class="coupon-row">
          <span><b><?=e($c['code'])?> <em class="coupon-state <?=$c['is_active']?'active':'inactive'?>"><?=$c['is_active']?'فعال':'متوقف'?></em></b><small>خصم <?=money($c['discount_percent'])?>% • الحد الأدنى <?=money($c['min_order_amount'])?> • الاستخدام: <?=$used?><?= $limit>0?' / '.$limit.' (متبقي '.$remaining.')':' / غير محدود' ?><?=!empty($c['first_order_only'])?' • أول طلب فقط':'' ?><?=!empty($c['expires_at'])?' • ينتهي '.e(date('Y-m-d H:i',strtotime($c['expires_at']))):'' ?><?= $expired?' • منتهي':'' ?></small></span>
          <?php if(admin_has_permission('settings_manage')):?><span class="row-actions"><a class="btn light" href="?tab=settings&edit_coupon=<?=$c['id']?>#settings-coupons">✏️ تعديل</a><form method="post" action="action.php"><?=admin_post_hidden('toggle_coupon','settings',$csrf)?><input type="hidden" name="id" value="<?=$c['id']?>"><button class="btn <?=$c['is_active']?'danger':'primary'?>"><?=$c['is_active']?'تعطيل':'تفعيل'?></button></form><form method="post" action="action.php" onsubmit="return confirm('حذف الكوبون؟ سيتم حذف سجل استخداماته أيضًا.')"><?=admin_post_hidden('delete_coupon','settings',$csrf)?><input type="hidden" name="id" value="<?=$c['id']?>"><button class="xbtn">✕</button></form></span><?php endif;?>
        </div>
        <?php endforeach;?>
        <?php if(!$coupons):?><div class="empty">لا توجد كوبونات حتى الآن.</div><?php endif;?>
      </div>
    </section>

    <section class="settings-panel" data-settings-panel="wawp">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">CUSTOMER AUTHENTICATION</span><h2>💬 WhatsApp OTP — Wawp</h2><p>إعدادات إرسال والتحقق من رموز تسجيل دخول العملاء عبر WhatsApp.</p></div><span class="settings-feature-badge">WAWP</span></div>
      <?php if(admin_has_permission('settings_manage')):?><form method="post" action="action.php" class="form-grid settings-form"><?=admin_post_hidden('save_wawp_settings','settings',$csrf)?><label class="check wide"><input type="checkbox" name="wawp_auth_enabled" <?=!empty($cfg['wawp_auth_enabled'])?'checked':''?>> تفعيل تسجيل دخول العملاء عبر WhatsApp OTP</label><label>Wawp Instance ID<input name="wawp_instance_id" value="<?=e($cfg['wawp_instance_id']??'')?>" placeholder="Instance ID"></label><label>Wawp Access Token<input type="password" name="wawp_access_token" value="<?=e($cfg['wawp_access_token']??'')?>" placeholder="Access Token" autocomplete="new-password"></label><label>لغة OTP<select name="wawp_otp_lang"><option value="ar" <?=($cfg['wawp_otp_lang']??'ar')==='ar'?'selected':''?>>العربية</option><option value="en" <?=($cfg['wawp_otp_lang']??'ar')==='en'?'selected':''?>>English</option></select></label><label>تذييل رسالة OTP<input name="wawp_otp_footer" value="<?=e($cfg['wawp_otp_footer']??'')?>" placeholder="مثال: <?=e($cfg['site_name'])?>"></label><div class="wide settings-note">من Wawp تحتاج Instance متصلًا وAccess Token صالحًا. Ordarat لا يخزن رمز OTP نفسه؛ Wawp ينشئ الرمز ويتحقق منه.</div><div class="wide settings-save-row"><button type="submit" class="btn dark">💾 حفظ إعدادات WhatsApp OTP</button></div></form><?php else:?><p class="empty">صلاحية العرض فقط.</p><?php endif;?>
    </section>

    <section class="settings-panel" data-settings-panel="payments">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">ONLINE PAYMENTS</span><h2>💳 الدفع الإلكتروني — Geidea</h2><p>إعداد بوابة الدفع الإلكتروني من خلال Geidea Checkout HPP.</p></div><span class="settings-feature-badge">GEIDEA</span></div>
      <?php if(admin_has_permission('settings_manage')): $gcfg=geidea_settings(); ?>
      <form method="post" action="action.php" class="form-grid settings-form">
        <?=admin_post_hidden('save_geidea_settings','settings',$csrf)?>
        <label class="check wide"><input type="checkbox" name="geidea_enabled" <?=$gcfg['enabled']?'checked':''?>> تفعيل الدفع الإلكتروني عبر Geidea</label>
        <label>بيئة التشغيل<select name="geidea_environment"><option value="test" <?=$gcfg['environment']==='test'?'selected':''?>>Test / Sandbox</option><option value="production" <?=$gcfg['environment']==='production'?'selected':''?>>Production</option></select></label>
        <label>Merchant Public Key<input name="geidea_public_key" value="<?=e($gcfg['public_key'])?>" autocomplete="off"></label>
        <label>API Password<input type="password" name="geidea_api_password" value="" placeholder="اتركه فارغًا للاحتفاظ بالمحفوظ" autocomplete="new-password"></label>
        <label>عملة الدفع<input name="geidea_currency" value="<?=e($gcfg['currency'])?>" maxlength="3" placeholder="EGP"></label>
        <div class="wide settings-note"><b>مهم:</b> يتم إنشاء جلسة الدفع من السيرفر فقط، ولا يتم إرسال API Password إلى المتصفح. استخدم بيانات حساب Geidea الخاصة بمصر، وتأكد أن الموقع يعمل عبر HTTPS قبل تفعيل Production.</div>
        <div class="wide settings-note">Callback: <code>api.php?action=geidea_callback</code></div>
        <div class="wide settings-save-row"><button type="submit" class="btn primary">💾 حفظ إعدادات Geidea</button></div>
      </form>
      <?php else:?><p class="empty">صلاحية العرض فقط.</p><?php endif;?>
    </section>

    <section class="settings-panel" data-settings-panel="push">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">CUSTOMER ENGAGEMENT</span><h2>🔔 Web Push Notifications</h2><p>إشعارات المتصفح وPWA للعملاء باستخدام VAPID وبدون Firebase.</p></div><span class="settings-feature-badge">WEB PUSH</span></div>
      <?php if(admin_has_permission('settings_manage')):?><form method="post" action="action.php" class="form-grid settings-form"><?=admin_post_hidden('save_push_settings','settings',$csrf)?><label class="check wide"><input type="checkbox" name="push_enabled" <?=$pushCfg['push_enabled']?'checked':''?>> تفعيل إشعارات العملاء</label><label class="wide">VAPID Subject<input name="push_vapid_subject" value="<?=e($pushCfg['push_vapid_subject']?:'mailto:admin@example.com')?>" placeholder="mailto:admin@example.com"></label><div class="wide settings-note">المفتاح الخاص يبقى على السيرفر ولا يظهر للمتصفح. عند التفعيل لأول مرة يتم توليد مفاتيح VAPID تلقائيًا. إعادة التوليد ستحتاج العملاء لإعادة الاشتراك.</div><div class="wide settings-save-row"><button class="btn dark" name="generate_vapid" value="1" type="submit" onclick="return confirm('إعادة توليد مفاتيح VAPID ستبطل الاشتراكات الحالية. هل تريد المتابعة؟')">🔑 إعادة إنشاء مفاتيح VAPID</button> <button class="btn primary" type="submit">💾 حفظ إعدادات Web Push</button></div><div class="wide"><label>VAPID Public Key<input value="<?=e($pushCfg['push_vapid_public'])?>" readonly></label></div></form><?php else:?><p class="empty">صلاحية العرض فقط.</p><?php endif;?>
    </section>

    <section class="settings-panel" data-settings-panel="security">
      <div class="settings-panel-head"><div><span class="settings-panel-eyebrow">SECURITY</span><h2>🔐 أمان لوحة التحكم</h2><p>تغيير كلمة المرور وإجراءات الإدارة الحساسة.</p></div><span class="settings-feature-badge danger">SECURE</span></div>
      <form method="post" action="action.php" class="form-grid settings-form"><?=admin_post_hidden('change_password','settings',$csrf)?><label>كلمة المرور الحالية<input type="password" name="current_password" required></label><label>كلمة المرور الجديدة<input type="password" name="new_password" minlength="8" required></label><div class="wide settings-save-row"><button class="btn dark">🔐 تغيير كلمة المرور</button></div></form>
      <?php if(is_super_admin()):?><div class="danger-zone settings-danger-card"><div><b>إعادة البيانات التجريبية</b><small>يحذف الطلبات والمنيو والإعدادات الحالية ويعيد Seed البداية. حساب المدير لن يُحذف.</small></div><form method="post" action="action.php" onsubmit="return confirm('تحذير: سيتم حذف بيانات المطعم الحالية. هل أنت متأكد؟')"><?=admin_post_hidden('reset_demo','settings',$csrf)?><button class="btn danger">إعادة البيانات الافتراضية</button></form></div><?php endif;?>
    </section>
  </div>
</div>
<?php endif; ?>

</main>
</div></div>
<script>
window.ordaratInitBranchZoneMap = function(){
  if(window.ordaratZoneMapBooted || !document.getElementById('branchZoneMap') || !window.L || !window.L.PM) return;
  window.ordaratZoneMapBooted=true;

  const mapEl=document.getElementById('branchZoneMap'),
        search=document.getElementById('zoneMapSearch'),
        searchBtn=document.getElementById('zoneMapSearchBtn'),
        startBtn=document.getElementById('zoneStartDraw'),
        clearBtn=document.getElementById('zoneClearDraw'),
        help=document.getElementById('zoneMapHelp'),
        form=document.getElementById('branchZoneForm'),
        polygonInput=document.getElementById('zonePolygonJson'),
        areaInput=document.getElementById('zoneAreaM2'),
        summary=document.getElementById('zoneDrawSummary'),
        formId=document.getElementById('zoneFormId'),
        saveBtn=document.getElementById('zoneSaveBtn'),
        district=document.getElementById('zoneDistrict'),
        subDistrict=document.getElementById('zoneSubDistrict'),
        fee=document.getElementById('zoneDeliveryFee'),
        sort=document.getElementById('zoneSortOrder'),
        active=document.getElementById('zoneActive');

  const zones=Array.isArray(window.ORDARAT_ZONE_MAP_DATA)?window.ORDARAT_ZONE_MAP_DATA:[];
  const defaultCenter=[30.0444,31.2357];
  let map=null, searchMarker=null, editingId=0, activeLayer=null, lastGeocodeAt=0;

  function pointsToLatLng(points){
    return (points||[]).map(p=>[Number(p.lat),Number(p.lng)]).filter(p=>Number.isFinite(p[0])&&Number.isFinite(p[1]));
  }
  function layerToPoints(layer){
    if(!layer || !layer.getLatLngs) return [];
    let latlngs=layer.getLatLngs();
    if(Array.isArray(latlngs[0])) latlngs=latlngs[0];
    return latlngs.map(p=>({lat:Number(p.lat),lng:Number(p.lng)})).filter(p=>Number.isFinite(p.lat)&&Number.isFinite(p.lng));
  }
  function areaM2(points){
    if(points.length<3)return 0;
    const R=6378137, lat0=points.reduce((a,p)=>a+p.lat,0)/points.length*Math.PI/180, cos=Math.cos(lat0);
    let a=0;
    for(let i=0,j=points.length-1;i<points.length;j=i++){
      const xi=points[i].lng*Math.PI/180*R*cos, yi=points[i].lat*Math.PI/180*R;
      const xj=points[j].lng*Math.PI/180*R*cos, yj=points[j].lat*Math.PI/180*R;
      a+=xj*yi-xi*yj;
    }
    return Math.abs(a)/2;
  }
  function syncForm(){
    const pts=layerToPoints(activeLayer);
    if(pts.length<3){
      polygonInput.value='';
      areaInput.value='0';
      summary.textContent='لم يتم رسم حدود بعد.';
      return;
    }
    const area=areaM2(pts);
    polygonInput.value=JSON.stringify(pts);
    areaInput.value=Math.round(area*100)/100;
    summary.innerHTML=`✅ ${pts.length} نقطة • مساحة تقريبية ${Math.round(area).toLocaleString('en-US')} م² • الحدود جاهزة للحفظ.`;
  }
  function clearActive(){
    if(activeLayer){
      try{activeLayer.pm.disable();}catch(e){}
      try{map.removeLayer(activeLayer);}catch(e){}
      activeLayer=null;
    }
    syncForm();
  }
  function setActiveLayer(layer, enableEdit=false){
    clearActive();
    activeLayer=layer;
    activeLayer.addTo(map);
    activeLayer.setStyle({color:'#d97706',weight:3,fillColor:'#f59e0b',fillOpacity:0.16});
    activeLayer.on('pm:edit',syncForm);
    activeLayer.on('pm:vertexadded',syncForm);
    activeLayer.on('pm:vertexremoved',syncForm);
    activeLayer.on('pm:markerdragend',syncForm);
    if(enableEdit) activeLayer.pm.enable({allowSelfIntersection:false});
    syncForm();
  }
  function loadEdit(z){
    editingId=Number(z.id||0);
    formId.value=editingId;
    district.value=z.district||'';
    subDistrict.value=z.sub_district||'';
    fee.value=z.delivery_fee||0;
    sort.value=z.sort_order||0;
    active.checked=!!z.is_active;
    saveBtn.textContent='💾 تحديث المنطقة';
    const pts=pointsToLatLng(z.polygon_json||[]);
    if(pts.length>=3){
      const layer=L.polygon(pts,{color:'#d97706',weight:3,fillColor:'#f59e0b',fillOpacity:0.16});
      setActiveLayer(layer,true);
      map.fitBounds(layer.getBounds(),{padding:[30,30]});
      help.textContent='وضع التعديل فعال: اسحب نقاط المنطقة ثم اضغط «تحديث المنطقة».';
    }else{
      clearActive();
      help.textContent='المنطقة لا تحتوي على حدود. ارسم حدودها ثم اضغط «تحديث المنطقة».';
    }
    formId.scrollIntoView({behavior:'smooth',block:'center'});
  }
  function resetForm(){
    editingId=0;
    formId.value='0';
    district.value='';
    subDistrict.value='';
    fee.value='0';
    sort.value='0';
    active.checked=true;
    saveBtn.textContent='💾 إضافة المنطقة';
    clearActive();
    help.textContent='ابحث عن مكان ثم اضغط «رسم منطقة» وحدد الحدود على الخريطة.';
  }
  async function geocode(q){
    const now=Date.now(), wait=Math.max(0,1100-(now-lastGeocodeAt));
    if(wait) await new Promise(r=>setTimeout(r,wait));
    lastGeocodeAt=Date.now();
    const url='https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&accept-language=ar&countrycodes=eg&q='+encodeURIComponent(q);
    const r=await fetch(url,{headers:{'Accept':'application/json'}});
    if(!r.ok) throw new Error('HTTP '+r.status);
    const j=await r.json();
    return j?.[0]||null;
  }
  async function searchMap(){
    const q=(search?.value||'').trim();
    if(!q){help.textContent='اكتب اسم منطقة أو عنوان للبحث.';return;}
    help.textContent='جاري البحث في OpenStreetMap...';
    try{
      const f=await geocode(q+'، مصر');
      if(!f){help.textContent='لم يتم العثور على العنوان.';return;}
      const c=[Number(f.lat),Number(f.lon)];
      map.flyTo(c,15,{duration:0.8});
      if(searchMarker)searchMarker.remove();
      searchMarker=L.marker(c).addTo(map).bindPopup(String(f.display_name||q)).openPopup();
      help.textContent='تم العثور على الموقع. اضغط «رسم منطقة» لتحديد نطاق التوصيل.';
    }catch(e){
      help.textContent='تعذر البحث الآن. يمكنك تحريك الخريطة يدويًا.';
    }
  }

  map=L.map(mapEl,{zoomControl:false,preferCanvas:true}).setView(defaultCenter,11);
  L.control.zoom({position:'topright'}).addTo(map);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{
    maxZoom:19,
    attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>'
  }).addTo(map);

  // Display saved zones without making all of them editable.
  zones.filter(z=>Array.isArray(z.polygon_json)&&z.polygon_json.length>=3).forEach(z=>{
    const layer=L.polygon(pointsToLatLng(z.polygon_json),{
      color:'#d97706',weight:2,fillColor:'#f59e0b',fillOpacity:0.08
    }).addTo(map);
    layer.bindTooltip(`${z.sub_district||'منطقة'} • ${Number(z.delivery_fee||0).toLocaleString('ar-EG')} ج.م`);
  });

  // Leaflet-Geoman handles reliable polygon drawing/editing.
  map.pm.setGlobalOptions({snappable:false,allowSelfIntersection:false});
  map.on('pm:create',e=>{
    if(e.shape!=='Polygon'){try{map.removeLayer(e.layer);}catch(x){};return;}
    setActiveLayer(e.layer,true);
    editingId=0;
    formId.value='0';
    saveBtn.textContent='💾 إضافة المنطقة';
    help.textContent='تم رسم المنطقة. حرّك النقاط إذا لزم ثم اضغط «إضافة المنطقة».';
  });
  map.on('pm:remove',()=>syncForm());
  map.on('pm:globaleditmodetoggled',()=>syncForm());

  startBtn?.addEventListener('click',()=>{
    clearActive();
    editingId=0;
    formId.value='0';
    saveBtn.textContent='💾 إضافة المنطقة';
    help.textContent='انقر نقاط حدود المنطقة على الخريطة، ثم أغلق الشكل لإتمام الرسم.';
    map.pm.enableDraw('Polygon',{
      snappable:false,
      allowSelfIntersection:false,
      templineStyle:{color:'#f59e0b'},
      hintlineStyle:{color:'#f59e0b',dashArray:[5,5]},
      pathOptions:{color:'#d97706',weight:3,fillColor:'#f59e0b',fillOpacity:0.16}
    });
  });

  clearBtn?.addEventListener('click',()=>{try{map.pm.disableDraw();}catch(e){};clearActive();help.textContent='تم مسح الرسم الحالي.';});
  searchBtn?.addEventListener('click',searchMap);
  search?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();searchMap();}});
  document.querySelectorAll('.zone-edit-btn').forEach(btn=>{
    btn.addEventListener('click',()=>{
      try{
        const row=btn.closest('.zone-management-row');
        document.querySelectorAll('.zone-management-row.is-editing').forEach(x=>x.classList.remove('is-editing'));
        row?.classList.add('is-editing');
        loadEdit(JSON.parse(btn.getAttribute('data-zone')||'{}'));
      }catch(e){help.textContent='تعذر فتح بيانات المنطقة.';}
    });
  });
  document.getElementById('zoneResetBtn')?.addEventListener('click',()=>{document.querySelectorAll('.zone-management-row.is-editing').forEach(x=>x.classList.remove('is-editing'));resetForm();});

  form?.addEventListener('submit',async e=>{
    e.preventDefault();
    syncForm();
    const pts=layerToPoints(activeLayer);
    if(pts.length<3){
      help.textContent='ارسم حدود المنطقة أولاً أو اضغط «تعديل» لتحميل حدود المنطقة الحالية.';
      summary.className='zone-draw-summary error';
      return;
    }
    polygonInput.value=JSON.stringify(pts);
    const submitBtn=saveBtn; const original=submitBtn?.textContent||'';
    if(submitBtn){submitBtn.disabled=true;submitBtn.textContent='⏳ جاري حفظ المنطقة...';}
    try{
      const fd=new FormData(form);
      // Use the main admin action endpoint directly. This avoids shared-hosting/WAF
      // rules that may block standalone PHP endpoints such as ajax-zone.php.
      const actionUrl=new URL('action.php',window.location.href).href;
      const res=await fetch(actionUrl,{method:'POST',body:fd,credentials:'same-origin',redirect:'follow',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},cache:'no-store'});
      const contentType=(res.headers.get('content-type')||'').toLowerCase();
      let data=null;
      if(contentType.includes('application/json')) data=await res.json().catch(()=>null);
      else {
        const text=await res.text();
        if(res.status===419) throw new Error('انتهت جلسة لوحة التحكم. حدّث الصفحة ثم حاول حفظ المنطقة مرة أخرى.');
        if(res.status===401||/تسجيل الدخول|login/i.test(text)) throw new Error('انتهت جلسة المدير. حدّث الصفحة وسجّل الدخول مرة أخرى.');
        throw new Error(`تعذر حفظ المنطقة (${res.status}).`);
      }
      if(!res.ok||!data?.ok) throw new Error(data?.message||`تعذر حفظ المنطقة (${res.status}).`);
      summary.className='zone-draw-summary success';
      summary.textContent='✅ '+(data.message||'تم حفظ المنطقة بنجاح.');
      help.textContent='تم حفظ التغييرات. جاري تحديث قائمة المناطق...';
      setTimeout(()=>window.location.href=`index.php?tab=branches&edit_branch=${encodeURIComponent(data.branch_id||form.querySelector('[name="branch_id"]')?.value||'')}`,350);
    }catch(err){
      summary.className='zone-draw-summary error';
      summary.textContent='❌ '+(err.message||'حدث خطأ أثناء الحفظ.');
      help.textContent='تحقق من بيانات المنطقة وحدودها ثم حاول مرة أخرى.';
    }finally{if(submitBtn){submitBtn.disabled=false;submitBtn.textContent=original;}}
  });

  if(window.ORDARAT_ZONE_BRANCH_ADDRESS){
    geocode(window.ORDARAT_ZONE_BRANCH_ADDRESS+'، مصر').then(f=>{
      if(f){
        const c=[Number(f.lat),Number(f.lon)];
        if(Number.isFinite(c[0])&&Number.isFinite(c[1])) map.setView(c,13);
      }
    }).catch(()=>{});
  }
};
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>window.ordaratInitBranchZoneMap());else window.ordaratInitBranchZoneMap();
</script>
<?php if($tab==='branches'): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="https://unpkg.com/@geoman-io/leaflet-geoman-free@2.18.0/dist/leaflet-geoman.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/@geoman-io/leaflet-geoman-free@2.18.0/dist/leaflet-geoman.min.js"></script>
<script>if(window.ordaratInitBranchZoneMap) window.ordaratInitBranchZoneMap();</script>
<?php endif; ?>
<script>
(function(){
  const tabs=document.querySelectorAll('.settings-tab');
  const panels=document.querySelectorAll('.settings-panel');
  if(!tabs.length) return;
  function activate(name, updateUrl){
    tabs.forEach(t=>{const on=t.dataset.settingsTarget===name;t.classList.toggle('is-active',on);t.setAttribute('aria-selected',on?'true':'false');});
    panels.forEach(p=>p.classList.toggle('is-active',p.dataset.settingsPanel===name));
    try{localStorage.setItem('ordarat_settings_tab',name);}catch(e){}
    if(updateUrl){try{history.replaceState(null,'',location.href.split('#')[0]+'#settings-'+name);}catch(e){}}
  }
  tabs.forEach(t=>t.addEventListener('click',()=>activate(t.dataset.settingsTarget,true)));
  const hash=(location.hash||'').replace('#settings-','');
  let initial=hash&&document.querySelector('.settings-panel[data-settings-panel="'+hash+'"]')?hash:null;
  if(!initial){try{const saved=localStorage.getItem('ordarat_settings_tab');if(saved&&document.querySelector('.settings-panel[data-settings-panel="'+saved+'"]')) initial=saved;}catch(e){}}
  if(initial) activate(initial,false);
})();
</script>
<script src="../assets/js/admin.js?v=2.11.6"></script>
<?php if(admin_has_permission('orders_view')):?><script src="../assets/js/order-alert.js?v=2.11.6"></script><?php endif;?>
</body></html>
