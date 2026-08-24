<?php
/** @var array|null $edit */
$edit = $edit ?? null;
$selectedAddonIds = $edit ? array_map(fn($a)=>(int)$a['id'], $edit['addons'] ?? []) : [];
$sizeLines = '';
if ($edit && !empty($edit['sizes'])) { $sizeLines = implode("\n", array_map(fn($s)=>$s['name'].'|'.money($s['price']), $edit['sizes'])); }
?>
<form method="post" action="action.php" enctype="multipart/form-data" class="form-grid item-form">
<?=admin_post_hidden('save_item','menu',$csrf)?><input type="hidden" name="id" value="<?=$edit ? (int)$edit['id'] : 0?>">
<label>اسم الصنف<input name="name" value="<?=e($edit['name']??'')?>" required></label><label>القسم<select name="category_id" required><?php foreach($cats as $c):?><option value="<?=e($c['id'])?>" <?=($edit['category_id']??'')===$c['id']?'selected':''?>><?=e($c['icon'].' '.$c['name'])?></option><?php endforeach;?></select></label>
<label class="wide">الوصف<textarea name="description"><?=e($edit['description']??'')?></textarea></label><label>السعر الأساسي<input type="number" step="0.01" name="base_price" value="<?=e((string)($edit['base_price']??30))?>" required></label><label>رابط الصورة<input name="image_url" value="<?=e($edit['image_path']??'')?>" placeholder="https://..."></label><label class="wide">أو رفع صورة<input type="file" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif"></label>
<label class="wide">الأحجام — كل سطر بالشكل: الاسم|السعر<textarea name="size_lines" placeholder="وسط|35&#10;كبير|45"><?=e($sizeLines)?></textarea></label>
<div class="wide addon-selector"><div class="field-title-row"><b class="field-title">الإضافات المتاحة للصنف</b><div class="addon-select-actions"><button type="button" class="btn secondary addon-select-all" data-addon-select-all>تحديد الكل</button><button type="button" class="btn secondary addon-select-none" data-addon-select-none>إلغاء الكل</button><span class="addon-selected-count" data-addon-selected-count>0 محدد</span></div></div><div class="checks addon-checks" data-addon-checks><?php foreach(($allAddons??[]) as $a):?><label><input type="checkbox" name="addon_ids[]" value="<?=$a['id']?>" <?=in_array((int)$a['id'],$selectedAddonIds,true)?'checked':''?>> <?=e($a['name'])?> (+<?=money($a['price'])?>)</label><?php endforeach;?></div></div>
<div class="wide checks flags"><label><input type="checkbox" name="is_slider" <?=$edit&&$edit['is_slider']?'checked':''?> > ⭐ يظهر في سلايدر العروض</label><label><input type="checkbox" name="is_available" <?=!$edit||$edit['is_available']?'checked':''?>> متوفر</label><label><input type="checkbox" name="is_popular" <?=$edit&&$edit['is_popular']?'checked':''?>> الأكثر طلباً</label><label><input type="checkbox" name="is_spicy" <?=$edit&&$edit['is_spicy']?'checked':''?>> حار</label><label><input type="checkbox" name="is_new" <?=$edit&&$edit['is_new']?'checked':''?>> جديد</label></div><div class="wide"><button class="btn primary">حفظ الصنف</button></div>
</form>
