<?php
if (!defined('ORDARAT_ADMIN_CONTEXT')) { http_response_code(403); exit; }
if (!isset($orders, $cfg, $csrf)) { exit; }
?>
<?php if(!$orders): ?>
<div class="empty card">لا توجد طلبات مطابقة.</div>
<?php else: foreach($orders as $o): $full = ['items' => $o['_items'] ?? []]; ?>
<details class="order-box">
<summary>
    <div><b>#<?=e($o['order_number'])?></b><small><?=e((string)($o['customer_name'] ?? ''))?> • <?=e((string)($o['customer_phone'] ?? ''))?><?php if(!empty($o['zone_name'])): ?> • 📍 <?=e((string)$o['zone_name'])?><?php endif; ?></small></div>
    <span class="status <?=order_status_class($o['status'])?>"><?=e(order_status_label($o['status']))?></span>
    <strong><?=money((float)($o['total'] ?? 0))?> <?=e((string)($cfg['currency'] ?? 'ج.م'))?></strong>
    <small><?=e(!empty($o['created_at']) ? date('Y-m-d H:i', strtotime((string)$o['created_at'])) : '-')?></small>
</summary>
<div class="order-detail">
    <div class="order-meta">
        <p><b>الفرع:</b> <?=e((string)($o['branch_name'] ?? ($o['branch_display_name'] ?? '-')))?></p><p><b>مصدر الطلب:</b> <?=e(order_source_label((string)($o['order_source'] ?? 'online')))?></p>
        <p><b>الاستلام:</b> <?=e(order_type_label((string)($o['order_type'] ?? 'delivery')))?></p>
        <p><b>الدفع:</b> <?=e(payment_label((string)($o['payment_method'] ?? 'cash')))?></p>
        <p><b>العنوان:</b> <?=e((string)($o['customer_address'] ?? '-'))?></p>
        <p><b>الدور/الشقة:</b> <?=e((string)($o['building_floor'] ?? '-'))?></p>
        <?php if(!empty($o['customer_notes'])): ?><p class="wide"><b>تعليمات:</b> <?=e((string)$o['customer_notes'])?></p><?php endif; ?>
    </div>
    <div class="line-items">
        <?php foreach($full['items'] as $it): ?>
        <div>
            <span>
                <b><?=e($it['item_name'])?> × <?=$it['quantity']?></b>
                <?php if($it['size_name']): ?><small>الحجم: <?=e($it['size_name'])?></small><?php endif; ?>
                <?php if(!empty($it['_addons'])): ?><small>الإضافات: <?=e(implode(' + ',array_column($it['_addons'],'addon_name')))?></small><?php endif; ?>
                <?php if($it['notes']): ?><small>ملاحظات: <?=e($it['notes'])?></small><?php endif; ?>
            </span>
            <strong><?=money($it['line_total'])?> <?=e($cfg['currency'])?></strong>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="order-totals">
        <span>فرعي: <?=money((float)($o['subtotal'] ?? 0))?></span>
        <span>توصيل: <?=money((float)($o['delivery_fee'] ?? 0))?></span>
        <span>خصم: <?=money((float)($o['discount'] ?? 0))?></span>
        <b>الإجمالي: <?=money((float)($o['total'] ?? 0))?> <?=e((string)($cfg['currency'] ?? 'ج.م'))?></b>
    </div>
    <div class="status-form">
        <?php if(admin_has_permission('orders_manage')):?><form method="post" action="action.php" class="status-form">
            <?=admin_post_hidden('update_order_status','orders',$csrf)?>
            <input type="hidden" name="id" value="<?= (int)($o['id'] ?? 0) ?>">
            <select name="status">
                <?php foreach(['pending','preparing','delivering','completed','cancelled'] as $s): ?>
                <option value="<?=$s?>" <?=$o['status']===$s?'selected':''?>><?=e(order_status_label($s))?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn primary">حفظ الحالة</button>
        </form><?php endif; ?>
        <a class="btn light" href="print-order.php?id=<?= (int)($o['id'] ?? 0) ?>" target="_blank" rel="noopener">🧾 طباعة A4</a><a class="btn light" href="print-order.php?id=<?= (int)($o['id'] ?? 0) ?>&thermal=1" target="_blank" rel="noopener">🧾 حراري 80mm</a>
        <?php if(!admin_has_permission('orders_manage')):?><span class="empty">عرض فقط — لا تملك صلاحية تغيير حالة الطلب.</span><?php endif; ?>
    </div>
</div>
</details>
<?php endforeach; endif; ?>
