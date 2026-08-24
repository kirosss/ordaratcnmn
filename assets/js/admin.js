(() => {
  document.querySelectorAll('form').forEach(form => form.addEventListener('submit', () => {
    const btn = form.querySelector('button[type="submit"],button:not([type])');
    if (btn && !form.dataset.noLock) { setTimeout(() => { btn.disabled = true; }, 20); }
  }));

  const filters = document.getElementById('ordersFilters');
  const branch = document.getElementById('ordersBranchFilter');
  const status = document.getElementById('ordersStatusFilter');
  const list = document.getElementById('ordersList');
  const count = document.getElementById('ordersCount');
  const pagination = document.getElementById('ordersPagination');
  const pageInput = document.getElementById('ordersPage');

  const reportBranch = document.getElementById('reportBranchFilter');
  const reportsFilters = document.getElementById('reportsFilters');
  if (reportBranch && reportsFilters) {
    reportBranch.addEventListener('change', () => reportsFilters.submit());
  }

  if (!filters || !branch || !status || !list) return;

  let controller = null;
  let timer = null;

  const syncUrl = () => {
    const params = new URLSearchParams(new FormData(filters));
    params.set('tab', 'orders');
    const url = `${window.location.pathname}?${params.toString()}`;
    window.history.replaceState({}, '', url);
  };

  const refreshOrders = async (requestedPage = 1) => {
    if (controller) controller.abort();
    controller = new AbortController();
    list.classList.add('ajax-loading');
    branch.disabled = true;
    status.disabled = true;

    const params = new URLSearchParams({
      branch_id: branch.value || '0',
      status: status.value || 'all',
      search: filters.querySelector('[name="search"]')?.value.trim() || '',
      page: String(requestedPage || 1)
    });

    try {
      const response = await fetch(`ajax-orders.php?${params.toString()}`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        signal: controller.signal,
        cache: 'no-store'
      });
      if (!response.ok) {
        const body = await response.text().catch(() => '');
        console.error('Ordarat AJAX orders failed:', response.status, body || '(empty response)');
        throw new Error('HTTP '+response.status);
      }
      const data = await response.json();
      if (!data.ok) throw new Error(data.message || 'AJAX error');
      list.innerHTML = data.html;
      if (count) count.textContent = `${data.count} طلب`;
      if (pagination) pagination.innerHTML = data.pagination || '';
      if (pageInput) pageInput.value = String(data.page || requestedPage || 1);
      syncUrl();
    } catch (error) {
      if (error.name !== 'AbortError') {
        list.innerHTML = '<div class="flash error">تعذر تحديث الطلبات الآن. يرجى المحاولة مرة أخرى.</div>';
      }
    } finally {
      list.classList.remove('ajax-loading');
      branch.disabled = false;
      status.disabled = false;
      controller = null;
    }
  };

  window.ordaratRefreshOrders = () => refreshOrders(parseInt(pageInput?.value || '1', 10) || 1);

  // Branch and status filters update instantly without submitting the form.
  branch.addEventListener('change', () => refreshOrders(1));
  status.addEventListener('change', () => refreshOrders(1));

  if (pagination) {
    pagination.addEventListener('click', (event) => {
      const btn = event.target.closest('[data-page]');
      if (!btn) return;
      event.preventDefault();
      refreshOrders(parseInt(btn.dataset.page || '1', 10) || 1);
    });
  }

  // Keep the normal search button, but submit search through AJAX too.
  filters.addEventListener('submit', (event) => {
    event.preventDefault();
    refreshOrders(1);
  });

  // Optional live search with a short debounce; branch filtering itself is immediate.
  const search = filters.querySelector('[name="search"]');
  if (search) {
    search.addEventListener('input', () => {
      clearTimeout(timer);
      timer = setTimeout(() => refreshOrders(1), 450);
    });
  }
})();

