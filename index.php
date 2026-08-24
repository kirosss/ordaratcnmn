<?php

declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
ordarat_require_installed();
$cfg = settings();
$pwa = pwa_settings();
$cats = categories();
$menu = menu_items(true);
$sliderItems = array_values(array_filter($menu, fn($item) => !empty($item['is_slider'])));
$branches = array_values(array_filter(branches(true), fn($b) => $b['accepting_orders']));
$csrf = csrf_token();
$site = $cfg['site_name'];
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&display=swap" rel="stylesheet">
  <meta name="theme-color" content="<?= e($pwa['pwa_theme_color']) ?>">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="<?= e($pwa['pwa_short_name']) ?>">
  <?php if ($pwa['pwa_enabled']): ?><link rel="manifest" href="manifest.php"><?php endif; ?>
  <link rel="apple-touch-icon" href="assets/icons/icon-192.png">
  <title><?= e($site) ?> | اطلب أونلاين</title>
  <meta name="description" content="اطلب من <?= e($site) ?> أونلاين وتابع حالة طلبك.">
  <link rel="stylesheet" href="assets/css/app.css?v=2.12.0">
  <?php if (!empty($cfg['geidea_enabled'])): ?><script src="https://www.merchant.geidea.net/hpp/geideaCheckout.min.js" defer></script><?php endif; ?>
</head>
<body data-api="api.php" data-csrf="<?= e($csrf) ?>" data-pwa-enabled="<?= $pwa['pwa_enabled'] ? '1' : '0' ?>" data-pwa-icon="<?= e($pwa['pwa_icon'] ?: 'assets/icons/icon-192.png') ?>" data-pwa-install-title="<?= e($pwa['pwa_install_title']) ?>" data-pwa-install-text="<?= e($pwa['pwa_install_text']) ?>" data-pwa-install-button="<?= e($pwa['pwa_install_button']) ?>" data-pwa-splash-enabled="<?= $pwa['pwa_splash_enabled'] ? '1' : '0' ?>" data-pwa-cache-version="<?= (int)$pwa['pwa_cache_version'] ?>" data-push-enabled="<?= !empty($cfg['push_enabled']) ? '1' : '0' ?>" data-push-vapid-public="<?= e($cfg['push_vapid_public'] ?? '') ?>">
<header class="topbar">
  <div class="container nav-row">
    <a class="brand" href="index.php"><?php if (!empty($cfg['brand_logo'])): ?><img class="brand-logo" src="<?= e(str_starts_with((string)$cfg['brand_logo'], 'uploads/') ? $cfg['brand_logo'] : $cfg['brand_logo']) ?>" alt="<?= e($site) ?>"><?php else: ?><span class="brand-mark">🍽️</span><?php endif; ?><span><b><?= e($site) ?></b><small>Digital Menu & Orders</small></span></a>
    <div class="nav-actions">
      <button class="ghost-btn" data-open-account>👤 حسابي</button>
      <button class="ghost-btn" data-open-track>🔎 تتبع طلبك</button>
      <?php if ($cfg['phone']): ?><a class="ghost-btn phone-action" href="tel:<?= e($cfg['phone']) ?>" aria-label="اتصل بنا" title="اتصل بنا">☎ <span class="phone-number-label"><?= e($cfg['phone']) ?></span></a><?php endif; ?>
      <button class="cart-btn" data-open-cart>🛒 <span>السلة</span><em data-cart-count>0</em></button>
    </div>
  </div>
</header>

<?php if (!$cfg['is_open'] || !$cfg['accepting_orders']): ?>
<div class="closed-bar"><div class="container"><b>المطعم مغلق حالياً</b><span><?= e($cfg['closing_message'] ?: 'لا نستقبل طلبات جديدة في الوقت الحالي.') ?></span></div></div>
<?php endif; ?>

