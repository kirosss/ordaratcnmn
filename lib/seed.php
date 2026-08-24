<?php

declare(strict_types=1);

function ordarat_seed(PDO $pdo, string $siteName = 'كشري هند'): void
{
    $pdo->beginTransaction();
    try {
        $settingsSql = "INSERT INTO restaurant_settings
            (id, site_name, branch_name, phone, whatsapp_number, address, is_open, accepting_orders,
             delivery_fee, min_order_amount, estimated_delivery_time, closing_message,
             hero_card_image, hero_card_badge, hero_card_title, hero_card_desc, hero_card_price, currency, order_prefix)
            VALUES (1, ?, ?, '19876', '201012345678', ?, 1, 1, 15, 30, '25 - 35 دقيقة', ?, ?, ?, ?, ?, '45', 'ج.م', 'OR')
            ON DUPLICATE KEY UPDATE site_name = VALUES(site_name)";
        $pdo->prepare($settingsSql)->execute([
            $siteName,
            "مطعم {$siteName} - الفرع الرئيسي",
            'شارع الحجاز - مصر الجديدة / فرع وسط البلد',
            'نعتذر، المطعم مغلق حالياً. يسعدنا استقبال طلباتكم في أوقات العمل.',
            'https://images.unsplash.com/photo-1541518763669-27fef04b14da?auto=format&fit=crop&q=80&w=800',
            'الأكثر مبيعاً 🔥',
            "{$siteName} الخصوصي",
            'حمص، عدس أصلي، تقلية مقرمشة، وصلصة المطعم المسبكة',
        ]);

        $branchStmt = $pdo->prepare('INSERT INTO branches (name,phone,whatsapp_number,address,delivery_fee,min_order_amount,estimated_delivery_time,is_active,accepting_orders,sort_order) VALUES (?,?,?,?,?,?,?,?,?,0)');
        $branchStmt->execute(["فرع {$siteName} الرئيسي", '19876', '201012345678', 'شارع الحجاز - مصر الجديدة / فرع وسط البلد', 15, 30, '25 - 35 دقيقة', 1, 1]);
        $defaultBranchId = (int)$pdo->lastInsertId();

        $categories = [
            ['koshari', 'الكشري', '🍜', 10],
            ['tajins', 'الطواجن', '🥘', 20],
            ['special', 'وجبات سبيشال', '🔥', 30],
            ['family', 'وجبات عائلية', '👨‍👩‍👧‍👦', 40],
            ['addons', 'إضافات وسلطات', '🥗', 50],
            ['desserts', 'الحلويات', '🍮', 60],
            ['beverages', 'المشروبات', '🥤', 70],
        ];
        $stmtCat = $pdo->prepare('INSERT IGNORE INTO categories (id, name, icon, sort_order, is_active) VALUES (?, ?, ?, ?, 1)');
        foreach ($categories as $cat) {
            $stmtCat->execute($cat);
        }

        $addons = [
            ['علبة دقة ثوم وخل', 5, 10],
            ['علبة صلصة طماطم زياده', 6, 20],
            ['علبة شطة زيتها حارة', 5, 30],
            ['باكيت تقلية بصل مقرمش', 7, 40],
            ['باكيت حمص مقرمش زياده', 7, 50],
            ['عيش توست محمص بالبهارات', 10, 60],
        ];
        $addonIds = [];
        $stmtAddon = $pdo->prepare('INSERT INTO addons (name, price, is_active, sort_order) VALUES (?, ?, 1, ?)');
        foreach ($addons as $addon) {
            $stmtAddon->execute($addon);
            $addonIds[] = (int)$pdo->lastInsertId();
        }

        $menu = [
            [
                'category' => 'koshari', 'name' => "{$siteName} المخصوص (سوبر)",
                'description' => 'أرز بشعرية، مكرونة مشكلة، عدس بجبه، حمص، تقلية بصل ذهبية، مع دقة وصلصة المطعم الخاصة.',
                'price' => 35, 'image' => 'https://images.unsplash.com/photo-1541518763669-27fef04b14da?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 0, 'new' => 0,
                'sizes' => [['فويل صغير',25],['علبة وسط',35],['علبة كبير سوبر',45],['طبق ملكي (ميجا)',60]], 'addons' => true,
            ],
            [
                'category' => 'koshari', 'name' => 'كشري أطباق الفويل الساخنة',
                'description' => 'طبق كشري سخن ومسبك بالكامل في أطباق الفويل، يحافظ على السخونة والقرمشة.',
                'price' => 30, 'image' => 'https://images.unsplash.com/photo-1512621776951-a57141f2eefd?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0,
                'sizes' => [['فويل وسط',30],['فويل جامبو',40]], 'addons' => true,
            ],
            [
                'category' => 'koshari', 'name' => 'كشري بدون مكرونة (دايت عدس وحمص)',
                'description' => 'طبق كشري غني بالعدس الأسمر والحمص المسبك والتقلية بدون مكرونة لراغبي الدايت.',
                'price' => 32, 'image' => 'https://images.unsplash.com/photo-1546069901-ba9599a7e63c?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 1,
                'sizes' => [['وسط',32],['كبير',42]], 'addons' => true,
            ],
            [
                'category' => 'tajins', 'name' => 'طاجن مكرونة باللحمة المفرومة',
                'description' => 'طاجن مكرونة فرن باللحم البلدي المفروم والصلصة المسبكة والبهارات الشرقية.',
                'price' => 45, 'image' => 'https://images.unsplash.com/photo-1621996346565-e3def616403c?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 0, 'new' => 0,
                'sizes' => [['طاجن وسط',45],['طاجن سوبر كبير',60]], 'addons' => true,
            ],
            [
                'category' => 'tajins', 'name' => 'طاجن مكرونة بالفراخ والموزاريلا',
                'description' => 'قطع دجاج متبلة بالفرن مع المكرونة والصلصة الحارة وجبنة موزاريلا سايحة.',
                'price' => 50, 'image' => 'https://images.unsplash.com/photo-1551183053-bf91a1d81141?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 1, 'new' => 0,
                'sizes' => [['طاجن وسط',50],['طاجن جامبو',68]], 'addons' => true,
            ],
            [
                'category' => 'tajins', 'name' => 'طاجن كبدة إسكندراني بالشرائح',
                'description' => 'كبدة بلدي بالثوم والفلفل الأخضر الحار مع مكرونة فرن مسبكة.',
                'price' => 48, 'image' => 'https://images.unsplash.com/photo-1544025162-d76694265947?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 1, 'new' => 0,
                'sizes' => [['وسط',48],['كبير',62]], 'addons' => true,
            ],
            [
                'category' => 'special', 'name' => "وجبة سبيشال {$siteName} (كشري + طاجن + حلو)",
                'description' => 'علبة كشري سوبر + طاجن لحمة مفرومة صغير + طبق أرز باللبن + مشروب.',
                'price' => 95, 'image' => 'https://images.unsplash.com/photo-1555939594-58d7cb561ad1?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => true,
            ],
            [
                'category' => 'family', 'name' => 'وجبة العائلة الكبيرة (4 أفراد)',
                'description' => 'سرفيس كشري عائلي عملاق + 2 طاجن + إضافات + 4 أرز باللبن + مشروب عائلي.',
                'price' => 280, 'image' => 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => true,
            ],
            [
                'category' => 'addons', 'name' => 'عيش محمص بالبهارات الكمونية',
                'description' => 'مثلثات خبز شامي مقرمش بالزيت والكمون والملح الثومي.',
                'price' => 12, 'image' => 'https://images.unsplash.com/photo-1509722747041-616f39b57569?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'addons', 'name' => 'سلطة خضراء بلدي طازجة',
                'description' => 'طماطم، خيار، جرجير، بصل، ليمون ودقة خل وثوم.',
                'price' => 12, 'image' => 'https://images.unsplash.com/photo-1512621776951-a57141f2eefd?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'desserts', 'name' => 'أرز باللبن والمكسرات بالفرن',
                'description' => 'أرز بلبن بلدي طازج مخبوز بالفرن مع القشطة والمكسرات المحمصة.',
                'price' => 20, 'image' => 'https://images.unsplash.com/photo-1579372786545-d24232daf58c?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'desserts', 'name' => "قنبلة {$siteName} (أرز بلبن + فواكه + بسبوسة + قشطة)",
                'description' => 'طبق أرز باللبن، قطع فواكه، قطعة بسبوسة، وقشطة وسيروب.',
                'price' => 38, 'image' => 'https://images.unsplash.com/photo-1551024709-8f23befc6f87?auto=format&fit=crop&q=80&w=800',
                'popular' => 1, 'spicy' => 0, 'new' => 1, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'desserts', 'name' => 'طاجن أم علي بالقشطة والمكسرات',
                'description' => 'أم علي سخنة بالحليب البلدي والسمن البلدي والقشطة والمكسرات.',
                'price' => 28, 'image' => 'https://images.unsplash.com/photo-1587314168485-3236d6710814?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'beverages', 'name' => 'مشروب حمص الشام الحار',
                'description' => 'كوب حمص شام سخن بالدقة والليمون والشطة الحارة.',
                'price' => 18, 'image' => 'https://images.unsplash.com/photo-1544787219-7f47ccb76574?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 1, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
            [
                'category' => 'beverages', 'name' => 'مشروب كانز بارد (كوكاكولا / سبرايت / فانتا)',
                'description' => 'عبوة كانز مثلجة اختيارية.',
                'price' => 15, 'image' => 'https://images.unsplash.com/photo-1622483767028-3f66f32aef97?auto=format&fit=crop&q=80&w=800',
                'popular' => 0, 'spicy' => 0, 'new' => 0, 'sizes' => [], 'addons' => false,
            ],
        ];

        $stmtItem = $pdo->prepare('INSERT INTO menu_items
            (category_id, name, description, base_price, image_path, is_available, is_popular, is_spicy, is_new, sort_order)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?)');
        $stmtSize = $pdo->prepare('INSERT INTO menu_sizes (menu_item_id, name, price, sort_order) VALUES (?, ?, ?, ?)');
        $stmtLinkAddon = $pdo->prepare('INSERT IGNORE INTO menu_item_addons (menu_item_id, addon_id) VALUES (?, ?)');

        foreach ($menu as $index => $item) {
            $stmtItem->execute([
                $item['category'], $item['name'], $item['description'], $item['price'], $item['image'],
                $item['popular'], $item['spicy'], $item['new'], ($index + 1) * 10,
            ]);
            $itemId = (int)$pdo->lastInsertId();
            foreach ($item['sizes'] as $sIndex => $size) {
                $stmtSize->execute([$itemId, $size[0], $size[1], ($sIndex + 1) * 10]);
            }
            if ($item['addons']) {
                foreach ($addonIds as $addonId) {
                    $stmtLinkAddon->execute([$itemId, $addonId]);
                }
            }
        }

        $stmtCoupon = $pdo->prepare('INSERT IGNORE INTO coupons (code, discount_percent, min_order_amount, is_active) VALUES (?, ?, ?, 1)');
        foreach ([['HIND10',10,50],['KOSHARI20',20,100],['WELCOME',15,40]] as $coupon) {
            $stmtCoupon->execute($coupon);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