// v2.5 Menu bulk selection and filter-preserving pagination.
(() => {
  const selectAll = document.getElementById('menuSelectAll');
  const checks = Array.from(document.querySelectorAll('.menu-item-check'));
  const selectedCount = document.getElementById('menuSelectedCount');
  const hiddenBox = document.getElementById('bulkSelectedInputs');
  const bulkForm = document.getElementById('bulkDeleteForm');
  const update = () => {
    const selected = checks.filter(c => c.checked).map(c => c.value);
    if (selectedCount) selectedCount.textContent = `${selected.length} محدد`;
    if (selectAll) {
      selectAll.checked = checks.length > 0 && selected.length === checks.length;
      selectAll.indeterminate = selected.length > 0 && selected.length < checks.length;
    }
    if (hiddenBox) hiddenBox.innerHTML = selected.map(id => `<input type="hidden" name="ids[]" value="${String(id).replace(/[^0-9]/g,'')}">`).join('');
  };
  if (selectAll) selectAll.addEventListener('change', () => { checks.forEach(c => { c.checked = selectAll.checked; }); update(); });
  checks.forEach(c => c.addEventListener('change', update));
  if (bulkForm) bulkForm.addEventListener('submit', e => {
    if (!checks.some(c => c.checked)) { e.preventDefault(); alert('حدد صنفاً واحداً على الأقل أولاً.'); }
  });
  update();

  document.querySelectorAll('.admin-pagination[data-pagination="menu_page"]').forEach(nav => {
    nav.addEventListener('click', event => {
      const btn = event.target.closest('[data-page]');
      if (!btn) return;
      event.preventDefault();
      const url = new URL(window.location.href);
      url.searchParams.set('tab', 'menu');
      url.searchParams.set('menu_page', btn.dataset.page);
      window.location.href = url.toString();
    });
  });
})();


// v2.8.4: Item edit addon bulk selection.
(() => {
  const box = document.querySelector('[data-addon-checks]');
  if (!box) return;

  const checks = Array.from(box.querySelectorAll('input[type="checkbox"][name="addon_ids[]"]'));
  const selectAll = document.querySelector('[data-addon-select-all]');
  const selectNone = document.querySelector('[data-addon-select-none]');
  const count = document.querySelector('[data-addon-selected-count]');

  const sync = () => {
    const selected = checks.filter(input => input.checked).length;
    if (count) count.textContent = `${selected} محدد`;
    if (selectAll) {
      selectAll.disabled = checks.length === 0 || selected === checks.length;
      selectAll.textContent = selected === checks.length && checks.length ? 'تم تحديد الكل' : 'تحديد الكل';
    }
    if (selectNone) {
      selectNone.disabled = checks.length === 0 || selected === 0;
    }
  };

  const setAll = (checked) => {
    checks.forEach(input => { input.checked = checked; });
    sync();
  };

  if (selectAll) {
    selectAll.addEventListener('click', (event) => {
      event.preventDefault();
      setAll(true);
    });
  }

  if (selectNone) {
    selectNone.addEventListener('click', (event) => {
      event.preventDefault();
      setAll(false);
    });
  }

  // Delegated fallback: keeps the controls working even if the inline editor
  // is injected/re-rendered after admin.js has initialized.
  document.addEventListener('click', (event) => {
    const target = event.target.closest('[data-addon-select-all],[data-addon-select-none]');
    if (!target || !document.contains(target)) return;
    const editor = target.closest('.item-form');
    if (!editor) return;
    const editorChecks = Array.from(editor.querySelectorAll('input[type="checkbox"][name="addon_ids[]"]'));
    if (!editorChecks.length) return;
    event.preventDefault();
    const value = target.hasAttribute('data-addon-select-all');
    editorChecks.forEach(input => { input.checked = value; });
    editorChecks.forEach(input => input.dispatchEvent(new Event('change', { bubbles: true })));
  });

  checks.forEach(input => input.addEventListener('change', sync));
  sync();
})();

