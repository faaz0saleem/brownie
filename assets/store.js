/* Fudgio shared storefront logic: catalog + cart (used by every page) */
var FUDGIO = { whatsapp:'', email:'faaz.saleem@fudgio.com', currency:'Rs', freeOver:2500, deliveryFee:150, city:'Lahore' };

/* Three flavours, and exactly three ways to buy each one: a single brownie to
   try it, a box of 6, or a box of 9. Keep this list in step with db_seed() in
   api/db.php — the API is the source of truth once the site is live, and
   loadLiveStock() below overwrites these prices with whatever the admin has
   set. This copy exists so the page is never blank while that request runs. */
var PRODUCTS = [
  { id:'chocolate', slug:'chocolate', path:'/brownies/classic-chocolate', image:'/assets/brownie-chocolate.svg', name:'Classic Chocolate', emoji:'🍫',
    gradient:'linear-gradient(135deg,#0b0a0a,#ff6a13)', featured:true, containsNuts:false,
    tagline:'The original, impossibly fudgy',
    desc:'Dense, gooey and deeply chocolatey with a crackly, paper-thin top. Made from our secret small-batch recipe using premium dark chocolate and real butter. The one everyone comes back for.',
    sizes:[{label:'Single brownie',pieces:1,price:190},{label:'Box of 6',pieces:6,price:900},{label:'Box of 9',pieces:9,price:1290}],
    allergens:['Gluten (wheat)','Dairy','Eggs','Soy'] },
  { id:'nutty-delight', slug:'nutty-delight', path:'/brownies/nutty-delight', image:'/assets/brownie-nutty.svg', name:'Nutty Delight', emoji:'🌰',
    gradient:'linear-gradient(135deg,#ff6a13,#ff2e88)', featured:true, containsNuts:true,
    tagline:'Loaded with toasted nuts',
    desc:'A rich chocolate brownie packed with roasted walnuts and hazelnuts for a satisfying crunch in every bite. Made from our secret small-batch recipe. For serious nut lovers.',
    sizes:[{label:'Single brownie',pieces:1,price:220},{label:'Box of 6',pieces:6,price:1050},{label:'Box of 9',pieces:9,price:1490}],
    allergens:['Tree nuts (walnut, hazelnut)','Gluten (wheat)','Dairy','Eggs','Soy'] },
  { id:'salted-caramel', slug:'salted-caramel', path:'/brownies/salted-caramel', image:'/assets/brownie-caramel.svg', name:'Salted Caramel', emoji:'🍯',
    gradient:'linear-gradient(135deg,#ff2e88,#0b0a0a)', featured:true, containsNuts:false,
    tagline:'Sweet, salty, unforgettable',
    desc:'Ribbons of golden salted caramel swirled through a fudgy chocolate brownie and finished with a pinch of flaky sea salt. Made from our secret small-batch recipe. The perfect balance of sweet and salty.',
    sizes:[{label:'Single brownie',pieces:1,price:220},{label:'Box of 6',pieces:6,price:1050},{label:'Box of 9',pieces:9,price:1490}],
    allergens:['Gluten (wheat)','Dairy','Eggs','Soy'] }
];
function getProduct(slug){ for(var i=0;i<PRODUCTS.length;i++) if(PRODUCTS[i].slug===slug) return PRODUCTS[i]; return null; }
function fromPrice(p){ return Math.min.apply(null, p.sizes.map(function(s){return s.price;})); }

/* ---- Live stock & prices from the admin ----------------------------------
   The catalog above renders instantly so the page is never blank, then this
   layers the real numbers on top. Without it the admin's "out of stock" switch
   would have no effect on the shop and a customer could reach checkout with a
   brownie we cannot bake. `stock` is undefined until this resolves, and
   inStock() treats undefined as available so nothing is hidden by mistake. */
function inStock(p){ return !p || p.stock === undefined || p.stock > 0; }
function loadLiveStock(done){
  var finish = function(){ if(done) done(); };
  try{
    var x = new XMLHttpRequest();
    x.open('GET','/api/products',true);
    x.timeout = 6000;
    x.onload = function(){
      try{
        var rows = JSON.parse(x.responseText);
        // Only trust a well-formed, non-empty catalog. Anything else is left
        // alone: showing the brownies we know about beats greying out the whole
        // menu because one response came back odd.
        if(Object.prototype.toString.call(rows) !== '[object Array]' || !rows.length) return finish();
        var live = {}, matched = 0;
        rows.forEach(function(r){ if(r && r.slug) live[r.slug] = r; });
        PRODUCTS.forEach(function(p){ if(live[p.slug]) matched++; });
        if(!matched) return finish();      // slugs don't line up — don't guess
        PRODUCTS.forEach(function(p){
          var r = live[p.slug];
          if(!r) return;                                       // leave as-is
          if(r.active === false){ p.stock = 0; return; }        // hidden by the admin
          if(r.stock !== undefined && r.stock !== null && !isNaN(Number(r.stock))) p.stock = Number(r.stock);
          if(r.sizes && r.sizes.length) p.sizes = r.sizes;
          // A real photo uploaded in the admin always beats the drawn default.
          if(r.imageUrl) p.image = r.imageUrl;
        });
      }catch(e){}
      finish();
    };
    x.onerror = finish; x.ontimeout = finish;
    x.send();
  }catch(e){ finish(); }
}


