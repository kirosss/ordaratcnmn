<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

if (!ordarat_installed()) { http_response_code(503); exit('النظام غير مثبت.'); }
ordarat_ensure_admin_schema();
if (!is_admin()) { http_response_code(401); exit('غير مصرح.'); }
require_permission('orders_view');

$orderId = max(0, (int)($_GET['id'] ?? 0));
if ($orderId <= 0) { http_response_code(400); exit('رقم الطلب غير صالح.'); }

$params = [$orderId];
$scope = admin_branch_scope_sql('o.branch_id', $params);
$st = db()->prepare("SELECT o.*, b.name AS branch_current_name, b.phone AS branch_phone, b.whatsapp_number AS branch_whatsapp, b.address AS branch_address FROM orders o LEFT JOIN branches b ON b.id=o.branch_id WHERE o.id=?{$scope} LIMIT 1");
$st->execute($params);
$order = $st->fetch();
if (!$order) { http_response_code(404); exit('الطلب غير موجود أو غير متاح لهذا المستخدم.'); }

$order = order_with_items($orderId) ?: $order;
$cfg = settings();
$branchParams = [(int)($order['branch_id'] ?? 0)];
$branch = null;
if ($branchParams[0] > 0) {
    $bst = db()->prepare('SELECT * FROM branches WHERE id=? LIMIT 1');
    $bst->execute($branchParams);
    $branch = $bst->fetch() ?: null;
}