// v2.9.2: Single-image replacement from the spreadsheet.
(() => {
  const sheet = document.querySelector('[data-menu-sheet]');
  if (!sheet) return;
  const csrf = sheet.querySelector('input[name="csrf"]')?.value || '';
  document.addEventListener('click', event => {
    const btn = event.target.closest('[data-image-upload-btn]');
    if (!btn) return;
    const id = btn.dataset.imageUploadBtn;
    const input = sheet.querySelector(`[data-image-input="${id}"]`);
    input?.click();
  });
  sheet.addEventListener('change', async event => {
    const input = event.target.closest('[data-image-input]');
    if (!input || !input.files?.length) return;
    const id = input.dataset.imageInput;
    const fd = new FormData();
    fd.append('action','upload_item_image');
    fd.append('return_tab','menu');
    fd.append('csrf',csrf);
    fd.append('id',id);
    fd.append('image_file',input.files[0]);
    const btn = sheet.querySelector(`[data-image-upload-btn="${id}"]`);
    const original = btn?.textContent || '📷 تغيير';
    if(btn){btn.disabled=true;btn.textContent='⏳ رفع...';}
    try {
      const response=await fetch('action.php',{method:'POST',body:fd,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},cache:'no-store'});
      const data=await response.json().catch(()=>null);
      if(!response.ok||!data?.ok) throw new Error(data?.message||'تعذر رفع الصورة.');
      const box=sheet.querySelector(`[data-image-box="${id}"]`);
      if(box){
        let img=box.querySelector('[data-item-image]');
        if(!img){img=document.createElement('img');img.dataset.itemImage='';box.replaceChildren(img);}
        img.src='../'+data.image_path+'?v='+Date.now();
      }
      if(btn) btn.textContent='✅ تم';
      setTimeout(()=>{if(btn){btn.textContent=original;btn.disabled=false;}},1200);
    } catch(error){
      if(btn){btn.textContent='❌ فشل';btn.disabled=false;}
      alert(error.message||'تعذر رفع الصورة.');
    } finally { input.value=''; }
  });
})();