/* The art for a product: its photo if one has been uploaded, otherwise the
   drawn brownie, otherwise the emoji. Images are decorative here — the name
   sits next to them in text — so alt stays empty for screen readers. */
function productArtHTML(p, cls){
  if(p.image) return '<img class="'+(cls||'art-img')+'" src="'+p.image+'" alt="" loading="lazy" decoding="async"/>';
  return '<span>'+p.emoji+'</span>';
}

function money(n){ return FUDGIO.currency + ' ' + Number(n).toLocaleString('en-US'); }
// A line with a print colour is a bandana, left over from when the shop sold them.
function getCart(){ try{ return JSON.parse(localStorage.getItem('fudgio_cart')||'[]').filter(function(i){ return i && !i.color; }); }catch(e){ return []; } }
function saveCart(c){ localStorage.setItem('fudgio_cart', JSON.stringify(c)); updateCount(); cartChanged(); }
function cartQty(){ return getCart().reduce(function(s,i){return s+i.qty;},0); }
function updateCount(){ var el=document.getElementById('cartCount'); if(el) el.textContent=cartQty(); }
function cartSubtotal(){ return getCart().reduce(function(s,i){return s+i.price*i.qty;},0); }
function cartDelivery(){
  var c=getCoupon(), sub=cartSubtotal();
  if(c && c.kind==='freeship' && couponApplies(c, sub)) return 0;
  return sub>=FUDGIO.freeOver?0:FUDGIO.deliveryFee;
}
function cartTotal(){ return cartSubtotal()-cartDiscount()+cartDelivery(); }

/* ---- Discount codes -------------------------------------------------------
   The code a shopper typed (or that came with a creator's ?ref= link) is kept
   in this browser with what it does, so the cart can show the saving straight
   away. The server checks it again, against the real basket, when the order
   is placed — this is only the preview. */
