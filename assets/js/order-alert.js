(function(){
  'use strict';
  const toggle=document.getElementById('orderSoundToggle');
  const icon=document.getElementById('orderSoundIcon');
  const badge=document.getElementById('orderAlertBadge');
  if(!toggle) return;

  const KEY='ordarat_order_sound_enabled_v1';
  const LAST='ordarat_order_alert_last_id_v1';
  let enabled=localStorage.getItem(KEY)==='1';
  let lastId=parseInt(localStorage.getItem(LAST)||'0',10)||0;
  let audioCtx=null;
  let pollBusy=false;
  let alertCount=0;
  let bootstrapped=false;

  function setUI(){
    toggle.classList.toggle('is-enabled',enabled);
    icon.textContent=enabled?'🔔':'🔕';
    toggle.title=enabled?'صوت الطلبات مفعّل — اضغط لإيقافه':'تفعيل صوت الطلبات';
  }
  setUI();

  function audioUnlock(){
    try{
      const C=window.AudioContext||window.webkitAudioContext;
      if(!C) return false;
      if(!audioCtx) audioCtx=new C();
      if(audioCtx.state==='suspended') audioCtx.resume().catch(()=>{});
      return true;
    }catch(e){return false;}
  }

  function beep(test){
    if(!enabled && !test) return;
    if(!audioUnlock() || !audioCtx) return;
    const now=audioCtx.currentTime;
    const gain=audioCtx.createGain();
    gain.gain.setValueAtTime(0.0001,now);
    gain.gain.exponentialRampToValueAtTime(0.18,now+0.015);
    gain.gain.exponentialRampToValueAtTime(0.0001,now+0.48);
    gain.connect(audioCtx.destination);
    const osc=audioCtx.createOscillator();
    osc.type='sine';
    osc.frequency.setValueAtTime(880,now);
    osc.frequency.setValueAtTime(1174.66,now+0.14);
    osc.connect(gain);
    osc.start(now); osc.stop(now+0.5);
    osc.onended=()=>{try{gain.disconnect();osc.disconnect();}catch(e){}};
    if(!test){
      setTimeout(()=>beepSecond(),260);
    }
  }
  function beepSecond(){
    if(!enabled || !audioCtx) return;
    const now=audioCtx.currentTime;
    const gain=audioCtx.createGain();
    gain.gain.setValueAtTime(0.0001,now);
    gain.gain.exponentialRampToValueAtTime(0.13,now+0.015);
    gain.gain.exponentialRampToValueAtTime(0.0001,now+0.34);
    gain.connect(audioCtx.destination);
    const osc=audioCtx.createOscillator();
    osc.type='sine'; osc.frequency.value=1046.5; osc.connect(gain); osc.start(now); osc.stop(now+0.35);
    osc.onended=()=>{try{gain.disconnect();osc.disconnect();}catch(e){}};
  }

  function toast(order){
    let box=document.getElementById('orderAlertToast');
    if(!box){
      box=document.createElement('div'); box.id='orderAlertToast'; box.className='order-alert-toast';
      document.body.appendChild(box);
    }
    const amount=Number(order.total||0).toLocaleString('ar-EG',{maximumFractionDigits:2});
    box.innerHTML='<div class="order-alert-toast-icon">🔔</div><div><b>طلب جديد #'+escapeHtml(order.order_number||'')+'</b><small>'+escapeHtml(order.customer_name||'عميل')+' • '+amount+' ج.م'+(order.branch_name?' • '+escapeHtml(order.branch_name):'')+'</small></div><button type="button" aria-label="إغلاق">×</button>';
    box.classList.add('show');
    box.querySelector('button').onclick=()=>box.classList.remove('show');
    clearTimeout(box._timer); box._timer=setTimeout(()=>box.classList.remove('show'),7000);
  }
  function escapeHtml(v){return String(v).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[c]));}
  function notify(order){
    if(!('Notification' in window)) return;
    if(Notification.permission==='granted'){
      try{new Notification('طلب جديد #'+(order.order_number||''),{body:(order.customer_name||'عميل')+' • '+Number(order.total||0).toLocaleString('ar-EG')+' ج.م'+(order.branch_name?' • '+order.branch_name:'')});}catch(e){}
    }
  }

  async function requestPermission(){
    try{
      if('Notification' in window && Notification.permission==='default') await Notification.requestPermission();
    }catch(e){}
  }

  toggle.addEventListener('click',async function(){
    enabled=!enabled;
    localStorage.setItem(KEY,enabled?'1':'0');
    setUI();
    if(enabled){
      audioUnlock();
      beep(true);
      await requestPermission();
    }
  });
  document.addEventListener('pointerdown',()=>{if(enabled) audioUnlock();},{passive:true});

  async function poll(){
    if(pollBusy) return;
    pollBusy=true;
    try{
      const bootstrap=!bootstrapped && lastId<=0;
      const url='ajax-orders.php?mode=order_alert&since='+encodeURIComponent(lastId)+'&bootstrap='+(bootstrap?'1':'0')+'&_='+Date.now();
      const r=await fetch(url,{credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}});
      if(!r.ok) throw new Error('HTTP '+r.status);
      const data=await r.json();
      if(!data||!data.ok) return;
      if(bootstrap){
        lastId=Number(data.latest_id||0)||0;
        localStorage.setItem(LAST,String(lastId));
        bootstrapped=true;
        return;
      }
      bootstrapped=true;
      const orders=Array.isArray(data.new_orders)?data.new_orders:[];
      if(Number(data.latest_id||0)>lastId){
        lastId=Number(data.latest_id)||lastId;
        localStorage.setItem(LAST,String(lastId));
      }
      if(!orders.length) return;
      alertCount+=orders.length;
      if(badge){badge.hidden=false;badge.textContent=String(Math.min(alertCount,99));}
      orders.forEach((order,i)=>{
        if(enabled){setTimeout(()=>beep(false),i*650);}
        toast(order); notify(order);
      });
      // If the admin is currently on Orders, refresh the list after the alert.
      if(document.getElementById('ordersList') && typeof window.ordaratRefreshOrders==='function'){
        setTimeout(()=>window.ordaratRefreshOrders(),450);
      }
    }catch(e){}
    finally{pollBusy=false;}
  }

  if(badge) badge.addEventListener('click',()=>{alertCount=0;badge.hidden=true;});
  setTimeout(poll,900);
  setInterval(poll,5000);
})();