// v2.9.1: Spreadsheet-style menu editor with dirty-row tracking + AJAX save.
(() => {
  const form = document.getElementById('menuSpreadsheetForm');
  const sheet = document.querySelector('[data-menu-sheet]');
  if (!form || !sheet) return;

  const rows = Array.from(sheet.querySelectorAll('.menu-sheet-row'));
  const dirtyCount = document.getElementById('menuSheetDirtyCount');
  const saveButtons = Array.from(form.querySelectorAll('#menuSheetSave, .menu-sheet-foot button[type="submit"]'));
  const payloadInput = document.getElementById('menuSheetPayload');
  const csrf = form.querySelector('input[name="csrf"]')?.value || '';
  const dirty = new Set();

  const sync = () => {
    rows.forEach(row => row.classList.toggle('is-dirty', dirty.has(row.dataset.itemId)));
    if (dirtyCount) dirtyCount.textContent = `${dirty.size} تعديل غير محفوظ`;
  };

  const markDirty = (row) => {
    if (!row) return;
    dirty.add(row.dataset.itemId);
    sync();
  };

  rows.forEach(row => {
    row.querySelectorAll('[data-field]').forEach(control => {
      control.addEventListener('input', () => markDirty(row));
      control.addEventListener('change', () => markDirty(row));
    });
  });

  const readRow = row => {
    const get = field => row.querySelector(`[data-field="${field}"]`);
    const addons = row.querySelector('[data-field="addon_ids"]');
    return {
      id: Number(row.dataset.itemId || 0),
      name: get('name')?.value.trim() || '',
      category_id: get('category_id')?.value || '',
      base_price: get('base_price')?.value || '0',
      description: get('description')?.value || '',
      size_lines: get('size_lines')?.value || '',
      addon_ids: addons ? Array.from(addons.selectedOptions).map(o => Number(o.value)).filter(Boolean) : [],
      is_available: !!get('is_available')?.checked,
      is_popular: !!get('is_popular')?.checked,
      is_spicy: !!get('is_spicy')?.checked,
      is_new: !!get('is_new')?.checked,
      is_slider: !!get('is_slider')?.checked,
      sort_order: Number(get('sort_order')?.value || 0)
    };
  };

  const setBusy = busy => {
    saveButtons.forEach(btn => { btn.disabled = busy; btn.dataset.originalText ||= btn.textContent; btn.textContent = busy ? '⏳ جاري الحفظ...' : btn.dataset.originalText; });
  };

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (!dirty.size) {
      if (dirtyCount) dirtyCount.textContent = 'لا توجد تعديلات للحفظ';
      return;
    }
    const selectedRows = rows.filter(row => dirty.has(row.dataset.itemId)).map(readRow);
    payloadInput.value = JSON.stringify(selectedRows);
    setBusy(true);
    try {
      const fd = new FormData(form);
      const response = await fetch('action.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        cache: 'no-store'
      });
      const data = await response.json().catch(() => null);
      if (!response.ok || !data?.ok) throw new Error(data?.message || 'تعذر حفظ التعديلات.');
      selectedRows.forEach(item => dirty.delete(String(item.id)));
      sync();
      if (dirtyCount) dirtyCount.textContent = `✅ تم حفظ ${data.saved || selectedRows.length} صنف بنجاح`;
    } catch (error) {
      if (dirtyCount) dirtyCount.textContent = `❌ ${error.message || 'حدث خطأ أثناء الحفظ'}`;
    } finally {
      setBusy(false);
      payloadInput.value = '';
    }
  });

  document.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && document.activeElement && sheet.contains(document.activeElement)) {
      event.preventDefault();
      form.requestSubmit();
    }
  });

  sync();
})();