<?php if ($pwa['pwa_enabled'] && $pwa['pwa_splash_enabled']): ?>
<div class="pwa-splash" id="pwaSplash" style="--pwa-splash-bg:<?=e($pwa['pwa_background_color'])?>;--pwa-splash-color:<?=e($pwa['pwa_theme_color'])?>">
  <div class="pwa-splash-inner">
    <?php if (!empty($pwa['pwa_splash_logo'])): ?><img src="<?=e($pwa['pwa_splash_logo'])?>" alt="<?=e($pwa['pwa_splash_title'])?>"><?php else: ?><div class="pwa-splash-mark">🍽️</div><?php endif; ?>
    <strong><?=e($pwa['pwa_splash_title'])?></strong>
  </div>
</div>
<?php endif; ?>
<main>
  <section class="hero">
    <div class="container hero-grid">
      <div class="hero-copy">
        <span class="eyebrow">🔥 سخن، سريع، وطازج</span>
        <h1><?= e($cfg['hero_heading_prefix'] ?: 'اطلب أكلك المفضل من') ?> <span><?= e($site) ?></span></h1>
        <p>اختار الحجم والإضافات، استخدم كوبون الخصم، وأرسل طلبك مباشرة للمطعم مع إمكانية متابعة حالته.</p>
        <div class="search-box"><span>⌕</span><input id="menuSearch" type="search" placeholder="ابحث عن طبق، طاجن، حلوى أو مشروب..."></div>
        <div class="hero-meta">
          <span>🛵 التوصيل <?= money($cfg['delivery_fee']) ?> <?= e($cfg['currency']) ?></span>
          <span>⏱ <?= e($cfg['estimated_delivery_time']) ?></span>
          <span class="<?= ($cfg['is_open'] && $cfg['accepting_orders']) ? 'is-open' : 'is-closed' ?>">● <?= ($cfg['is_open'] && $cfg['accepting_orders']) ? 'مفتوح للطلبات' : 'لا يستقبل طلبات' ?></span>
        </div>
      </div>
      <?php if ($sliderItems): ?>
      <div class="hero-offer-slider" id="heroOfferSlider" aria-label="عروض المنيو">
        <div class="hero-offer-track">
          <?php foreach ($sliderItems as $si => $item): ?>
          <article class="hero-offer-slide<?= $si===0 ? ' active' : '' ?>">
            <img src="<?= e($item['image_path'] ?: 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=1200') ?>" alt="<?= e($item['name']) ?>" data-offer-image>
            <div class="hero-offer-overlay">
              <span class="hero-offer-badge">🔥 عرض مميز</span>
              <h2><?= e($item['name']) ?></h2>
              <p><?= e($item['description'] ?: 'اطلبه الآن واستمتع بأشهى اختياراتنا.') ?></p>
              <b>من <?= money($item['sizes'] ? min(array_column($item['sizes'],'price')) : $item['base_price']) ?> <?= e($cfg['currency']) ?></b>
              <button class="hero-offer-cta" type="button" data-customize="<?= (int)$item['id'] ?>">اطلب الآن +</button>
            </div>
          </article>
          <?php endforeach; ?>
        </div>
        <?php if (count($sliderItems) > 1): ?>
        <button type="button" class="hero-offer-arrow hero-offer-prev" aria-label="العرض السابق">‹</button>
        <button type="button" class="hero-offer-arrow hero-offer-next" aria-label="العرض التالي">›</button>
        <div class="hero-offer-dots" aria-label="التنقل بين العروض"><?php foreach ($sliderItems as $si => $_): ?><button type="button" class="hero-offer-dot<?= $si===0 ? ' active' : '' ?>" data-slide="<?= $si ?>" aria-label="العرض <?= $si+1 ?>"></button><?php endforeach; ?></div>
        <?php endif; ?>
      </div>
      <?php else: ?>
      <div class="hero-card">
        <img src="<?= e($cfg['hero_card_image'] ?: 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=900') ?>" alt="<?= e($cfg['hero_card_title'] ?: $site) ?>">
        <div class="hero-card-overlay">
          <span><?= e($cfg['hero_card_badge'] ?: 'الأكثر مبيعاً 🔥') ?></span>
          <h2><?= e($cfg['hero_card_title'] ?: $site) ?></h2>
          <p><?= e($cfg['hero_card_desc'] ?: '') ?></p>
          <?php if ($cfg['hero_card_price'] !== null && $cfg['hero_card_price'] !== ''): ?><b>من <?= e($cfg['hero_card_price']) ?> <?= e($cfg['currency']) ?></b><?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="menu-section">
    <div class="container">
      <div class="section-head"><div><span class="eyebrow">منيو <?= e($site) ?></span><h2>اختار اللي نفسك فيه</h2></div><span id="resultCount" class="result-count"><?= count($menu) ?> صنف</span></div>
      <div class="category-carousel" aria-label="تصنيفات المنيو">
        <button class="category-arrow category-prev" id="categoryPrev" type="button" aria-label="التصنيف السابق">‹</button>
        <div class="category-strip" id="categoryStrip">
          <button class="category-chip active" data-category="all"><span>🍽️</span> الكل</button>
          <?php foreach ($cats as $cat): ?><button class="category-chip" data-category="<?= e($cat['id']) ?>"><span><?= e($cat['icon']) ?></span> <?= e($cat['name']) ?></button><?php endforeach; ?>
        </div>
        <button class="category-arrow category-next" id="categoryNext" type="button" aria-label="التصنيف التالي">›</button>
      </div>

      <div class="menu-grid" id="menuGrid">
        <?php foreach ($menu as $item): ?>
        <article class="menu-card" data-category="<?= e($item['category_id']) ?>" data-search="<?= e(text_lower($item['name'] . ' ' . ($item['description'] ?? ''))) ?>" data-item-details="<?= (int)$item['id'] ?>" tabindex="0" role="button" aria-label="عرض تفاصيل <?= e($item['name']) ?>">
          <div class="menu-image-wrap">
            <img loading="lazy" src="<?= e($item['image_path'] ?: 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=70&w=700') ?>" alt="<?= e($item['name']) ?>">
            <div class="badges">
              <?php if ($item['is_popular']): ?><span class="badge hot">🔥 الأكثر طلباً</span><?php endif; ?>
              <?php if ($item['is_new']): ?><span class="badge new">جديد</span><?php endif; ?>
              <?php if ($item['is_spicy']): ?><span class="badge spicy">🌶️ حار</span><?php endif; ?>
            </div>
          </div>
          <div class="menu-body">
            <div class="title-price"><h3><?= e($item['name']) ?></h3><b><?= $item['sizes'] ? 'من ' : '' ?><?= money($item['sizes'] ? min(array_column($item['sizes'], 'price')) : $item['base_price']) ?> <?= e($cfg['currency']) ?></b></div>
            <p><?= e($item['description']) ?></p>
            <button class="add-btn" data-customize="<?= (int)$item['id'] ?>">+ أضف للطلب</button>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <div id="emptyResults" class="empty-state hidden">لا توجد أصناف مطابقة للبحث الحالي.</div>
      <nav class="menu-pagination" id="menuPagination" aria-label="صفحات المنيو"></nav>
    </div>
  </section>