$currency = (string)($cfg['currency'] ?? 'ج.م');
$logo = trim((string)($cfg['brand_logo'] ?? ''));
$logoUrl = '';
if ($logo !== '') {
    if (preg_match('~^https?://~i', $logo)) $logoUrl = $logo;
    else $logoUrl = '../' . ltrim($logo, '/');
}
$siteName = (string)($cfg['site_name'] ?? 'Ordarat Restaurant');
$branchName = (string)($order['branch_name'] ?? ($branch['name'] ?? $cfg['branch_name'] ?? $siteName));
$branchPhone = (string)($order['branch_phone'] ?? ($branch['phone'] ?? ''));
$branchWhatsapp = (string)($order['branch_whatsapp'] ?? ($branch['whatsapp_number'] ?? ''));
$branchAddress = (string)($branch['address'] ?? ($cfg['address'] ?? ''));
$orderType = order_type_label((string)($order['order_type'] ?? 'delivery'));
$payment = payment_label((string)($order['payment_method'] ?? 'cash'));
$created = !empty($order['created_at']) ? date('Y/m/d — H:i', strtotime((string)$order['created_at'])) : date('Y/m/d — H:i');
$thermal = isset($_GET['thermal']) && (string)$_GET['thermal'] === '1';
$backUrl = 'index.php?tab=orders&search=' . rawurlencode((string)$order['order_number']);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $thermal ? 'إيصال حراري' : 'فاتورة' ?> #<?=e((string)$order['order_number'])?> — <?=e($siteName)?></title><?php if($thermal): ?><style>@page{size:80mm auto;margin:0}</style><?php endif; ?>
<style>
@page{size:A4;margin:12mm}
:root{--ink:#111827;--muted:#64748b;--line:#dbe3ec;--accent:#d97706;--soft:#fff7ed}
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:var(--ink);font-family:"IBM Plex Sans Arabic",Tahoma,"Segoe UI",Arial,sans-serif}
.invoice{width:min(820px,100%);margin:28px auto;background:#fff;border:1px solid #e2e8f0;border-radius:20px;box-shadow:0 18px 50px rgba(15,23,42,.10);overflow:hidden}
.invoice-head{padding:28px 32px 22px;background:linear-gradient(135deg,#0f172a,#1e293b);color:#fff;display:flex;justify-content:space-between;gap:25px;align-items:flex-start}
.brand{display:flex;align-items:center;gap:14px}.brand img{width:68px;height:68px;object-fit:contain;border-radius:15px;background:#fff;padding:7px}.brand-mark{width:68px;height:68px;border-radius:15px;background:#f59e0b;color:#111827;display:grid;place-items:center;font-size:28px}.brand h1{font-size:22px;margin:0 0 4px}.brand p{margin:0;color:#cbd5e1;font-size:10px;line-height:1.8}.invoice-no{text-align:left}.invoice-no b{display:block;font-size:16px}.invoice-no span{display:block;color:#cbd5e1;font-size:10px;margin-top:4px}.body{padding:26px 32px}.meta-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:20px}.meta-card{border:1px solid var(--line);border-radius:12px;padding:11px 13px;background:#fbfdff}.meta-card small{display:block;color:var(--muted);font-size:9px;margin-bottom:3px}.meta-card b{font-size:11px}.section-title{font-size:12px;font-weight:900;margin:20px 0 9px;display:flex;align-items:center;gap:8px}.section-title:after{content:"";height:1px;background:var(--line);flex:1}.items{border:1px solid var(--line);border-radius:14px;overflow:hidden}.items-head,.item{display:grid;grid-template-columns:1fr 70px 100px;gap:10px;align-items:center;padding:11px 13px}.items-head{background:#f8fafc;color:#475569;font-size:9px;font-weight:900}.item{border-top:1px solid #eef2f7;font-size:10px}.item:first-child{border-top:0}.item b{font-size:10px}.item small{display:block;color:var(--muted);font-size:8px;margin-top:2px}.qty{text-align:center}.price{text-align:left;font-weight:900}.summary{margin-top:16px;margin-right:auto;width:min(370px,100%);border:1px solid var(--line);border-radius:14px;overflow:hidden}.sum-row{display:flex;justify-content:space-between;gap:15px;padding:9px 12px;font-size:10px;border-bottom:1px solid #eef2f7}.sum-row:last-child{border-bottom:0}.sum-row.total{background:#0f172a;color:#fff;font-size:14px;font-weight:900}.notes{margin-top:16px;border:1px dashed #cbd5e1;border-radius:12px;padding:12px;background:#fbfdff;font-size:10px}.notes b{display:block;margin-bottom:3px}.footer{padding:18px 32px;border-top:1px solid var(--line);text-align:center;color:var(--muted);font-size:9px}.footer b{color:var(--ink);font-size:11px}.print-actions{width:min(820px,100%);margin:0 auto 18px;display:flex;justify-content:flex-end;gap:8px}.print-actions button{border:0;border-radius:10px;padding:10px 15px;background:#0f172a;color:#fbbf24;font:inherit;font-weight:800;cursor:pointer}.print-actions a{border:1px solid #cbd5e1;border-radius:10px;padding:9px 14px;background:#fff;color:#334155;text-decoration:none;font-size:11px;font-weight:800}

/* 80mm thermal receipt */
.thermal-mode{background:#fff;color:#000}
.thermal-mode .invoice{width:80mm;max-width:80mm;margin:8px auto;border:0;border-radius:0;box-shadow:none;overflow:visible}
.thermal-mode .invoice-head{padding:10px 6mm;background:#fff;color:#000;border-bottom:1px dashed #000;display:block;text-align:center}
.thermal-mode .brand{display:block}.thermal-mode .brand img,.thermal-mode .brand-mark{width:34mm;height:34mm;margin:0 auto 5px;border-radius:4px;background:#fff;padding:2mm;color:#000}
.thermal-mode .brand h1{font-size:16px;margin:0 0 2px;color:#000}.thermal-mode .brand p{font-size:8px;line-height:1.5;color:#000}.thermal-mode .invoice-no{text-align:center;margin-top:7px}.thermal-mode .invoice-no b{font-size:11px}.thermal-mode .invoice-no span{font-size:8px;color:#000;margin-top:1px}
.thermal-mode .body{padding:8px 5mm}.thermal-mode .meta-grid{display:block;margin-bottom:8px}.thermal-mode .meta-card{border:0;border-bottom:1px dotted #777;border-radius:0;padding:4px 0;background:#fff;display:flex;justify-content:space-between;gap:8px}.thermal-mode .meta-card small{font-size:7px;margin:0;color:#000}.thermal-mode .meta-card b{font-size:8px;text-align:left}
.thermal-mode .section-title{font-size:9px;margin:8px 0 5px}.thermal-mode .items{border:0;border-radius:0}.thermal-mode .items-head{display:grid;grid-template-columns:1fr 28px 54px;padding:4px 0;border-bottom:1px solid #000;background:#fff;color:#000;font-size:7px}.thermal-mode .item{grid-template-columns:1fr 28px 54px;padding:5px 0;gap:4px;border-top:1px dotted #999;font-size:8px}.thermal-mode .item b{font-size:8px}.thermal-mode .item small{font-size:6.5px;color:#000;line-height:1.35}.thermal-mode .price{font-size:8px}.thermal-mode .summary{width:100%;margin-top:8px;border:0;border-radius:0}.thermal-mode .sum-row{padding:4px 0;border-bottom:1px dotted #777;font-size:8px}.thermal-mode .sum-row.total{margin-top:3px;padding:7px 0;background:#fff;color:#000;border-top:2px solid #000;border-bottom:2px solid #000;font-size:11px}.thermal-mode .notes{margin-top:7px;border:1px dashed #777;border-radius:0;padding:6px;font-size:8px;background:#fff}.thermal-mode .notes b{font-size:8px}.thermal-mode .footer{padding:8px 5mm;border-top:1px dashed #000;font-size:7px;color:#000}.thermal-mode .footer b{font-size:9px;color:#000}.thermal-mode .print-actions{width:min(820px,100%);margin:0 auto 10px}
@media(max-width:650px){.invoice{margin:0;border-radius:0}.invoice-head{padding:20px 18px}.body{padding:18px}.meta-grid{grid-template-columns:1fr}.items-head,.item{grid-template-columns:1fr 48px 78px;padding:9px 8px}.brand h1{font-size:18px}.brand img,.brand-mark{width:54px;height:54px}.invoice-no b{font-size:12px}.footer{padding:15px 18px}.print-actions{padding:10px;margin:0}.print-actions a{display:none}}
@media print{body{background:#fff}.invoice{width:100%;margin:0;border:0;border-radius:0;box-shadow:none}.print-actions{display:none}.invoice-head{-webkit-print-color-adjust:exact;print-color-adjust:exact}.sum-row.total{-webkit-print-color-adjust:exact;print-color-adjust:exact}.items-head{background:#f8fafc!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.thermal-mode{width:80mm!important;max-width:80mm!important}.thermal-mode .invoice{width:80mm!important;max-width:80mm!important;margin:0!important}.thermal-mode .invoice-head,.thermal-mode .body,.thermal-mode .footer{padding-left:4mm!important;padding-right:4mm!important}.thermal-mode .print-actions{display:none!important}}
</style>
</head>
<body class="<?= $thermal ? 'thermal-mode' : 'a4-mode' ?>">
<div class="print-actions"><a class="back-btn" href="<?=e($backUrl)?>">← العودة</a><?php if(!$thermal): ?><a class="thermal-btn" href="print-order.php?id=<?= (int)$orderId ?>&thermal=1">🧾 طباعة حرارية 80mm</a><?php else: ?><a class="a4-btn" href="print-order.php?id=<?= (int)$orderId ?>">📄 طباعة A4</a><?php endif; ?><button type="button" onclick="window.print()">🖨️ <?= $thermal ? 'طباعة الإيصال' : 'طباعة الفاتورة' ?></button></div>
<main class="invoice">
<header class="invoice-head">
  <div class="brand">
    <?php if($logoUrl): ?><img src="<?=e($logoUrl)?>" alt="<?=e($siteName)?>"><?php else: ?><div class="brand-mark">🍽️</div><?php endif; ?>
    <div><h1><?=e($siteName)?></h1><p><?=e($branchName)?><?php if($branchAddress): ?> • <?=e($branchAddress)?><?php endif; ?><?php if($branchPhone): ?><br>هاتف: <?=e($branchPhone)?><?php endif; ?><?php if($branchWhatsapp): ?> • واتساب: <?=e($branchWhatsapp)?><?php endif; ?></p></div>
  </div>
  <div class="invoice-no"><b>#<?=e((string)$order['order_number'])?></b><span><?=e($created)?></span><span><?=e(order_status_label((string)$order['status']))?></span></div>
</header>
<section class="body">
  <div class="meta-grid">
    <div class="meta-card"><small>اسم العميل</small><b><?=e((string)$order['customer_name'])?></b></div>
    <div class="meta-card"><small>رقم الهاتف</small><b><?=e((string)$order['customer_phone'])?></b></div>
    <div class="meta-card"><small>نوع الاستلام</small><b><?=e($orderType)?></b></div>
    <div class="meta-card"><small>طريقة الدفع</small><b><?=e($payment)?></b></div>
    <div class="meta-card"><small>الفرع</small><b><?=e($branchName)?></b></div>
    <?php if(!empty($order['zone_district']) || !empty($order['zone_name'])): ?><div class="meta-card"><small>منطقة التوصيل</small><b><?=e(trim((string)($order['zone_district'] ?? '') . ' — ' . (string)($order['zone_name'] ?? ''),' —'))?></b></div><?php endif; ?>
    <?php if(!empty($order['customer_address'])): ?><div class="meta-card"><small>العنوان</small><b><?=e((string)$order['customer_address'])?></b></div><?php endif; ?>
    <?php if(!empty($order['building_floor'])): ?><div class="meta-card"><small>الدور / الشقة</small><b><?=e((string)$order['building_floor'])?></b></div><?php endif; ?>
  </div>
  <div class="section-title">تفاصيل الطلب</div>
  <div class="items">
    <div class="items-head"><span>الصنف</span><span class="qty">الكمية</span><span class="price">الإجمالي</span></div>
    <?php foreach(($order['items'] ?? []) as $it): ?>
    <div class="item">
      <div><b><?=e((string)$it['item_name'])?></b><?php if(!empty($it['size_name'])):?><small>الحجم: <?=e((string)$it['size_name'])?></small><?php endif;?><?php if(!empty($it['addons'])):?><small>الإضافات: <?=e(implode(' + ',array_map(static fn($a)=>(string)$a['addon_name'],$it['addons'])))?></small><?php endif;?><?php if(!empty($it['notes'])):?><small>ملاحظات: <?=e((string)$it['notes'])?></small><?php endif;?></div>
      <div class="qty">× <?=e((string)$it['quantity'])?></div>
      <div class="price"><?=money((float)$it['line_total'])?> <?=e($currency)?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="summary">
    <div class="sum-row"><span>المجموع الفرعي</span><b><?=money((float)$order['subtotal'])?> <?=e($currency)?></b></div>
    <?php if((float)$order['discount']>0): ?><div class="sum-row"><span>الخصم<?php if(!empty($order['coupon_code'])): ?> (<?=e((string)$order['coupon_code'])?>)<?php endif;?></span><b>- <?=money((float)$order['discount'])?> <?=e($currency)?></b></div><?php endif; ?>
    <div class="sum-row"><span>رسوم التوصيل</span><b><?=money((float)$order['delivery_fee'])?> <?=e($currency)?></b></div>
    <div class="sum-row total"><span>الإجمالي النهائي</span><span><?=money((float)$order['total'])?> <?=e($currency)?></span></div>
  </div>
  <?php if(!empty($order['customer_notes'])): ?><div class="notes"><b>تعليمات العميل</b><?=nl2br(e((string)$order['customer_notes']))?></div><?php endif; ?>
</section>
<footer class="footer"><b>شكرًا لطلبك من <?=e($siteName)?> ❤️</b><br>هذه الفاتورة تم إصدارها إلكترونيًا بواسطة Ordarat Restaurant Orders.</footer>
</main>
<script>window.addEventListener('load',function(){setTimeout(function(){window.print();},350);});</script>
</body>
</html>
