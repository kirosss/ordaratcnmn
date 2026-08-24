(() => {
  const body = document.body;
  const enabled = body?.dataset?.pwaEnabled === '1';
  if (!enabled) return;

  let deferredPrompt = null;
  const cacheVersion = body.dataset.pwaCacheVersion || '1';
  const dismissKey = `ordarat_pwa_install_dismissed_v${cacheVersion}`;
  const installedKey = 'ordarat_pwa_installed';

  const isStandalone = () => (
    window.matchMedia('(display-mode: standalone)').matches ||
    window.matchMedia('(display-mode: fullscreen)').matches ||
    window.matchMedia('(display-mode: minimal-ui)').matches ||
    window.navigator.standalone === true
  );

  const ua = navigator.userAgent || '';
  const isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const isAndroid = /android/i.test(ua);
  const isInAppBrowser = /FBAN|FBAV|Instagram|Line\/|Twitter|TikTok|Snapchat|WhatsApp/i.test(ua);

  const cfg = {
    icon: body.dataset.pwaIcon || 'assets/icons/icon-192.png',
    title: body.dataset.pwaInstallTitle || 'ثبّت التطبيق على هاتفك 📱',
    text: body.dataset.pwaInstallText || 'ثبّت المنيو على هاتفك للوصول السريع وفتح الطلبات كتطبيق.',
    button: body.dataset.pwaInstallButton || 'تثبيت التطبيق'
  };

  async function setupServiceWorker() {
    if (!('serviceWorker' in navigator)) return;
    try {
      const reg = await navigator.serviceWorker.register(`sw.js?v=${encodeURIComponent(cacheVersion)}`, {scope: './'});
      const stored = localStorage.getItem('ordarat_pwa_cache_version');
      if (stored !== cacheVersion) {
        localStorage.setItem('ordarat_pwa_cache_version', cacheVersion);
        await reg.update().catch(() => {});
        const ready = await navigator.serviceWorker.ready;
        if (ready.active) {
          ready.active.postMessage({type: 'CLEAR_ALL_CACHES'});
          setTimeout(() => location.reload(), 180);
        }
      }
    } catch (e) {
      console.warn('Ordarat PWA service worker registration failed', e);
    }
  }
  setupServiceWorker();

  function styles() {
    if (document.getElementById('pwaInstallStyles')) return;
    const s = document.createElement('style');
    s.id = 'pwaInstallStyles';
    s.textContent = `
      .pwa-install-banner{position:fixed;z-index:10050;left:14px;right:14px;bottom:14px;max-width:620px;margin:auto;background:#0f172a;color:#fff;border:1px solid rgba(255,255,255,.12);border-radius:18px;padding:14px;box-shadow:0 18px 50px rgba(15,23,42,.28);display:flex;gap:12px;align-items:center;font-family:inherit;direction:rtl}
      .pwa-install-icon{width:48px;height:48px;border-radius:13px;flex:0 0 48px;object-fit:cover;background:#fff}
      .pwa-install-copy{flex:1;min-width:0}.pwa-install-copy strong{display:block;font-size:15px;margin-bottom:3px}.pwa-install-copy span{display:block;font-size:12px;color:#cbd5e1;line-height:1.5}.pwa-install-help{margin-top:5px;font-size:11px;color:#fbbf24;line-height:1.45}
      .pwa-install-actions{display:flex;gap:7px;align-items:center}.pwa-install-btn{border:0;border-radius:11px;padding:10px 13px;font:inherit;font-weight:700;cursor:pointer;white-space:nowrap}.pwa-install-btn.primary{background:#f59e0b;color:#0f172a}.pwa-install-btn.close{background:transparent;color:#cbd5e1;font-size:18px;padding:8px}
      @media(max-width:520px){.pwa-install-banner{left:8px;right:8px;bottom:8px;padding:10px;gap:9px}.pwa-install-icon{width:42px;height:42px;flex-basis:42px}.pwa-install-copy strong{font-size:13px}.pwa-install-copy span{font-size:10.5px}.pwa-install-btn.primary{padding:9px 10px;font-size:12px}}
    `;
    document.head.appendChild(s);
  }

  function shouldShow() {
    if (isStandalone()) return false;
    if (localStorage.getItem(installedKey) === '1') return false;
    if (localStorage.getItem(dismissKey) === '1') return false;
    return true;
  }

  function removeBanner() {
    document.getElementById('pwaInstallBanner')?.remove();
  }

  function show(mode) {
    if (!shouldShow() || document.getElementById('pwaInstallBanner')) return;
    styles();
    const b = document.createElement('div');
    b.id = 'pwaInstallBanner';
    b.className = 'pwa-install-banner';

    let buttonText = cfg.button;
    let help = '';
    if (mode === 'ios') {
      buttonText = 'كيفية التثبيت';
      help = 'Safari: اضغط مشاركة ↗ ثم «إضافة إلى الشاشة الرئيسية».';
    } else if (mode === 'android-manual') {
      buttonText = 'طريقة التثبيت';
      help = 'من Chrome: افتح القائمة ⋮ ثم اختر «تثبيت التطبيق» أو «إضافة إلى الشاشة الرئيسية». لا تحتاج إلى تنزيل APK.';
    } else if (mode === 'in-app') {
      buttonText = 'فتح في المتصفح';
      help = 'افتح الرابط في Chrome أو Safari ثم اضغط «تثبيت التطبيق» لتثبيت Ordarat كـPWA آمن.';
    }

    b.innerHTML = `<img class="pwa-install-icon" src="${cfg.icon}" alt=""><div class="pwa-install-copy"><strong>${cfg.title}</strong><span>${cfg.text}</span>${help ? `<div class="pwa-install-help">${help}</div>` : ''}</div><div class="pwa-install-actions"><button class="pwa-install-btn primary" id="pwaInstallAction">${buttonText}</button><button class="pwa-install-btn close" id="pwaInstallClose" aria-label="إغلاق">×</button></div>`;
    document.body.appendChild(b);

    b.querySelector('#pwaInstallClose').onclick = () => {
      b.remove();
      localStorage.setItem(dismissKey, '1');
    };

    b.querySelector('#pwaInstallAction').onclick = async () => {
      if (deferredPrompt) {
        deferredPrompt.prompt();
        try {
          const result = await deferredPrompt.userChoice;
          if (result?.outcome === 'accepted') localStorage.setItem(installedKey, '1');
        } catch (_) {}
        deferredPrompt = null;
        removeBanner();
        return;
      }

      if (mode === 'ios') {
        alert('على iPhone: اضغط زر المشاركة ↗ ثم اختر «إضافة إلى الشاشة الرئيسية».');
        return;
      }

      if (mode === 'in-app') {
        const opened = window.open(location.href, '_blank', 'noopener,noreferrer');
        if (!opened) alert('افتح قائمة المتصفح واختر «فتح في Chrome» أو «فتح في Safari»، ثم اختر «تثبيت التطبيق».');
        return;
      }

      alert('على Android: افتح قائمة Chrome ⋮ ثم اختر «تثبيت التطبيق» أو «إضافة إلى الشاشة الرئيسية». لا تقم بتنزيل APK.');
    };
  }

  window.addEventListener('beforeinstallprompt', e => {
    e.preventDefault();
    deferredPrompt = e;
    setTimeout(() => show('native'), 450);
  });

  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    localStorage.setItem(installedKey, '1');
    removeBanner();
  });

  // Native prompt is preferred. Manual instructions are only a fallback when
  // the browser does not expose beforeinstallprompt (e.g. iOS or some browsers).
  setTimeout(() => {
    if (!shouldShow() || deferredPrompt) return;
    if (isIOS) {
      show('ios');
    } else if (isInAppBrowser) {
      show('in-app');
    } else if (isAndroid) {
      show('android-manual');
    }
  }, 1800);

  // If the page is opened in standalone mode after an update, never show install UI.
  if (isStandalone()) {
    localStorage.setItem(installedKey, '1');
  }

  const splash = document.getElementById('pwaSplash');
  if (splash) {
    if (isStandalone()) {
      setTimeout(() => {
        splash.classList.add('hide');
        setTimeout(() => splash.remove(), 420);
      }, 900);
    } else {
      splash.remove();
    }
  }
})();