// v2.9.4: Responsive admin hamburger navigation.
(() => {
  const toggle = document.getElementById('adminMenuToggle');
  const nav = document.getElementById('adminNavTabs');
  const backdrop = document.getElementById('adminNavBackdrop');
  if (!toggle || !nav || !backdrop) return;

  const setOpen = (open) => {
    toggle.classList.toggle('is-open', open);
    nav.classList.toggle('is-open', open);
    backdrop.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    backdrop.setAttribute('aria-hidden', open ? 'false' : 'true');
    document.body.classList.toggle('admin-menu-open', open);
  };

  toggle.addEventListener('click', () => setOpen(!nav.classList.contains('is-open')));
  backdrop.addEventListener('click', () => setOpen(false));
  nav.addEventListener('click', (event) => {
    if (event.target.closest('a')) setOpen(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setOpen(false);
  });
  window.addEventListener('resize', () => {
    if (window.innerWidth > 700) setOpen(false);
  });
})();

// v2.10.14 — Web Push audience controls
(() => {
  const type = document.getElementById('pushAudienceType');
  const branchWrap = document.getElementById('pushBranchWrap');
  const branch = document.getElementById('pushBranchSelect');
  const customerWrap = document.getElementById('pushCustomerWrap');
  const customer = document.getElementById('pushCustomerSelect');
  const hidden = document.getElementById('pushAudienceValue');
  if (!type || !hidden) return;
  const sync = () => {
    const value = type.value;
    branchWrap?.classList.toggle('hidden', value !== 'branch');
    customerWrap?.classList.toggle('hidden', value !== 'selected');
    if (value === 'branch') hidden.value = branch?.value || '';
    else if (value === 'selected') hidden.value = customer ? Array.from(customer.selectedOptions).map(o => o.value).join(',') : '';
    else hidden.value = '';
  };
  type.addEventListener('change', sync);
  branch?.addEventListener('change', sync);
  customer?.addEventListener('change', sync);
  document.getElementById('pushNotificationForm')?.addEventListener('submit', () => sync());
  sync();
})();

// v2.11.0 — Modern Admin shell interactions
(() => {
  const body = document.body;
  const menuBtn = document.getElementById('mobileMenuBtn');
  const closeBtn = document.getElementById('sidebarClose');
  const backdrop = document.getElementById('sidebarBackdrop');
  const closeMenu = () => body.classList.remove('sidebar-open');
  menuBtn?.addEventListener('click', () => body.classList.add('sidebar-open'));
  closeBtn?.addEventListener('click', closeMenu);
  backdrop?.addEventListener('click', closeMenu);
  document.querySelectorAll('.modern-sidebar a').forEach(a => a.addEventListener('click', closeMenu));

  const themeBtn = document.getElementById('adminThemeToggle');
  const applyTheme = (dark) => {
    document.documentElement.classList.toggle('admin-dark', dark);
    if (themeBtn) themeBtn.textContent = dark ? '☀' : '☾';
    if (themeBtn) themeBtn.title = dark ? 'الوضع الفاتح' : 'الوضع الداكن';
  };
  let dark = false;
  try { dark = localStorage.getItem('ordarat_admin_theme') === 'dark'; } catch (e) {}
  applyTheme(dark);
  themeBtn?.addEventListener('click', () => {
    dark = !document.documentElement.classList.contains('admin-dark');
    applyTheme(dark);
    try { localStorage.setItem('ordarat_admin_theme', dark ? 'dark' : 'light'); } catch (e) {}
  });

  const search = document.getElementById('adminGlobalSearch');
  const focusSearch = () => { search?.focus(); search?.select(); };
  document.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); focusSearch(); }
    if (e.key === 'Escape' && body.classList.contains('sidebar-open')) closeMenu();
  });
  search?.addEventListener('keydown', e => {
    if (e.key !== 'Enter') return;
    const value = search.value.trim();
    if (!value) return;
    window.location.href = '?tab=orders&search=' + encodeURIComponent(value);
  });
})();

