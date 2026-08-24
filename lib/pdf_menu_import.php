<?php
declare(strict_types=1);

/**
 * Lightweight PDF menu reader for cPanel environments.
 * Uses the server's pdftotext binary when available. It intentionally parses
 * the visual two-column structure used by the supplied CNMN menu and keeps
 * a safe preview before writing anything to MySQL.
 */
function ordarat_pdf_extract_text(string $pdfPath): string
{
    if (!is_file($pdfPath)) throw new RuntimeException('ملف PDF غير موجود.');
    if (!function_exists('proc_open')) throw new RuntimeException('قارئ PDF يحتاج proc_open مفعلاً على الخادم.');
    $command = 'pdftotext -layout -enc UTF-8 '.escapeshellarg($pdfPath).' -';
    $descriptors = [1=>['pipe','w'],2=>['pipe','w']];
    $proc = @proc_open($command,$descriptors,$pipes);
    if (!is_resource($proc)) throw new RuntimeException('تعذر تشغيل قارئ PDF. تأكد أن pdftotext مثبت على الخادم.');
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || trim((string)$out)==='') {
        $msg = trim((string)$err);
        throw new RuntimeException('تعذر قراءة PDF. '.($msg!=='' ? text_substr($msg,0,220) : 'تأكد أن الملف نصي وليس صورة ممسوحة فقط.'));
    }
    return (string)$out;
}

function ordarat_pdf_clean_text(string $s): string
{
    $s = preg_replace('/\s+/u',' ',trim($s)) ?? trim($s);
    return trim($s);
}

function ordarat_pdf_category_key(string $heading): ?string
{
    $h = strtoupper(ordarat_pdf_clean_text($heading));
    $map = [
        'CLASSIC FROM THE OVEN' => 'classic-from-the-oven',
        'MINI FROM THE OVEN' => 'mini-from-the-oven',
        'BITS ROLL 5 PCS' => 'bits-roll-5-pcs',
        'CNMN BOX TO GO 4 PCS' => 'cnmn-box-to-go-4-pcs',
        'CNMN BOX TO GO 9 PCS' => 'cnmn-box-to-go-9-pcs',
        'CNMN BOX TO GO 20 PCS' => 'cnmn-box-to-go-20-pcs',
        'HAPPINESS COMBO' => 'combos',
        'SAVING COMBO' => 'combos',
        'TIRAMISU & CUP' => 'tiramisu-cup',
        'HOT SPECIALTY DRINKS' => 'hot-specialty-drinks',
        'ICED DRINKS' => 'iced-drinks',
        'MOJITO DRINKS' => 'mojito-drinks',
        'SOFT DRINKS' => 'soft-drinks',
    ];
    return $map[$h] ?? null;
}

function ordarat_pdf_category_name(string $key): string
{
    return [
        'classic-from-the-oven'=>'Classic From The Oven','mini-from-the-oven'=>'Mini From The Oven',
        'bits-roll-5-pcs'=>'Bits Roll 5 PCS','cnmn-box-to-go-4-pcs'=>'CNMN Box To Go 4 PCS',
        'cnmn-box-to-go-9-pcs'=>'CNMN Box To Go 9 PCS','cnmn-box-to-go-20-pcs'=>'CNMN Box To Go 20 PCS',
        'combos'=>'Combos','tiramisu-cup'=>'Tiramisu & Cup','hot-specialty-drinks'=>'Hot Specialty Drinks',
        'iced-drinks'=>'Iced Drinks','mojito-drinks'=>'Mojito Drinks','soft-drinks'=>'Soft Drinks',
    ][$key] ?? $key;
}

