(() => {
  'use strict';
  const $ = (s, r=document) => r.querySelector(s);
  const $$ = (s, r=document) => [...r.querySelectorAll(s)];
  const body = document.body;
  const api = body.dataset.api || 'api.php';
  const csrf = body.dataset.csrf || '';
  const data = window.ORDARAT_DATA || {menu:[],settings:{}};
  const settings = data.settings || {};
  const branches = Array.isArray(data.branches) ? data.branches : [];
  let selectedBranchId = Number(branches[0]?.id || 0);
  let branchZones = [];
  let branchHasZones = false;
  let selectedZoneId = 0;
  let locationMap = null, locationMarker = null, locationPickerContext = null, locationCandidate = null, locationMapBranchId = 0, locationMapZones = [], locationMapLayers = [];
  let locationMapLastGeocodeAt = 0;
  const currency = settings.currency || 'ج.م';
  const menuMap = new Map((data.menu || []).map(i => [Number(i.id), i]));
  const storageKey = 'ordarat_cart_v1';
  let cart = [];
  let coupon = null;
  let currentItem = null;
  let currentQty = 1;

  try { cart = JSON.parse(localStorage.getItem(storageKey) || '[]'); if (!Array.isArray(cart)) cart=[]; } catch { cart=[]; }
  const fmt = n => Number(n || 0).toFixed(2).replace(/\.00$/,'').replace(/(\.\d)0$/,'$1');
  const esc = s => String(s ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
  const save = () => { localStorage.setItem(storageKey, JSON.stringify(cart)); renderCart(); };
  const subtotal = () => cart.reduce((sum, x) => sum + Number(x.line_total || 0), 0);
  const discount = () => coupon ? Math.min(subtotal(), Math.round((subtotal() * Number(coupon.discount_percent || 0) / 100) * 100) / 100) : 0;
  const selectedBranch = () => branches.find(b => Number(b.id) === Number(selectedBranchId)) || branches[0] || null;
  const delivery = type => type === 'delivery' ? (branchHasZones ? Number(branchZones.find(z => Number(z.id) === Number(selectedZoneId))?.delivery_fee || 0) : Number(selectedBranch()?.delivery_fee || 0)) : 0;
  const total = type => Math.max(0, subtotal() - discount() + delivery(type));
  const count = () => cart.reduce((sum,x)=>sum+Number(x.quantity||0),0);

  function show(el){ if(el) el.classList.remove('hidden'); }
  function hide(el){ if(el) el.classList.add('hidden'); }
  function closePanels(){
    hide($('#cartDrawer')); hide($('#customizeModal')); hide($('#itemDetailsModal')); hide($('#checkoutModal')); hide($('#trackModal')); hide($('#accountModal')); hide($('#customerOrderDetailModal')); hide($('#locationPickerModal')); hide($('#overlay'));
    document.body.classList.remove('panel-open');
    document.body.style.overflow='';
  }
  function openPanel(el, withOverlay=true){
    closePanels(); show(el); if(withOverlay) show($('#overlay')); document.body.classList.add('panel-open');
    // Keep the modal itself responsible for scrolling on mobile; this avoids iOS nested-scroll locking.
    requestAnimationFrame(()=>{ const scroller=el?.querySelector('.modal-body'); if(scroller) scroller.scrollTop=0; });
  }

  $$('[data-close-panel]').forEach(b=>b.addEventListener('click', closePanels));
  document.addEventListener('keydown',e=>{if(e.key==='Escape')closePanels();});
  $('#overlay')?.addEventListener('click', closePanels);
  $$('[data-open-cart]').forEach(b=>b.addEventListener('click',()=>openPanel($('#cartDrawer'))));
  $$('[data-open-track]').forEach(b=>b.addEventListener('click',()=>openPanel($('#trackModal'))));

  function renderCart(){
    $$('[data-cart-count]').forEach(el=>el.textContent=String(count()));
    const root=$('#cartItems'), totals=$('#cartTotals');
    if(!root||!totals) return;
    if(!cart.length){
      root.innerHTML='<div class="cart-empty"><div><div style="font-size:46px">🛒</div><b>السلة فارغة حالياً</b><div style="font-size:11px;margin-top:5px">ابدأ بإضافة أصناف من المنيو</div></div></div>';
    } else {
      root.innerHTML=cart.map((x,idx)=>{
        const extras=[];
        if(x.size_name) extras.push(x.size_name);
        if(x.addons?.length) extras.push(x.addons.map(a=>a.name).join(' + '));
        if(x.notes) extras.push('ملاحظة: '+x.notes);
        return `<div class="cart-item">
          <img src="${esc(x.image || '')}" alt="">
          <div><h4>${esc(x.name)}</h4><small>${esc(extras.join(' • '))}</small><b>${fmt(x.line_total)} ${esc(currency)}</b></div>
          <div class="cart-actions"><button class="cart-remove" type="button" data-cart-remove="${idx}" aria-label="حذف ${esc(x.name)}" title="حذف الصنف">🗑️</button><div class="qty"><button data-cart-plus="${idx}">+</button><span>${x.quantity}</span><button data-cart-minus="${idx}">−</button></div></div>
        </div>`;
      }).join('');
      $$('[data-cart-plus]',root).forEach(b=>b.onclick=()=>changeQty(Number(b.dataset.cartPlus),1));
      $$('[data-cart-minus]',root).forEach(b=>b.onclick=()=>changeQty(Number(b.dataset.cartMinus),-1));
      $$('[data-cart-remove]',root).forEach(b=>b.onclick=()=>removeItem(Number(b.dataset.cartRemove)));
    }
    const sub=subtotal(), disc=discount();
    const couponRemoveBtn=$('#removeCouponBtn');
    if(couponRemoveBtn) couponRemoveBtn.classList.toggle('hidden', !coupon);
    totals.innerHTML=`<div class="total-row"><span>المجموع الفرعي</span><b>${fmt(sub)} ${esc(currency)}</b></div>
      ${disc>0?`<div class="total-row discount"><span>الخصم (${esc(coupon.code)})</span><b>- ${fmt(disc)} ${esc(currency)}</b></div>`:''}
      <div class="total-row"><span>رسوم التوصيل</span><span>تُحسب حسب طريقة الاستلام</span></div>
      <div class="total-row grand"><span>الإجمالي قبل اختيار الاستلام</span><b>${fmt(Math.max(0,sub-disc))} ${esc(currency)}</b></div>`;
    const checkout=$('#checkoutBtn');
    if(checkout) checkout.disabled=!cart.length || !settings.is_open || !settings.accepting_orders;
  }
  function removeItem(index){
    if(index<0 || index>=cart.length) return;
    cart.splice(index,1);
    if(!cart.length) coupon=null;
    save();
  }

  function changeQty(index,delta){
    const x=cart[index]; if(!x) return;
    x.quantity=Math.max(0,Number(x.quantity)+delta);
    if(x.quantity<=0) cart.splice(index,1); else x.line_total=Number(x.unit_price)*x.quantity;
    if(!cart.length) coupon=null;
    save();
  }

  function updateCheckoutSelectedLocation(zoneName='', lat=null, lng=null, zoneId=0){
    const box=$('#checkoutSelectedLocation'), name=$('#checkoutSelectedZoneName'), fee=$('#checkoutSelectedZoneFee');
    const zone=branchZones.find(z=>Number(z.id)===Number(zoneId||selectedZoneId));
    const resolvedName=zoneName || (zone ? `${zone.district?zone.district+' — ':''}${zone.sub_district}` : '');
    if(box) box.classList.toggle('hidden', !(lat!==null && lng!==null));
    if(name) name.textContent=resolvedName || 'تم تحديد موقعك';
    if(fee) fee.textContent=zone ? `رسوم التوصيل: ${fmt(zone.delivery_fee)} ${currency}` : (lat!==null ? 'سيتم التحقق من رسوم التوصيل عند التأكيد.' : '');
  }
  function updateCustomerAddressSelectedLocation(zoneName='', zoneId=0, lat=null, lng=null){
    const box=$('#customerAddressSelectedLocation'), name=$('#customerAddressSelectedZone'), fee=$('#customerAddressSelectedFee');
    const zone=branchZones.find(z=>Number(z.id)===Number(zoneId||0)) || locationMapZones.find(z=>Number(z.id)===Number(zoneId||0));
    const resolvedName=zoneName || (zone ? `${zone.district?zone.district+' — ':''}${zone.sub_district}` : '');
    if(box) box.classList.toggle('hidden', !(lat!==null && lng!==null && lat!=='' && lng!==''));
    if(name) name.textContent=resolvedName || (lat!==null ? 'تم تحديد الموقع' : 'لم يتم تحديد المنطقة');
    if(fee) fee.textContent=zone ? `رسوم التوصيل: ${fmt(zone.delivery_fee)} ${currency}` : '';
  }
  function clearLocationMapLayers(){ locationMapLayers.forEach(layer=>{try{locationMap.removeLayer(layer);}catch(e){}}); locationMapLayers=[]; }
  function renderLocationMapZones(){
    if(!locationMap)return; clearLocationMapLayers();
    (locationMapZones||[]).filter(z=>Array.isArray(z.polygon_json)&&z.polygon_json.length>=3).forEach(z=>{
      const pts=z.polygon_json.map(p=>[Number(p.lat),Number(p.lng)]).filter(p=>Number.isFinite(p[0])&&Number.isFinite(p[1])); if(pts.length<3)return;
      locationMapLayers.push(L.polygon(pts,{color:'#f59e0b',weight:2,fillColor:'#f59e0b',fillOpacity:0.10,interactive:false}).addTo(locationMap));
    });
  }
  async function nominatimSearch(query){
    const now=Date.now(),wait=Math.max(0,1100-(now-locationMapLastGeocodeAt)); if(wait)await new Promise(r=>setTimeout(r,wait)); locationMapLastGeocodeAt=Date.now();
    const res=await fetch('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&accept-language=ar&countrycodes=eg&q='+encodeURIComponent(query+', مصر'),{headers:{'Accept':'application/json'},cache:'no-store'}); if(!res.ok)throw new Error('تعذر البحث عن العنوان.'); const rows=await res.json(); return rows?.[0]||null;
  }
  async function nominatimReverse(lat,lng){
    const now=Date.now(),wait=Math.max(0,1100-(now-locationMapLastGeocodeAt)); if(wait)await new Promise(r=>setTimeout(r,wait)); locationMapLastGeocodeAt=Date.now();
    const res=await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1&accept-language=ar`,{headers:{'Accept':'application/json'},cache:'no-store'}); if(!res.ok)throw new Error('تعذر قراءة العنوان من الخريطة.'); return await res.json();
  }
  async function resolveLocationCandidate(lat,lng){
    if(!Number.isFinite(lat)||!Number.isFinite(lng))return; locationCandidate={lat,lng,address:locationCandidate?.address||'',zoneId:0,zone:null};
    if(locationMarker)locationMarker.setLatLng([lat,lng]); else if(locationMap){locationMarker=L.marker([lat,lng],{draggable:true}).addTo(locationMap);locationMarker.on('dragend',()=>{const p=locationMarker.getLatLng();resolveLocationCandidate(p.lat,p.lng);});}
    if(locationMap)locationMap.setView([lat,lng],Math.max(locationMap.getZoom(),15),{animate:true});
    const status=$('#locationPickerStatus'),summary=$('#locationPickerSummary'); if(status)status.textContent='📍 جاري تحديد المنطقة ورسوم التوصيل...';
    try{
      if(locationMapBranchId){const res=await fetch(`${api}?action=branch_zone_by_point&branch_id=${encodeURIComponent(locationMapBranchId)}&latitude=${encodeURIComponent(lat)}&longitude=${encodeURIComponent(lng)}`,{cache:'no-store',credentials:'same-origin'});const j=await res.json();if(j.ok&&j.found&&j.zone){locationCandidate.zoneId=Number(j.zone.id);locationCandidate.zone=j.zone;}}
      try{const rev=await nominatimReverse(lat,lng);locationCandidate.address=rev?.display_name||'';}catch(e){}
      const zone=locationCandidate.zone,hasZones=Array.isArray(locationMapZones)&&locationMapZones.length>0;
      if(zone){if(status)status.textContent=`✅ ${zone.district?zone.district+' — ':''}${zone.sub_district} • رسوم التوصيل ${fmt(zone.delivery_fee)} ${currency}`;if(summary)summary.innerHTML=`<b>${esc(zone.sub_district)}</b><small>رسوم التوصيل: ${fmt(zone.delivery_fee)} ${esc(currency)}${locationCandidate.address?` • ${esc(locationCandidate.address)}`:''}</small>`;}
      else{if(status)status.textContent=hasZones?'⚠️ الموقع خارج مناطق التوصيل لهذا الفرع.':'📍 تم تحديد الموقع. سيتم استخدام رسوم الفرع الأساسية.';if(summary)summary.innerHTML=`<b>${hasZones?'خارج نطاق التوصيل':'تم تحديد الموقع'}</b><small>${locationCandidate.address?esc(locationCandidate.address):'يمكنك تأكيد الموقع أو تغييره.'}</small>`;}
    }catch(err){if(status)status.textContent=err.message||'تعذر تحديد المنطقة.';}
  }
  async function ensureLocationMap(){
    const el=$('#customerLocationMap');if(!el||!window.L)throw new Error('لم يتم تحميل مكتبة الخريطة. حدّث الصفحة وحاول مرة أخرى.');if(locationMap){setTimeout(()=>locationMap.invalidateSize(),80);return;}
    locationMap=L.map(el,{zoomControl:true,preferCanvas:true}).setView([30.0444,31.2357],11);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>'}).addTo(locationMap);locationMap.on('click',e=>resolveLocationCandidate(e.latlng.lat,e.latlng.lng));setTimeout(()=>locationMap.invalidateSize(),100);
  }
  async function loadLocationPickerZones(branchId){
    locationMapBranchId=Number(branchId||0);if(locationMapBranchId===selectedBranchId&&branchZones.length){locationMapZones=branchZones;renderLocationMapZones();return;}
    try{const res=await fetch(`${api}?action=branch_zones&branch_id=${encodeURIComponent(locationMapBranchId)}`,{cache:'no-store',credentials:'same-origin'});const j=await res.json();locationMapZones=Array.isArray(j.zones)?j.zones:[];}catch(e){locationMapZones=[];}renderLocationMapZones();
  }
  async function openLocationPicker(context,opts={}){
    const modal=$('#locationPickerModal');if(!modal)return;const branchId=context==='address'?Number($('#customerAddressBranch')?.value||0):Number($('#branchSelect')?.value||selectedBranchId||0);if(!branchId){alert('اختر الفرع أولاً.');return;}
    locationPickerContext=context;locationMapBranchId=branchId;locationCandidate=null;show(modal);document.body.classList.add('panel-open');const status=$('#locationPickerStatus'),summary=$('#locationPickerSummary');if(status)status.textContent='جاري تجهيز الخريطة...';if(summary)summary.textContent='لم يتم تحديد موقع بعد.';
    await ensureLocationMap();await loadLocationPickerZones(branchId);const branch=branches.find(b=>Number(b.id)===branchId);let center=null;const existing=context==='checkout'?{lat:$('#checkoutLatitude')?.value,lng:$('#checkoutLongitude')?.value}:{lat:$('#customerAddressLatitude')?.value,lng:$('#customerAddressLongitude')?.value};
    if(existing.lat!==''&&existing.lng!==''&&Number.isFinite(Number(existing.lat))&&Number.isFinite(Number(existing.lng)))center=[Number(existing.lat),Number(existing.lng)];
    if(!center&&branch?.address){try{const f=await nominatimSearch(branch.address);if(f)center=[Number(f.lat),Number(f.lon)];}catch(e){}}
    const hasExistingLocation=existing.lat!==''&&existing.lng!==''&&Number.isFinite(Number(existing.lat))&&Number.isFinite(Number(existing.lng));
    if(center){locationMap.setView(center,15);if(hasExistingLocation)resolveLocationCandidate(center[0],center[1]);else{if(locationMarker){try{locationMap.removeLayer(locationMarker);}catch(e){}locationMarker=null;}if(status)status.textContent='اضغط على الخريطة لتحديد موقعك أو استخدم زر الموقع الحالي.';}}else{if(locationMarker){try{locationMap.removeLayer(locationMarker);}catch(e){}locationMarker=null;}locationMap.setView([30.0444,31.2357],11);if(status)status.textContent='اضغط على الخريطة لتحديد موقعك أو استخدم زر الموقع الحالي.';}
    if(opts.autoLocate)setTimeout(()=>useCurrentLocationForPicker(),120);setTimeout(()=>locationMap.invalidateSize(),120);
  }
  function closeLocationPicker(){hide($('#locationPickerModal'));locationPickerContext=null;locationCandidate=null;if(!$('#checkoutModal')?.classList.contains('hidden')||!$('#accountModal')?.classList.contains('hidden'))document.body.classList.add('panel-open');else document.body.classList.remove('panel-open');}
  function useCurrentLocationForPicker(){const status=$('#locationPickerStatus');if(!navigator.geolocation){if(status)status.textContent='المتصفح لا يدعم تحديد الموقع.';return;}if(!window.isSecureContext&&location.hostname!=='localhost'){if(status)status.textContent='تحديد الموقع يحتاج HTTPS.';return;}if(status)status.textContent='📍 جاري تحديد موقعك الحالي...';navigator.geolocation.getCurrentPosition(pos=>resolveLocationCandidate(Number(pos.coords.latitude),Number(pos.coords.longitude)),err=>{if(status)status.textContent=err.code===1?'اسمح للموقع من إعدادات المتصفح ثم حاول مرة أخرى.':'تعذر تحديد موقعك الآن. يمكنك الضغط على الخريطة يدويًا.';},{enableHighAccuracy:true,timeout:20000,maximumAge:60000});}
  function confirmLocationPicker(){const c=locationCandidate,status=$('#locationPickerStatus');if(!c){if(status)status.textContent='حدد موقعك أولاً على الخريطة.';return;}if(locationMapZones.length&&!c.zone){if(status)status.textContent='الموقع خارج نطاق التوصيل. اختر نقطة داخل إحدى المناطق المرسومة.';return;}const zone=c.zone,zoneId=zone?Number(zone.id):0;if(locationPickerContext==='checkout'){selectedZoneId=zoneId;const hidden=$('#deliveryZoneSelect');if(hidden)hidden.value=zoneId?String(zoneId):'';const lat=$('#checkoutLatitude'),lng=$('#checkoutLongitude'),addr=$('#checkoutAddress');if(lat)lat.value=String(c.lat);if(lng)lng.value=String(c.lng);if(addr&&c.address)addr.value=c.address;updateCheckoutSelectedLocation(zone?.sub_district||'',c.lat,c.lng,zoneId);checkoutSummary();}else if(locationPickerContext==='address'){const z=$('#customerAddressZone'),lat=$('#customerAddressLatitude'),lng=$('#customerAddressLongitude'),addr=$('#customerAddressText');if(z)z.value=zoneId?String(zoneId):'';if(lat)lat.value=String(c.lat);if(lng)lng.value=String(c.lng);if(addr&&c.address)addr.value=c.address;updateCustomerAddressSelectedLocation(zone?.sub_district||'',zoneId,c.lat,c.lng);}closeLocationPicker();}
  $('#openCheckoutLocationPicker')?.addEventListener('click',()=>openLocationPicker('checkout'));$('#changeCheckoutLocation')?.addEventListener('click',()=>openLocationPicker('checkout'));$('#detectCheckoutLocation')?.addEventListener('click',()=>openLocationPicker('checkout',{autoLocate:true}));$('#openAddressLocationPicker')?.addEventListener('click',()=>openLocationPicker('address'));$('#changeAddressLocation')?.addEventListener('click',()=>openLocationPicker('address'));$('#locationMapUseCurrent')?.addEventListener('click',useCurrentLocationForPicker);$('#confirmLocationPicker')?.addEventListener('click',confirmLocationPicker);
  $('#locationMapSearchBtn')?.addEventListener('click',async()=>{const q=($('#locationMapSearch')?.value||'').trim();if(!q)return;const status=$('#locationPickerStatus');if(status)status.textContent='🔎 جاري البحث...';try{const f=await nominatimSearch(q);if(!f)throw new Error('لم يتم العثور على العنوان.');resolveLocationCandidate(Number(f.lat),Number(f.lon));}catch(e){if(status)status.textContent=e.message||'تعذر البحث.';}});$('#locationMapSearch')?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();$('#locationMapSearchBtn')?.click();}});$('#locationPickerModal [data-close-panel]')?.addEventListener('click',e=>{e.preventDefault();closeLocationPicker();});

  function setupHeroOfferSlider(){
    const slider=document.getElementById('heroOfferSlider');
    if(!slider) return;
    const slides=Array.from(slider.querySelectorAll('.hero-offer-slide'));
    const dots=Array.from(slider.querySelectorAll('.hero-offer-dot'));
    const prev=slider.querySelector('.hero-offer-prev');
    const next=slider.querySelector('.hero-offer-next');
    const fallback='https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=1200';
    slider.querySelectorAll('[data-offer-image]').forEach(img=>{
      img.addEventListener('error',()=>{
        if(img.dataset.fallbackApplied==='1') return;
        img.dataset.fallbackApplied='1';
        img.src=fallback;
      },{once:true});
    });
    if(slides.length===0) return;
    let index=0, timer=null;
    const render=(nextIndex)=>{
      index=(nextIndex+slides.length)%slides.length;
      slides.forEach((slide,i)=>slide.classList.toggle('active',i===index));
      dots.forEach((dot,i)=>dot.classList.toggle('active',i===index));
    };
    const stop=()=>{if(timer){clearInterval(timer);timer=null;}};
    const start=()=>{stop();if(slides.length>1) timer=setInterval(()=>render(index+1),5500);};
    render(0);
    if(slides.length>1){
      prev?.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();render(index-1);start();});
      next?.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();render(index+1);start();});
      dots.forEach(dot=>dot.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();render(Number(dot.dataset.slide)||0);start();}));
      slider.addEventListener('mouseenter',stop);
      slider.addEventListener('mouseleave',start);
      let touchX=0;
      slider.addEventListener('touchstart',e=>{touchX=e.changedTouches?.[0]?.clientX||0;stop();},{passive:true});
      slider.addEventListener('touchend',e=>{
        const x=e.changedTouches?.[0]?.clientX||touchX;
        const delta=x-touchX;
        if(Math.abs(delta)>45) render(delta>0?index-1:index+1);
        start();
      },{passive:true});
      start();
    }
  }

function setupFilters(){
    let cat='all';
    let page=1;
    const search=$('#menuSearch');
    const grid=$('#menuGrid');
    const pagination=$('#menuPagination');
    const strip=$('#categoryStrip');
    const prev=$('#categoryPrev');
    const next=$('#categoryNext');
    const cards=$$('.menu-card', grid);

    const pageSize=()=>window.matchMedia('(max-width: 640px)').matches ? 6 : 9;
    const getFilteredCards=()=>{
      const q=(search?.value||'').trim().toLowerCase();
      return cards.filter(card=>{
        const okCat=cat==='all'||card.dataset.category===cat;
        const okQ=!q||(card.dataset.search||'').toLowerCase().includes(q);
        return okCat&&okQ;
      });
    };

    const renderPagination=(total,pages)=>{
      if(!pagination) return;
      if(pages<=1){ pagination.innerHTML=''; pagination.classList.add('hidden'); return; }
      pagination.classList.remove('hidden');
      const buttons=[];
      buttons.push(`<button type="button" class="page-btn page-arrow" data-page="${Math.max(1,page-1)}" ${page===1?'disabled':''} aria-label="السابق">‹</button>`);
      const windowSize=5;
      let from=Math.max(1,page-2), to=Math.min(pages,from+windowSize-1);
      from=Math.max(1,to-windowSize+1);
      if(from>1) buttons.push(`<button type="button" class="page-btn" data-page="1">1</button>${from>2?'<span class="page-gap">…</span>':''}`);
      for(let i=from;i<=to;i++) buttons.push(`<button type="button" class="page-btn ${i===page?'active':''}" data-page="${i}">${i}</button>`);
      if(to<pages) buttons.push(`${to<pages-1?'<span class="page-gap">…</span>':''}<button type="button" class="page-btn" data-page="${pages}">${pages}</button>`);
      buttons.push(`<button type="button" class="page-btn page-arrow" data-page="${Math.min(pages,page+1)}" ${page===pages?'disabled':''} aria-label="التالي">›</button>`);
      pagination.innerHTML=buttons.join('');
      $$('[data-page]',pagination).forEach(btn=>btn.addEventListener('click',()=>{
        if(btn.disabled) return;
        page=Math.min(pages,Math.max(1,Number(btn.dataset.page)||1));
        render();
        requestAnimationFrame(()=>grid?.scrollIntoView({behavior:'smooth',block:'start'}));
      }));
    };

    const render=()=>{
      const filtered=getFilteredCards();
      const size=pageSize();
      const pages=Math.max(1,Math.ceil(filtered.length/size));
      if(page>pages) page=pages;
      const start=(page-1)*size;
      const visible=new Set(filtered.slice(start,start+size));
      cards.forEach(card=>card.classList.toggle('page-hidden',!visible.has(card)));
      $('#resultCount').textContent=`${filtered.length} صنف`;
      $('#emptyResults').classList.toggle('hidden',filtered.length!==0);
      renderPagination(filtered.length,pages);
    };

    search?.addEventListener('input',()=>{page=1;render();});
    $$('.category-chip').forEach(btn=>btn.addEventListener('click',()=>{
      $$('.category-chip').forEach(x=>x.classList.remove('active'));
      btn.classList.add('active');
      cat=btn.dataset.category||'all';
      page=1;
      render();
    }));

    // Category carousel (RTL-safe):
    // Do NOT rely on scrollLeft/scrollBy direction because browsers expose RTL
    // scrollLeft differently (Chrome/Safari/Firefox). Instead, use the actual
    // visual position of each chip and scroll the next/previous chip into view.
    const getCategoryChips=()=>strip ? $$('.category-chip',strip) : [];

    const updateCategoryArrows=()=>{
      if(!strip||!prev||!next) return;
      const chips=getCategoryChips();
      const sr=strip.getBoundingClientRect();
      const visible=chips.filter(ch=>{
        const r=ch.getBoundingClientRect();
        return r.right > sr.left+2 && r.left < sr.right-2;
      });
      if(!chips.length || !visible.length){
        prev.disabled=true; next.disabled=true; return;
      }
      const first=chips.indexOf(visible[0]);
      const last=chips.indexOf(visible[visible.length-1]);

      // Visual left arrow: reveal the chip immediately to the left.
      // Visual right arrow: reveal the chip immediately to the right.
      const leftCandidate=chips.slice(0,first).reverse()[0] || null;
      const rightCandidate=chips.slice(last+1)[0] || null;
      prev.disabled=!leftCandidate;
      next.disabled=!rightCandidate;
    };

    const moveCategory=(visualDirection)=>{
      if(!strip) return;
      const chips=getCategoryChips();
      if(!chips.length) return;

      const sr=strip.getBoundingClientRect();
      const visible=chips.filter(ch=>{
        const r=ch.getBoundingClientRect();
        return r.right > sr.left+2 && r.left < sr.right-2;
      });
      if(!visible.length) return;

      const first=chips.indexOf(visible[0]);
      const last=chips.indexOf(visible[visible.length-1]);
      let target=null;

      if(visualDirection==='left'){
        target=chips[first-1] || null;
      }else{
        target=chips[last+1] || null;
      }

      if(!target) return;
      target.scrollIntoView({behavior:'smooth',block:'nearest',inline:'nearest'});
      setTimeout(updateCategoryArrows,350);
    };

    prev?.addEventListener('click',(e)=>{
      e.preventDefault();
      e.stopPropagation();
      moveCategory('left');
    });
    next?.addEventListener('click',(e)=>{
      e.preventDefault();
      e.stopPropagation();
      moveCategory('right');
    });

    strip?.addEventListener('scroll',updateCategoryArrows,{passive:true});
    window.addEventListener('resize',()=>{ page=1; render(); requestAnimationFrame(updateCategoryArrows); },{passive:true});

    render();
    requestAnimationFrame(updateCategoryArrows);
  }

  function itemBaseUnit(item,sizeId,addonIds){
    const size=(item.sizes||[]).find(s=>Number(s.id)===Number(sizeId));
    let unit=size?Number(size.price):Number(item.base_price);
    const chosen=(item.addons||[]).filter(a=>addonIds.includes(Number(a.id)));
    chosen.forEach(a=>unit+=Number(a.price));
    return {size,chosen,unit};
  }

  function openItemDetails(id){
    const item=menuMap.get(Number(id));
    if(!item) return;
    const sizes=item.sizes||[];
    const adds=item.addons||[];
    const minPrice=sizes.length ? Math.min(...sizes.map(s=>Number(s.price)||0)) : Number(item.base_price||0);
    const image=item.image_path || 'https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=1000';
    $('#itemDetailsTitle').textContent=item.name;
    $('#itemDetailsBody').innerHTML=`
      <div class="item-details-hero"><img src="${esc(image)}" alt="${esc(item.name)}" data-details-image></div>
      <div class="item-details-content">
        <div class="item-details-badges">
          ${item.is_popular?'<span class="badge hot">🔥 الأكثر طلباً</span>':''}
          ${item.is_new?'<span class="badge new">جديد</span>':''}
          ${item.is_spicy?'<span class="badge spicy">🌶️ حار</span>':''}
        </div>
        <h3>${esc(item.name)}</h3>
        ${item.description?`<p class="item-details-description">${esc(item.description)}</p>`:''}
        <div class="item-details-price">من ${fmt(minPrice)} ${esc(currency)}</div>
        ${sizes.length?`<section class="item-details-section"><h4>الأحجام والأسعار</h4><div class="details-list">${sizes.map(s=>`<div><span>${esc(s.name)}</span><b>${fmt(s.price)} ${esc(currency)}</b></div>`).join('')}</div></section>`:''}
        ${adds.length?`<section class="item-details-section"><h4>الإضافات المتاحة</h4><div class="details-addon-list">${adds.map(a=>`<span>${esc(a.name)} <b>+${fmt(a.price)} ${esc(currency)}</b></span>`).join('')}</div></section>`:''}
      </div>`;
    const detailsImg=$('#itemDetailsBody [data-details-image]');
    detailsImg?.addEventListener('error',()=>{
      if(detailsImg.dataset.fallbackApplied==='1') return;
      detailsImg.dataset.fallbackApplied='1';
      detailsImg.src='https://images.unsplash.com/photo-1504674900247-0877df9cc836?auto=format&fit=crop&q=80&w=1000';
    });
    $('#itemDetailsPrice').textContent=`(${fmt(minPrice)} ${currency})`;
    const orderBtn=$('#itemDetailsOrderBtn');
    if(orderBtn) orderBtn.onclick=()=>{closePanels();openCustomize(item.id);};
    openPanel($('#itemDetailsModal'));
  }

  function openCustomize(id){
    const item=menuMap.get(Number(id)); if(!item) return;
    currentItem=item; currentQty=1;
    $('#customizeTitle').textContent=item.name;
    const sizes=item.sizes||[], adds=item.addons||[];
    $('#customizeBody').innerHTML=`
      <div style="display:flex;gap:12px;align-items:center;margin-bottom:14px"><img src="${esc(item.image_path||'')}" style="width:84px;height:84px;object-fit:cover;border-radius:16px"><div><b>${esc(item.name)}</b><div style="font-size:10px;color:#64748b;margin-top:4px">${esc(item.description||'')}</div></div></div>
      ${sizes.length?`<div style="margin-bottom:14px"><b style="font-size:12px">اختر الحجم</b><div class="option-list" style="margin-top:7px">${sizes.map((s,i)=>`<div class="option"><label><input type="radio" name="size" value="${s.id}" ${i===0?'checked':''}> <span>${esc(s.name)}</span></label><b>${fmt(s.price)} ${esc(currency)}</b></div>`).join('')}</div></div>`:''}
      ${adds.length?`<div style="margin-bottom:14px"><b style="font-size:12px">إضافات اختيارية</b><div class="option-list" style="margin-top:7px">${adds.map(a=>`<div class="option"><label><input type="checkbox" name="addon" value="${a.id}"> <span>${esc(a.name)}</span></label><b>+ ${fmt(a.price)} ${esc(currency)}</b></div>`).join('')}</div></div>`:''}
      <div><b style="font-size:12px">الكمية</b><div class="qty-inline"><button type="button" id="qtyMinus">−</button><strong id="customQty">1</strong><button type="button" id="qtyPlus">+</button></div></div>
      <div><b style="font-size:12px">ملاحظات التحضير</b><textarea class="notes-area" id="customNotes" placeholder="مثال: صوص زيادة أو بدون شطة"></textarea></div>`;
    const updatePrice=()=>{
      const sizeId=Number($('input[name="size"]:checked',$('#customizeBody'))?.value||0);
      const addonIds=$$('input[name="addon"]:checked',$('#customizeBody')).map(x=>Number(x.value));
      const {unit}=itemBaseUnit(item,sizeId,addonIds);
      $('#customizeTotal').textContent=`(${fmt(unit*currentQty)} ${currency})`;
    };
    $('#qtyMinus').onclick=()=>{currentQty=Math.max(1,currentQty-1);$('#customQty').textContent=currentQty;updatePrice();};
    $('#qtyPlus').onclick=()=>{currentQty=Math.min(99,currentQty+1);$('#customQty').textContent=currentQty;updatePrice();};
    $$('input',$('#customizeBody')).forEach(i=>i.addEventListener('change',updatePrice));
    updatePrice(); openPanel($('#customizeModal'));
  }
  $$('[data-customize]').forEach(b=>b.addEventListener('click',()=>openCustomize(b.dataset.customize)));
  document.addEventListener('click',e=>{
    const card=e.target.closest?.('[data-item-details]');
    if(!card) return;
    if(e.target.closest('button,a,input,textarea,select,[data-customize]')) return;
    openItemDetails(card.dataset.itemDetails);
  });
  document.addEventListener('keydown',e=>{
    if(e.key!=='Enter' && e.key!==' ') return;
    const card=e.target.closest?.('[data-item-details]');
    if(!card || e.target!==card) return;
    e.preventDefault();
    openItemDetails(card.dataset.itemDetails);
  });

  $('#addCustomizedBtn')?.addEventListener('click',()=>{
    if(!currentItem) return;
    const root=$('#customizeBody');
    const sizeId=Number($('input[name="size"]:checked',root)?.value||0);
    const addonIds=$$('input[name="addon"]:checked',root).map(x=>Number(x.value));
    const notes=($('#customNotes')?.value||'').trim();
    const {size,chosen,unit}=itemBaseUnit(currentItem,sizeId,addonIds);
    const key=[currentItem.id,size?.id||0,...addonIds.sort((a,b)=>a-b)].join('-');
    const existing=cart.find(x=>x.key===key);
    if(existing){existing.quantity+=currentQty;existing.line_total=existing.unit_price*existing.quantity;if(notes)existing.notes=notes;}
    else cart.push({key,item_id:Number(currentItem.id),name:currentItem.name,image:currentItem.image_path,size_id:size?Number(size.id):0,size_name:size?.name||'',addon_ids:addonIds,addons:chosen.map(a=>({id:Number(a.id),name:a.name,price:Number(a.price)})),quantity:currentQty,notes,unit_price:unit,line_total:unit*currentQty});
    save(); closePanels(); openPanel($('#cartDrawer'));
  });

  $('#applyCouponBtn')?.addEventListener('click',async()=>{
    const code=($('#couponInput')?.value||'').trim(); const msg=$('#couponMessage');
    if(!code){msg.textContent='أدخل كود الخصم.';msg.className='bad';return;}
    try{
      const res=await fetch(`${api}?action=apply_coupon`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,code,subtotal:subtotal(),phone:($('#checkoutForm input[name=\"phone\"]')?.value||'').trim()})});
      const j=await res.json();
      if(!j.ok) throw new Error(j.message||'تعذر تطبيق الكوبون');
      coupon=j.coupon; msg.textContent=j.message; msg.className='good';
      const removeBtn=$('#removeCouponBtn'); if(removeBtn) removeBtn.classList.remove('hidden');
      renderCart();
    }catch(err){coupon=null;msg.textContent=err.message;msg.className='bad';const removeBtn=$('#removeCouponBtn');if(removeBtn)removeBtn.classList.add('hidden');renderCart();}
  });

  $('#removeCouponBtn')?.addEventListener('click',()=>{
    coupon=null;
    const input=$('#couponInput'); if(input) input.value='';
    const msg=$('#couponMessage'); if(msg){msg.textContent='تم حذف كود الخصم.';msg.className='good';}
    const removeBtn=$('#removeCouponBtn'); if(removeBtn) removeBtn.classList.add('hidden');
    renderCart();
  });

  async function loadBranchZones(branchId){
    const help=$('#deliveryZoneHelp');
    branchZones=[]; branchHasZones=false; selectedZoneId=0;
    const hiddenZone=$('#deliveryZoneSelect');
    if(hiddenZone) hiddenZone.value='';
    updateCheckoutSelectedLocation();
    try{
      const res=await fetch(`${api}?action=branch_zones&branch_id=${encodeURIComponent(branchId)}`,{cache:'no-store',credentials:'same-origin'});
      const j=await res.json();
      if(!j.ok) throw new Error(j.message||'تعذر تحميل مناطق الفرع');
      branchZones=Array.isArray(j.zones)?j.zones:[];
      branchHasZones=!!j.has_zones;
      if(help) help.textContent=branchHasZones ? 'حدد موقع التوصيل على الخريطة وسيتم التعرف على المنطقة ورسومها تلقائيًا.' : `لا توجد مناطق مرسومة لهذا الفرع. رسوم التوصيل الأساسية: ${fmt(j.fallback_fee||0)} ${currency}`;
    }catch(err){
      branchZones=[]; branchHasZones=false;
      if(help) help.textContent='تعذر تحميل مناطق الفرع الآن. يمكنك تحديد موقعك وسيتم التحقق منه عند تسجيل الطلب.';
    }
    if(locationMap && locationMapBranchId===Number(branchId)) renderLocationMapZones();
    checkoutSummary();
  }

  function checkoutSummary(){
    const type=$('input[name="order_type"]:checked',$('#checkoutForm'))?.value||'delivery';
    $('#checkoutSummary').innerHTML=`<div class="total-row"><span>المجموع الفرعي</span><b>${fmt(subtotal())} ${esc(currency)}</b></div>${discount()>0?`<div class="total-row discount"><span>الخصم</span><b>- ${fmt(discount())} ${esc(currency)}</b></div>`:''}<div class="total-row"><span>التوصيل</span><b>${fmt(delivery(type))} ${esc(currency)}</b></div><div class="total-row grand"><span>الإجمالي</span><b>${fmt(total(type))} ${esc(currency)}</b></div>`;
    $$('[data-delivery-field]').forEach(el=>el.classList.toggle('hidden',type!=='delivery'));
    const address=$('input[name="address"]',$('#checkoutForm')); if(address) address.required=type==='delivery';
    const zone=$('#deliveryZoneSelect'); if(zone) zone.required=type==='delivery' && branchHasZones;
  }
  async function openCheckoutForAuthenticatedCustomer(){
    if(!cart.length) return;
    if(!customerStateLoaded){ await loadCustomerState(false); }
    if(!currentCustomer){
      pendingCheckoutAfterLogin=true;
      closePanels();
      switchAccountView(false);
      openPanel($('#accountModal'));
      accountMessage('لإتمام الطلب، يجب إنشاء حساب أو تسجيل الدخول أولاً.');
      return;
    }
    applyCustomerToCheckout();
    closePanels();
    await loadBranchZones(selectedBranchId);
    applyCustomerToCheckout();
    checkoutSummary();
    openPanel($('#checkoutModal'));
    requestAnimationFrame(()=>{const body=$('#checkoutModal .modal-body'); if(body) body.scrollTop=0;});
  }
  async function detectCheckoutLocation(){ await openLocationPicker('checkout', {autoLocate:true}); }

  $('#checkoutBtn')?.addEventListener('click',()=>{openCheckoutForAuthenticatedCustomer();});
  $$('input[name="order_type"]',$('#checkoutForm')).forEach(r=>r.addEventListener('change',checkoutSummary));
  $('#branchSelect')?.addEventListener('change',e=>{selectedBranchId=Number(e.target.value||0);selectedZoneId=0;loadBranchZones(selectedBranchId);const lat=$('#checkoutLatitude'),lng=$('#checkoutLongitude');if(lat)lat.value='';if(lng)lng.value='';updateCheckoutSelectedLocation();});
  $('#detectCheckoutLocation')?.addEventListener('click',detectCheckoutLocation);
  $('#deliveryZoneSelect')?.addEventListener('change',e=>{selectedZoneId=Number(e.target.value||0);checkoutSummary();});

  $('#checkoutForm')?.addEventListener('submit',async e=>{
    e.preventDefault();
    const form=e.currentTarget, btn=$('#placeOrderBtn'), err=$('#checkoutError');
    err.classList.add('hidden'); btn.disabled=true; btn.textContent='جاري تسجيل الطلب...';
    const fd=new FormData(form), type=fd.get('order_type')||'delivery', branchId=Number(fd.get('branch_id')||selectedBranchId||0);
    try{
      if(!branchId) throw new Error('اختر الفرع أولاً.');
      if(type==='delivery' && branchHasZones && !selectedZoneId && !($('#checkoutLatitude')?.value&&$('#checkoutLongitude')?.value)) throw new Error('حدد موقعك على الخريطة أو اختر منطقة التوصيل أولاً.');
      const payload={csrf,branch_id:branchId,zone_id:selectedZoneId||0,order_type:type,payment_method:(fd.get('payment_method')||'cash'),coupon_code:coupon?.code||'',customer:{name:fd.get('name'),phone:fd.get('phone'),address:fd.get('address'),building_floor:fd.get('building_floor'),notes:fd.get('notes'),latitude:fd.get('latitude')||null,longitude:fd.get('longitude')||null},cart:cart.map(x=>({item_id:x.item_id,size_id:x.size_id||null,addon_ids:x.addon_ids||[],quantity:x.quantity,notes:x.notes||''}))};
      const res=await fetch(`${api}?action=place_order`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});
      const j=await res.json();
      if(!j.ok) throw new Error(j.message||'تعذر تسجيل الطلب');
      const selectedPayment=fd.get('payment_method')||'cash';
      cart=[];coupon=null;save();form.reset();closePanels();
      if(selectedPayment==='card' && j.payment && j.payment.session_id){
        if(typeof GeideaCheckout==='undefined') throw new Error('بوابة Geidea غير متاحة حاليًا. حاول مرة أخرى.');
        const onSuccess=async info=>{
          renderTrackedOrder(j.order,j.whatsapp_url,j.status_label,true);
          openPanel($('#trackModal'));
          const msg=$('#trackResult');
          if(msg) msg.insertAdjacentHTML('afterbegin','<div class="payment-success-note">✅ تم إرسال نتيجة الدفع بنجاح. جاري تأكيد العملية من السيرفر.</div>');
          setTimeout(()=>loadCustomerState(false),1200);
        };
        const onError=info=>{
          renderTrackedOrder(j.order,j.whatsapp_url,'في انتظار الدفع',true);
          openPanel($('#trackModal'));
          const msg=$('#trackResult');
          if(msg) msg.insertAdjacentHTML('afterbegin','<div class="payment-error-note">⚠️ لم تكتمل عملية الدفع. الطلب محفوظ ويمكنك المحاولة مرة أخرى.</div>');
        };
        const onCancel=info=>{
          renderTrackedOrder(j.order,j.whatsapp_url,'في انتظار الدفع',true);
          openPanel($('#trackModal'));
          const msg=$('#trackResult');
          if(msg) msg.insertAdjacentHTML('afterbegin','<div class="payment-error-note">⚠️ تم إلغاء عملية الدفع. الطلب محفوظ ويمكنك إعادة المحاولة.</div>');
        };
        const payment=new GeideaCheckout(onSuccess,onError,onCancel);
        payment.startPayment(j.payment.session_id);
      } else if(j.whatsapp_url){
        window.location.assign(j.whatsapp_url);
      } else {
        renderTrackedOrder(j.order,j.whatsapp_url,j.status_label,true);
        openPanel($('#trackModal'));
      }
    }catch(ex){err.textContent=ex.message;err.classList.remove('hidden');}
    finally{btn.disabled=false;btn.textContent='تأكيد وتسجيل الطلب';checkoutSummary();}
  });

  function statusIndex(status){return {pending:0,preparing:1,delivering:2,completed:3}[status] ?? 0;}
  function renderTrackedOrder(order,wa,statusLabel,isNew=false){
    const root=$('#trackResult'); if(!root||!order)return;
    const cancelled=order.status==='cancelled', idx=statusIndex(order.status);
    const steps=['تم استلام الطلب','جاري التحضير','خرج للتوصيل','تم التسليم'];
    root.innerHTML=`<div class="order-card">
      <div class="order-card-head"><div><b>#${esc(order.order_number)}</b><span style="display:block">${esc(order.customer_name)} • ${esc(order.customer_phone)}</span></div><div style="text-align:left"><b>${fmt(order.total)} ${esc(currency)}</b><span style="display:block">${esc(statusLabel||order.status)}</span></div></div>
      ${cancelled?'<div class="empty-state" style="margin:12px;color:#b91c1c">تم إلغاء هذا الطلب.</div>':`<div class="status-steps">${steps.map((s,i)=>`<div class="step ${i<=idx?'done':''}"><i>${i<=idx?'✓':i+1}</i>${s}</div>`).join('')}</div>`}
      <div class="order-items-mini">${(order.items||[]).map(x=>`<div><span>${esc(x.item_name)} × ${x.quantity}${x.size_name?` <small>(${esc(x.size_name)})</small>`:''}</span><b>${fmt(x.line_total)} ${esc(currency)}</b></div>`).join('')}</div>
      ${wa?`<a class="wa-btn" href="${esc(wa)}" target="_blank" rel="noopener">📱 ${isNew?'إرسال الطلب إلى واتساب المطعم':'تواصل مع المطعم على واتساب'}</a>`:''}
    </div>`;
    if(isNew) { $('#trackPhone').value=order.customer_phone || ''; }
  }

  $('#trackBtn')?.addEventListener('click',async()=>{
    const phone=($('#trackPhone')?.value||'').trim(), root=$('#trackResult');
    if(!phone){root.innerHTML='<div class="empty-state" style="color:#b45309">أدخل رقم الهاتف المرتبط بالطلب.</div>';return;}
    root.innerHTML='<div class="empty-state">جاري البحث...</div>';
    try{const res=await fetch(`${api}?action=track&phone=${encodeURIComponent(phone)}`);const j=await res.json();if(!j.ok)throw new Error(j.message||'لم يتم العثور على الطلب');renderTrackedOrder(j.order,j.whatsapp_url,j.status_label,false);}catch(ex){root.innerHTML=`<div class="empty-state" style="color:#b91c1c">${esc(ex.message)}</div>`;}
  });
  $('#trackPhone')?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();$('#trackBtn').click();}});

  // iOS/Safari: ensure the checkout scroller always receives touch gestures.
  document.addEventListener('touchmove',e=>{
    const modal=e.target.closest?.('.modal-body');
    if(modal && modal.scrollHeight>modal.clientHeight) e.stopPropagation();
  },{passive:true});

  // v2.10.0 — Customer Accounts & CRM
  let currentCustomer = null;
  let customerData = {orders:[],addresses:[],coupons:[]};
  let customerStateLoaded = false;
  let customerStateLoading = null;
  let pendingCheckoutAfterLogin = false;
  let otpPhonePending = '';
  let otpCooldownTimer = null;
  let otpNeedsName = false;

  function accountMessage(text, ok=false){ const el=$('#accountAuthMessage'); if(el){el.textContent=text;el.className='account-message '+(ok?'good':'bad');} }
  function switchAccountView(authenticated){ $('#accountLoginView')?.classList.toggle('hidden',authenticated); $('#accountDashboardView')?.classList.toggle('hidden',!authenticated); }
  function applyCustomerToCheckout(){
    if(!currentCustomer) return;
    const f=$('#checkoutForm'); if(!f) return;
    const name=f.querySelector('[name="name"]'), phone=f.querySelector('[name="phone"]');
    if(name) name.value=currentCustomer.name||'';
    if(phone){phone.value=currentCustomer.phone||'';phone.readOnly=true;phone.title='رقم الهاتف مرتبط بحسابك';}
    const addr=(customerData.addresses||[]).find(a=>a.is_default) || (customerData.addresses||[])[0];
    if(!addr){ checkoutSummary(); return; }
    const address=f.querySelector('[name="address"]'), floor=f.querySelector('[name="building_floor"]'), notes=f.querySelector('[name="notes"]');
    if(address) address.value=addr.address||'';
    if(floor) floor.value=addr.building_floor||'';
    if(notes) notes.value=addr.notes||'';
    const lat=$('#checkoutLatitude'), lng=$('#checkoutLongitude'); if(lat) lat.value=addr.latitude??''; if(lng) lng.value=addr.longitude??'';
    const bs=$('#branchSelect');
    if(addr.branch_id && bs && [...bs.options].some(o=>Number(o.value)===Number(addr.branch_id))){
      bs.value=String(addr.branch_id);
      selectedBranchId=Number(addr.branch_id);
    }
    selectedZoneId=Number(addr.zone_id||0);
    const zoneHidden=$('#deliveryZoneSelect');
    if(zoneHidden) zoneHidden.value=selectedZoneId>0?String(selectedZoneId):'';
    if(addr.latitude!==null && addr.latitude!==undefined && addr.longitude!==null && addr.longitude!==undefined){
      const lat=$('#checkoutLatitude'),lng=$('#checkoutLongitude');
      if(lat) lat.value=String(addr.latitude); if(lng) lng.value=String(addr.longitude);
      updateCheckoutSelectedLocation(addr.zone_name||'', addr.latitude, addr.longitude, addr.zone_id||0);
    }
  }
  function renderCustomerOrders(){
    const root=$('#customerOrdersList'); if(!root)return; const rows=customerData.orders||[];
    if(!rows.length){root.innerHTML='<div class="empty-state">لا توجد طلبات سابقة حتى الآن.</div>';return;}
    const labels={pending:'جديد / قيد الانتظار',preparing:'جاري التحضير',delivering:'خرج للتوصيل',completed:'مكتمل',cancelled:'ملغي'};
    const classes={pending:'status-pending',preparing:'status-preparing',delivering:'status-delivering',completed:'status-completed',cancelled:'status-cancelled'};
    root.innerHTML=rows.map(o=>`<button type="button" class="account-order-card account-order-clickable" data-customer-order="${Number(o.id)}"><div><b>#${esc(o.order_number)}</b><small>${esc(o.branch_name||'')} ${o.created_at?'• '+esc(new Date(o.created_at.replace(' ','T')).toLocaleDateString('ar-EG')):''}</small></div><div><strong>${fmt(o.total)} ${esc(currency)}</strong><span class="status ${classes[o.status]||'status-pending'}">${esc(labels[o.status]||o.status)}</span></div><span class="account-order-chevron">‹</span></button>`).join('');
    $$('[data-customer-order]',root).forEach(b=>b.onclick=()=>openCustomerOrderDetails(Number(b.dataset.customerOrder)));
  }
  async function openCustomerOrderDetails(orderId){
    if(!orderId)return;
    const modal=$('#customerOrderDetailModal'), body=$('#customerOrderDetailBody'); if(!modal||!body)return;
    body.innerHTML='<div class="empty-state">جاري تحميل تفاصيل الطلب...</div>'; openPanel(modal);
    try{
      const res=await fetch(`${api}?action=customer_order_details&order_id=${encodeURIComponent(orderId)}`,{cache:'no-store'});
      const j=await res.json(); if(!j.ok)throw new Error(j.message||'تعذر تحميل تفاصيل الطلب.');
      const o=j.order||{}; const labels={pending:'جديد / قيد الانتظار',preparing:'جاري التحضير',delivering:'خرج للتوصيل',completed:'مكتمل',cancelled:'ملغي'}; const classes={pending:'status-pending',preparing:'status-preparing',delivering:'status-delivering',completed:'status-completed',cancelled:'status-cancelled'};
      $('#customerOrderDetailSubtitle').textContent=`#${o.order_number||''} • ${o.created_at?new Date(String(o.created_at).replace(' ','T')).toLocaleString('ar-EG'):''}`;
      body.innerHTML=`<div class="customer-order-detail-head"><div><b>#${esc(o.order_number||'')}</b><small>${esc(o.branch_name||'')}</small></div><span class="status ${classes[o.status]||'status-pending'}">${esc(labels[o.status]||o.status)}</span></div>
        <div class="customer-order-detail-grid"><div><span>طريقة الاستلام</span><b>${esc({delivery:'توصيل',pickup:'استلام من الفرع',dinein:'داخل المطعم'}[o.order_type]||o.order_type||'')}</b></div><div><span>طريقة الدفع</span><b>${esc({cash:'كاش',vodafone_cash:'فودافون كاش',card:'كارت'}[o.payment_method]||o.payment_method||'')}</b></div><div><span>الهاتف</span><b>${esc(o.customer_phone||'')}</b></div><div><span>المنطقة</span><b>${esc([o.zone_district,o.zone_name].filter(Boolean).join(' — ')||'—')}</b></div><div class="wide"><span>العنوان</span><b>${esc(o.customer_address||'استلام من الفرع')}</b></div>${o.building_floor?`<div><span>الدور / الشقة</span><b>${esc(o.building_floor)}</b></div>`:''}${o.customer_notes?`<div class="wide"><span>ملاحظات</span><b>${esc(o.customer_notes)}</b></div>`:''}</div>
        <div class="customer-order-items">${(o.items||[]).map((it,i)=>`<div class="customer-order-item"><div><b>${i+1}. ${esc(it.item_name)}</b>${it.size_name?`<small>الحجم: ${esc(it.size_name)}</small>`:''}${it.addons?.length?`<small>الإضافات: ${it.addons.map(a=>esc(a.addon_name)).join(' + ')}</small>`:''}${it.notes?`<small>ملاحظة: ${esc(it.notes)}</small>`:''}</div><div><span>× ${Number(it.quantity||0)}</span><strong>${fmt(it.line_total)} ${esc(currency)}</strong></div></div>`).join('')}</div>
        <div class="customer-order-totals"><div><span>المجموع الفرعي</span><b>${fmt(o.subtotal)} ${esc(currency)}</b></div>${Number(o.discount)>0?`<div><span>الخصم${o.coupon_code?' ('+esc(o.coupon_code)+')':''}</span><b>- ${fmt(o.discount)} ${esc(currency)}</b></div>`:''}<div><span>التوصيل</span><b>${fmt(o.delivery_fee)} ${esc(currency)}</b></div><div class="grand"><span>الإجمالي</span><b>${fmt(o.total)} ${esc(currency)}</b></div></div>`;
    }catch(e){body.innerHTML=`<div class="account-message bad">${esc(e.message||'تعذر تحميل تفاصيل الطلب.')}</div>`;}
  }
  function renderCustomerAddresses(){
    const root=$('#customerAddressesList'); if(!root)return; const rows=customerData.addresses||[];
    if(!rows.length){root.innerHTML='<div class="empty-state">لم تحفظ أي عنوان بعد.</div>';return;}
    root.innerHTML=rows.map(a=>`<div class="account-address-card"><div><b>${esc(a.label||'العنوان')}</b>${a.is_default?'<span class="account-default">افتراضي</span>':''}<small>${esc(a.address)}</small><small>${a.zone_name?esc(a.zone_name)+' • ':''}${a.building_floor?esc(a.building_floor):''}</small></div><div class="row-actions"><button type="button" class="btn light" data-edit-address="${a.id}">تعديل</button><button type="button" class="btn danger" data-delete-address="${a.id}">حذف</button></div></div>`).join('');
    $$('[data-edit-address]',root).forEach(b=>b.onclick=()=>editCustomerAddress(Number(b.dataset.editAddress)));
    $$('[data-delete-address]',root).forEach(b=>b.onclick=()=>deleteCustomerAddress(Number(b.dataset.deleteAddress)));
  }
  function renderCustomerCoupons(){
    const root=$('#customerCouponsList'); if(!root)return; const rows=customerData.coupons||[];
    if(!rows.length){root.innerHTML='<div class="empty-state">لا توجد كوبونات متاحة لك حاليًا.</div>';return;}
    root.innerHTML=rows.map(c=>`<div class="account-coupon-card"><div><b>${esc(c.code)}</b><small>خصم ${fmt(c.discount_percent)}% • الحد الأدنى ${fmt(c.min_order_amount)} ${esc(currency)}${c.first_order_only?' • لأول طلب فقط':''}${c.expires_at ? ' • حتى '+esc(new Date(c.expires_at.replace(' ','T')).toLocaleDateString('ar-EG')) : ''}</small></div><button type="button" class="btn dark" data-use-coupon="${esc(c.code)}">استخدام</button></div>`).join('');
    $$('[data-use-coupon]',root).forEach(b=>b.onclick=()=>{closePanels();openPanel($('#cartDrawer'));const input=$('#couponInput');if(input){input.value=b.dataset.useCoupon;$('#applyCouponBtn')?.click();}});
  }
  function pushConfig(){const b=document.body;return {enabled:b?.dataset?.pushEnabled==='1',publicKey:b?.dataset?.pushVapidPublic||''};}
  function urlBase64ToUint8Array(base64String){const padding='='.repeat((4-base64String.length%4)%4);const base64=(base64String+padding).replace(/-/g,'+').replace(/_/g,'/');const raw=atob(base64);return Uint8Array.from([...raw].map(c=>c.charCodeAt(0)));}
  async function getPushRegistration(){
    if(!('serviceWorker' in navigator)) throw new Error('المتصفح لا يدعم الإشعارات على هذا الجهاز.');
    let reg=await navigator.serviceWorker.getRegistration('./');
    if(!reg) reg=await navigator.serviceWorker.register(`sw.js?v=2.10.14`,{scope:'./'});
    return navigator.serviceWorker.ready;
  }
  async function refreshPushButton(){
    const btn=$('#enablePushBtn'); if(!btn)return;
    const cfg=pushConfig(); if(!cfg.enabled||!cfg.publicKey||!currentCustomer){btn.classList.add('hidden');return;}
    btn.classList.remove('hidden');
    if(!('Notification' in window)||!('PushManager' in window)){btn.disabled=true;btn.textContent='🔔 غير مدعوم على الجهاز';return;}
    try{const reg=await getPushRegistration();const sub=await reg.pushManager.getSubscription();if(sub){btn.textContent='🔔 الإشعارات مفعّلة';btn.classList.add('push-enabled');}else if(Notification.permission==='denied'){btn.disabled=true;btn.textContent='🔕 الإشعارات محظورة من المتصفح';}else{btn.disabled=false;btn.textContent='🔔 تفعيل الإشعارات';}}catch(e){btn.disabled=false;btn.textContent='🔔 تفعيل الإشعارات';}
  }
  async function enableCustomerPush(){
    const btn=$('#enablePushBtn'); const cfg=pushConfig(); if(!cfg.enabled||!cfg.publicKey||!currentCustomer){accountMessage('إشعارات العملاء غير مفعلة حاليًا.');return;}
    if(!('Notification' in window)||!('PushManager' in window)){accountMessage('هذا الجهاز أو المتصفح لا يدعم Web Push.');return;}
    try{
      if(btn){btn.disabled=true;btn.textContent='جاري تفعيل الإشعارات...';}
      const permission=Notification.permission==='default'?await Notification.requestPermission():Notification.permission;
      if(permission!=='granted') throw new Error('لم يتم السماح بالإشعارات. يمكنك السماح بها من إعدادات المتصفح.');
      const reg=await getPushRegistration();
      let sub=await reg.pushManager.getSubscription();
      if(!sub) sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:urlBase64ToUint8Array(cfg.publicKey)});
      const json=sub.toJSON();
      const res=await fetch(`${api}?action=save_push_subscription`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,subscription:{endpoint:json.endpoint,expirationTime:json.expirationTime||null,keys:json.keys,contentEncoding:'aes128gcm'}})});
      const data=await res.json(); if(!data.ok) throw new Error(data.message||'تعذر حفظ اشتراك الإشعارات.');
      accountMessage('تم تفعيل إشعارات العروض والطلبات على جهازك.',true);
      refreshPushButton();
    }catch(e){accountMessage(e.message||'تعذر تفعيل الإشعارات.');if(btn)btn.disabled=false;refreshPushButton();}
  }

  function populateCustomerDashboard(){
    if(!currentCustomer)return; $('#accountWelcome').textContent='مرحبًا، '+(currentCustomer.name||'عميلنا'); $('#accountPhoneDisplay').textContent=currentCustomer.phone||''; $('#customerProfileName').value=currentCustomer.name||''; $('#customerProfilePhone').value=currentCustomer.phone||''; $('#customerProfileEmail').value=currentCustomer.email||''; renderCustomerOrders();renderCustomerAddresses();renderCustomerCoupons(); refreshPushButton();
  }
  async function loadCustomerState(open=false){
    if(customerStateLoading) return customerStateLoading;
    customerStateLoading=(async()=>{
      try{
        const res=await fetch(`${api}?action=customer_me`,{cache:'no-store'});
        const j=await res.json();
        if(!j.ok) throw new Error(j.message||'تعذر تحميل حساب العميل');
        if(j.authenticated){
          currentCustomer=j.customer;
          customerData={orders:j.orders||[],addresses:j.customer.addresses||[],coupons:j.coupons||[]};
          switchAccountView(true);
          populateCustomerDashboard();
          applyCustomerToCheckout();
        }else{
          currentCustomer=null;
          customerData={orders:[],addresses:[],coupons:[]};
          switchAccountView(false);
        }
        customerStateLoaded=true;
        updateAccountButton();
        if(open) openPanel($('#accountModal'));
        return true;
      }catch(e){
        customerStateLoaded=true;
        if(open){switchAccountView(false);openPanel($('#accountModal'));accountMessage(e.message||'تعذر تحميل حساب العميل.');}
        return false;
      }finally{customerStateLoading=null;}
    })();
    return customerStateLoading;
  }
  function updateAccountButton(){const b=$('[data-open-account]');if(b)b.textContent=currentCustomer?'👤 '+(currentCustomer.name||'حسابي'):'👤 حسابي';}
  const OTP_COOLDOWN_KEY='ordarat_otp_cooldown_until_v1';
  function getOtpCooldownUntil(){
    try{return Math.max(0,Number(sessionStorage.getItem(OTP_COOLDOWN_KEY)||0));}catch(e){return 0;}
  }
  function setOtpCooldown(seconds){
    const until=Date.now()+Math.max(0,Number(seconds||0))*1000;
    try{sessionStorage.setItem(OTP_COOLDOWN_KEY,String(until));}catch(e){}
    updateOtpCooldownUI();
    return until;
  }
  function clearOtpCooldown(){try{sessionStorage.removeItem(OTP_COOLDOWN_KEY);}catch(e){}; updateOtpCooldownUI();}
  function updateOtpCooldownUI(){
    const until=getOtpCooldownUntil(), remaining=Math.max(0,Math.ceil((until-Date.now())/1000));
    const requestBtn=$('#requestOtpBtn'), resendBtn=$('#resendOtpBtn');
    if(!requestBtn && !resendBtn) return;
    if(remaining<=0){
      if(requestBtn){requestBtn.disabled=false;requestBtn.textContent='إرسال رمز التحقق';}
      if(resendBtn){resendBtn.disabled=false;resendBtn.textContent='إرسال رمز جديد';}
      return;
    }
    const label=remaining>=60?`انتظر ${Math.ceil(remaining/60)} د`: `إعادة المحاولة (${remaining})`;
    if(requestBtn){requestBtn.disabled=true;requestBtn.textContent=label;}
    if(resendBtn){resendBtn.disabled=true;resendBtn.textContent=label;}
    clearTimeout(updateOtpCooldownUI._timer);
    updateOtpCooldownUI._timer=setTimeout(updateOtpCooldownUI,1000);
  }
  function currentOtpCooldownRemaining(){return Math.max(0,Math.ceil((getOtpCooldownUntil()-Date.now())/1000));}
  async function requestCustomerOtp(){
    const phone=($('#accountPhone')?.value||'').trim();
    if(!phone){accountMessage('أدخل رقم الهاتف أولًا.');return;}
    const remaining=currentOtpCooldownRemaining(); if(remaining>0){accountMessage(`يرجى الانتظار ${remaining} ثانية قبل طلب رمز جديد.`);updateOtpCooldownUI();return;}
    const btn=$('#requestOtpBtn');if(btn){btn.disabled=true;btn.textContent='جاري إرسال الرمز عبر WhatsApp...';}
    try{
      const res=await fetch(`${api}?action=customer_request_otp`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,phone})});
      const j=await res.json(); if(!j.ok) throw new Error(j.message||'تعذر إرسال رمز التحقق.');
      otpPhonePending=phone; otpNeedsName=!!j.is_new; $('#otpPhoneLabel').textContent=phone; const nameWrap=$('#newCustomerNameWrap'); if(nameWrap) nameWrap.classList.toggle('hidden',!otpNeedsName); const newName=$('#newCustomerName'); if(newName) newName.value=''; $('#otpView').classList.remove('hidden'); accountMessage('تم إرسال رمز التحقق إلى WhatsApp.',true); setOtpCooldown(Math.max(60,Number(j.expires_in||300)>60?60:Number(j.expires_in||300))); $('#accountOtp')?.focus();
    }catch(e){accountMessage(e.message||'تعذر إرسال رمز التحقق.');setOtpCooldown(60);}
    finally{if(btn && currentOtpCooldownRemaining()<=0){btn.disabled=false;btn.textContent='إرسال رمز التحقق عبر WhatsApp';}updateOtpCooldownUI();}
  }
  async function verifyCustomerOtp(){
    const code=($('#accountOtp')?.value||'').trim(),phone=otpPhonePending||($('#accountPhone')?.value||'').trim(),name=($('#newCustomerName')?.value||'').trim();
    if(!/^\d{6}$/.test(code)){accountMessage('أدخل رمز التحقق المكون من 6 أرقام.');return;}
    if(otpNeedsName && name.length<2){accountMessage('أدخل اسم العميل لإكمال إنشاء الحساب.');$('#newCustomerName')?.focus();return;}
    const btn=$('#verifyOtpBtn');if(btn){btn.disabled=true;btn.textContent='جاري التحقق...';}
    try{
      const res=await fetch(`${api}?action=customer_verify_otp`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,phone,code,name})});
      const j=await res.json(); if(!j.ok) throw new Error(j.message||'تعذر التحقق.');
      currentCustomer=j.customer;customerData={orders:j.orders||[],addresses:j.customer.addresses||[],coupons:j.coupons||[]};customerStateLoaded=true;switchAccountView(true);populateCustomerDashboard();updateAccountButton();applyCustomerToCheckout();accountMessage('تم تسجيل الدخول بنجاح عبر WhatsApp.',true);const otpView=$('#otpView');if(otpView)otpView.classList.add('hidden');otpPhonePending=''; otpNeedsName=false; const nameWrap2=$('#newCustomerNameWrap'); if(nameWrap2) nameWrap2.classList.add('hidden'); const newName2=$('#newCustomerName'); if(newName2) newName2.value=''; sessionStorage.removeItem(OTP_COOLDOWN_KEY);updateOtpCooldownUI();
      if(pendingCheckoutAfterLogin){
        pendingCheckoutAfterLogin=false;
        setTimeout(()=>openCheckoutForAuthenticatedCustomer(),0);
      }
    }catch(e){accountMessage(e.message||'رمز التحقق غير صحيح.');}
    finally{if(btn){btn.disabled=false;btn.textContent='تأكيد وتسجيل الدخول';}}
  }
  function editCustomerAddress(id){
    const a=(customerData.addresses||[]).find(x=>Number(x.id)===id);
    if(!a)return;
    const f=$('#customerAddressForm');
    if(!f)return;
    f.classList.remove('hidden');
    const idEl=$('#customerAddressId'),labelEl=$('#customerAddressLabel'),textEl=$('#customerAddressText'),floorEl=$('#customerAddressFloor'),notesEl=$('#customerAddressNotes'),defaultEl=$('#customerAddressDefault');
    if(idEl)idEl.value=a.id||'';
    if(labelEl)labelEl.value=a.label||'المنزل';
    if(textEl)textEl.value=a.address||'';
    if(floorEl)floorEl.value=a.building_floor||'';
    if(notesEl)notesEl.value=a.notes||'';
    if(defaultEl)defaultEl.checked=!!a.is_default;
    const bs=$('#customerAddressBranch');
    if(bs){bs.value=a.branch_id?String(a.branch_id):'';}
    const z=$('#customerAddressZone'); if(z) z.value=a.zone_id?String(a.zone_id):'';
    const lat=$('#customerAddressLatitude'),lng=$('#customerAddressLongitude');
    if(lat) lat.value=a.latitude??''; if(lng) lng.value=a.longitude??'';
    updateCustomerAddressSelectedLocation(a.zone_name||'', a.zone_id||0, a.latitude, a.longitude);
  }
  async function loadCustomerAddressZones(branchId,selected=0){ const z=$('#customerAddressZone'); if(z) z.value=selected?String(selected):''; }
  async function deleteCustomerAddress(id){if(!confirm('حذف هذا العنوان؟'))return;try{const res=await fetch(`${api}?action=customer_delete_address`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,id})});const j=await res.json();if(!j.ok)throw new Error(j.message||'تعذر حذف العنوان');customerData.addresses=j.addresses||[];renderCustomerAddresses();}catch(e){alert(e.message);}}

  $('[data-open-account]')?.addEventListener('click',()=>loadCustomerState(true));
  $('#requestOtpBtn')?.addEventListener('click',requestCustomerOtp); $('#resendOtpBtn')?.addEventListener('click',requestCustomerOtp); $('#verifyOtpBtn')?.addEventListener('click',verifyCustomerOtp); $('#enablePushBtn')?.addEventListener('click',enableCustomerPush);
  $('#customerLogoutBtn')?.addEventListener('click',async()=>{try{await fetch(`${api}?action=customer_logout`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf})});}finally{currentCustomer=null;customerData={orders:[],addresses:[],coupons:[]};switchAccountView(false);updateAccountButton();otpPhonePending=''; otpNeedsName=false;}});
  $$('[data-account-tab]').forEach(btn=>btn.addEventListener('click',()=>{const tab=btn.dataset.accountTab;$$('[data-account-tab]').forEach(x=>x.classList.toggle('active',x===btn));$$('[data-account-pane]').forEach(x=>x.classList.toggle('hidden',x.dataset.accountPane!==tab));}));
  $('#customerProfileForm')?.addEventListener('submit',async e=>{e.preventDefault();const msg=$('#profileMessage');try{const res=await fetch(`${api}?action=customer_save_profile`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,name:$('#customerProfileName').value,email:$('#customerProfileEmail').value})});const j=await res.json();if(!j.ok)throw new Error(j.message||'تعذر الحفظ');currentCustomer=j.customer;populateCustomerDashboard();updateAccountButton();msg.textContent='تم حفظ بياناتك.';msg.className='account-message good';}catch(ex){msg.textContent=ex.message;msg.className='account-message bad';}});
  $('#addCustomerAddressBtn')?.addEventListener('click',()=>{const f=$('#customerAddressForm');f.reset();$('#customerAddressId').value='';$('#customerAddressZone').value='';$('#customerAddressLatitude').value='';$('#customerAddressLongitude').value='';updateCustomerAddressSelectedLocation('',0,null,null);f.classList.remove('hidden');});
  $('#cancelCustomerAddressBtn')?.addEventListener('click',()=>$('#customerAddressForm')?.classList.add('hidden'));
  $('#customerAddressBranch')?.addEventListener('change',e=>{ const z=$('#customerAddressZone');if(z)z.value='';const lat=$('#customerAddressLatitude'),lng=$('#customerAddressLongitude');if(lat)lat.value='';if(lng)lng.value='';updateCustomerAddressSelectedLocation('',0,null,null); });
  $('#customerAddressForm')?.addEventListener('submit',async e=>{
    e.preventDefault();
    const form=e.currentTarget;
    const msg=$('#addressMessage');
    const value=id=>$(id)?.value||'';
    try{
      const res=await fetch(`${api}?action=customer_save_address`,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf,id:Number(value('#customerAddressId')||0),label:value('#customerAddressLabel'),address:value('#customerAddressText'),building_floor:value('#customerAddressFloor'),notes:value('#customerAddressNotes'),branch_id:Number(value('#customerAddressBranch')||0),zone_id:Number(value('#customerAddressZone')||0),latitude:value('#customerAddressLatitude')||null,longitude:value('#customerAddressLongitude')||null,is_default:!!$('#customerAddressDefault')?.checked})});
      const j=await res.json();
      if(!j.ok)throw new Error(j.message||'تعذر حفظ العنوان');
      customerData.addresses=Array.isArray(j.addresses)?j.addresses:[];
      renderCustomerAddresses();
      if(form)form.classList.add('hidden');
      if(msg){msg.textContent='تم حفظ العنوان.';msg.className='account-message good';}
      applyCustomerToCheckout();
    }catch(ex){
      if(msg){msg.textContent=ex.message||'تعذر حفظ العنوان.';msg.className='account-message bad';}
    }
  });
  updateOtpCooldownUI();
  loadCustomerState(false);

  setupHeroOfferSlider();
  setupFilters(); renderCart(); if(selectedBranchId) loadBranchZones(selectedBranchId);
  // Standalone PWA pull-to-refresh: activate only when the app is installed and the page is at the top.
  (function setupPullToRefresh(){
    const standalone=window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone===true;
    if(!standalone) return;
    let startY=0, pulling=false, refreshing=false;
    let indicator=document.getElementById('pwaPullRefreshIndicator');
    if(!indicator){
      indicator=document.createElement('div'); indicator.id='pwaPullRefreshIndicator'; indicator.textContent='اسحب للتحديث';
      indicator.style.cssText='position:fixed;top:8px;left:50%;transform:translate(-50%,-70px);z-index:10070;background:#0f172a;color:#fbbf24;border-radius:999px;padding:8px 14px;font:700 11px/1.2 inherit;box-shadow:0 8px 25px rgba(15,23,42,.22);transition:transform .18s ease,opacity .18s ease;opacity:.95;pointer-events:none;';
      document.body.appendChild(indicator);
    }
    const hide=()=>{indicator.style.transform='translate(-50%,-70px)';};
    window.addEventListener('touchstart',e=>{
      if(refreshing || document.body.classList.contains('panel-open') || window.scrollY>0) return;
      const t=e.touches?.[0]; if(!t)return; startY=t.clientY; pulling=true;
    },{passive:true});
    window.addEventListener('touchmove',e=>{
      if(!pulling || refreshing || document.body.classList.contains('panel-open')) return;
      const t=e.touches?.[0]; if(!t)return; const distance=t.clientY-startY;
      if(distance<=0){hide();return;}
      const progress=Math.min(1,distance/90); indicator.style.transform=`translate(-50%,${(-70+progress*78)}px)`; indicator.textContent=distance>85?'اترك للتحديث ↻':'اسحب للتحديث';
    },{passive:true});
    window.addEventListener('touchend',()=>{
      if(!pulling)return; pulling=false;
      const visible=indicator.getBoundingClientRect().top>=0;
      if(visible && !refreshing){ refreshing=true; indicator.textContent='جاري التحديث…'; indicator.style.transform='translate(-50%,10px)'; setTimeout(()=>location.reload(),120); }
      else hide();
    },{passive:true});
    window.addEventListener('touchcancel',()=>{pulling=false;hide();},{passive:true});
  })();

})();