</main>

<footer>
  <div class="container footer-grid">
    <div><div class="brand footer-brand"><?php if (!empty($cfg['brand_logo'])): ?><img class="brand-logo" src="<?= e($cfg['brand_logo']) ?>" alt="<?= e($site) ?>"><?php else: ?><span class="brand-mark">🍽️</span><?php endif; ?><span><b><?= e($site) ?></b><small>طلبات أونلاين بسهولة</small></span></div><p><?= e($cfg['branch_name']) ?></p></div>
    <div><b>التواصل</b><p><?= e($cfg['phone']) ?></p><p><?= e($cfg['address']) ?></p></div>
    <div><b>روابط سريعة</b><p><button data-open-track>تتبع الطلب</button></p></div>
  </div>
</footer>

<button class="floating-cart" data-open-cart>🛒 <span data-cart-count>0</span></button>

<div class="overlay hidden" id="overlay"></div>

<aside class="drawer hidden" id="cartDrawer" aria-label="سلة الطلبات">
  <div class="panel-head"><div><h2>🛒 سلة طلباتك</h2><small>راجع الأصناف قبل تأكيد الطلب</small></div><button data-close-panel>✕</button></div>
  <div class="panel-scroll" id="cartItems"></div>
  <div class="coupon-box">
    <div class="coupon-row"><input id="couponInput" placeholder="كود الخصم"><button id="applyCouponBtn" type="button">تطبيق</button><button id="removeCouponBtn" type="button" class="coupon-remove hidden" aria-label="حذف الكوبون">حذف</button></div>
    <small id="couponMessage"></small>
  </div>
  <div class="totals" id="cartTotals"></div>
  <div class="panel-foot"><button class="primary-btn" id="checkoutBtn" <?= (!$cfg['is_open'] || !$cfg['accepting_orders'] || !$branches) ? 'disabled' : '' ?>><?= $branches ? 'إتمام الطلب' : 'لا توجد فروع متاحة للطلب' ?></button></div>