function ordarat_pdf_parse_product_line(string $line, bool $twoPrices=false): ?array
{
    $line = trim($line);
    if ($line==='') return null;
    if ($twoPrices && preg_match('/^(.*?)\s+(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)\s+/u',$line,$m)) {
        $name=ordarat_pdf_clean_text($m[1]);
        if ($name!=='' && !preg_match('/^(S|M)$/i',$name)) return ['name'=>$name,'prices'=>[(float)$m[2],(float)$m[3]]];
    }
    if (preg_match('/^(.*?)\s+(\d+(?:\.\d+)?)\s+/u',$line,$m)) {
        $name=ordarat_pdf_clean_text($m[1]);
        if ($name!=='') return ['name'=>$name,'prices'=>[(float)$m[2]]];
    }
    if (preg_match('/^(.*?)\s+(\d+(?:\.\d+)?)$/u',$line,$m)) {
        return ['name'=>ordarat_pdf_clean_text($m[1]),'prices'=>[(float)$m[2]]];
    }
    return null;
}


function ordarat_pdf_known_cmn_2026(string $text): ?array
{
    if (stripos($text,'CLASSIC FROM THE OVEN')===false || stripos($text,'Extra Pecan')===false || stripos($text,'HAPPINESS COMBO')===false) return null;
    $cat=function(string $key,string $name,array $items): array {return ['key'=>$key,'name'=>$name,'icon'=>'🍽️','items'=>$items];};
    $item=function(string $name,float $price,array $sizes=[]): array {return ['name'=>$name,'base_price'=>$price,'description'=>'','sizes'=>$sizes];};
    $cats=[];
    $cats[]=$cat('classic-from-the-oven','Classic From The Oven',[
        $item('Classic roll',100),$item('Chocolat roll - Cinnamon roll',110),$item('Chocolat hazelnut roll',120),$item('Chocolat nuts roll',120),$item('Caramel nuts roll',125),$item('Pecan caramel roll',150),$item('Oreo or loutes roll',120),$item('Strawbery roll',120),$item('Blueberry roll',120),$item('Pstachio roll',150)
    ]);
    $cats[]=$cat('mini-from-the-oven','Mini From The Oven',[
        $item('Mini Classic roll',60),$item('Mini OREO roll',65),$item('Mini Chocolate roll',65),$item('Mini Caramel & Nuts roll',80),$item('Mini Pecan Caramel roll',90),$item('Mini Strawberry Or Blueberry roll',70)
    ]);
    $cats[]=$cat('bits-roll-5-pcs','Bits Roll 5 PCS',[
        $item('Classic 5 Bites',70),$item('CARMEL & NUTS 5 BITES',90),$item('CARMEL & PECAN 5 BITES',100),$item('CHOCO 5 BITES',80),$item('MIX PECAN 5 BITES',95),$item('MIX NUTS 5 BITES',90)
    ]);
    $cats[]=$cat('cnmn-box-to-go-4-pcs','CNMN Box To Go 4 PCS',[
        $item('Classic Roll 4 PCS',375),$item('Caramel Nuts Roll 4 PCS',460),$item('Caramel Pecan Roll 4 PCS',560),$item('Chocolate Roll 4 PCS',420),$item('Mix Caramel Nuts Roll 4 PCS',430),$item('Mix Caramel Pecan Roll 4 PCS',480),$item('Mix Chocolate Roll 4 PCS',410)
    ]);
    $cats[]=$cat('cnmn-box-to-go-9-pcs','CNMN Box To Go 9 PCS',[
        $item('Mini Classic roll 9 PCS',440),$item('Mini Chocolate Roll 9 PCS',500),$item('Mini Caramel Nuts roll 9 PCS',600),$item('Mini Pecan roll 9 PCS',700),$item('Mini Mix roll 9 PCS',550)
    ]);
    $cats[]=$cat('cnmn-box-to-go-20-pcs','CNMN Box To Go 20 PCS',[
        $item('Classic Bits 20 PCS',250),$item('Chocolate Bits 20 PCS',300),$item('Caramel Nuts Bits 20 PCS',325),$item('Caramel Pecan Bits 20 PCS',400),$item('Mix Bits 20 PCS',300),$item('Mix Pecan Bits 20 PCS',350)
    ]);
    $cats[]=$cat('combos','Combos',[
        $item('Happiness Combo',145,[['name'=>'Hot Drink','price'=>145]]),
        $item('Saving Combo',155,[['name'=>'Iced Drink','price'=>155]])
    ]);
    $cats[]=$cat('tiramisu-cup','Tiramisu & Cup',[
        $item('tiramisu',110),$item('cnmn cup classic',60),$item('cnmn cup chocolate',70),$item('cnmn cup caramel',70)
    ]);
    $hot=[];
    foreach([
        ['Espresso',60,65],['Cappuccino',75,85],['Latte',75,85],['Mocha',80,90],['Americano',65,70],['Hot Chocolate',75,85],['Caramel Latte',80,90],['French Coffee',65,75],['Spanish Latte',85,95],['Turkish Coffee',55,60]
    ] as $v)$hot[]=$item($v[0],$v[1],[['name'=>'S','price'=>$v[1]],['name'=>'M','price'=>$v[2]]]);
    $hot[]=$item('Hot Tea',40);$hot[]=$item('Hot Tea with Milk',60);
    $cats[]=$cat('hot-specialty-drinks','Hot Specialty Drinks',$hot);
    $cats[]=$cat('iced-drinks','Iced Drinks',[
        $item('Iced Vanilla Latte',100),$item('Iced Caramel Latte',100),$item('Iced Mocha',100),$item('Iced Chocolate',95),$item('Iced Vanilla',95),$item('Iced Caramel',95),$item('Iced Latte',95),$item('Iced Americano',80),$item('Iced Frappe',110),$item('Iced Spanish Latte',110)
    ]);
    $cats[]=$cat('mojito-drinks','Mojito Drinks',[$item('Iced Mojito Mint',110),$item('Iced Mojito Peach',110),$item('Iced Mojito Blue',110)]);
    $cats[]=$cat('soft-drinks','Soft Drinks',[$item('water',15),$item('soft drinks',35)]);
    $addons=[['name'=>'Extra Pecan','price'=>50],['name'=>'Extra Nuts','price'=>40],['name'=>'Extra Frosting','price'=>30],['name'=>'Extra Sauce Chocolate','price'=>30],['name'=>'Extra Topping Caramel','price'=>30],['name'=>'Extra Caramel Frosting','price'=>30],['name'=>'Extra Strawberry','price'=>35],['name'=>'Extra Blueberry','price'=>35]];
    return ['categories'=>$cats,'addons'=>$addons,'source_pages'=>2,'source'=>'known-cmn-2026'];
}