// v2.11.5 — Admin Internal Orders / Call Center.
(() => {
  const modal = document.getElementById('internalOrderModal');
  const open = document.getElementById('openInternalOrder');
  if (!modal || !open) return;
  const els = {
    branch: document.getElementById('internalBranch'), zone: document.getElementById('internalZone'), type: document.getElementById('internalOrderType'),
    menuSearch: document.getElementById('internalMenuSearch'), menuResults: document.getElementById('internalMenuResults'), cartItems: document.getElementById('internalCartItems'),
    cartCount: document.getElementById('internalCartCount'), subtotal: document.getElementById('internalSubtotal'), delivery: document.getElementById('internalDelivery'), discount: document.getElementById('internalDiscount'), total: document.getElementById('internalTotal'),
    cartJson: document.getElementById('internalCartJson'), coupon: document.getElementById('internalCoupon'), applyCoupon: document.getElementById('internalApplyCoupon'),
    customerSearch: document.getElementById('internalCustomerSearch'), customerResults: document.getElementById('internalCustomerResults'), customerName: document.getElementById('internalCustomerName'), customerPhone: document.getElementById('internalCustomerPhone'), customerEmail: document.getElementById('internalCustomerEmail'),
    address: document.getElementById('internalCustomerAddress'), floor: document.getElementById('internalFloor'), notes: document.getElementById('internalCustomerNotes'), savedAddress: document.getElementById('internalSavedAddress'), lat: document.getElementById('internalLat'), lng: document.getElementById('internalLng')
  };
  let state={branches:[],menu:[],cart:[],discount:0,customer:null}, dataLoaded=false;
  const money=n=>Number(n||0).toFixed(2).replace(/\.00$/,'');
  const esc=v=>String(v??'').replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c]));
  const branch=()=>state.branches.find(b=>Number(b.id)===Number(els.branch.value));
  const sub=()=>state.cart.reduce((s,x)=>s+x.unit_price*x.quantity,0);
  function zones(){const b=branch(),zs=b?.zones||[];els.zone.innerHTML=`<option value="0">${zs.length?'اختر المنطقة أو استخدم الموقع':'لا توجد مناطق مرسومة'}</option>`+zs.map(z=>`<option value="${z.id}">${esc(z.name)} — ${money(z.delivery_fee)}</option>`).join('');totals();}
  function totals(){const b=branch(),z=(b?.zones||[]).find(x=>Number(x.id)===Number(els.zone.value));let d=els.type.value==='delivery'?(z?Number(z.delivery_fee):Number(b?.delivery_fee||0)):0;const dis=Math.min(sub(),Number(state.discount||0));els.subtotal.textContent=money(sub());els.delivery.textContent=money(d);els.discount.textContent=money(dis);els.total.textContent=money(Math.max(0,sub()-dis+d));}
  function renderBranches(){els.branch.innerHTML=state.branches.map((b,i)=>`<option value="${b.id}" ${i===0?'selected':''}>${esc(b.name)}</option>`).join('');zones();}
  function renderMenu(){const q=(els.menuSearch.value||'').trim().toLowerCase(),rows=state.menu.filter(m=>!q||`${m.name} ${m.category_name}`.toLowerCase().includes(q)).slice(0,40);els.menuResults.innerHTML=rows.map(m=>`<button type="button" class="internal-menu-card" data-add-item="${m.id}"><span><b>${esc(m.name)}</b><small>${esc(m.category_name||'')}</small></span><strong>${money(m.base_price)}</strong></button>`).join('')||'<div class="internal-empty">لا توجد أصناف مطابقة.</div>';}
  function add(id){const m=state.menu.find(x=>Number(x.id)===Number(id));if(!m)return;if((m.sizes&&m.sizes.length)||(m.addons&&m.addons.length))return configure(m);let x=state.cart.find(x=>x.item_id===Number(id)&&!x.size_id&&(!x.addon_ids||!x.addon_ids.length));if(x)x.quantity=Math.min(99,x.quantity+1);else state.cart.push({item_id:Number(m.id),item_name:m.name,size_id:0,addon_ids:[],unit_price:Number(m.base_price),quantity:1,notes:''});cart();}
  function configure(m){
    let box=document.getElementById('internalItemConfig');
    if(!box){box=document.createElement('div');box.id='internalItemConfig';box.className='internal-item-config';document.body.appendChild(box);}
    box.innerHTML=`<div class="internal-item-config-backdrop" data-config-close></div><section><header><b>تخصيص ${esc(m.name)}</b><button type="button" data-config-close>×</button></header><div class="internal-config-body">${m.sizes?.length?`<label>الحجم<select id="configSize">${m.sizes.map((z,i)=>`<option value="${z.id}" ${i===0?'selected':''}>${esc(z.name)} — ${money(z.price)}</option>`).join('')}</select></label>`:''}${m.addons?.length?`<div class="internal-config-addons"><b>الإضافات</b>${m.addons.map(a=>`<label><input type="checkbox" value="${a.id}" data-addon-price="${a.price}" data-addon-name="${esc(a.name)}"> ${esc(a.name)} <span>+${money(a.price)}</span></label>`).join('')}</div>`:''}<label>ملاحظات الصنف<textarea id="configNotes" rows=3></textarea></label></div><footer><button type="button" class="btn light" data-config-close>إلغاء</button><button type="button" class="btn primary" id="configAdd">إضافة للطلب</button></footer></section>`;
    box.classList.add('is-active');
    box.querySelectorAll('[data-config-close]').forEach(x=>x.addEventListener('click',()=>box.classList.remove('is-active')));
    box.querySelector('#configAdd').addEventListener('click',()=>{let unit=Number(m.base_price),sizeId=0,sizeName='';const sz=box.querySelector('#configSize');if(sz){sizeId=Number(sz.value);const s=(m.sizes||[]).find(x=>Number(x.id)===sizeId);if(s){unit=Number(s.price);sizeName=s.name;}}const addonIds=[],addons=[];box.querySelectorAll('.internal-config-addons input:checked').forEach(ch=>{const price=Number(ch.dataset.addonPrice||0);addonIds.push(Number(ch.value));addons.push({name:ch.dataset.addonName||'',price});unit+=price;});state.cart.push({item_id:Number(m.id),item_name:m.name,size_id:sizeId,size_name:sizeName,addon_ids:addonIds,addons,unit_price:unit,quantity:1,notes:box.querySelector('#configNotes')?.value||''});box.classList.remove('is-active');cart();});
  }
  function cart(){els.cartItems.innerHTML=state.cart.length?state.cart.map((x,i)=>`<div class="internal-cart-row"><div><b>${esc(x.item_name)}</b></div><div class="internal-cart-controls"><button type="button" data-minus="${i}">−</button><b>${x.quantity}</b><button type="button" data-plus="${i}">+</button><strong>${money(x.unit_price*x.quantity)}</strong><button type="button" class="remove" data-remove="${i}">×</button></div></div>`).join(''):'<div class="internal-empty">لم تتم إضافة أصناف بعد.</div>';els.cartCount.textContent=`${state.cart.reduce((n,x)=>n+x.quantity,0)} صنف`;els.cartJson.value=JSON.stringify(state.cart.map(x=>({item_id:x.item_id,quantity:x.quantity,size_id:x.size_id||0,addon_ids:x.addon_ids||[],notes:x.notes||''})));totals();}
  function address(a){if(!a)return;els.address.value=a.address||'';els.floor.value=a.building_floor||'';els.notes.value=a.notes||'';els.lat.value=a.latitude??'';els.lng.value=a.longitude??'';if(a.branch_id&&state.branches.some(b=>Number(b.id)===Number(a.branch_id))){els.branch.value=a.branch_id;zones();}if(a.zone_id){els.zone.value=a.zone_id;totals();}}
  function customer(c){state.customer=c;els.customerName.value=c.name||'';els.customerPhone.value=c.phone||'';els.customerEmail.value=c.email||'';els.savedAddress.innerHTML='<option value="">اختر عنوانًا محفوظًا</option>'+(c.addresses||[]).map((a,i)=>`<option value="${i}">${esc(a.label||'عنوان')} — ${esc(a.address)}</option>`).join('');if(c.addresses?.[0])address(c.addresses[0]);els.customerResults.innerHTML='';}
  async function searchCustomers(){const q=els.customerSearch.value.trim();if(q.length<2){els.customerResults.innerHTML='';return;}const r=await fetch(`ajax-orders.php?mode=customer_search&q=${encodeURIComponent(q)}`,{credentials:'same-origin',headers:{Accept:'application/json'}}),d=await r.json();if(!d.ok)return;els.customerResults._customers=d.customers||[];els.customerResults.innerHTML=(d.customers||[]).map(c=>`<button type="button" data-customer-id="${c.id}"><b>${esc(c.name||'بدون اسم')}</b><small>${esc(c.phone)}</small></button>`).join('')||'<div class="internal-empty">لا يوجد عميل مطابق.</div>';}
  async function load(){if(dataLoaded)return;open.disabled=true;open.textContent='جاري تجهيز الطلب...';try{const r=await fetch('ajax-orders.php?mode=internal_order_data',{credentials:'same-origin',headers:{Accept:'application/json'}}),d=await r.json();if(!d.ok)throw Error(d.message||'تعذر تحميل بيانات الطلب');state.branches=d.branches||[];state.menu=d.menu||[];dataLoaded=true;renderBranches();renderMenu();}catch(e){alert(e.message||'تعذر تجهيز نموذج الطلب.')}finally{open.disabled=false;open.textContent='＋ إنشاء طلب داخلي';}}
  function show(){modal.classList.add('is-active');modal.setAttribute('aria-hidden','false');document.body.classList.add('internal-order-open');load();setTimeout(()=>els.customerSearch.focus(),100)}
  function hide(){modal.classList.remove('is-active');modal.setAttribute('aria-hidden','true');document.body.classList.remove('internal-order-open');}
  open.addEventListener('click',show);modal.querySelectorAll('[data-close-internal-order]').forEach(x=>x.addEventListener('click',hide));els.branch.addEventListener('change',()=>{zones();state.discount=0;});els.zone.addEventListener('change',totals);els.type.addEventListener('change',()=>{els.address.required=els.type.value==='delivery';totals();});els.menuSearch.addEventListener('input',renderMenu);els.menuResults.addEventListener('click',e=>{const b=e.target.closest('[data-add-item]');if(b)add(Number(b.dataset.addItem));});els.cartItems.addEventListener('click',e=>{const i=Number(e.target.dataset.minus??e.target.dataset.plus??e.target.dataset.remove);if(!Number.isInteger(i)||!state.cart[i])return;if(e.target.dataset.minus)state.cart[i].quantity=Math.max(1,state.cart[i].quantity-1);else if(e.target.dataset.plus)state.cart[i].quantity=Math.min(99,state.cart[i].quantity+1);else state.cart.splice(i,1);cart();});
  let ct;els.customerSearch.addEventListener('input',()=>{clearTimeout(ct);ct=setTimeout(searchCustomers,250);});els.customerResults.addEventListener('click',e=>{const b=e.target.closest('[data-customer-id]');if(!b)return;const c=(els.customerResults._customers||[]).find(x=>Number(x.id)===Number(b.dataset.customerId));if(c)customer(c);});els.savedAddress.addEventListener('change',()=>{const c=state.customer,a=(c?.addresses||[])[Number(els.savedAddress.value)];if(a)address(a);});
  document.getElementById('internalUseLocation')?.addEventListener('click',()=>{if(!navigator.geolocation)return alert('المتصفح لا يدعم تحديد الموقع.');navigator.geolocation.getCurrentPosition(p=>{els.lat.value=p.coords.latitude;els.lng.value=p.coords.longitude;alert('تم حفظ إحداثيات الموقع وسيتم تحديد المنطقة تلقائيًا عند إنشاء الطلب.');},()=>alert('تعذر الوصول إلى موقع الجهاز.'),{enableHighAccuracy:true,timeout:10000,maximumAge:60000});});
  els.applyCoupon.addEventListener('click',async()=>{const code=els.coupon.value.trim();if(!code){state.discount=0;return totals();}const csrf=document.querySelector('#internalOrderForm input[name="csrf"]')?.value||'';try{const r=await fetch('../api.php?action=apply_coupon',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({csrf,code,subtotal:sub(),phone:els.customerPhone.value.trim()})}),d=await r.json();if(!d.ok)throw Error(d.message||'الكوبون غير صالح');state.discount=Number(d.discount||0);totals();alert(d.message||'تم تطبيق الكوبون.');}catch(e){state.discount=0;totals();alert(e.message||'تعذر تطبيق الكوبون.');}});
  document.getElementById('internalOrderForm').addEventListener('submit',e=>{if(!state.cart.length){e.preventDefault();return alert('أضف صنفًا واحدًا على الأقل.');}if(els.type.value==='delivery'&&!els.address.value.trim()){e.preventDefault();return alert('عنوان التوصيل مطلوب.');}els.cartJson.value=JSON.stringify(state.cart.map(x=>({item_id:x.item_id,quantity:x.quantity,size_id:x.size_id||0,addon_ids:x.addon_ids||[],notes:x.notes||''})));});
})();