</aside>

<section class="modal hidden" id="itemDetailsModal" aria-label="تفاصيل الصنف">
  <div class="modal-card item-details-modal-card">
    <div class="panel-head">
      <div><h2 id="itemDetailsTitle">تفاصيل الصنف</h2><small>كل تفاصيل المنتج</small></div>
      <button type="button" data-close-panel aria-label="إغلاق">✕</button>
    </div>
    <div class="modal-body item-details-body" id="itemDetailsBody"></div>
    <div class="panel-foot item-details-foot">
      <button type="button" class="primary-btn" id="itemDetailsOrderBtn">+ أضف للطلب <span id="itemDetailsPrice"></span></button>
    </div>
  </div>
</section>

<section class="modal hidden" id="customizeModal">
  <div class="modal-card small">
    <div class="panel-head"><div><h2 id="customizeTitle">تخصيص الصنف</h2><small>اختار الحجم والإضافات</small></div><button data-close-panel>✕</button></div>
    <div class="modal-body" id="customizeBody"></div>
    <div class="panel-foot"><button class="primary-btn" id="addCustomizedBtn">أضف للسلة <span id="customizeTotal"></span></button></div>
  </div>
</section>

<section class="modal hidden" id="checkoutModal">
  <div class="modal-card">
    <div class="panel-head"><div><h2>✅ إتمام الطلب</h2><small>أدخل بياناتك وسيتم تسجيل الطلب في المطعم</small></div><button data-close-panel>✕</button></div>
    <form id="checkoutForm">
      <div class="modal-body form-stack">
        <div class="branch-field"><label for="branchSelect">اختر الفرع <span style="color:#b91c1c">*</span></label><select class="branch-select" id="branchSelect" name="branch_id" required><?php foreach($branches as $i=>$br): ?><option value="<?= (int)$br['id'] ?>" <?= $i===0?'selected':'' ?>><?= e($br['name']) ?><?= $br['address'] ? ' — '.e($br['address']) : '' ?> — توصيل يبدأ من <?= money($br['delivery_fee']) ?> <?= e($cfg['currency']) ?> — <?= e($br['estimated_delivery_time'] ?: '30 دقيقة') ?></option><?php endforeach; ?></select><small class="branch-help">سيتم إرسال الطلب تلقائيًا إلى واتساب الفرع الذي تختاره.</small></div>
        <div class="zone-field hidden" data-delivery-field>
          <label>منطقة التوصيل <span style="color:#b91c1c">*</span></label>
          <input type="hidden" id="deliveryZoneSelect" name="zone_id" value="">
          <button type="button" class="map-location-btn" id="openCheckoutLocationPicker">📍 تحديد موقع التوصيل على الخريطة</button>
          <div class="selected-location-card hidden" id="checkoutSelectedLocation">
            <div><b id="checkoutSelectedZoneName">لم يتم تحديد المنطقة</b><small id="checkoutSelectedZoneFee"></small></div>
            <button type="button" class="link-btn" id="changeCheckoutLocation">تغيير الموقع</button>
          </div>
          <small class="branch-help" id="deliveryZoneHelp">حدد موقعك على الخريطة وسيحدد النظام المنطقة ورسوم التوصيل تلقائيًا.</small>
        </div>
        <div><label>طريقة الاستلام</label><div class="choice-grid"><label class="choice"><input type="radio" name="order_type" value="delivery" checked><span>🛵 توصيل للمنزل<small>+ <?= money($cfg['delivery_fee']) ?> <?= e($cfg['currency']) ?></small></span></label><label class="choice"><input type="radio" name="order_type" value="pickup"><span>🏪 استلام من الفرع<small>بدون رسوم توصيل</small></span></label></div></div>
        <div class="field-grid"><label>الاسم<input name="name" required minlength="2" placeholder="مثال: أحمد محمود"></label><label>رقم الهاتف<input name="phone" required inputmode="tel" placeholder="01012345678"></label></div>
        <label data-delivery-field>عنوان التوصيل<input name="address" id="checkoutAddress" placeholder="المنطقة، الشارع، رقم العمارة"></label><div class="location-detect-row" data-delivery-field><button type="button" class="secondary-btn" id="detectCheckoutLocation">📍 تحديد موقعي وتحديد المنطقة تلقائيًا</button><small id="checkoutLocationStatus">يمكنك استخدام GPS لتحديد المنطقة ورسوم التوصيل تلقائيًا.</small></div><input type="hidden" name="latitude" id="checkoutLatitude"><input type="hidden" name="longitude" id="checkoutLongitude">
        <div class="field-grid" data-delivery-field><label>الدور / الشقة<input name="building_floor" placeholder="الدور الثالث / شقة 302"></label><label>تعليمات إضافية<input name="notes" placeholder="اتصل عند الوصول"></label></div>
        <div><label>طريقة الدفع</label><div class="choice-grid payment-method-grid"><label class="choice"><input type="radio" name="payment_method" value="cash" checked><span>💵 الدفع كاش عند الاستلام</span></label><?php if (!empty($cfg['geidea_enabled'])): ?><label class="choice"><input type="radio" name="payment_method" value="card"><span>💳 الدفع الإلكتروني <small>Visa / Mastercard وطرق الدفع المتاحة عبر Geidea</small></span></label><?php endif; ?></div></div>
        <div class="checkout-summary" id="checkoutSummary"></div>
        <div class="form-error hidden" id="checkoutError"></div>
      </div>
      <div class="panel-foot"><button type="submit" class="primary-btn" id="placeOrderBtn">تأكيد وتسجيل الطلب</button></div>
    </form>
  </div>