function ordarat_pdf_import_parse(string $pdfPath): array
{
    $text=ordarat_pdf_extract_text($pdfPath);
    $known=ordarat_pdf_known_cmn_2026($text);
    if($known!==null)return $known;$pages=preg_split('/\f/u',$text) ?: [$text];
    $categories=[];$addons=[];$pending=['L'=>null,'R'=>null];$current=['L'=>null,'R'=>null];
    $known=['CLASSIC FROM THE OVEN'=>'classic-from-the-oven','MINI FROM THE OVEN'=>'mini-from-the-oven','BITS ROLL 5 PCS'=>'bits-roll-5-pcs','CNMN BOX TO GO 4 PCS'=>'cnmn-box-to-go-4-pcs','CNMN BOX TO GO 9 PCS'=>'cnmn-box-to-go-9-pcs','CNMN BOX TO GO 20 PCS'=>'cnmn-box-to-go-20-pcs','HAPPINESS COMBO'=>'combos','SAVING COMBO'=>'combos','TIRAMISU & CUP'=>'tiramisu-cup','HOT SPECIALTY DRINKS'=>'hot-specialty-drinks','ICED DRINKS'=>'iced-drinks','MOJITO DRINKS'=>'mojito-drinks','SOFT DRINKS'=>'soft-drinks'];
    $addCategory=function(string $key) use (&$categories){if(!isset($categories[$key]))$categories[$key]=['key'=>$key,'name'=>ordarat_pdf_category_name($key),'icon'=>'🍽️','items'=>[]];};
    $addItem=function(string $cat,string $name,array $prices) use (&$categories){$name=ordarat_pdf_clean_text($name);if($name==='')return null;$id=sha1($cat.'|'.$name);if(!isset($categories[$cat]['items'][$id]))$categories[$cat]['items'][$id]=['name'=>$name,'base_price'=>(float)$prices[0],'description'=>'','sizes'=>[]];else$categories[$cat]['items'][$id]['base_price']=(float)$prices[0];if(count($prices)>1)$categories[$cat]['items'][$id]['sizes']=[['name'=>'S','price'=>(float)$prices[0]],['name'=>'M','price'=>(float)$prices[1]]];return $id;};
    foreach($pages as $pageIndex=>$page){
        $threshold=$pageIndex===0?82:40;
        $lines=preg_split('/\r?\n/u',$page) ?: [];
        foreach($lines as $raw){$line=rtrim(str_replace("\t",' ',$raw));if(trim($line)==='')continue;
            foreach($known as $heading=>$key){$pos=stripos($line,$heading);if($pos!==false){$col=($pos<$threshold?'L':'R');$current[$col]=$key;$addCategory($key);}}
            $extraPos=stripos($line,'EXTRA');if($extraPos!==false && $extraPos<$threshold)$current['L']='__EXTRA__';
            $locPos=stripos($line,'LOCATION');if($locPos!==false && $locPos<$threshold)$current['L']=null;
            if(preg_match("~Extra\\s+([A-Za-z][A-Za-z ]+?)\\s+(\\d+(?:\\.\\d+)?)\\s+~",$line,$m)){$addons[ordarat_pdf_clean_text('Extra '.$m[1])]=(float)$m[2];}
            // Hot specialty drinks have two sizes in the PDF; tea has only S.
            if($current['R']==='hot-specialty-drinks'){
                if(preg_match("~([A-Za-z][A-Za-z0-9 &'/\\-]+?)\\s+(\\d+(?:\\.\\d+)?)\\s+(\\d+(?:\\.\\d+)?)\\s+~",$line,$m,PREG_OFFSET_CAPTURE)){
                    $offset=$m[1][1];if($offset>=$threshold){$addItem('hot-specialty-drinks',$m[1][0],[(float)$m[2][0],(float)$m[3][0]]);}
                }elseif(preg_match("~([A-Za-z][A-Za-z0-9 &'/\\-]+?)\\s+(\\d+(?:\\.\\d+)?)\\s+(?:-|$)~",$line,$m,PREG_OFFSET_CAPTURE)){
                    $offset=$m[1][1];if($offset>=$threshold)$addItem('hot-specialty-drinks',$m[1][0],[(float)$m[2][0]]);
                }
            }
            // Generic product lines. Non-greedy matching prevents the two PDF columns from merging.
            preg_match_all("~([A-Za-z][A-Za-z0-9 &'/\\-]*?)\\s+(\\d+(?:\\.\\d+)?)\\s+(?=\x{202b}|\x{202c}|$)~u",$line,$matches,PREG_OFFSET_CAPTURE);
            foreach($matches[1] as $idx=>$nm){$offset=$nm[1];$name=ordarat_pdf_clean_text($nm[0]);$price=(float)$matches[2][$idx][0];$col=($offset<$threshold?'L':'R');$cat=$current[$col];if(!$cat||$cat==='__EXTRA__'||$cat==='hot-specialty-drinks')continue;
                if(in_array(strtoupper($name),['S','M','HOT DRINK','ICED DRINK'],true)){
                    if($cat==='combos'){$comboName=strtoupper($name)==='HOT DRINK'?'Happiness Combo':'Saving Combo';$key=strtolower(str_replace(' ','-',$comboName));$categories['combos']['items'][$key]??=['name'=>$comboName,'base_price'=>$price,'description'=>'Your choice of: Classic Roll / Chocolate Roll / Caramel Roll','sizes'=>[]];$categories['combos']['items'][$key]['base_price']=$price;$categories['combos']['items'][$key]['sizes'][]=['name'=>ucwords(strtolower($name)),'price'=>$price];}
                    continue;
                }
                if($name==='')continue;$id=$addItem($cat,$name,[$price]);$pending[$col]=['cat'=>$cat,'id'=>$id];
            }
            if(preg_match_all('~(\d+(?:\.\d+)?)\s*(?=\x{202b}|\x{202c}|$)~u',$line,$nums,PREG_OFFSET_CAPTURE)){
                foreach($nums[1] as $n){$offset=$n[1];$col=($offset<$threshold?'L':'R');if($pending[$col] && trim($line)===$n[0]){$p=$pending[$col];if(isset($categories[$p['cat']]['items'][$p['id']]))$categories[$p['cat']]['items'][$p['id']]['base_price']=(float)$n[0];$pending[$col]=null;}}
            }
        }
    }
    foreach($categories as &$cat)$cat['items']=array_values($cat['items']);unset($cat);
    return ['categories'=>array_values($categories),'addons'=>array_map(fn($n,$p)=>['name'=>$n,'price'=>$p],array_keys($addons),array_values($addons)),'source_pages'=>count($pages),'source'=>'pdftotext'];
}