function getCoupon(){ try{ var c=JSON.parse(localStorage.getItem('fud_coupon')||'null'); return c && c.code ? c : null; }catch(e){ return null; } }
function setCoupon(c){ try{ if(c) localStorage.setItem('fud_coupon', JSON.stringify(c)); else localStorage.removeItem('fud_coupon'); }catch(e){} }
function couponApplies(c, sub){ return !!c && sub >= (c.minSubtotal||0); }
function cartDiscount(){
  var c=getCoupon(), sub=cartSubtotal();
  if(!couponApplies(c, sub)) return 0;
  if(c.kind==='percent') return Math.min(sub, Math.round(sub*c.value/100));
  if(c.kind==='fixed') return Math.min(sub, c.value);
  return 0;
}
function couponPost(url, data, cb){
  var x=new XMLHttpRequest(); x.open('POST', url, true); x.setRequestHeader('Content-Type','application/json'); x.timeout=12000;
  x.onload=function(){ var d=null; try{ d=JSON.parse(x.responseText); }catch(e){} cb(x.status, d||{}); };
  x.onerror=x.ontimeout=function(){ cb(0, {}); };
  x.send(JSON.stringify(data));
}
/** Asks the server about a code; on success it becomes the applied code. cb(errorMessage|null, info) */
function checkCoupon(code, cb){
  code=String(code||'').trim();
  if(!code){ cb('Enter a discount code.'); return; }
  couponPost('/api/coupon/check', { code: code, subtotal: cartSubtotal() }, function(status, d){
    if(status===200 && d.code){ setCoupon({ code:d.code, kind:d.kind, value:d.value, minSubtotal:d.minSubtotal||0, label:d.label, creator:d.creator||'' }); cb(null, d); }
    else if(status===0) cb('Could not check the code — please check your connection.');
    else { cb(d.error || 'That discount code is not valid.'); }
  });
}
/** Re-reads the applied code (its value may have changed, or it may have ended). cb(removedMessage|null) */
function refreshCoupon(cb){
  var c=getCoupon(); if(!c){ cb && cb(null); return; }
  couponPost('/api/coupon/check', { code: c.code, subtotal: cartSubtotal() }, function(status, d){
    if(status===200 && d.code){ setCoupon({ code:d.code, kind:d.kind, value:d.value, minSubtotal:d.minSubtotal||0, label:d.label, creator:d.creator||c.creator||'' }); cb && cb(null); }
    else if(status>=400 && status<500 && status!==429){ setCoupon(null); cb && cb((d.error||'That code no longer works') + ' It has been removed.'); }
    else cb && cb(null);   // offline or busy: keep it, the order will check it
  });
}
function escHTML(s){ return String(s==null?'':s).replace(/[&<>"']/g, function(ch){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]; }); }
/** The discount box for the cart and checkout. The page sets window.couponRerender to repaint. */
function couponBoxHTML(msg){
  var c=getCoupon(), sub=cartSubtotal();
  if(c){
    var short = couponApplies(c, sub) ? '' : '<div class="coupon-note">Add '+money(c.minSubtotal-sub)+' more to use this code (it needs '+money(c.minSubtotal)+').</div>';
    return '<div class="coupon-box on"><div class="coupon-applied"><span class="coupon-tag">🏷️ '+escHTML(c.code)+'</span>'
      +'<span class="coupon-what">'+escHTML(c.label||'')+(c.creator?' · via '+escHTML(c.creator):'')+'</span>'
      +'<button type="button" class="coupon-rm" onclick="removeCoupon()">Remove</button></div>'+short
      +(msg?'<div class="coupon-msg">'+escHTML(msg)+'</div>':'')+'</div>';
  }
  return '<div class="coupon-box"><form class="coupon-form" onsubmit="applyCouponForm(this);return false">'
    +'<input name="code" placeholder="Discount code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="30" aria-label="Discount code"/>'
    +'<button type="submit" class="btn btn-ghost">Apply</button></form>'
    +(msg?'<div class="coupon-msg err">'+escHTML(msg)+'</div>':'')+'</div>';
}
function applyCouponForm(f){
  var b=f.querySelector('button'); b.disabled=true; b.textContent='…';
  checkCoupon(f.code.value, function(err, d){
    if(window.couponRerender) window.couponRerender(err || (d && d.note) || '');
    if(!err) toast('🎉 '+d.code+' applied — '+d.label);
  });
}
function removeCoupon(){ setCoupon(null); if(window.couponRerender) window.couponRerender(''); }
/** A summary line for the saving, or '' when there is none. */
function discountRowHTML(){
  var c=getCoupon(), d=cartDiscount();
  return d>0 ? '<div class="srow disc"><span>Discount ('+escHTML(c.code)+')</span><span>−'+money(d)+'</span></div>' : '';
}
function addToCart(product, sizeLabel, price, qty){
  var cart=getCart(), key=product.id+'::'+(sizeLabel||'');
  var ex=cart.filter(function(i){return i.key===key;})[0];
  if(ex) ex.qty+=qty;
  else cart.push({key:key,id:product.id,name:product.name,emoji:product.emoji,image:product.image||'',gradient:product.gradient,size:sizeLabel||'',price:price,qty:qty});
  saveCart(cart); toast(qty+' × '+product.name+' added 🎉');
}
var _tt;
function toast(m, ms){ var t=document.getElementById('toast'); if(!t)return; t.textContent=m; t.classList.add('show'); clearTimeout(_tt); _tt=setTimeout(function(){t.classList.remove('show');},ms||2000); }

/* mobile hamburger + active nav (runs on every page) */
(function(){
  function ready(fn){ if(document.readyState!=='loading') fn(); else document.addEventListener('DOMContentLoaded',fn); }
  ready(function(){
    var nav=document.querySelector('.site-header .nav'); if(!nav) return;
    var links=nav.querySelector('.nav-links'); var cart=nav.querySelector('.cart-btn');
    if(links && cart){
      var b=document.createElement('button'); b.className='menu-toggle'; b.setAttribute('aria-label','Menu'); b.innerHTML='☰';
      b.onclick=function(){ links.classList.toggle('open'); };
      nav.insertBefore(b, cart);
    }
    // highlight the current page in the nav
    var here=location.pathname.replace(/\/$/,'')||'/';
    (links?links.querySelectorAll('a'):[]).forEach(function(a){
      var href=a.getAttribute('href')||''; var path=href.split('#')[0].replace(/\/$/,'')||'/';
      if((here==='/'&&href.indexOf('#')===0)) return;
      if(path===here && !(here==='/' && href.charAt(0)==='#')) a.classList.add('active');
    });
    // Footer bits that appear on every page, filled here so each page does not
    // need its own copy of the same two lines.
    var yr=document.getElementById('yr'); if(yr) yr.textContent=new Date().getFullYear();
    var mail=document.getElementById('mail');
    if(mail && FUDGIO.email){ mail.href='mailto:'+FUDGIO.email; if(!mail.textContent.trim()) mail.textContent=FUDGIO.email; }
    updateCount();
  });
})();

/* validation helpers */
function validEmail(e){ return /^[^\s@]+@[^\s@]+\.[a-zA-Z]{2,}$/.test((e||'').trim()); }
function validPhone(p){ var d=(p||'').replace(/\D/g,''); return d.length>=10 && d.length<=15; }

/* ---- Anonymous analytics for the admin (fire-and-forget) ----------------
   A visitor id (kept in this browser) and a shopping session that ends after
   30 minutes of inactivity. Each page view is counted once; a visible tab
   says "still here" every 30 seconds and sends its cart whenever it changes,
   so the admin can show who is on the site now, time on site, the path from
   visit to order, and abandoned carts. No names, phones or emails are sent. */
var FUD_VID = '', FUD_SID = '';
(function(){
  try{
    FUD_VID = localStorage.getItem('fud_vid') || '';
    if(!FUD_VID){ FUD_VID = Date.now().toString(36)+Math.random().toString(36).slice(2,8); localStorage.setItem('fud_vid', FUD_VID); }
    var s = null; try{ s = JSON.parse(localStorage.getItem('fud_sess') || 'null'); }catch(e){}
    if(!s || !s.id || Date.now() - s.at > 30*60*1000) s = { id: Date.now().toString(36) + Math.random().toString(36).slice(2,10) };
    FUD_SID = s.id; s.at = Date.now(); localStorage.setItem('fud_sess', JSON.stringify(s));
  }catch(e){}
})();
function cartSnapshot(){
  return { items: getCart().map(function(i){ return { id:i.id, size:i.size, qty:i.qty }; }), value: cartSubtotal() };
}
function sendStat(url, data){
  if(!FUD_SID) return;
  try{
    var s = JSON.parse(localStorage.getItem('fud_sess') || 'null');
    if(s && s.id === FUD_SID){ s.at = Date.now(); localStorage.setItem('fud_sess', JSON.stringify(s)); }
  }catch(e){}
  var body = JSON.stringify(Object.assign({ sid:FUD_SID, visitor:FUD_VID, page:location.pathname || '/' }, data || {}));
  try{
    if(navigator.sendBeacon && navigator.sendBeacon(url, new Blob([body], { type:'application/json' }))) return;
    var x = new XMLHttpRequest(); x.open('POST', url, true); x.setRequestHeader('Content-Type','application/json'); x.send(body);
  }catch(e){}
}
var _cartTimer = null;
function cartChanged(){ clearTimeout(_cartTimer); _cartTimer = setTimeout(function(){ sendStat('/api/ping', { cart: cartSnapshot() }); }, 800); }
/* A creator's link (fudgio.com/?ref=CODE, or ?code=CODE on any page) applies
   their code for the visitor, counts the click for the creator, and then tidies
   the address bar so the code is not shared on by accident. */
var FUD_REF = '';
(function(){
  var q; try{ q = new URLSearchParams(location.search); }catch(e){ return; }
  var code = (q.get('ref') || q.get('code') || '').replace(/[^A-Za-z0-9_-]/g, '').slice(0, 30);
  if(!code) return;
  FUD_REF = code.toUpperCase();
  try{ q.delete('ref'); q.delete('code'); history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + location.hash); }catch(e){}
  couponPost('/api/ref', { code: code }, function(status, d){
    if(status !== 200 || !d.code) return;
    setCoupon({ code:d.code, kind:d.kind, value:d.value, minSubtotal:d.minSubtotal||0, label:d.label, creator:d.creator||'' });
    var show = function(){ toast('🎉 Code '+d.code+' applied — '+d.label+(d.creator?' from '+d.creator:'')+'. It is waiting in your cart.', 6000); };
    if(document.readyState !== 'loading') show(); else document.addEventListener('DOMContentLoaded', show);
    if(window.couponRerender) window.couponRerender('');
  });
})();
(function(){
  var utm = ''; try{ utm = new URLSearchParams(location.search).get('utm_source') || ''; }catch(e){}
  if(FUD_REF && !utm) utm = 'creator:' + FUD_REF;
  sendStat('/api/visit', { ref: document.referrer || '', utm: utm, cart: cartSnapshot() });
  setInterval(function(){ if(document.visibilityState === 'visible') sendStat('/api/ping'); }, 30000);
  // Leaving or hiding the tab records the last moment the visitor was here.
  document.addEventListener('visibilitychange', function(){ if(document.visibilityState === 'hidden') sendStat('/api/ping'); });
})();

/* ---- Store settings: announcement bar, delivery pricing, open/closed ----
   The admin owns the delivery fee and the free-delivery threshold, and the
   server charges from those values. Fetching them here keeps the cart's
   arithmetic identical to the server's instead of quoting from a stale
   hardcoded copy. The defaults in FUDGIO above are only what shows for the
   fraction of a second before this resolves. ---- */
var FUDGIO_SLOGAN = 'Life is short. Eat the brownie. 🍫 Handcrafted brownies, delivered fresh across Lahore — Cash on Delivery.';
var STORE_OPEN = true;
/* True when an SMS gateway is configured server-side, which is what decides
   whether checkout asks for a texted code. Read by checkout.html. */
var FUDGIO_SMS = false;
var _settingsWaiters = [];
/** Runs fn once store settings have loaded (or immediately if already done). */
function onStoreSettings(fn){ _settingsWaiters ? _settingsWaiters.push(fn) : fn(); }

(function(){
  function ready(fn){ if(document.readyState!=='loading') fn(); else document.addEventListener('DOMContentLoaded',fn); }

  function applySettings(d){
    if(!d) return;
    if(typeof d.deliveryFee === 'number') FUDGIO.deliveryFee = d.deliveryFee;
    if(typeof d.freeDeliveryOver === 'number') FUDGIO.freeOver = d.freeDeliveryOver;
    if(d.currency) FUDGIO.currency = d.currency;
    if(d.storeOpen === false) STORE_OPEN = false;
    FUDGIO_SMS = !!d.smsVerification;
  }

  function finish(){
    var q=_settingsWaiters; _settingsWaiters=null;
    if(q) q.forEach(function(fn){ try{ fn(); }catch(e){} });
  }

  ready(function(){
    var bar=document.getElementById('sloganBar');
    if(!bar){
      bar=document.createElement('div');
      bar.id='sloganBar'; bar.className='slogan-bar';
      bar.innerHTML='<div class="wrap slogan-inner"><span class="slogan-text">'+FUDGIO_SLOGAN+'</span></div>';
      document.body.insertBefore(bar, document.body.firstChild);
    }
    try{
      var x=new XMLHttpRequest(); x.open('GET','/api/storefront',true); x.timeout=6000;
      x.onload=function(){
        try{
          var d=JSON.parse(x.responseText);
          applySettings(d);
          if(d && d.announcement){ bar.querySelector('.slogan-text').textContent=d.announcement; }
          if(!STORE_OPEN) showClosedNotice();
        }catch(e){}
        finish();
      };
      x.onerror=finish; x.ontimeout=finish;
      x.send();
    }catch(e){ finish(); }
  });

  /* When the admin closes the store, say so at the top of every page rather
     than letting someone fill in a whole checkout and be refused at the end. */
  function showClosedNotice(){
    if(document.getElementById('closedNotice')) return;
    var n=document.createElement('div');
    n.id='closedNotice'; n.className='closed-notice';
    n.innerHTML='<div class="wrap">😴 <strong>We’re not taking orders right now.</strong> '
      +'You can still browse the menu — please check back soon.</div>';
    var bar=document.getElementById('sloganBar');
    if(bar && bar.nextSibling) document.body.insertBefore(n, bar.nextSibling);
    else document.body.insertBefore(n, document.body.firstChild);
  }
})();

/* ---- Entrance animations ------------------------------------------------
   Purely decorative, and deliberately opt-in per element: `.fu-hidden` (the
   class that sets opacity:0) is only ever added here, immediately before the
   element is handed to the observer. Anything the observer never sees stays
   visible.

   revealIn() is re-runnable and skips elements it has already handled, so
   code that injects markup later — the menu grid re-rendering with live
   stock, a product page building itself — just calls it again. Doing this
   with a plain CSS rule instead would blank out every re-rendered card,
   because the replacements are new nodes that nothing is observing. ---- */
var _fuIO = null, _fuSeen = 0;
var FU_REVEAL_SELECTOR = '.section-head,.card,.feature,.step,.quote,.cta-band,.panel,.pd-art,.pd-info,.tile,.faq-list details,.areas li';
function revealIn(root){
  if(!_fuIO) return;                                  // disabled: nothing to do
  var scope = root || document;
  var targets = scope.querySelectorAll(FU_REVEAL_SELECTOR);
  Array.prototype.forEach.call(targets, function(t){
    if(t.getAttribute('data-fu-reveal')) return;      // already being watched
    t.setAttribute('data-fu-reveal','1');
    t.style.animationDelay = Math.min((_fuSeen++ % 4) * 60, 180) + 'ms';
    t.classList.add('fu-hidden');
    _fuIO.observe(t);
  });
}
(function(){
  function ready(fn){ if(document.readyState!=='loading') fn(); else document.addEventListener('DOMContentLoaded',fn); }
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if(reduce || !('IntersectionObserver' in window)) return;   // _fuIO stays null
  _fuIO = new IntersectionObserver(function(entries){
    entries.forEach(function(e){ if(e.isIntersecting){ e.target.classList.add('reveal'); _fuIO.unobserve(e.target); } });
  },{rootMargin:'0px 0px -40px 0px',threshold:0});
  ready(function(){ revealIn(document); });
})();

/* ---- Quick-add straight from a product card ---- */
function quickAdd(ev, slug){
  ev.preventDefault(); ev.stopPropagation();
  var p=getProduct(slug); if(!p) return;
  if(!inStock(p)){ toast(p.name+' is sold out right now'); return; }
  var s=p.sizes[0];
  addToCart(p, s.label, s.price, 1);
}

/* ---- Render a product card (shared by home & menu) ---- */
function productCardHTML(p){
  var out = !inStock(p);
  return '<a class="card'+(out?' is-sold-out':'')+'" href="'+(p.path||('/product?b='+p.slug))+'">'
    +'<div class="card-art" style="background:'+p.gradient+'">'
    +(p.featured?'<span class="fav">★ Signature</span>':'')
    +(p.containsNuts?'<span class="nut-tag">⚠️ Contains nuts</span>':'')
    + productArtHTML(p)
    +(out?'<span class="sold-out-flag">Sold out</span>'
         :'<button class="quick-add" onclick="quickAdd(event,\''+p.slug+'\')">+ Quick add</button>')
    +'</div>'
    +'<div class="card-body"><h3>'+p.name+'</h3><div class="tagline">'+p.tagline+'</div>'
    +'<div class="card-foot"><div class="price">'+(out?'Sold out':'from '+money(fromPrice(p)))+'</div>'
    +'<span class="card-btn">'+(out?'See details →':'Choose →')+'</span></div></div></a>';
}

/* A campaign link can preselect a pack by piece count without altering
   inventory, pricing or cart behaviour. Unrecognised sizes are ignored. */
function getSizeByPieces(sizes, pieces){
  if(!/^[1-9][0-9]*$/.test(String(pieces))) return null;
  for(var i=0;i<sizes.length;i++){
    if(Number(sizes[i].pieces)===Number(pieces)) return sizes[i];
  }
  return null;
}

function renderHeroOffer(){
  var link=document.getElementById('heroOfferLink'), quote=document.getElementById('heroOfferQuote');
  if(!link || !quote) return;
  var p=getProduct('chocolate');
  var size=p && getSizeByPieces(p.sizes || [], 6);
  var eligible=STORE_OPEN && p && inStock(p) && size && Number.isFinite(Number(size.price)) && Number(size.price)>0;
  link.href=eligible ? p.path+'?size=6' : '/menu';
  link.textContent=eligible ? 'Shop the Classic box of 6' : 'Browse the menu';
  quote.hidden=!eligible;
  if(eligible){
    var delivery=Number(size.price)>=FUDGIO.freeOver ? 0 : FUDGIO.deliveryFee;
    quote.textContent=money(size.price)+(delivery ? ' + '+money(delivery)+' Lahore delivery.' : ' with free Lahore delivery.')+' Pay cash at your door.';
  }
}

/* Render the grid now, then re-render once real stock arrives. Each paint
   replaces every card node, so the reveal observer has to be pointed at the
   new ones or they would sit at opacity:0 forever. */
function renderGrid(id){
  var el=document.getElementById(id); if(!el) return;
  var paint=function(){ el.innerHTML = PRODUCTS.map(productCardHTML).join(''); revealIn(el); renderHeroOffer(); };
  paint();
  loadLiveStock(paint);
}

/* ---- Product detail page renderer -------------------------------------
   Shared by every brownie page so each flavour can live at its own real URL
   (/brownies/classic-chocolate) with its own title, description and schema,
   instead of three products sharing one query-string page. ---- */
function renderProductDetail(slug){
  var root=document.getElementById('root');
  if(!root) return;
  if(!getProduct(slug)){ root.innerHTML='<div class="empty"><div class="em">🤔</div><p>Brownie not found.</p><a href="/menu" class="btn btn-primary" style="margin-top:16px">See the menu</a></div>'; return; }

  // Survives a repaint so the shopper does not lose their selection when the
  // live catalogue lands a moment after first paint.
  var state=null;
  var requestedPieces=new URLSearchParams(location.search).get('size');

  /* Builds the whole page from the current catalogue entry. Called once
     immediately (so nothing is blank) and again when loadLiveStock resolves.
     It has to redraw everything, not just the stock line: the admin can
     change the photo, the prices and the sizes, and a page that only
     refreshed its stock note would keep showing the old ones — and quote a
     price the server will not honour at checkout. */
  function paint(){
    var p=getProduct(slug);
    var sizes=(p.sizes && p.sizes.length) ? p.sizes : [{label:'Standard',price:p.price||0}];

    // Keep the chosen size across a repaint when it still exists.
    var keep=state && sizes.filter(function(s){ return s.label===state.size; })[0];
    var base=keep || getSizeByPieces(sizes,requestedPieces) || sizes[0];
    state={ size:base.label, price:Number(base.price), qty:(state?state.qty:1) };

    var crumb=document.getElementById('crumbName'); if(crumb) crumb.textContent=p.name;

    var out=!inStock(p);
    var note=out
      ? '<div class="stock-note out">😔 <strong>Out of stock</strong> — this one has sold out. It will be back soon.</div>'
      : (p.stock!==undefined && p.stock<=10
          ? '<div class="stock-note low">🔥 <strong>Only '+p.stock+' left</strong> — baked fresh to order</div>'
          : '<div class="stock-note in">✅ In stock &amp; baked fresh to order</div>');
    var nut=p.containsNuts?'<div class="nut-warning">⚠️ <div><strong>Allergy warning:</strong> This brownie contains <strong>nuts</strong>. If you have a nut allergy, please do not eat it.</div></div>':'';

    var active=document.activeElement;
    var focusChoice=active && root.contains(active) && active.hasAttribute('data-size-index');
    var focusControl=active && root.contains(active) && active.id;
    root.innerHTML='<div class="pd"><div class="pd-art" style="background:'+p.gradient+'">'+productArtHTML(p,'pd-img')+'</div>'
      +'<div class="pd-info"><h1>'+p.name+'</h1><div class="tagline">'+p.tagline+'</div><div class="desc">'+p.desc+'</div>'
      +'<div class="pd-price" id="price">'+money(state.price)+'</div>'
      +note
      +nut
      +'<div class="field-label" id="sizeLabel">Choose your size</div><div class="choices" id="sizes" role="group" aria-labelledby="sizeLabel">'
      +sizes.map(function(s,i){var chosen=s.label===state.size;return '<button type="button" class="choice'+(chosen?' active':'')+'" aria-pressed="'+chosen+'" data-size-index="'+i+'">'+s.label+'<small>'+money(s.price)+'</small></button>';}).join('')
      +'</div><div class="field-label">Quantity</div>'
      +'<div class="stepper"><button id="qm" aria-label="Decrease quantity">−</button><span id="qv">'+state.qty+'</span><button id="qp" aria-label="Increase quantity">+</button></div>'
      +'<div class="pd-actions">'
      +'<button class="btn btn-ghost" id="add"'+(out?' disabled':'')+'>🛒 Add to cart · <span id="bt">'+money(state.price*state.qty)+'</span></button>'
      +'<button class="btn btn-primary" id="buy"'+(out?' disabled':'')+'>⚡ Buy now</button></div>'
      +'<div style="margin-top:10px"><a href="/cart" style="color:var(--orange);font-weight:700;font-size:.9rem">View cart →</a></div>'
      +'<div class="allergen-box"><h4>🥜 Allergen information</h4><div class="allergen-list">'+(p.allergens||[]).map(function(a){return '<span>'+a+'</span>';}).join('')+'</div></div>'
      +'<div class="cod" style="margin-top:16px">💵 Cash on Delivery only — pay when it arrives</div>'
      +'<a href="/menu" class="back-link">← Back to menu</a>'
      +'</div></div>';

    // The sticky mobile bar lives on <body>, so reuse it instead of appending
    // a second one on every repaint.
    var bb=document.querySelector('.buy-bar');
    if(!bb){
      bb=document.createElement('div'); bb.className='buy-bar';
      bb.innerHTML='<span class="bb-price" id="bbPrice"></span>'
        +'<button class="btn btn-ghost" id="bbAdd">Add</button>'
        +'<button class="btn btn-primary" id="bbBuy">⚡ Buy now</button>';
      document.body.appendChild(bb);
      document.body.classList.add('has-buy-bar');
    }

    function sync(){
      document.getElementById('bt').textContent=money(state.price*state.qty);
      document.getElementById('price').textContent=money(state.price);
      document.getElementById('qv').textContent=state.qty;
      var e=document.getElementById('bbPrice'); if(e) e.textContent=money(state.price*state.qty);
    }
    var choices=root.querySelectorAll('#sizes .choice');
    Array.prototype.forEach.call(choices,function(el){
      el.onclick=function(){
        Array.prototype.forEach.call(choices,function(e){e.classList.remove('active');e.setAttribute('aria-pressed','false');});
        el.classList.add('active');el.setAttribute('aria-pressed','true');
        var chosen=sizes[Number(el.getAttribute('data-size-index'))];
        state.size=chosen.label; state.price=Number(chosen.price); sync();
      };
    });
    document.getElementById('qm').onclick=function(){ state.qty=Math.max(1,state.qty-1); sync(); };
    document.getElementById('qp').onclick=function(){ state.qty=Math.min(20,state.qty+1); sync(); };

    var add=function(){ addToCart(getProduct(slug),state.size,state.price,state.qty); };
    var buy=function(){ add(); location.href='/checkout'; };
    document.getElementById('add').onclick=add;
    document.getElementById('buy').onclick=buy;
    var bbAdd=document.getElementById('bbAdd'), bbBuy=document.getElementById('bbBuy');
    bbAdd.onclick=add; bbBuy.onclick=buy;
    bbAdd.disabled=out; bbBuy.disabled=out;
    if(out){ document.getElementById('add').innerHTML='Out of stock'; document.getElementById('buy').innerHTML='Out of stock'; }

    sync();
    var restore=focusChoice ? root.querySelector('#sizes [aria-pressed="true"]') : focusControl ? document.getElementById(focusControl) : null;
    if(restore && !restore.disabled) restore.focus({preventScroll:true});
    revealIn(root);
  }

  paint();
  loadLiveStock(paint);
  updateCount();
}


/* ---- Scroll-linked motion ------------------------------------------------
   The header slims once you scroll, the hero picture grows into place, the
   dark statement lights up word by word, and figures count up when they come
   into view. All of it is decoration on top of content that is already in
   the page: with reduced motion, no JavaScript or a crawler, every word and
   number is simply there. One scroll listener, throttled to animation frames. */
(function(){
  function ready(fn){ if(document.readyState!=='loading') fn(); else document.addEventListener('DOMContentLoaded',fn); }
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function wrapWords(el){
    Array.prototype.slice.call(el.childNodes).forEach(function(n){
      if(n.nodeType === 3){
        var frag = document.createDocumentFragment();
        n.textContent.split(/(\s+)/).forEach(function(part){
          if(!part) return;
          if(/^\s+$/.test(part)) frag.appendChild(document.createTextNode(part));
          else { var w = document.createElement('span'); w.className = 'w'; w.textContent = part; frag.appendChild(w); }
        });
        n.parentNode.replaceChild(frag, n);
      } else if(n.nodeType === 1) wrapWords(n);
    });
  }
  ready(function(){
    var header = document.querySelector('.site-header');
    var stage = document.getElementById('heroStage');
    var story = document.querySelector('[data-words]');
    var words = [];
    if(story && !reduce){ wrapWords(story); words = story.querySelectorAll('.w'); document.documentElement.classList.add('story-js'); }
    var ticking = false;
    function frame(){
      ticking = false;
      var vh = window.innerHeight || 800;
      if(header) header.classList.toggle('scrolled', window.scrollY > 8);
      if(stage && !reduce){
        var p = Math.min(1, Math.max(0, 1 - stage.getBoundingClientRect().top / vh));
        stage.style.transform = 'scale(' + (0.9 + 0.1 * p).toFixed(4) + ')';
      }
      if(words.length){
        var r = story.getBoundingClientRect();
        var prog = Math.min(1, Math.max(0, (vh * 0.85 - r.top) / (r.height + vh * 0.35)));
        var lit = Math.round(prog * words.length);
        for(var i = 0; i < words.length; i++) words[i].classList.toggle('lit', i < lit);
      }
    }
    function onScroll(){ if(!ticking){ ticking = true; requestAnimationFrame(frame); } }
    window.addEventListener('scroll', onScroll, { passive:true });
    window.addEventListener('resize', onScroll);
    frame();

    // Figures marked data-count run up from zero the first time they are seen.
    var counters = document.querySelectorAll('[data-count]');
    if(reduce || !counters.length || !('IntersectionObserver' in window)) return;
    var io = new IntersectionObserver(function(entries){
      entries.forEach(function(e){
        if(!e.isIntersecting) return;
        io.unobserve(e.target);
        var el = e.target, to = Number(el.getAttribute('data-count')) || 0, t0 = null;
        if(!to) return;
        (function step(ts){
          if(t0 === null) t0 = ts;
          var k = Math.min(1, (ts - t0) / 1100), v = Math.round(to * (1 - Math.pow(1 - k, 3)));
          el.textContent = v.toLocaleString('en-US');
          if(k < 1) requestAnimationFrame(step);
        })(performance.now());
      });
    }, { threshold:0.6 });
    Array.prototype.forEach.call(counters, function(c){ io.observe(c); });
  });
})();