</section>

<section class="modal hidden" id="accountModal" aria-label="حساب العميل">
  <div class="modal-card account-modal-card">
    <div class="panel-head"><div><h2>👤 حسابي</h2><small id="accountSubtitle">سجّل دخولك واحفظ بياناتك وطلباتك</small></div><button type="button" data-close-panel>✕</button></div>
    <div class="modal-body account-body" id="accountBody">
      <div id="accountLoginView">
        <div class="account-intro"><div class="account-icon">👤</div><h3>حسابك في Ordarat</h3><p>استخدم رقم هاتفك للحصول على حسابك، متابعة طلباتك وحفظ عناوينك وكوبوناتك.</p></div>
        <div class="account-form-stack">
          <label>رقم الهاتف<input id="accountPhone" inputmode="tel" autocomplete="tel" placeholder="01012345678"></label>
          <button type="button" class="primary-btn" id="requestOtpBtn">إرسال رمز التحقق عبر WhatsApp</button>
          <div class="account-note">سيتم إرسال رمز تحقق آمن إلى WhatsApp المرتبط بهذا الرقم.</div>
        </div>
        <div id="otpView" class="hidden">
          <div class="otp-sent">تم إرسال رمز التحقق إلى <b id="otpPhoneLabel"></b></div>
          <label>رمز التحقق<input id="accountOtp" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456"></label>
          <label id="newCustomerNameWrap" class="hidden">اسم العميل <small>مطلوب للحساب الجديد بعد التحقق</small><input id="newCustomerName" autocomplete="name" placeholder="أحمد محمد"></label>
          <button type="button" class="primary-btn" id="verifyOtpBtn">تأكيد وتسجيل الدخول</button>
          <button type="button" class="link-btn" id="resendOtpBtn">إرسال رمز جديد</button>
          <div id="accountAuthMessage" class="account-message"></div>
        </div>
      </div>
      <div id="accountDashboardView" class="hidden">
        <div class="account-profile-head"><div class="account-avatar">👤</div><div><h3 id="accountWelcome">مرحبًا</h3><small id="accountPhoneDisplay"></small></div><div class="account-head-actions"><button type="button" class="btn push-enable-btn" id="enablePushBtn">🔔 تفعيل الإشعارات</button><button type="button" class="btn light" id="customerLogoutBtn">خروج</button></div></div>
        <div class="account-tabs"><button type="button" class="active" data-account-tab="profile">بياناتي</button><button type="button" data-account-tab="orders">طلباتي</button><button type="button" data-account-tab="addresses">عناويني</button><button type="button" data-account-tab="coupons">🎁 كوبوناتي</button></div>
        <div class="account-pane" data-account-pane="profile"><form id="customerProfileForm" class="account-form-stack"><label>الاسم<input id="customerProfileName" required></label><label>رقم الهاتف<input id="customerProfilePhone" disabled></label><label>البريد الإلكتروني<input id="customerProfileEmail" type="email"></label><button class="primary-btn" type="submit">حفظ بياناتي</button><div id="profileMessage" class="account-message"></div></form></div>
        <div class="account-pane hidden" data-account-pane="orders"><div id="customerOrdersList" class="account-list"></div></div>
        <div class="account-pane hidden" data-account-pane="addresses"><div class="account-address-actions"><button type="button" class="btn dark" id="addCustomerAddressBtn">+ إضافة عنوان</button></div><div id="customerAddressesList" class="account-list"></div><form id="customerAddressForm" class="account-form-stack hidden"><input type="hidden" id="customerAddressId"><label>اسم العنوان<input id="customerAddressLabel" value="المنزل"></label><label>العنوان<input id="customerAddressText" required placeholder="المنطقة، الشارع، رقم العمارة"></label><div class="field-grid"><label>الدور / الشقة<input id="customerAddressFloor"></label><label>ملاحظات<input id="customerAddressNotes"></label></div><div class="field-grid"><label>الفرع<select id="customerAddressBranch"><option value="">اختر الفرع</option><?php foreach($branches as $br):?><option value="<?=$br['id']?>"><?=e($br['name'])?></option><?php endforeach;?></select></label><div><label>منطقة التوصيل</label><input type="hidden" id="customerAddressZone" value=""><button type="button" class="map-location-btn compact" id="openAddressLocationPicker">📍 تحديد العنوان والمنطقة على الخريطة</button><div class="selected-location-card hidden" id="customerAddressSelectedLocation"><div><b id="customerAddressSelectedZone">لم يتم تحديد المنطقة</b><small id="customerAddressSelectedFee"></small></div><button type="button" class="link-btn" id="changeAddressLocation">تغيير</button></div></div></div>