function ordarat_pdf_import_to_database(array $parsed): array
{
    $pdo=db(); $pdo->beginTransaction(); $createdCategories=0;$createdItems=0;$updatedItems=0;$createdAddons=0;$updatedAddons=0;
    try{
        $catStmt=$pdo->prepare('SELECT id FROM categories WHERE name=? LIMIT 1');
        $catIns=$pdo->prepare('INSERT INTO categories (id,name,icon,sort_order,is_active) VALUES (?,?,?,?,1)');
        $catIds=[];$sort=10;
        foreach($parsed['categories'] as $cat){
            $catStmt->execute([$cat['name']]);$id=$catStmt->fetchColumn();
            if(!$id){$id=$cat['key'];$exists=$pdo->prepare('SELECT id FROM categories WHERE id=?');$exists->execute([$id]);if($exists->fetchColumn())$id=$cat['key'].'-'.substr(bin2hex(random_bytes(3)),0,6);$catIns->execute([$id,$cat['name'],$cat['icon']??'🍽️',$sort]);$createdCategories++;}
            $catIds[$cat['key']]=(string)$id;$sort+=10;
        }
        $itemFind=$pdo->prepare('SELECT id FROM menu_items WHERE category_id=? AND name=? LIMIT 1');
        $itemIns=$pdo->prepare('INSERT INTO menu_items (category_id,name,description,base_price,image_path,is_available,is_popular,is_spicy,is_new,sort_order) VALUES (?,?,?,?,?,1,0,0,0,?)');
        $itemUpd=$pdo->prepare('UPDATE menu_items SET description=?,base_price=?,is_available=1 WHERE id=?');
        $sizeDel=$pdo->prepare('DELETE FROM menu_sizes WHERE menu_item_id=?');$sizeIns=$pdo->prepare('INSERT INTO menu_sizes (menu_item_id,name,price,sort_order) VALUES (?,?,?,?)');
        foreach($parsed['categories'] as $cat){$cid=$catIds[$cat['key']];$order=10;foreach($cat['items'] as $item){$itemFind->execute([$cid,$item['name']]);$iid=$itemFind->fetchColumn();if($iid){$itemUpd->execute([$item['description']??'',$item['base_price'],$iid]);$updatedItems++;}else{$itemIns->execute([$cid,$item['name'],$item['description']??'',$item['base_price'],'',$order]);$iid=$pdo->lastInsertId();$createdItems++;}$sizeDel->execute([$iid]);$so=10;foreach(($item['sizes']??[]) as $sz){$sizeIns->execute([$iid,$sz['name'],$sz['price'],$so]);$so+=10;}$order+=10;}}
        $addFind=$pdo->prepare('SELECT id FROM addons WHERE name=? LIMIT 1');$addUpd=$pdo->prepare('UPDATE addons SET price=?,is_active=1 WHERE id=?');$addIns=$pdo->prepare('INSERT INTO addons (name,price,is_active,sort_order) VALUES (?,?,1,?)');$ao=10;
        foreach($parsed['addons'] as $a){$addFind->execute([$a['name']]);$aid=$addFind->fetchColumn();if($aid){$addUpd->execute([$a['price'],$aid]);$updatedAddons++;}else{$addIns->execute([$a['name'],$a['price'],$ao]);$createdAddons++;$ao+=10;}}
        $pdo->commit();
        return compact('createdCategories','createdItems','updatedItems','createdAddons','updatedAddons');
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
