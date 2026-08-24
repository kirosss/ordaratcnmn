<?php

declare(strict_types=1);

function ordarat_xlsx_file(PharData $zip, string $path): string { try { return isset($zip[$path]) ? (string)$zip[$path]->getContent() : ''; } catch(Throwable $e){ return ''; } }
function ordarat_xlsx_attrs(string $raw): array { $out=[]; if(preg_match_all('/([A-Za-z_:][A-Za-z0-9_.:-]*)\s*=\s*(["\'])(.*?)\2/s',$raw,$m,PREG_SET_ORDER)) foreach($m as $row) $out[$row[1]]=html_entity_decode($row[3],ENT_QUOTES|ENT_XML1,'UTF-8'); return $out; }
function ordarat_xlsx_inline_text(string $body): string { $text=''; if(preg_match_all('/<(?:t|r:t)\b[^>]*>(.*?)<\/(?:t|r:t)>/s',$body,$m)) foreach($m[1] as $part) $text.=html_entity_decode(strip_tags($part),ENT_QUOTES|ENT_XML1,'UTF-8'); else $text=html_entity_decode(strip_tags($body),ENT_QUOTES|ENT_XML1,'UTF-8'); return trim($text); }
function ordarat_xlsx_col_number(string $letters): int { $n=0; for($i=0,$len=strlen($letters);$i<$len;$i++) $n=($n*26)+(ord($letters[$i])-64); return $n; }
function ordarat_xlsx_sheet_paths(PharData $zip): array
{
    $workbook=ordarat_xlsx_file($zip,'xl/workbook.xml');
    $rels=ordarat_xlsx_file($zip,'xl/_rels/workbook.xml.rels');
    $out=[];
    if ($workbook!=='' && $rels!=='' && preg_match_all('/<sheet\b([^>]*)\/>/s',$workbook,$sm,PREG_SET_ORDER)) {
        $relMap=[];
        if (preg_match_all('/<Relationship\b([^>]*)\/>/s',$rels,$rm,PREG_SET_ORDER)) foreach($rm as $r){$a=ordarat_xlsx_attrs($r[1]);if(!empty($a['Id'])&&!empty($a['Target']))$relMap[$a['Id']]=$a['Target'];}
        foreach($sm as $m){$a=ordarat_xlsx_attrs($m[1]);$name=(string)($a['name']??'');$rid=(string)($a['r:id']??'');$target=$relMap[$rid]??'';if($target!==''){ $target=ltrim(str_replace('\\','/',$target),'/');if(!str_starts_with($target,'xl/'))$target='xl/'.$target;$out[]=['name'=>$name,'path'=>$target]; }}
    }
    if (!$out) $out[]=['name'=>'Sheet1','path'=>'xl/worksheets/sheet1.xml'];
    return $out;
}
function ordarat_xlsx_read_sheet(PharData $zip,string $sheetPath,array $sharedStrings): array
{
    $sheetXml=ordarat_xlsx_file($zip,$sheetPath); if($sheetXml==='')return [];
    if(strlen($sheetXml)>40*1024*1024)throw new RuntimeException('ورقة Excel كبيرة جداً. قسّم الملف إلى ملفات أصغر.');
    $rows=[];if(!preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s',$sheetXml,$rowMatches))return [];
    foreach($rowMatches[1] as $rowXml){$cells=[];if(preg_match_all('/<c\b([^>]*?)(?:\/\s*>|>(.*?)<\/c\s*>)/s',$rowXml,$cellMatches,PREG_SET_ORDER))foreach($cellMatches as $cell){$attrs=ordarat_xlsx_attrs($cell[1]);$body=$cell[2]??'';$ref=(string)($attrs['r']??'');if($ref===''||!preg_match('/^([A-Z]+)\d+$/i',$ref,$refMatch))continue;$col=ordarat_xlsx_col_number(strtoupper($refMatch[1]));$type=(string)($attrs['t']??'');$value='';if($type==='inlineStr')$value=ordarat_xlsx_inline_text($body);elseif(preg_match('/<v\b[^>]*>(.*?)<\/v>/s',$body,$vm)){$raw=html_entity_decode(trim($vm[1]),ENT_QUOTES|ENT_XML1,'UTF-8');if($type==='s')$value=$sharedStrings[(int)$raw]??'';elseif($type==='b')$value=$raw==='1'?'1':'0';else$value=$raw;}$cells[$col]=trim($value);}if($cells){ksort($cells);$max=max(array_keys($cells));$normalized=[];for($i=1;$i<=$max;$i++)$normalized[]=$cells[$i]??'';$rows[]=$normalized;}}
    return $rows;
}
function ordarat_xlsx_parse_sheet_xml(string $sheetXml,array $sharedStrings): array
{
    if($sheetXml==='') return [];
    if(strlen($sheetXml)>40*1024*1024) throw new RuntimeException('ورقة Excel كبيرة جداً. قسّم الملف إلى ملفات أصغر.');
    $rows=[];
    if(!preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s',$sheetXml,$rowMatches)) return [];
    foreach($rowMatches[1] as $rowXml){
        $cells=[];
        if(preg_match_all('/<c\b([^>]*?)(?:\/\s*>|>(.*?)<\/c\s*>)/s',$rowXml,$cellMatches,PREG_SET_ORDER)){
            foreach($cellMatches as $cell){
                $attrs=ordarat_xlsx_attrs($cell[1]);
                $body=$cell[2]??'';
                $ref=(string)($attrs['r']??'');
                if($ref===''||!preg_match('/^([A-Z]+)\d+$/i',$ref,$refMatch)) continue;
                $col=ordarat_xlsx_col_number(strtoupper($refMatch[1]));
                $type=(string)($attrs['t']??'');
                $value='';
                if($type==='inlineStr'){
                    $value=ordarat_xlsx_inline_text($body);
                } elseif(preg_match('/<v\b[^>]*>(.*?)<\/v>/s',$body,$vm)){
                    $raw=html_entity_decode(trim($vm[1]),ENT_QUOTES|ENT_XML1,'UTF-8');
                    if($type==='s') $value=$sharedStrings[(int)$raw]??'';
                    elseif($type==='b') $value=$raw==='1'?'1':'0';
                    else $value=$raw;
                }
                $cells[$col]=trim($value);
            }
        }
        if($cells){
            ksort($cells);
            $max=max(array_keys($cells));
            $normalized=[];
            for($i=1;$i<=$max;$i++) $normalized[]=$cells[$i]??'';
            $rows[]=$normalized;
        }
    }
    return $rows;
}

function ordarat_xlsx_read_with_ziparchive(string $path): array
{
    if(!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive غير متاح.');
    $zip=new ZipArchive();
    $open=$zip->open($path);
    if($open!==true) throw new RuntimeException('تعذر فتح ملف XLSX بواسطة ZipArchive. رمز الخطأ: '.$open);
    try{
        $contentTypes=(string)$zip->getFromName('[Content_Types].xml');
        if($contentTypes==='') throw new RuntimeException('ملف Excel غير صالح: ملف المحتويات الرئيسي مفقود.');
        if(stripos($contentTypes,'macroEnabled')!==false||stripos($contentTypes,'.xlsm')!==false) throw new RuntimeException('ملفات Excel التي تحتوي على Macros غير مسموحة. استخدم XLSX عادي.');
        $sharedStrings=[];
        $sharedXml=(string)$zip->getFromName('xl/sharedStrings.xml');
        if($sharedXml!==''){
            if(strlen($sharedXml)>25*1024*1024) throw new RuntimeException('ملف Excel كبير جداً من الداخل.');
            if(preg_match_all('/<si\b[^>]*>(.*?)<\/si>/s',$sharedXml,$matches)){
                foreach($matches[1] as $si){
                    $text='';
                    if(preg_match_all('/<(?:t|r:t)\b[^>]*>(.*?)<\/(?:t|r:t)>/s',$si,$tm))
                        foreach($tm[1] as $part) $text.=html_entity_decode(strip_tags($part),ENT_QUOTES|ENT_XML1,'UTF-8');
                    else $text=html_entity_decode(strip_tags($si),ENT_QUOTES|ENT_XML1,'UTF-8');
                    $sharedStrings[]=trim($text);
                }
            }
        }
        $workbook=(string)$zip->getFromName('xl/workbook.xml');
        $rels=(string)$zip->getFromName('xl/_rels/workbook.xml.rels');
        $sheetDefs=[];
        if($workbook!==''&&$rels!==''&&preg_match_all('/<sheet\b([^>]*)\/?>/s',$workbook,$sm,PREG_SET_ORDER)){
            $relMap=[];
            if(preg_match_all('/<Relationship\b([^>]*)\/?>/s',$rels,$rm,PREG_SET_ORDER)){
                foreach($rm as $r){$a=ordarat_xlsx_attrs($r[1]);if(!empty($a['Id'])&&!empty($a['Target']))$relMap[$a['Id']]=$a['Target'];}
            }
            foreach($sm as $m){
                $a=ordarat_xlsx_attrs($m[1]);
                $name=(string)($a['name']??''); $rid=(string)($a['r:id']??''); $target=$relMap[$rid]??'';
                if($target==='') continue;
                $target=ltrim(str_replace('\\','/',$target),'/');
                if(!str_starts_with($target,'xl/')) $target='xl/'.$target;
                $sheetDefs[]=['name'=>$name,'path'=>$target];
            }
        }
        if(!$sheetDefs) $sheetDefs=[['name'=>'Sheet1','path'=>'xl/worksheets/sheet1.xml']];
        $sheets=[];
        foreach($sheetDefs as $sheet){
            $xml=(string)$zip->getFromName($sheet['path']);
            $sheets[$sheet['name']]=ordarat_xlsx_parse_sheet_xml($xml,$sharedStrings);
        }
        return $sheets;
    } finally { $zip->close(); }
}

function ordarat_xlsx_read(string $path): array
{
    if(!is_file($path)) throw new RuntimeException('ملف Excel غير موجود.');
    if(class_exists('ZipArchive')){
        try { return ordarat_xlsx_read_with_ziparchive($path); }
        catch(Throwable $zipError){
            // Fall back to PharData where available.
        }
    }
    if(!class_exists('PharData')) throw new RuntimeException('لا توجد خدمة قراءة XLSX متاحة على الخادم. فعّل ZipArchive أو Phar في PHP.');
    try {
        $zip=new PharData($path);
        $contentTypes=ordarat_xlsx_file($zip,'[Content_Types].xml');
        if($contentTypes==='') throw new RuntimeException('ملف Excel غير صالح: ملف المحتويات الرئيسي مفقود.');
        if(stripos($contentTypes,'macroEnabled')!==false||stripos($contentTypes,'.xlsm')!==false) throw new RuntimeException('ملفات Excel التي تحتوي على Macros غير مسموحة. استخدم XLSX عادي.');
        $sharedStrings=[];
        $sharedXml=ordarat_xlsx_file($zip,'xl/sharedStrings.xml');
        if($sharedXml!==''){
            if(strlen($sharedXml)>25*1024*1024) throw new RuntimeException('ملف Excel كبير جداً من الداخل.');
            if(preg_match_all('/<si\b[^>]*>(.*?)<\/si>/s',$sharedXml,$matches))
                foreach($matches[1] as $si){
                    $text='';
                    if(preg_match_all('/<(?:t|r:t)\b[^>]*>(.*?)<\/(?:t|r:t)>/s',$si,$tm))
                        foreach($tm[1] as $part) $text.=html_entity_decode(strip_tags($part),ENT_QUOTES|ENT_XML1,'UTF-8');
                    else $text=html_entity_decode(strip_tags($si),ENT_QUOTES|ENT_XML1,'UTF-8');
                    $sharedStrings[]=trim($text);
                }
        }
        $sheets=[];
        foreach(ordarat_xlsx_sheet_paths($zip) as $sheet)
            $sheets[$sheet['name']]=ordarat_xlsx_read_sheet($zip,$sheet['path'],$sharedStrings);
        return $sheets;
    } catch(Throwable $e){
        throw new RuntimeException('تعذر قراءة ملف XLSX على الخادم. الملف نفسه صالح؛ جرّب حفظه مرة أخرى كـ Excel Workbook (*.xlsx). التفاصيل: '.$e->getMessage());
    }
}

function ordarat_xlsx_first_sheet_path(PharData $zip): string { $s=ordarat_xlsx_sheet_paths($zip);return $s[0]['path']??'xl/worksheets/sheet1.xml'; }
function ordarat_normalize_import_header(string $value): string { $value=preg_replace('/^\xEF\xBB\xBF/','',trim($value))??trim($value); $value=preg_replace('/[\s\-]+/u','_',$value)??$value; return text_lower($value); }
function ordarat_import_header_map(): array {
    $map=[]; $aliases=[
        'name'=>['name','item_name','dish_name','الاسم','اسم_الصنف','اسم الصنف','الصنف'],
        'category'=>['category','category_name','category_id','القسم','اسم_القسم','اسم القسم','category id','category name'],
        'description'=>['description','desc','الوصف','وصف'],
        'base_price'=>['base_price','price','السعر','السعر_الأساسي','السعر الأساسي','base price'],
        'image_url'=>['image_url','image','image_path','الصورة','رابط_الصورة','رابط الصورة','صورة'],
        'sizes'=>['sizes','size','الأحجام','الاحجام','الأحجام والأسعار','الاحجام والاسعار'],
        'addons'=>['addons','addon','الإضافات','الاضافات','إضافات','اضافات'],
        'is_available'=>['is_available','available','متوفر','التوفر','available?'],
        'is_popular'=>['is_popular','popular','الأكثر طلباً','الاكثر طلبا','popular?'],
        'is_spicy'=>['is_spicy','spicy','حار','spicy?'],
        'is_new'=>['is_new','new','جديد','new?'],
        'sort_order'=>['sort_order','sort','الترتيب','ترتيب'],
    ]; foreach($aliases as $key=>$list) foreach($list as $alias) $map[ordarat_normalize_import_header($alias)]=$key; return $map;
}
function ordarat_import_bool(string $value,bool $default=true): int { $v=text_lower(trim($value)); if($v==='')return $default?1:0; return in_array($v,['1','true','yes','y','on','نعم','متاح','متوفر','فعال','فعالة','مفعل'],true)?1:0; }
function ordarat_import_decimal(string $value): float { $value=trim($value); $digits=['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.','٬'=>',']; $value=strtr($value,$digits); $value=str_replace(['٬',',',' '],['','.', ''],$value); $value=preg_replace('/[^0-9.\-]/','',$value)??''; return is_numeric($value)?max(0,(float)$value):-1; }
function ordarat_category_id_from_name(string $name): string { return 'cat-'.substr(hash('sha256',text_lower(trim($name))),0,12); }
function ordarat_parse_inline_addons(string $value): array
{
    $out=[];
    $value=trim($value);
    if($value==='') return $out;
    $parts=preg_split('/[;,،؛]+/u',$value) ?: [];
    foreach($parts as $part){
        $part=trim($part);
        if($part==='') continue;
        $name=$part; $price=null;
        // Support: Addon|50 or Addon:50. If no price is supplied, the
        // existing addon-sheet/database price remains authoritative.
        if(preg_match('/^(.*?)\\s*[|:]\\s*([0-9٠-٩]+(?:[.,٫][0-9٠-٩]+)?)\\s*$/u',$part,$m)){
            $name=trim($m[1]);
            $price=ordarat_import_decimal($m[2]);
            if($price<0) $price=null;
        }
        if($name!=='') $out[]=['name'=>$name,'price'=>$price];
    }
    return $out;
}

function ordarat_import_items_from_xlsx(string $path,bool $createCategories=true,bool $createAddons=true,string $mode='upsert'): array
{
    $sheets=ordarat_xlsx_read($path); if(!$sheets)throw new RuntimeException('ملف Excel لا يحتوي على أوراق قابلة للقراءة.');
    $sheetByNorm=[];foreach($sheets as $name=>$rows)$sheetByNorm[text_lower(trim((string)$name))]=$rows;
    $itemsRows=$sheetByNorm[text_lower('الأصناف')]??reset($sheets);if(!is_array($itemsRows)||count($itemsRows)<2)throw new RuntimeException('ورقة الأصناف فارغة أو غير موجودة.');
    $addonsRows=$sheetByNorm[text_lower('الإضافات')]??null;
    $categoriesRows=$sheetByNorm[text_lower('التصنيفات')]??null;
    $headerMap=ordarat_import_header_map();$header=[];foreach($itemsRows[0] as $idx=>$value){$n=ordarat_normalize_import_header((string)$value);if($n!==''&&isset($headerMap[$n]))$header[$idx]=$headerMap[$n];}
    if(!in_array('name',$header,true))throw new RuntimeException('عمود الاسم مطلوب. استخدم الاسم أو name.');
    if(!in_array('category',$header,true))throw new RuntimeException('عمود القسم مطلوب. استخدم القسم أو category.');
    if(!in_array('base_price',$header,true))throw new RuntimeException('عمود السعر مطلوب. استخدم السعر أو base_price.');
    $records=[];$errors=[];$seen=[];
    foreach(array_slice($itemsRows,1) as $rowNumber=>$row){$excelRow=$rowNumber+2;$data=[];foreach($header as $idx=>$key)$data[$key]=trim((string)($row[$idx]??''));$hasAny=false;foreach($data as $v)if($v!==''){$hasAny=true;break;}if(!$hasAny)continue;
        $name=$data['name']??'';$category=$data['category']??'';$price=ordarat_import_decimal($data['base_price']??'');
        if($name==='')$errors[]="الصف {$excelRow}: اسم الصنف فارغ.";if($category==='')$errors[]="الصف {$excelRow}: القسم فارغ.";if($price<0)$errors[]="الصف {$excelRow}: السعر غير صالح.";if(text_len($name)>220)$errors[]="الصف {$excelRow}: اسم الصنف أطول من 220 حرفاً.";if(text_len($category)>120)$errors[]="الصف {$excelRow}: اسم القسم طويل جداً.";
        $key=text_lower($category).'|'.text_lower($name);if(isset($seen[$key]))$errors[]="الصف {$excelRow}: الصنف مكرر داخل الشيت.";$seen[$key]=true;
        $records[]=['row'=>$excelRow,'name'=>$name,'category'=>$category,'description'=>text_substr($data['description']??'',0,5000),'base_price'=>$price,'image_url'=>trim($data['image_url']??''),'sizes'=>trim($data['sizes']??''),'addons'=>trim($data['addons']??''),'is_available'=>ordarat_import_bool($data['is_available']??'',true),'is_popular'=>ordarat_import_bool($data['is_popular']??'',false),'is_spicy'=>ordarat_import_bool($data['is_spicy']??'',false),'is_new'=>ordarat_import_bool($data['is_new']??'',false),'sort_order'=>is_numeric($data['sort_order']??'')?(int)$data['sort_order']:100];
    }
    $sheetAddons=[];$addonSeen=[];
    if(is_array($addonsRows)&&count($addonsRows)>1){$ah=[];foreach($addonsRows[0] as $idx=>$v){$n=ordarat_normalize_import_header((string)$v);if(in_array($n,['name','addon','addon_name','اسم_الإضافة','اسم الاضافة','الإضافة','الاضافة'],true))$ah[$idx]='name';if(in_array($n,['price','السعر'],true))$ah[$idx]='price';}if(!in_array('name',$ah,true)||!in_array('price',$ah,true))throw new RuntimeException('ورقة الإضافات يجب أن تحتوي على: اسم الإضافة + السعر.');foreach(array_slice($addonsRows,1) as $rn=>$row){$n='';$p='';foreach($ah as $idx=>$key){if($key==='name')$n=trim((string)($row[$idx]??''));else$p=trim((string)($row[$idx]??''));}if($n==='')continue;$price=ordarat_import_decimal($p);if($price<0)$errors[]='ورقة الإضافات — الصف '.($rn+2).': السعر غير صالح.';$key=text_lower($n);if(isset($addonSeen[$key]))$errors[]='ورقة الإضافات — الصف '.($rn+2).': الإضافة مكررة.';$addonSeen[$key]=true;$sheetAddons[]=['name'=>$n,'price'=>max(0,$price)];}}
    $sheetCategories=[];
    if(is_array($categoriesRows)&&count($categoriesRows)>1){$ch=[];foreach($categoriesRows[0] as $idx=>$v){$n=ordarat_normalize_import_header((string)$v);if(in_array($n,['name','category','اسم_القسم','اسم القسم','القسم'],true))$ch[$idx]='name';if(in_array($n,['icon','أيقونة','الايقونة','الأيقونة'],true))$ch[$idx]='icon';if(in_array($n,['sort_order','الترتيب'],true))$ch[$idx]='sort';}foreach(array_slice($categoriesRows,1) as $rn=>$row){$n='';$icon='🍽️';$sort=100;foreach($ch as $idx=>$key){if($key==='name')$n=trim((string)($row[$idx]??''));elseif($key==='icon')$icon=trim((string)($row[$idx]??''));elseif($key==='sort'&&is_numeric($row[$idx]??''))$sort=(int)$row[$idx];}if($n!=='')$sheetCategories[]=['name'=>$n,'icon'=>$icon?:'🍽️','sort'=>$sort];}}
    if(!$records)throw new RuntimeException('لم يتم العثور على صفوف بيانات صالحة في ورقة الأصناف.');if($errors)throw new RuntimeException('لم يتم الاستيراد بسبب أخطاء في الشيت:\n'.implode("\n",array_slice($errors,0,40)));
    $pdo=db();$pdo->beginTransaction();try{
        $categoryByName=[];foreach($pdo->query('SELECT id,name FROM categories')->fetchAll() as $c){$categoryByName[text_lower(trim((string)$c['name']))]=(string)$c['id'];$categoryByName[text_lower(trim((string)$c['id']))]=(string)$c['id'];}
        $createdCategories=0;if($createCategories){foreach($sheetCategories as $c){$key=text_lower($c['name']);if(!isset($categoryByName[$key])){$id=ordarat_category_id_from_name($c['name']);$base=$id;$i=1;while(isset($categoryByName[text_lower($id)]))$id=$base.'-'.$i++;$pdo->prepare('INSERT INTO categories (id,name,icon,sort_order,is_active) VALUES (?,?,?,?,1)')->execute([$id,$c['name'],$c['icon'],$c['sort']]);$categoryByName[$key]=$id;$categoryByName[text_lower($id)]=$id;$createdCategories++;}else{$cid=$categoryByName[$key];$pdo->prepare('UPDATE categories SET icon=?,sort_order=? WHERE id=?')->execute([$c['icon'],$c['sort'],$cid]);}}}
        foreach($records as $r){$key=text_lower($r['category']);if(!isset($categoryByName[$key])){if(!$createCategories)throw new RuntimeException("الصف {$r['row']}: القسم «{$r['category']}» غير موجود.");$id=ordarat_category_id_from_name($r['category']);$base=$id;$i=1;while(isset($categoryByName[text_lower($id)]))$id=$base.'-'.$i++;$pdo->prepare('INSERT INTO categories (id,name,icon,sort_order,is_active) VALUES (?,?,?,?,1)')->execute([$id,$r['category'],'🍽️',100]);$categoryByName[$key]=$id;$categoryByName[text_lower($id)]=$id;$createdCategories++;}}
        $addonByName=[];foreach($pdo->query('SELECT id,name FROM addons')->fetchAll() as $a)$addonByName[text_lower(trim((string)$a['name']))]=(int)$a['id'];
        $createdAddons=0;if($createAddons){foreach($sheetAddons as $a){$key=text_lower($a['name']);if(isset($addonByName[$key])){$pdo->prepare('UPDATE addons SET price=?,is_active=1 WHERE id=?')->execute([$a['price'],$addonByName[$key]]);}else{$pdo->prepare('INSERT INTO addons (name,price,is_active,sort_order) VALUES (?,?,1,100)')->execute([$a['name'],$a['price']]);$addonByName[$key]=(int)$pdo->lastInsertId();$createdAddons++;}}}
        // Inline addons in the main Items sheet are supported too.
        // Formats: "Addon A, Addon B" or "Addon A|50, Addon B|40".
        // If the dedicated الإضافات sheet contains the same addon, its price wins.
        if($createAddons){
            foreach($records as $r){
                if($r['addons']==='') continue;
                foreach(ordarat_parse_inline_addons($r['addons']) as $inlineAddon){
                    $addonName=$inlineAddon['name']; $key=text_lower($addonName); $inlinePrice=$inlineAddon['price'];
                    if(isset($addonByName[$key])){
                        if($inlinePrice!==null && !$sheetAddons) {
                            $pdo->prepare('UPDATE addons SET price=?,is_active=1 WHERE id=?')->execute([$inlinePrice,$addonByName[$key]]);
                        }
                    } else {
                        $price=$inlinePrice===null?0:$inlinePrice;
                        $pdo->prepare('INSERT INTO addons (name,price,is_active,sort_order) VALUES (?,?,1,100)')->execute([$addonName,$price]);
                        $addonByName[$key]=(int)$pdo->lastInsertId(); $createdAddons++;
                    }
                }
            }
        }
        $inserted=0;$updated=0;
        foreach($records as $r){$categoryId=$categoryByName[text_lower($r['category'])];$existingId=0;$st=$pdo->prepare('SELECT id FROM menu_items WHERE category_id=? AND name=? LIMIT 1');$st->execute([$categoryId,$r['name']]);$existingId=(int)($st->fetchColumn()?:0);if($mode==='insert'&&$existingId)continue;
            if($existingId){$pdo->prepare('UPDATE menu_items SET description=?,base_price=?,image_path=?,is_available=?,is_popular=?,is_spicy=?,is_new=?,sort_order=? WHERE id=?')->execute([$r['description'],$r['base_price'],$r['image_url'],$r['is_available'],$r['is_popular'],$r['is_spicy'],$r['is_new'],$r['sort_order'],$existingId]);$id=$existingId;$updated++;}
            else{$pdo->prepare('INSERT INTO menu_items (category_id,name,description,base_price,image_path,is_available,is_popular,is_spicy,is_new,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$categoryId,$r['name'],$r['description'],$r['base_price'],$r['image_url'],$r['is_available'],$r['is_popular'],$r['is_spicy'],$r['is_new'],$r['sort_order']]);$id=(int)$pdo->lastInsertId();$inserted++;}
            $pdo->prepare('DELETE FROM menu_sizes WHERE menu_item_id=?')->execute([$id]);$sizeStmt=$pdo->prepare('INSERT INTO menu_sizes (menu_item_id,name,price,sort_order) VALUES (?,?,?,?)');$sizeOrder=10;if($r['sizes']!=='')foreach(preg_split('/[;؛]+/u',$r['sizes']) as $line){$parts=array_map('trim',explode('|',$line,2));if(count($parts)!==2||$parts[0]==='')continue;$sizePrice=ordarat_import_decimal($parts[1]);if($sizePrice<0)throw new RuntimeException("الصف {$r['row']}: سعر الحجم غير صالح.");$sizeStmt->execute([$id,$parts[0],$sizePrice,$sizeOrder]);$sizeOrder+=10;}
            if($createAddons){$pdo->prepare('DELETE FROM menu_item_addons WHERE menu_item_id=?')->execute([$id]);$link=$pdo->prepare('INSERT IGNORE INTO menu_item_addons (menu_item_id,addon_id) VALUES (?,?)');foreach(ordarat_parse_inline_addons($r['addons']) as $inlineAddon){$key=text_lower($inlineAddon['name']);if(!isset($addonByName[$key]))continue;$link->execute([$id,$addonByName[$key]]);}}
        }
        $pdo->commit();return ['rows'=>count($records),'inserted'=>$inserted,'updated'=>$updated,'createdCategories'=>$createdCategories,'createdAddons'=>$createdAddons,'sheets'=>array_keys($sheets)];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