<input type="hidden" id="customerAddressLatitude"><input type="hidden" id="customerAddressLongitude"><label class="check"><input type="checkbox" id="customerAddressDefault"> جعله العنوان الافتراضي</label><div class="field-grid"><button type="submit" class="primary-btn">حفظ العنوان</button><button type="button" class="btn light" id="cancelCustomerAddressBtn">إلغاء</button></div><div id="addressMessage" class="account-message"></div></form></div>
        <div class="account-pane hidden" data-account-pane="coupons"><div id="customerCouponsList" class="account-list"></div></div>
      </div>
    </div>
  </div>
</section>

<section class="modal hidden" id="customerOrderDetailModal" aria-label="تفاصيل الطلب">
  <div class="modal-card order-detail-modal-card">
    <div class="panel-head"><div><h2>🧾 تفاصيل الطلب</h2><small id="customerOrderDetailSubtitle">بيانات الطلب كاملة</small></div><button type="button" data-close-panel>✕</button></div>
    <div class="modal-body" id="customerOrderDetailBody"><div class="empty-state">جاري تحميل تفاصيل الطلب...</div></div>
  </div>
</section>

<section class="modal hidden" id="locationPickerModal" aria-label="تحديد موقع التوصيل">
  <div class="modal-card location-picker-card">
    <div class="panel-head">
      <div><h2>📍 تحديد موقع التوصيل</h2><small>حرّك العلامة إلى باب المنزل أو اضغط على موقعك على الخريطة</small></div>
      <button type="button" id="closeLocationPicker">✕</button>
    </div>
    <div class="location-picker-tools">
      <div class="location-search-row">
        <input id="locationMapSearch" type="text" placeholder="ابحث عن العنوان أو المنطقة..." autocomplete="street-address">
        <button type="button" class="secondary-btn" id="locationMapSearchBtn">بحث</button>
      </div>
      <button type="button" class="secondary-btn location-gps-btn" id="locationMapUseCurrent">📍 استخدام موقعي الحالي</button>
      <div class="location-picker-status" id="locationPickerStatus">اختر مكانك على الخريطة، وسيتم تحديد منطقة التوصيل ورسومها تلقائيًا.</div>
    </div>
    <div class="modal-body location-picker-body"><div id="customerLocationMap" class="customer-location-map"></div></div>
    <div class="panel-foot location-picker-foot">
      <div class="selected-location-summary" id="locationPickerSummary">لم يتم تحديد موقع بعد.</div>
      <button type="button" class="primary-btn" id="confirmLocationPicker">✅ تأكيد الموقع</button>
    </div>
  </div>
</section>

<section class="modal hidden" id="trackModal">
  <div class="modal-card">
    <div class="panel-head"><div><h2>🔎 متابعة حالة الطلب</h2><small>أدخل رقم الهاتف المرتبط بالطلب</small></div><button data-close-panel>✕</button></div>
    <div class="modal-body">
      <div class="track-search"><input id="trackPhone" inputmode="tel" autocomplete="tel" placeholder="مثال: 01012345678"><button id="trackBtn" type="button">بحث</button></div>
      <div class="track-hint">سيتم عرض أحدث طلب مسجل بهذا الرقم.</div>
      <div id="trackResult" class="track-result"><div class="empty-state">أدخل رقم الهاتف لعرض أحدث حالة للطلب.</div></div>
    </div>
  </div>
</section>

<script>
window.ORDARAT_DATA = <?= json_encode([
  'menu' => $menu,
  'branches' => $branches,
  'api' => 'api.php',
  'settings' => [
    'site_name' => $cfg['site_name'],
    'currency' => $cfg['currency'],
    'delivery_fee' => $cfg['delivery_fee'],
    'min_order_amount' => $cfg['min_order_amount'],
    'estimated_delivery_time' => $cfg['estimated_delivery_time'],
    'customer_logged_in' => customer_current() !== null,
    'wawp_auth_enabled' => !empty($cfg['wawp_auth_enabled']),
    'is_open' => $cfg['is_open'],
    'accepting_orders' => $cfg['accepting_orders'],
  ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" defer></script>
<script src="assets/js/app.js?v=2.10.15.4" defer></script>
<script src="pwa.js?v=2.10.15.4" defer></script>
</body>
</html>
