/* ===== Fudgio — Admin dashboard logic ===== */
let CUR = 'Rs';
// Escape anything a customer typed before putting it in HTML. Order details are
// attacker-controlled text, so this is what stops a stored XSS in the dashboard.
const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) =>
  ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const RS = (n) => CUR + ' ' + Number(n).toLocaleString('en-US');
let TOKEN = localStorage.getItem('fud_admin_token') || '';
// Who is signed in: {id, name, owner, perms}. The owner can do everything;
// staff only what the owner ticked for them. The API enforces the same rules.
let ME = null;
const can = (perm) => !!ME && (ME.owner || (perm !== 'owner' && (ME.perms || []).includes(perm)));
let STATUSES = ['Pending', 'Confirmed', 'Baking', 'Out for Delivery', 'Delivered', 'Cancelled'];
const ADMIN_RECAPTCHA = (window.FUDGIO_ADMIN && window.FUDGIO_ADMIN.recaptcha) || { enabled: false, siteKey: '' };
let recaptchaScriptPromise = null;
const ORDER_ALERTS = new window.FudgioOrderAlerts({
  refresh: () => refreshOrdersIfChanged(),
  money: (total) => RS(total),
  toast: (message) => toast(message),
  openOrders: () => document.querySelector('.nav-item[data-view="orders"]').click()
});

function loadRecaptchaScript() {
  if (!ADMIN_RECAPTCHA.enabled) return Promise.resolve();
  if (window.grecaptcha && window.grecaptcha.enterprise) return Promise.resolve();
  if (recaptchaScriptPromise) return recaptchaScriptPromise;

  recaptchaScriptPromise = new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = 'https://www.google.com/recaptcha/enterprise.js?render=' + encodeURIComponent(ADMIN_RECAPTCHA.siteKey);
    script.async = true;
    script.onload = () => resolve();
    script.onerror = () => reject(new Error('Security verification could not be loaded.'));
    document.head.appendChild(script);
  });
  return recaptchaScriptPromise;
}

async function getAdminRecaptchaToken(action) {
  if (!ADMIN_RECAPTCHA.enabled) return null;
  await loadRecaptchaScript();
  if (!window.grecaptcha || !window.grecaptcha.enterprise) {
    throw new Error('Security verification is still loading. Please try again.');
  }

  return new Promise((resolve, reject) => {
    window.grecaptcha.enterprise.ready(async () => {
      try {
        const token = await window.grecaptcha.enterprise.execute(ADMIN_RECAPTCHA.siteKey, { action });
        resolve(token);
      } catch {
        reject(new Error('Security verification failed. Please try again.'));
      }
    });
  });
}

// If we're on the admin subdomain, call the main domain's API (same PHP backend).
var API_BASE = (location.hostname.indexOf('admin.') === 0)
  ? location.protocol + '//' + location.hostname.replace(/^admin\./, '') + '/api'
  : '/api';
async function api(path, opts = {}) {
  const res = await fetch(API_BASE + path, {
    ...opts, credentials: 'include',
    headers: { 'Content-Type': 'application/json', 'x-admin-token': TOKEN, ...(opts.headers || {}) }
  });
  if (res.status === 401) { logout(); throw new Error('unauthorized'); }
  if (res.status === 403) { accessChanged(); throw new Error('forbidden'); }
  return res;
}
// A 403 usually means the owner changed this account's sections while it was
// open. If so, reload to show the new set; otherwise just say no.
let checkingAccess = false;
async function accessChanged() {
  if (checkingAccess) return;
  checkingAccess = true;
  const me = await fetchMe();
  if (me && me !== 'offline' && ME && JSON.stringify(me.perms) !== JSON.stringify(ME.perms)) { location.reload(); return; }
  toast('Your account is not allowed to do that.');
  checkingAccess = false;
}

let toastTimer;
function toast(msg) {
  const t = document.getElementById('toast');
  t.textContent = msg; t.classList.add('show');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => t.classList.remove('show'), 2000);
}

// ---------- Auth ----------
// The sign-in page lists the owner and every active admin user; each signs in
// with their own password. If the list cannot be loaded (an older server), the
// page falls back to the single owner password, as it worked before.
async function loadAccounts() {
  const wrap = document.getElementById('loginWho'), sel = document.getElementById('loginUser');
  try {
    const res = await fetch(API_BASE + '/admin/accounts', { credentials: 'include' });
    const list = res.ok ? await res.json() : null;
    if (!Array.isArray(list) || !list.length) throw new Error('no accounts');
    let last = ''; try { last = localStorage.getItem('fud_admin_user') || ''; } catch {}
    sel.innerHTML = '';
    list.forEach((a) => sel.appendChild(new Option(a.name, a.id, false, a.id === last)));
    wrap.hidden = false;
  } catch {
    wrap.hidden = true;
    // If the shop cannot reach its database, say so: that also stops orders.
    try {
      const h = await (await fetch(API_BASE + '/health', { credentials: 'include' })).json();
      if (h && h.ok === false) document.getElementById('loginErr').textContent =
        'The shop cannot reach its database right now, so customers cannot place orders. See DEPLOY.md → "Is the database running?"';
    } catch {}
  }
}
async function login() {
  const err = document.getElementById('loginErr');
  const password = document.getElementById('loginToken').value;
  const user = document.getElementById('loginWho').hidden ? 'owner' : document.getElementById('loginUser').value;
  err.textContent = '';
  if (!password) { err.textContent = 'Please enter your password.'; return; }
  try {
    const recaptchaToken = await getAdminRecaptchaToken('ADMIN_LOGIN');
    const body = { user, password, recaptchaToken };
    if (user === 'owner') body.token = password;   // what an older server reads
    const res = await fetch(API_BASE + '/login', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { err.textContent = res.status === 401 ? 'Wrong password. Try again.' : (d.error || 'Could not sign in. Try again.'); return; }
    TOKEN = d.token || password;
    localStorage.setItem('fud_admin_token', TOKEN);
    try { localStorage.setItem('fud_admin_user', user); } catch {}
    document.getElementById('loginToken').value = '';
    showApp();
  } catch (e) { err.textContent = e.message || 'Network error.'; }
}
function logout() {
  ORDER_ALERTS.stop();
  if (TOKEN.startsWith('s.')) fetch(API_BASE + '/admin/logout', { method: 'POST', credentials: 'include', headers: { 'x-admin-token': TOKEN } }).catch(() => {});
  localStorage.removeItem('fud_admin_token'); TOKEN = '';
  // The next person may be allowed different sections, so start from a clean page.
  if (ME) { ME = null; location.reload(); return; }
  document.getElementById('app').classList.remove('show');
  document.getElementById('loginScreen').style.display = 'grid';
  loadAccounts();
}
/** The signed-in account, null if the token is no longer valid, or 'offline'. */
let WARNINGS = [];
async function fetchMe() {
  try {
    const res = await fetch(API_BASE + '/admin/me', { credentials: 'include', headers: { 'x-admin-token': TOKEN } });
    if (res.status === 404) return { id: 'owner', name: 'Owner', owner: true, perms: [] };   // older server: one password, full access
    if (!res.ok) return null;
    const d = await res.json();
    WARNINGS = d.warnings || [];
    return d.admin || null;
  } catch { return 'offline'; }
}
/** Security problems only the owner can fix (e.g. a password that is public), shown until fixed. */
function showWarnings() {
  let box = document.getElementById('securityWarnings');
  if (!WARNINGS.length) { if (box) box.remove(); return; }
  if (!box) {
    box = document.createElement('div'); box.id = 'securityWarnings'; box.className = 'security-warnings';
    const top = document.querySelector('.topbar'); top.parentNode.insertBefore(box, top.nextSibling);
  }
  box.innerHTML = '<b>🔒 Fix to keep your shop safe</b><ul>' + WARNINGS.map((w) => '<li>' + esc(w) + '</li>').join('') + '</ul>';
}
async function showApp() {
  const me = await fetchMe();
  if (me === 'offline') { document.getElementById('loginErr').textContent = 'Could not reach the server. Check your connection and try again.'; return; }
  if (!me) { logout(); return; }
  ME = me;
  document.getElementById('loginScreen').style.display = 'none';
  document.getElementById('app').classList.add('show');
  applyPermissions();
  showWarnings();
  try { const cfg = await (await api('/config')).json(); STATUSES = cfg.statuses; CUR = cfg.currency; } catch {}
  if (!TOKEN) return;
  ensureQuickBar();
  if (can('orders')) ORDER_ALERTS.start();
  if (can('dashboard')) startLiveChip();
  refreshAll().catch(() => { if (TOKEN) toast('Could not refresh the admin. Order checks will retry.'); });
  if (location.hash === '#orders' && can('orders')) ORDER_ALERTS.openOrders();
}
/** Shows only the sections this account may use, and opens the first of them. */
function applyPermissions() {
  document.querySelectorAll('.nav-item[data-perm]').forEach((b) => { b.hidden = !can(b.dataset.perm); });
  document.querySelector('.order-alert-controls').hidden = !can('orders');
  document.getElementById('signedIn').innerHTML = 'Signed in as <b>' + esc(ME.name) + '</b>' + (ME.owner ? ' · owner' : '');
  const first = document.querySelector('.nav-item[data-view]:not([hidden])');
  showView(first ? first.dataset.view : 'none');
}

// ---------- Nav ----------
const VIEW_META = {
  dashboard: ['Dashboard', 'Store overview & analytics'],
  orders: ['Orders', 'Manage and track every order'],
  inventory: ['Products & Stock', 'Images, stock levels & product management'],
  customers: ['Customers', 'Your buyers and their locations'],
  settings: ['Settings', 'Delivery, store availability & more'],
  team: ['Admin users', 'Who can sign in here, and what each person can see'],
  insights: ['Live & insights', 'Who is on the shop now, and what visitors do'],
  none: ['Welcome', 'Nothing to show yet']
};
function showView(view) {
  document.querySelectorAll('.nav-item[data-view]').forEach((b) => b.classList.toggle('active', b.dataset.view === view));
  document.querySelectorAll('.view').forEach((v) => v.classList.toggle('active', v.id === 'view-' + view));
  document.getElementById('viewTitle').textContent = VIEW_META[view][0];
  document.getElementById('viewSub').textContent = VIEW_META[view][1];
  if (view === 'settings') loadSettings();
  if (view === 'team') loadTeam();
  if (view === 'insights') loadInsights();
  if (view === 'orders') ORDER_ALERTS.acknowledge();
  if (view === 'codes' && typeof loadCodes === 'function') loadCodes();
  if (view === 'creators' && typeof loadCreators === 'function') loadCreators();
  if (view === 'messages' && typeof loadMessages === 'function') loadMessages();
}
document.querySelectorAll('.nav-item[data-view]').forEach((btn) => {
  btn.addEventListener('click', () => showView(btn.dataset.view));
});

async function refreshAll() {
  const open = document.querySelector('.view.active')?.id || '';
  const extra = open === 'view-codes' ? [loadCodes()] : open === 'view-creators' ? [loadCreators()] : [];
  if (typeof loadMessages === 'function') extra.push(loadMessages());   // also keeps the unread count fresh
  await Promise.all([loadDashboard(), loadOrders(), loadInventory(), loadCustomers(), ...extra]);
}

// ---------- Dashboard ----------
async function loadDashboard() {
  if (!can('dashboard')) return;
  loadBlockers();
  const a = await (await api('/analytics')).json();
  const t = a.totals;
  const kpis = [
    { ico: '👀', label: 'Site visitors', value: t.visitors ?? 0, foot: `${t.pageViews ?? 0} total page views` },
    { ico: '📈', label: 'Visitors today', value: t.visitorsToday ?? 0, foot: `${t.viewsToday ?? 0} views today` },
    { ico: '💰', label: 'Revenue', value: RS(t.revenue), foot: `${t.activeOrders} active orders` },
    { ico: '🧾', label: 'Total orders', value: t.orders, foot: `${t.pendingOrders} in progress · ${t.deliveredOrders} delivered` },
    { ico: '🍫', label: 'Brownies sold', value: t.unitsSold, foot: 'boxes delivered/pending' },
    { ico: '👥', label: 'Customers', value: t.customers, foot: 'unique buyers' },
    { ico: '📊', label: 'Avg order value', value: RS(t.avgOrderValue), foot: 'per order' },
    { ico: '📦', label: 'Out of stock', value: t.outOfStock, foot: `${t.products} active products` }
  ];
  document.getElementById('kpiGrid').innerHTML = kpis.map((k) => `
    <div class="kpi"><span class="ico">${k.ico}</span><div class="label">${k.label}</div><div class="value">${k.value}</div><div class="foot">${k.foot}</div></div>`).join('');

  const alertEl = document.getElementById('lowStockAlert');
  alertEl.innerHTML = a.lowStock.length
    ? `<div class="alert-strip">⚠️ Low / out of stock: ${a.lowStock.map((p) => `${esc(p.emoji)} ${esc(p.name)} (${p.stock})`).join(' · ')}</div>` : '';

  const maxRev = Math.max(1, ...a.salesByDay.map((d) => d.revenue));
  document.getElementById('salesChart').innerHTML = a.salesByDay.map((d) => `
    <div class="bar-col"><div class="bar-val">${d.revenue ? RS(d.revenue) : ''}</div>
      <div class="bar" style="height:${(d.revenue / maxRev) * 100}%" title="${d.label}: ${RS(d.revenue)} (${d.orders} orders)"></div>
      <div class="bar-label">${d.label}</div></div>`).join('');

  const maxUnits = Math.max(1, ...a.topProducts.map((p) => p.units));
  document.getElementById('topProducts').innerHTML = a.topProducts.length ? a.topProducts.map((p) => `
    <div class="rank-item"><div class="r-emoji">${esc(p.emoji)}</div><div class="r-body">
      <div class="r-name"><span>${esc(p.name)}</span><span>${p.units} sold</span></div>
      <div class="r-track"><div class="r-fill" style="width:${(p.units / maxUnits) * 100}%"></div></div></div></div>`).join('')
    : '<div class="empty-state"><div class="em">🍫</div>No sales yet.</div>';

  const maxCity = Math.max(1, ...a.cityBreakdown.map((c) => c.count));
  document.getElementById('cityBreakdown').innerHTML = a.cityBreakdown.length ? a.cityBreakdown.map((c) => `
    <div class="rank-item"><div class="r-emoji">📍</div><div class="r-body">
      <div class="r-name"><span>${c.city}</span><span>${c.count} order(s)</span></div>
      <div class="r-track"><div class="r-fill" style="width:${(c.count / maxCity) * 100}%"></div></div></div></div>`).join('')
    : '<div class="empty-state"><div class="em">📍</div>No orders yet.</div>';

  const statusEmoji = { Pending: '🕒', Confirmed: '✅', Baking: '👩‍🍳', 'Out for Delivery': '🚚', Delivered: '📦', Cancelled: '❌' };
  const entries = Object.entries(a.statusCounts);
  const maxStatus = Math.max(1, ...entries.map(([, v]) => v));
  document.getElementById('statusBreakdown').innerHTML = entries.length ? entries.map(([status, count]) => `
    <div class="rank-item"><div class="r-emoji">${statusEmoji[status] || '•'}</div><div class="r-body">
      <div class="r-name"><span>${status}</span><span>${count}</span></div>
      <div class="r-track"><div class="r-fill" style="width:${(count / maxStatus) * 100}%"></div></div></div></div>`).join('')
    : '<div class="empty-state"><div class="em">🧾</div>No orders yet.</div>';

  // ----- Visitor analytics (injected once) -----
  const v = a.visits || { byDay: [], topPages: [] };
  let vp = document.getElementById('visitorsPanel');
  if (!vp) {
    vp = document.createElement('div'); vp.id = 'visitorsPanel'; vp.className = 'two-col';
    vp.innerHTML = `<div class="panel"><h3>👀 Visitors — last 14 days</h3><div class="panel-sub">Page views per day</div><div class="chart" id="visitsChart"></div></div>
      <div class="panel"><h3>🔗 Top pages</h3><div class="panel-sub">Most viewed pages, last 30 days</div><div class="rank-list" id="topPages"></div></div>`;
    document.getElementById('view-dashboard').appendChild(vp);
  }
  const maxV = Math.max(1, ...v.byDay.map((d) => d.views));
  document.getElementById('visitsChart').innerHTML = v.byDay.map((d) => `
    <div class="bar-col"><div class="bar-val">${d.views || ''}</div>
      <div class="bar" style="height:${(d.views / maxV) * 100}%" title="${d.label}: ${d.views} views"></div>
      <div class="bar-label">${d.label}</div></div>`).join('');
  const maxP = Math.max(1, ...v.topPages.map((p) => p.views));
  document.getElementById('topPages').innerHTML = v.topPages.length ? v.topPages.map((p) => `
    <div class="rank-item"><div class="r-emoji">📄</div><div class="r-body">
      <div class="r-name"><span>${esc(p.page)}</span><span>${p.views}</span></div>
      <div class="r-track"><div class="r-fill" style="width:${(p.views / maxP) * 100}%"></div></div></div></div>`).join('')
    : '<div class="empty-state"><div class="em">👀</div>No visits recorded yet.</div>';
}

// ---------- Orders ----------
const STATUS_CLASS = { Pending: 'b-pending', Confirmed: 'b-confirmed', Baking: 'b-confirmed', 'Out for Delivery': 'b-out', Delivered: 'b-delivered', Cancelled: 'b-cancelled' };
const fmtDate = (ts) => new Date(ts).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
let ORDERS = [];
async function loadOrders() {
  if (!can('orders')) return;
  const res = await api('/orders');
  if (!res.ok) throw new Error('Could not load orders'); // never wipe the table on error
  const orders = await res.json();
  if (!Array.isArray(orders)) throw new Error('Invalid order response');
  if (!TOKEN) return;
  ORDERS = orders;
  ensureOrderToolbar();
  renderOrders();
  if (ORDER_ALERTS.observe(ORDERS).length) void loadDashboard().catch(() => {});
}
// Every 20 seconds the alerts ask for a tiny fingerprint of the order list and
// download every order again only when it changed. With thousands of orders
// that is the difference between a few bytes and megabytes per check.
let ORDER_SIG = '';
async function refreshOrdersIfChanged() {
  if (!can('orders')) return;
  const res = await api('/orders/summary');
  if (res.status === 404) return loadOrders();   // older server without the summary
  if (!res.ok) throw new Error('Could not check orders');
  const s = await res.json();
  if (s.sig === ORDER_SIG) return;
  await loadOrders();
  ORDER_SIG = s.sig;
}
function ensureOrderToolbar() {
  if (document.getElementById('orderToolbar')) return;
  const panel = document.querySelector('#view-orders .panel');
  const wrap = panel.querySelector('.table-wrap');
  const bar = document.createElement('div');
  bar.id = 'orderToolbar'; bar.className = 'order-toolbar';
  bar.innerHTML = `<input id="ordSearch" placeholder="🔎 Search name, phone or order #" oninput="renderOrders()">
    <select id="ordFilter" onchange="renderOrders()"><option value="">All statuses</option>${STATUSES.map((s) => `<option>${s}</option>`).join('')}</select>
    <button class="refresh-btn" onclick="exportOrders()">⬇ Export CSV</button>`;
  panel.insertBefore(bar, wrap);
}
function renderOrders() {
  const q = (document.getElementById('ordSearch')?.value || '').toLowerCase();
  const f = document.getElementById('ordFilter')?.value || '';
  const list = ORDERS.filter((o) => {
    if (f && o.status !== f) return false;
    if (q && ((o.id + ' ' + o.customer.name + ' ' + o.customer.phone + ' ' + o.customer.city).toLowerCase().indexOf(q) < 0)) return false;
    return true;
  });
  const body = document.getElementById('ordersBody');
  if (!list.length) { body.innerHTML = `<tr><td colspan="8"><div class="empty-state"><div class="em">🧾</div>No matching orders.</div></td></tr>`; return; }
  body.innerHTML = list.map((o) => `
    <tr>
      <td class="mono"><b>${esc(o.id)}</b></td>
      <td><b>${esc(o.customer.name)}</b><br/><span class="muted">${esc(o.customer.phone)}</span>${o.customer.email ? `<br/><span class="muted" style="font-size:.76rem">${esc(o.customer.email)}</span>` : ''}</td>
      <td>${esc(o.customer.city)}<br/><span class="muted" style="font-size:.8rem">${esc(o.customer.address)}</span></td>
      <td class="order-items">${o.items.map((i) => `<span class="oi">${esc(i.emoji)} ${i.qty}× ${esc(i.name)}${i.size ? ` <span class="muted">(${esc(i.size)})</span>` : ''}</span>`).join('<br/>')}</td>
      <td class="mono"><b>${RS(o.total)}</b>${o.discount || o.couponCode ? `<br/><span class="muted" style="font-size:.76rem" title="Discount code">🏷️ ${esc(o.couponCode || '')}${o.discount ? ' −' + RS(o.discount) : ''}</span>` : ''}${o.creatorId ? `<br/><span class="muted" style="font-size:.76rem" title="Commission to the creator">🤝 ${RS(o.commission)} to creator</span>` : ''}</td>
      <td><span class="pill-cod">💵 COD</span></td>
      <td class="muted" style="white-space:nowrap">${fmtDate(o.createdAt)}</td>
      <td>
        <span class="badge ${STATUS_CLASS[o.status]}" style="margin-bottom:6px;display:inline-flex">${o.status}</span><br/>
        <select class="status-select" onchange="setStatus('${esc(o.id)}', this.value)">${STATUSES.map((s) => `<option ${s === o.status ? 'selected' : ''}>${s}</option>`).join('')}</select>
        <div style="display:flex;gap:6px;margin-top:6px">
          <button class="mini" onclick="orderDetail('${esc(o.id)}')">Details</button>
          <button class="mini" onclick="printOrder('${esc(o.id)}')" title="Print packing slip">🖨</button>
          <button class="mini" onclick="contactCustomer('${esc(o.id)}','wa')" title="WhatsApp customer">💬</button>
          <button class="mini" onclick="contactCustomer('${esc(o.id)}','call')" title="Call customer">📞</button>
          ${can('orders_delete') ? `<button class="mini danger" onclick="deleteOrder('${esc(o.id)}')">Delete</button>` : ''}
        </div>
      </td>
    </tr>`).join('');
}
async function setStatus(id, status) {
  const res = await api('/orders/' + id, { method: 'PATCH', body: JSON.stringify({ status }) });
  if (!res.ok) { toast('Could not update status'); return; }
  const u = await res.json();
  const o = ORDERS.find((x) => x.id === id); if (o) { o.status = u.status; o.statusHistory = u.statusHistory; }
  toast(`Order ${id} → ${status}`);
  renderOrders(); loadDashboard();
}
async function deleteOrder(id) {
  if (!confirm('Delete order ' + id + '? This restocks items and cannot be undone.')) return;
  const res = await api('/orders/' + id, { method: 'DELETE' });
  if (!res.ok) { toast('Delete failed'); return; }
  ORDERS = ORDERS.filter((o) => o.id !== id);
  toast('Order deleted'); renderOrders(); loadDashboard(); loadInventory();
}
function orderDetail(id) {
  const o = ORDERS.find((x) => x.id === id); if (!o) return;
  const steps = ['Pending', 'Confirmed', 'Baking', 'Out for Delivery', 'Delivered'];
  const idx = steps.indexOf(o.status);
  const tl = o.status === 'Cancelled' ? '<div style="color:var(--bad);font-weight:700">✖ Cancelled</div>'
    : steps.map((s, i) => `<div style="color:${i <= idx ? 'var(--ok)' : 'var(--dim)'};font-weight:600">${i <= idx ? '●' : '○'} ${s}</div>`).join('');
  showModal(`<h3 style="font-size:1.3rem;margin-bottom:6px">${esc(o.id)}</h3>
    <span class="badge ${STATUS_CLASS[o.status]}">${o.status}</span>
    <p style="margin:12px 0"><b>${esc(o.customer.name)}</b> · ${esc(o.customer.phone)}${o.customer.email ? ' · ' + esc(o.customer.email) : ''}<br>📍 ${esc(o.customer.address)}, ${esc(o.customer.city)}${o.customer.notes ? '<br><i>Note: ' + esc(o.customer.notes) + '</i>' : ''}</p>
    <table style="width:100%;border-collapse:collapse">${o.items.map((i) => `<tr><td style="padding:6px 0">${esc(i.emoji)} ${i.qty}× ${esc(i.name)}${i.size ? ' (' + esc(i.size) + ')' : ''}</td><td style="text-align:right">${RS(i.lineTotal)}</td></tr>`).join('')}
      ${o.discount ? `<tr><td style="padding:6px 0">🏷️ Discount (${esc(o.couponCode || '')})</td><td style="text-align:right">−${RS(o.discount)}</td></tr>` : ''}
      <tr><td style="padding:6px 0">Delivery${o.couponCode && !o.discount && !o.deliveryFee ? ' (free with ' + esc(o.couponCode) + ')' : ''}</td><td style="text-align:right">${o.deliveryFee ? RS(o.deliveryFee) : 'FREE'}</td></tr>
      <tr><td style="padding:8px 0;border-top:1px solid var(--line);font-weight:800">Total</td><td style="text-align:right;border-top:1px solid var(--line);font-weight:800">${RS(o.total)} (COD)</td></tr></table>
    ${o.creatorId ? `<p class="muted" style="margin-top:10px;font-size:.85rem">🤝 Creator code — ${RS(o.commission)} commission, counted once this order is delivered.</p>` : ''}
    <h4 style="margin:16px 0 8px">Status timeline</h4><div style="display:flex;gap:16px;flex-wrap:wrap">${tl}</div>`);
}
// Downloaded with the token in a header, never in the URL, where it would end
// up in server logs and browser history.
async function exportOrders() {
  const res = await api('/export/orders');
  if (!res.ok) { toast('Export failed'); return; }
  const a = document.createElement('a');
  a.href = URL.createObjectURL(await res.blob());
  a.download = 'fudgio-orders.csv'; document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}

// ---------- Inventory ----------
function stockChip(stock) {
  if (stock === 0) return `<span class="stock-chip sc-out">Out of stock</span>`;
  if (stock <= 10) return `<span class="stock-chip sc-low">Low · ${stock}</span>`;
  return `<span class="stock-chip sc-in">${stock} in stock</span>`;
}
async function loadInventory() {
  if (!can('products')) return;
  const products = await (await api('/products?all=1')).json();
  const grid = document.getElementById('invGrid');
  const addBar = document.getElementById('invAddBar');
  if (!addBar) {
    const bar = document.createElement('div'); bar.id = 'invAddBar'; bar.style.marginBottom = '16px';
    bar.innerHTML = '<button class="btn-sm btn-save" style="max-width:180px" onclick="addProduct()">➕ Add new product</button>';
    grid.parentNode.insertBefore(bar, grid);
  }
  grid.innerHTML = products.map((p) => `
    <div class="inv-card">
      <div class="inv-top" style="background:${esc(p.gradient)}">
        ${!p.active ? '<span class="inactive-flag">Hidden</span>' : ''}
        ${p.imageUrl ? `<img src="${esc(p.imageUrl)}" alt="${esc(p.name)}" class="inv-img">` : `<span class="inv-emoji">${esc(p.emoji)}</span>`}
      </div>
      <div class="inv-body">
        <h4>${esc(p.name)} ${stockChip(p.stock)}</h4>
        <div class="inv-meta">${p.containsNuts ? '🥜 Contains nuts · ' : ''}${esc((p.allergens || []).join(', ')) || '—'}</div>
        <div class="inv-stats">
          <div><div class="n">${p.sold || 0}</div><div class="t">Sold</div></div>
          <div><div class="n">${p.stock}</div><div class="t">In stock</div></div>
          <div><div class="n">${RS((p.sold || 0) * p.price).replace(CUR + ' ', '')}</div><div class="t">Revenue</div></div>
        </div>
        <div class="inv-row"><label>Price</label><input type="number" id="price-${p.id}" value="${p.price}" /></div>
        <div class="inv-row"><label>Stock</label><input type="number" id="stock-${p.id}" value="${p.stock}" /></div>
        <div class="inv-sizes">${(p.sizes || []).map((s) => `<span>${esc(s.label)} · ${RS(s.price)}</span>`).join('') || '<span>No sizes set</span>'}</div>
        <div class="inv-actions">
          <button class="btn-sm btn-save" onclick="saveProduct('${p.id}')">💾 Save</button>
          <button class="btn-sm btn-toggle" onclick="editProductDetails('${p.id}')">✏️ Edit</button>
          <button class="btn-sm btn-toggle" onclick="toggleActive('${p.id}', ${p.active})">${p.active ? '🚫 Hide' : '✅ Show'}</button>
        </div>
        <div class="inv-actions" style="margin-top:8px">
          <label class="btn-sm btn-toggle upload-label">📷 ${p.imageUrl ? 'Replace' : 'Add'} image
            <input type="file" accept="image/*" style="display:none" onchange="uploadImage('${p.id}', this)">
          </label>
          ${p.imageUrl ? `<button class="btn-sm btn-toggle" onclick="removeImage('${p.id}')">🗑 Remove</button>` : `<button class="btn-sm btn-toggle" onclick="markOutOfStock('${p.id}')">Out of stock</button>`}
          <button class="btn-sm btn-danger" onclick="deleteProduct('${p.id}', '${esc(p.name).replace(/'/g, "\\'")}')">🗑 Delete</button>
        </div>
      </div>
    </div>`).join('');
}
async function saveProduct(id) {
  const price = document.getElementById('price-' + id).value;
  const stock = document.getElementById('stock-' + id).value;
  await api('/products/' + id, { method: 'PATCH', body: JSON.stringify({ price, stock }) });
  toast('Product updated ✓'); loadInventory(); loadDashboard();
}
async function toggleActive(id, active) {
  await api('/products/' + id, { method: 'PATCH', body: JSON.stringify({ active: !active }) });
  toast(active ? 'Product hidden' : 'Product visible'); loadInventory(); loadDashboard();
}
async function markOutOfStock(id) {
  await api('/products/' + id, { method: 'PATCH', body: JSON.stringify({ stock: 0 }) });
  toast('Marked out of stock'); loadInventory(); loadDashboard();
}
async function deleteProduct(id, name) {
  // Deleting removes it from the shop for good. Past orders are unaffected —
  // each order stores its own copy of the item's name, size and price.
  if (!confirm(`Delete "${name}" from the shop permanently?\n\nPast orders keep their records. To just take it off the menu, use Hide instead.`)) return;
  const res = await api('/products/' + id, { method: 'DELETE' });
  toast(res.ok ? 'Product deleted' : 'Delete failed');
  loadInventory(); loadDashboard();
}
function uploadImage(id, input) {
  const file = input.files && input.files[0];
  if (!file) return;
  if (file.size > 4 * 1024 * 1024) { toast('Image too large (max 4MB)'); return; }
  const reader = new FileReader();
  reader.onload = async () => {
    const dataUrl = await downscale(reader.result, 900);
    const res = await api('/products/' + id + '/image', { method: 'PUT', body: JSON.stringify({ imageUrl: dataUrl }) });
    if (res.ok) { toast('Image updated 📷'); loadInventory(); }
    else { const e = await res.json(); toast(e.error || 'Upload failed'); }
  };
  reader.readAsDataURL(file);
}
async function removeImage(id) {
  await api('/products/' + id + '/image', { method: 'DELETE' });
  toast('Image removed'); loadInventory();
}
// Downscale/compress an image in the browser to keep DB payload small.
function downscale(dataUrl, maxW) {
  return new Promise((resolve) => {
    const img = new Image();
    img.onload = () => {
      const scale = Math.min(1, maxW / img.width);
      const w = Math.round(img.width * scale), h = Math.round(img.height * scale);
      const canvas = document.createElement('canvas');
      canvas.width = w; canvas.height = h;
      canvas.getContext('2d').drawImage(img, 0, 0, w, h);
      resolve(canvas.toDataURL('image/jpeg', 0.82));
    };
    img.onerror = () => resolve(dataUrl);
    img.src = dataUrl;
  });
}

// ---------- Customers ----------
let CUSTOMERS = [];
async function loadCustomers() {
  if (!can('customers')) return;
  CUSTOMERS = await (await api('/users')).json();
  ensureCustomerToolbar();
  renderCustomers();
}
function ensureCustomerToolbar() {
  if (document.getElementById('custToolbar')) return;
  const body = document.getElementById('customersBody');
  const wrap = body.closest('.panel').querySelector('.table-wrap');
  const bar = document.createElement('div');
  bar.id = 'custToolbar'; bar.className = 'order-toolbar';
  bar.innerHTML = `<input id="custSearch" placeholder="🔎 Search name, phone, email or city" oninput="renderCustomers()">
    ${can('orders') ? '<button class="btn-sm btn-toggle" onclick="exportOrders()">⬇ Export orders CSV</button>' : ''}`;
  wrap.parentNode.insertBefore(bar, wrap);
}
function renderCustomers() {
  const body = document.getElementById('customersBody');
  const q = (document.getElementById('custSearch')?.value || '').trim().toLowerCase();
  const users = q
    ? CUSTOMERS.filter((u) => [u.name, u.phone, u.email, u.city]
        .some((f) => String(f || '').toLowerCase().includes(q)))
    : CUSTOMERS;
  if (!users.length) {
    body.innerHTML = `<tr><td colspan="7"><div class="empty-state"><div class="em">👥</div>${q ? 'No customers match that search.' : 'No customers yet.'}</div></td></tr>`;
    return;
  }
  body.innerHTML = users.map((u) => `
    <tr>
      <td><b><a href="#" onclick="customerDetail('${esc(u.id)}','${esc((u.name||'').replace(/['\\]/g,''))}');return false" style="color:var(--brand)">${esc(u.name || '—')}</a></b></td>
      <td class="mono">${esc(u.phone || '')}${u.email ? `<br/><span class="muted" style="font-size:.8rem">${esc(u.email)}</span>` : ''}</td>
      <td>${u.city ? '📍 ' + esc(u.city) : '<span class="muted">—</span>'}</td>
      <td class="muted" style="max-width:240px">${esc(u.address || '—')}</td>
      <td class="mono">${u.orders || 0}</td>
      <td class="mono"><b>${RS(u.totalSpent || 0)}</b></td>
      <td class="muted" style="white-space:nowrap">${u.lastOrderAt ? fmtDate(u.lastOrderAt) : '—'}</td>
    </tr>`).join('');
}

// ---------- Init ----------
document.getElementById('loginBtn').addEventListener('click', login);
document.getElementById('loginToken').addEventListener('keydown', (e) => { if (e.key === 'Enter') login(); });
loadAccounts();
if (TOKEN) showApp();

// ---------- Generic modal ----------
function showModal(html, wide) {
  let m = document.getElementById('adminModal');
  if (!m) { m = document.createElement('div'); m.id = 'adminModal'; m.className = 'admin-modal';
    m.innerHTML = '<div class="am-inner"></div>'; m.onclick = (e) => { if (e.target === m) closeModal(); };
    document.body.appendChild(m); }
  m.querySelector('.am-inner').innerHTML = '<button class="am-close" onclick="closeModal()">×</button>' + html;
  m.querySelector('.am-inner').classList.toggle('wide', !!wide);
  m.classList.add('open');
}
function closeModal() { const m = document.getElementById('adminModal'); if (m) m.classList.remove('open'); }

// ---------- Settings ----------
async function loadSettings() {
  const el = document.getElementById('settingsBody'); if (!el || !can('settings')) return;
  const s = await (await api('/settings')).json();
  el.innerHTML = `
    <div class="panel" style="max-width:560px">
      <h3>🏪 Store settings</h3>
      <div class="inv-row"><label style="width:170px">Delivery fee (${CUR})</label><input type="number" id="setFee" value="${s.deliveryFee}"></div>
      <div class="inv-row"><label style="width:170px">Free delivery over (${CUR})</label><input type="number" id="setFree" value="${s.freeDeliveryOver}"></div>
      <div class="inv-row"><label style="width:170px">Store open for orders</label>
        <select id="setOpen"><option value="1" ${s.storeOpen ? 'selected' : ''}>Open</option><option value="0" ${!s.storeOpen ? 'selected' : ''}>Closed</option></select></div>
      <div class="inv-row"><label style="width:170px">Announcement</label><input id="setAnn" value="${(s.announcement || '').replace(/"/g, '&quot;')}" placeholder="Optional banner text"></div>
      <button class="btn-sm btn-save" style="margin-top:10px" onclick="saveSettings()">💾 Save settings</button>
    </div>`;
}
async function saveSettings() {
  const body = { deliveryFee: document.getElementById('setFee').value, freeDeliveryOver: document.getElementById('setFree').value,
    storeOpen: document.getElementById('setOpen').value === '1', announcement: document.getElementById('setAnn').value };
  const res = await api('/settings', { method: 'POST', body: JSON.stringify(body) });
  toast(res.ok ? 'Settings saved ✓' : 'Save failed');
}

// ---------- Product add / full edit ----------
function productForm(p) {
  p = p || { name: '', tagline: '', description: '', price: 900, stock: 30, emoji: '🍫', gradient: 'linear-gradient(135deg,#5b3a29,#2b1a12)', flavors: [], allergens: [], sizes: [], containsNuts: false, featured: false };
  const sizes = (p.sizes && p.sizes.length ? p.sizes : [{ label: 'Box of 6', price: p.price }]).map((s) => `${s.label}:${s.price}`).join(', ');
  return `<h3 style="font-size:1.3rem;margin-bottom:14px">${p.id ? 'Edit' : 'Add'} product</h3>
    <div class="inv-row"><label style="width:120px">Name</label><input id="pfName" value="${esc(p.name)}"></div>
    <div class="inv-row"><label style="width:120px">Tagline</label><input id="pfTag" value="${esc(p.tagline)}"></div>
    <div class="inv-row"><label style="width:120px">Description</label><input id="pfDesc" value="${esc(p.description)}"></div>
    <div class="inv-row"><label style="width:120px">Emoji</label><input id="pfEmoji" value="${esc(p.emoji || '🍫')}" style="max-width:90px"></div>
    <div class="inv-row"><label style="width:120px">Base price</label><input type="number" id="pfPrice" value="${p.price}"></div>
    <div class="inv-row"><label style="width:120px">Stock</label><input type="number" id="pfStock" value="${p.stock}"></div>
    <div class="inv-row"><label style="width:120px">Sizes</label><input id="pfSizes" value="${esc(sizes)}" placeholder="Single brownie:190, Box of 6:900, Box of 9:1290"></div>
    <div class="inv-row"><label style="width:120px">Flavours</label><input id="pfFlav" value="${esc((p.flavors || []).join(', '))}"></div>
    <div class="inv-row"><label style="width:120px">Allergens</label><input id="pfAll" value="${esc((p.allergens || []).join(', '))}"></div>
    <div class="inv-row"><label style="width:120px">Contains nuts</label><select id="pfNuts"><option value="0" ${!p.containsNuts ? 'selected' : ''}>No</option><option value="1" ${p.containsNuts ? 'selected' : ''}>Yes</option></select></div>
    <div class="inv-row"><label style="width:120px">Featured</label><select id="pfFeat"><option value="0" ${!p.featured ? 'selected' : ''}>No</option><option value="1" ${p.featured ? 'selected' : ''}>Yes</option></select></div>
    <button class="btn-sm btn-save" style="margin-top:10px" onclick="submitProduct('${p.id || ''}')">💾 Save</button>`;
}
function parseSizes(str) {
  return str.split(',').map((s) => s.trim()).filter(Boolean).map((pair) => {
    const idx = pair.lastIndexOf(':'); return { label: pair.slice(0, idx).trim() || 'Box', price: parseInt(pair.slice(idx + 1), 10) || 0 };
  });
}
function addProduct() { showModal(productForm(null)); }
async function editProductDetails(id) { const p = (await (await api('/products?all=1')).json()).find((x) => x.id === id); showModal(productForm(p)); }
async function submitProduct(id) {
  const v = (x) => document.getElementById(x).value;
  const data = { name: v('pfName'), tagline: v('pfTag'), description: v('pfDesc'), emoji: v('pfEmoji'),
    price: v('pfPrice'), stock: v('pfStock'), sizes: parseSizes(v('pfSizes')),
    flavors: v('pfFlav').split(',').map((s) => s.trim()).filter(Boolean),
    allergens: v('pfAll').split(',').map((s) => s.trim()).filter(Boolean),
    containsNuts: v('pfNuts') === '1', featured: v('pfFeat') === '1' };
  const res = id ? await api('/products/' + id, { method: 'PATCH', body: JSON.stringify(data) })
                 : await api('/products', { method: 'POST', body: JSON.stringify(data) });
  if (res.ok) { toast('Product saved ✓'); closeModal(); loadInventory(); loadDashboard(); } else toast('Save failed');
}

/* ================= EXTRA ADMIN FUNCTIONS ================= */

// --- 1. Print / packing slip for an order ---
function printOrder(id){
  var o=ORDERS.find(function(x){return x.id===id;}); if(!o) return;
  var rows=o.items.map(function(i){return '<tr><td>'+i.qty+'× '+esc(i.name)+(i.size?' ('+esc(i.size)+')':'')+'</td><td style="text-align:right">'+RS(i.lineTotal)+'</td></tr>';}).join('');
  var w=window.open('','_blank','width=620,height=760');
  w.document.write('<html><head><title>'+esc(o.id)+' — Fudgio</title><style>'
    +'body{font-family:Arial,sans-serif;padding:28px;color:#222}h1{margin:0 0 4px;font-size:22px}'
    +'.muted{color:#666;font-size:13px}table{width:100%;border-collapse:collapse;margin:16px 0}'
    +'td{padding:7px 0;border-bottom:1px solid #eee}.tot td{font-weight:800;border-top:2px solid #333;border-bottom:none}'
    +'.box{border:1px solid #ddd;border-radius:8px;padding:14px;margin-top:14px}</style></head><body>'
    +'<h1>🍫 Fudgio — Packing Slip</h1><div class="muted">Order '+esc(o.id)+' · '+esc(fmtDate(o.createdAt))+' · '+esc(o.status)+'</div>'
    +'<div class="box"><b>'+esc(o.customer.name)+'</b><br>'+esc(o.customer.phone)+(o.customer.email?'<br>'+esc(o.customer.email):'')
    +'<br>'+esc(o.customer.address)+', '+esc(o.customer.city)+(o.customer.notes?'<br><i>Note: '+esc(o.customer.notes)+'</i>':'')+'</div>'
    +'<table>'+rows+'<tr><td>Delivery</td><td style="text-align:right">'+(o.deliveryFee===0?'FREE':RS(o.deliveryFee))+'</td></tr>'
    +'<tr class="tot"><td>TOTAL (Cash on Delivery)</td><td style="text-align:right">'+RS(o.total)+'</td></tr></table>'
    +'<p class="muted">Thank you for ordering from Fudgio 💛</p></body></html>');
  w.document.close(); w.print();
}

// --- 2. Call / WhatsApp / email the customer directly ---
function contactCustomer(id, how){
  var o=ORDERS.find(function(x){return x.id===id;}); if(!o) return;
  var phone=(o.customer.phone||'').replace(/\D/g,'');
  if(how==='call') location.href='tel:'+phone;
  else if(how==='wa'){
    var msg='Hi '+o.customer.name+', this is Fudgio about your order '+o.id+' ('+RS(o.total)+', Cash on Delivery). ';
    var wa=phone.replace(/^0/,'92');
    window.open('https://wa.me/'+wa+'?text='+encodeURIComponent(msg),'_blank');
  } else if(how==='mail' && o.customer.email){
    location.href='mailto:'+o.customer.email+'?subject='+encodeURIComponent('Your Fudgio order '+o.id);
  }
}

// --- 3. Bulk-advance all pending orders ---
async function bulkAdvance(){
  var pend=ORDERS.filter(function(o){return o.status==='Pending';});
  if(!pend.length){ toast('No pending orders'); return; }
  if(!confirm('Mark all '+pend.length+' Pending order(s) as Confirmed?')) return;
  for(const o of pend){ await api('/orders/'+o.id,{method:'PATCH',body:JSON.stringify({status:'Confirmed'})}); o.status='Confirmed'; }
  toast(pend.length+' order(s) confirmed'); renderOrders(); loadDashboard();
}

// --- 4. Restock all low/out-of-stock products at once ---
async function restockAll(){
  var qty=prompt('Restock every product to how many units?','50');
  if(!qty) return;
  var products=await (await api('/products?all=1')).json();
  for(const p of products){ await api('/products/'+p.id,{method:'PATCH',body:JSON.stringify({stock:parseInt(qty,10)||0})}); }
  toast('All products restocked to '+qty); loadInventory(); loadDashboard();
}

// --- 5. Customer detail: full order history for one buyer ---
async function customerDetail(id,name){
  var orders=await (await api('/users/'+id+'/orders')).json();
  var rows=orders.length?orders.map(function(o){
    return '<tr><td><b>'+o.id+'</b></td><td>'+fmtDate(o.createdAt)+'</td><td>'+RS(o.total)+'</td><td><span class="badge '+STATUS_CLASS[o.status]+'">'+o.status+'</span></td></tr>';
  }).join(''):'<tr><td colspan="4" class="muted">No orders.</td></tr>';
  var spend=orders.filter(function(o){return o.status!=='Cancelled';}).reduce(function(s,o){return s+o.total;},0);
  showModal('<h3 style="font-size:1.3rem;margin-bottom:4px">'+name+'</h3>'
    +'<div class="muted" style="margin-bottom:14px">'+orders.length+' order(s) · '+RS(spend)+' lifetime</div>'
    +'<table style="width:100%;border-collapse:collapse">'+rows+'</table>');
}

// --- 6. Revenue report by period ---
async function revenueReport(){
  var orders=ORDERS.filter(function(o){return o.status!=='Cancelled';});
  var now=Date.now(), day=864e5;
  function sum(days){ var c=now-days*day; return orders.filter(function(o){return o.createdAt>=c;}).reduce(function(s,o){return s+o.total;},0); }
  function cnt(days){ var c=now-days*day; return orders.filter(function(o){return o.createdAt>=c;}).length; }
  var rows=[['Today',1],['Last 7 days',7],['Last 30 days',30],['Last 90 days',90],['All time',36500]]
    .map(function(r){ return '<tr><td>'+r[0]+'</td><td style="text-align:right">'+cnt(r[1])+'</td><td style="text-align:right"><b>'+RS(sum(r[1]))+'</b></td></tr>'; }).join('');
  showModal('<h3 style="font-size:1.3rem;margin-bottom:14px">💰 Revenue report</h3>'
    +'<table style="width:100%;border-collapse:collapse">'
    +'<tr><th style="text-align:left">Period</th><th style="text-align:right">Orders</th><th style="text-align:right">Revenue</th></tr>'
    +rows+'</table><p class="muted" style="margin-top:12px;font-size:.82rem">Cancelled orders excluded.</p>');
}

// --- 7. Export customers to CSV ---
async function exportCustomers(){
  var users=await (await api('/users')).json();
  var csv='Name,Phone,Email,City,Address,Orders,Total Spent\n'+users.map(function(u){
    return [u.name,u.phone,u.email,u.city,u.address,u.orders,u.totalSpent]
      .map(function(x){return '"'+String(x==null?'':x).replace(/"/g,'""')+'"';}).join(',');
  }).join('\n');
  var a=document.createElement('a');
  a.href='data:text/csv;charset=utf-8,'+encodeURIComponent(csv);
  a.download='fudgio-customers.csv'; a.click();
  toast('Customers exported');
}

// --- 8. Today's kitchen list (what to bake) ---
function kitchenList(){
  var todayStart=new Date(); todayStart.setHours(0,0,0,0);
  var live=ORDERS.filter(function(o){return ['Pending','Confirmed','Baking'].indexOf(o.status)>=0;});
  var tally={};
  live.forEach(function(o){ o.items.forEach(function(i){
    var k=i.name+(i.size?' — '+i.size:''); tally[k]=(tally[k]||0)+i.qty; }); });
  var keys=Object.keys(tally).sort();
  var rows=keys.length?keys.map(function(k){return '<tr><td>'+k+'</td><td style="text-align:right"><b>'+tally[k]+'</b></td></tr>';}).join('')
    :'<tr><td colspan="2" class="muted">Nothing to bake right now.</td></tr>';
  showModal('<h3 style="font-size:1.3rem;margin-bottom:4px">👩‍🍳 Kitchen list</h3>'
    +'<div class="muted" style="margin-bottom:14px">Everything in Pending / Confirmed / Baking</div>'
    +'<table style="width:100%;border-collapse:collapse">'+rows+'</table>');
}

// --- 9. Toggle store open/closed from anywhere ---
async function quickToggleStore(){
  var s=await (await api('/settings')).json();
  var next=!s.storeOpen;
  if(!confirm(next?'Open the store for orders?':'Close the store? Customers will not be able to order.')) return;
  await api('/settings',{method:'POST',body:JSON.stringify({storeOpen:next})});
  toast(next?'Store is now OPEN':'Store is now CLOSED');
  loadSettings();
}

// --- 10. Edit the site slogan / announcement ---
async function editSlogan(){
  var s=await (await api('/settings')).json();
  var v=prompt('Slogan shown at the top of every page (leave blank for the default):', s.announcement||'');
  if(v===null) return;
  await api('/settings',{method:'POST',body:JSON.stringify({announcement:v})});
  toast('Slogan updated');
}

// --- Wire the new buttons into the UI once the app is shown ---
function ensureQuickBar(){
  if(document.getElementById('quickBar')) return;
  var top=document.querySelector('.topbar');
  if(!top) return;
  // Each shortcut needs the same permission as the section it belongs to.
  var items=[['orders','kitchenList()','👩‍🍳 Kitchen list'],['orders','revenueReport()','💰 Revenue report'],
    ['orders','bulkAdvance()','✅ Confirm all pending'],['products','restockAll()','📦 Restock all'],
    ['customers','exportCustomers()','⬇ Export customers'],['settings','editSlogan()','📣 Edit slogan'],
    ['settings','quickToggleStore()','🏪 Open/Close store']].filter(function(i){ return can(i[0]); });
  if(!items.length) return;
  var bar=document.createElement('div');
  bar.id='quickBar'; bar.className='order-toolbar'; bar.style.marginBottom='18px';
  bar.innerHTML=items.map(function(i){ return '<button class="refresh-btn" onclick="'+i[1]+'">'+i[2]+'</button>'; }).join('');
  top.parentNode.insertBefore(bar, top.nextSibling);
}

/* ================= ADMIN USERS (owner only) ================= */
// The owner adds people here. Each one appears in the sign-in list, signs in
// with their own password and sees only the sections ticked for them.
let TEAM = { owner: null, users: [], permissions: {} };
async function loadTeam() {
  const el = document.getElementById('teamBody'); if (!el || !can('owner')) return;
  const res = await api('/admin/users');
  if (!res.ok) { el.innerHTML = '<div class="panel muted">Could not load the admin users. Try Refresh.</div>'; return; }
  TEAM = await res.json();
  renderTeam();
}
function permBoxes(name, chosen) {
  return '<div class="perm-grid">' + Object.entries(TEAM.permissions).map(([key, label]) =>
    `<label class="perm"><input type="checkbox" name="${name}" value="${esc(key)}" ${chosen.includes(key) ? 'checked' : ''} onchange="permLink(this)"><span>${esc(label)}</span></label>`).join('') + '</div>';
}
// "Delete orders" means nothing without "Orders", so the two move together.
function permLink(box) {
  const find = (key) => document.querySelector(`input[name="${box.name}"][value="${key}"]`);
  if (box.value === 'orders_delete' && box.checked && find('orders')) find('orders').checked = true;
  if (box.value === 'orders' && !box.checked && find('orders_delete')) find('orders_delete').checked = false;
}
const checkedPerms = (name) => Array.from(document.querySelectorAll(`input[name="${name}"]:checked`)).map((b) => b.value);
function permChips(perms) {
  if (!perms.length) return '<span class="muted">Nothing yet</span>';
  return '<div class="perm-chips">' + perms.map((k) => `<span class="perm-chip">${esc((TEAM.permissions[k] || k).split(' — ')[0])}</span>`).join('') + '</div>';
}
function renderTeam() {
  const el = document.getElementById('teamBody');
  const rows = TEAM.users.map((u) => `
    <tr class="${u.active ? '' : 'is-off'}">
      <td><b>${esc(u.name)}</b>${u.active ? '' : ' <span class="badge b-cancelled">Turned off</span>'}</td>
      <td>${permChips(u.perms)}</td>
      <td class="muted last-seen" style="white-space:nowrap">${u.lastLoginAt ? fmtDate(u.lastLoginAt) : 'Never'}</td>
      <td style="white-space:nowrap">
        <button class="mini" onclick="editAdminUser('${esc(u.id)}')">Edit</button>
        <button class="mini" onclick="toggleAdminUser('${esc(u.id)}')">${u.active ? 'Turn off' : 'Turn on'}</button>
        <button class="mini danger" onclick="deleteAdminUser('${esc(u.id)}')">Delete</button>
      </td>
    </tr>`).join('');
  el.innerHTML = `
    <div class="panel">
      <h3>🔑 Admin users</h3>
      <div class="panel-sub">Everyone here appears in the “Who are you?” list on the sign-in page. Each person signs in with their own password and sees only the sections you tick for them.</div>
      <div class="table-wrap"><table class="team-table">
        <thead><tr><th>Name</th><th>Can see</th><th>Last sign-in</th><th></th></tr></thead>
        <tbody>
          <tr><td><b>${esc(TEAM.owner.name)}</b> <span class="badge b-delivered">Owner</span></td>
            <td><span class="muted">Everything, including this page. Signs in with the main admin password.</span></td>
            <td class="muted last-seen">—</td><td><button class="mini" onclick="renameOwner()">Rename</button></td></tr>
          ${rows || '<tr><td colspan="4" class="muted">No one else yet. Add someone below.</td></tr>'}
        </tbody>
      </table></div>
    </div>
    <div class="panel" style="max-width:700px">
      <h3>➕ Add an admin</h3>
      <div class="panel-sub">Choose their name, set a password and tick what they may see. Give them the password yourself; it is not sent anywhere.</div>
      <div class="inv-row"><label style="width:110px" for="nuName">Name</label><input id="nuName" maxlength="60" placeholder="e.g. Ali" autocomplete="off"></div>
      <div class="inv-row"><label style="width:110px" for="nuPass">Password</label><input id="nuPass" autocomplete="new-password" placeholder="At least 8 characters">
        <button class="mini" type="button" onclick="suggestPassword('nuPass')">Make one</button></div>
      <div class="field-label">They can see</div>
      ${permBoxes('nuPerm', [])}
      <div class="login-err" id="nuErr"></div>
      <button class="btn-sm btn-save" style="max-width:200px" onclick="addAdminUser()">➕ Add admin</button>
    </div>`;
}
// A readable random password (no 0/O or 1/l to misread when passing it on).
function suggestPassword(id) {
  const abc = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  const bytes = crypto.getRandomValues(new Uint8Array(12));
  document.getElementById(id).value = Array.from(bytes, (b) => abc[b % abc.length]).join('');
}
async function addAdminUser() {
  const err = document.getElementById('nuErr'); err.textContent = '';
  const body = { name: document.getElementById('nuName').value, password: document.getElementById('nuPass').value, perms: checkedPerms('nuPerm') };
  if (!body.perms.length && !confirm('You have not ticked anything, so they will see nothing yet. Add them anyway?')) return;
  const res = await api('/admin/users', { method: 'POST', body: JSON.stringify(body) });
  const d = await res.json().catch(() => ({}));
  if (!res.ok) { err.textContent = d.error || 'Could not add that admin.'; return; }
  toast(d.name + ' can now sign in ✓'); loadTeam();
}
function editAdminUser(id) {
  const u = TEAM.users.find((x) => x.id === id); if (!u) return;
  showModal(`<h3 style="font-size:1.3rem;margin-bottom:14px">Edit ${esc(u.name)}</h3>
    <div class="inv-row"><label style="width:110px" for="euName">Name</label><input id="euName" maxlength="60" value="${esc(u.name)}"></div>
    <div class="inv-row"><label style="width:110px" for="euPass">New password</label><input id="euPass" autocomplete="new-password" placeholder="Optional">
      <button class="mini" type="button" onclick="suggestPassword('euPass')">Make one</button></div>
    <div class="field-label">They can see</div>
    ${permBoxes('euPerm', u.perms)}
    <p class="muted" style="font-size:.8rem">Changes apply straight away. A new password signs them out on every device.</p>
    <div class="login-err" id="euErr"></div>
    <button class="btn-sm btn-save" style="max-width:180px" onclick="saveAdminUser('${esc(u.id)}')">💾 Save</button>`);
}
async function saveAdminUser(id) {
  const body = { name: document.getElementById('euName').value, perms: checkedPerms('euPerm') };
  const pass = document.getElementById('euPass').value; if (pass) body.password = pass;
  const res = await api('/admin/users/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify(body) });
  const d = await res.json().catch(() => ({}));
  if (!res.ok) { document.getElementById('euErr').textContent = d.error || 'Could not save.'; return; }
  closeModal(); toast('Saved ✓'); loadTeam();
}
async function toggleAdminUser(id) {
  const u = TEAM.users.find((x) => x.id === id); if (!u) return;
  if (u.active && !confirm(`Turn off ${u.name}? They are signed out at once and leave the sign-in list until you turn them back on.`)) return;
  const res = await api('/admin/users/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify({ active: !u.active }) });
  toast(res.ok ? (u.active ? u.name + ' turned off' : u.name + ' turned on') : 'Could not change that');
  loadTeam();
}
async function deleteAdminUser(id) {
  const u = TEAM.users.find((x) => x.id === id); if (!u) return;
  if (!confirm(`Delete ${u.name}? They can no longer sign in. Orders and everything else they worked on stay as they are.`)) return;
  const res = await api('/admin/users/' + encodeURIComponent(id), { method: 'DELETE' });
  toast(res.ok ? u.name + ' deleted' : 'Delete failed');
  loadTeam();
}
async function renameOwner() {
  const name = prompt('Your name in the sign-in list:', TEAM.owner.name);
  if (name === null) return;
  const res = await api('/admin/owner', { method: 'PATCH', body: JSON.stringify({ name }) });
  const d = await res.json().catch(() => ({}));
  if (!res.ok) { toast(d.error || 'Could not rename'); return; }
  ME.name = d.name;
  document.getElementById('signedIn').innerHTML = 'Signed in as <b>' + esc(ME.name) + '</b> · owner';
  toast('Renamed ✓'); loadTeam();
}


/* ================= LIVE & INSIGHTS ================= */
// Read from the shop's own anonymous session tracking: who is on the site now,
// how long people stay, how many add to cart / reach checkout / order, and the
// carts left behind. Nothing here identifies a customer.
let INSIGHT_RANGE = 'today', LIVE_TIMER = null, CHIP_TIMER = null;
const fmtDur = (sec) => sec >= 3600 ? Math.floor(sec / 3600) + 'h ' + Math.floor(sec % 3600 / 60) + 'm' : Math.floor(sec / 60) + 'm ' + String(sec % 60).padStart(2, '0') + 's';
const pct = (a, b) => b ? Math.round(a / b * 1000) / 10 + '%' : '—';
const ago = (ts) => { const m = Math.round((Date.now() - ts) / 60000); return m < 60 ? m + ' min ago' : m < 1440 ? Math.round(m / 60) + ' h ago' : Math.round(m / 1440) + ' d ago'; };

// The "N on the site now" chip in the top bar, refreshed every 15 seconds.
function startLiveChip() {
  const tick = async () => {
    try {
      const res = await api('/live'); if (!res.ok) return;
      const l = await res.json(); const chip = document.getElementById('liveChip');
      chip.hidden = false; document.getElementById('liveChipN').textContent = l.count;
    } catch {}
  };
  clearInterval(CHIP_TIMER); tick(); CHIP_TIMER = setInterval(tick, 15000);
}

async function loadInsights() {
  const el = document.getElementById('insightsBody'); if (!el || !can('dashboard')) return;
  if (!el.innerHTML) el.innerHTML = '<div class="panel muted">Loading…</div>';
  const res = await api('/insights?range=' + INSIGHT_RANGE);
  if (!res.ok) { el.innerHTML = '<div class="panel muted">Could not load insights.</div>'; return; }
  renderInsights(await res.json());
  // While this screen is open, the live panel refreshes every 10 seconds.
  clearInterval(LIVE_TIMER);
  LIVE_TIMER = setInterval(async () => {
    if (!document.getElementById('view-insights').classList.contains('active')) { clearInterval(LIVE_TIMER); return; }
    try { const r = await api('/live'); if (r.ok) renderLive(await r.json()); } catch {}
  }, 10000);
}
function setInsightRange(r) { INSIGHT_RANGE = r; loadInsights(); }

function renderLive(l) {
  const box = document.getElementById('livePanel'); if (!box) return;
  box.innerHTML = `
    <div class="live-head"><span class="pulse"></span><div><div class="live-n">${l.count}</div><div class="muted">${l.count === 1 ? 'person' : 'people'} on the shop right now${l.withCart ? ` · <b>${l.withCart}</b> with something in their cart` : ''}</div></div></div>
    <div class="rank-list">${l.pages.length ? l.pages.map((p) => `<div class="rank-item"><div class="r-emoji">📄</div><div class="r-body"><div class="r-name"><span>${esc(p.page)}</span><span>${p.n}</span></div>
      <div class="r-track"><div class="r-fill" style="width:${p.n / Math.max(1, l.count) * 100}%"></div></div></div></div>`).join('') : '<div class="empty-state" style="padding:24px"><div class="em">🌙</div>Nobody on the shop this minute.</div>'}</div>`;
  const chip = document.getElementById('liveChipN'); if (chip) chip.textContent = l.count;
}

function renderInsights(d) {
  const f = d.funnel, a = d.abandoned;
  const label = { today: 'today', '7d': 'the last 7 days', '30d': 'the last 30 days' }[d.range];
  const steps = [['Visited', f.visited, '👀'], ['Added to cart', f.carted, '🛒'], ['Reached checkout', f.checkout, '📝'], ['Ordered', f.ordered, '✅']];
  const maxH = Math.max(1, ...d.hours);
  const devTotal = Math.max(1, d.devices.reduce((s, x) => s + x.sessions, 0));
  document.getElementById('insightsBody').innerHTML = `
    <div class="range-tabs">${[['today', 'Today'], ['7d', '7 days'], ['30d', '30 days']].map(([k, t]) =>
      `<button class="${k === d.range ? 'on' : ''}" onclick="setInsightRange('${k}')">${t}</button>`).join('')}</div>

    <div class="two-col insights-top">
      <div class="panel live-panel" id="livePanel"></div>
      <div class="kpi-grid kpi-grid-2">
        <div class="kpi"><span class="ico">🧭</span><div class="label">Visits</div><div class="value">${d.sessions}</div><div class="foot">${label}</div></div>
        <div class="kpi"><span class="ico">⏱️</span><div class="label">Avg time on site</div><div class="value">${fmtDur(d.avgSeconds)}</div><div class="foot">${pct(d.bounced, d.sessions)} left within 15 seconds</div></div>
        <div class="kpi"><span class="ico">🛒</span><div class="label">Added to cart</div><div class="value">${pct(f.carted, f.visited)}</div><div class="foot">${f.carted} of ${f.visited} visits</div></div>
        <div class="kpi"><span class="ico">✅</span><div class="label">Ordered</div><div class="value">${pct(f.ordered, f.visited)}</div><div class="foot">${f.ordered} orders · conversion rate</div></div>
        <div class="kpi"><span class="ico">🚶</span><div class="label">Looked, didn't add</div><div class="value">${d.browsedOnly}</div><div class="foot">${pct(d.browsedOnly, d.sessions)} of visits</div></div>
        <div class="kpi"><span class="ico">💔</span><div class="label">Abandoned carts</div><div class="value">${a.count}</div><div class="foot">${RS(a.value)} left in carts</div></div>
      </div>
    </div>

    <div class="panel">
      <h3>🪜 From visit to order</h3>
      <div class="panel-sub">Where people drop off, ${label}.</div>
      <div class="funnel">${steps.map(([t, n, ico], i) => `
        <div class="funnel-step">
          <div class="funnel-label"><span>${ico} ${t}</span><b>${n}</b></div>
          <div class="funnel-bar"><div style="width:${f.visited ? Math.max(2, n / f.visited * 100) : 0}%"></div></div>
          <div class="funnel-note">${i === 0 ? '100%' : pct(n, f.visited) + ' of visits' + (i > 0 && steps[i - 1][1] ? ' · ' + pct(n, steps[i - 1][1]) + ' of the step before' : '')}</div>
        </div>`).join('')}</div>
    </div>

    <div class="panel">
      <h3>💔 Abandoned carts</h3>
      <div class="panel-sub">Carts with brownies in them, untouched for 30 minutes and never ordered (${label}). The shop does not collect names or numbers before an order, so these are for spotting patterns — which brownies, which sources, how far people got.</div>
      <div class="table-wrap"><table>
        <thead><tr><th>Last seen</th><th>In the cart</th><th>Value</th><th>Got to</th><th>Came from</th><th>Device</th></tr></thead>
        <tbody>${a.list.length ? a.list.map((c) => `<tr>
          <td class="muted" style="white-space:nowrap">${ago(c.lastSeen)}<br><span style="font-size:.76rem">${fmtDur(Math.round((c.lastSeen - c.startedAt) / 1000))} on site · ${c.pages} page${c.pages === 1 ? '' : 's'}</span></td>
          <td>${c.items.map((i) => `${i.qty}× ${esc(i.name)}${i.size ? ` <span class="muted">(${esc(i.size)})</span>` : ''}`).join('<br>') || '—'}</td>
          <td class="mono"><b>${RS(c.value)}</b></td>
          <td>${c.reachedCheckout ? '<span class="badge b-out">Checkout</span>' : '<span class="badge b-pending">Cart</span>'}</td>
          <td>${esc(c.source)}<br><span class="muted" style="font-size:.76rem">landed on ${esc(c.landing)}</span></td>
          <td>${{ mobile: '📱 Phone', tablet: '📱 Tablet', desktop: '💻 Computer' }[c.device] || esc(c.device)}</td></tr>`).join('')
          : '<tr><td colspan="6"><div class="empty-state" style="padding:28px"><div class="em">🎉</div>No abandoned carts in this period.</div></td></tr>'}</tbody>
      </table></div>
    </div>

    <div class="two-col">
      <div class="panel">
        <h3>🔗 Where visitors come from</h3>
        <div class="panel-sub">Visits and orders by source. Add <code>?utm_source=instagram</code> to links you post to see each campaign here.</div>
        <div class="table-wrap"><table><thead><tr><th>Source</th><th>Visits</th><th>Orders</th><th>Converts</th></tr></thead>
          <tbody>${d.sources.map((s) => `<tr><td><b>${esc(s.source)}</b></td><td class="mono">${s.sessions}</td><td class="mono">${s.orders}</td><td class="mono">${pct(s.orders, s.sessions)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No visits yet.</td></tr>'}</tbody></table></div>
      </div>
      <div class="panel">
        <h3>📱 Devices</h3>
        <div class="panel-sub">What people browse on.</div>
        <div class="device-bar">${d.devices.map((x) => `<span class="dv-${esc(x.device)}" style="width:${x.sessions / devTotal * 100}%"></span>`).join('')}</div>
        <div class="rank-list" style="margin-top:14px">${d.devices.map((x) => `<div class="r-name" style="display:flex;justify-content:space-between;padding:4px 0"><span>${{ mobile: '📱 Phone', tablet: '📱 Tablet', desktop: '💻 Computer' }[x.device] || esc(x.device)}</span><span>${x.sessions} · ${pct(x.sessions, devTotal)}</span></div>`).join('') || '<div class="muted">No visits yet.</div>'}</div>
        <h3 style="margin-top:22px">🚪 First page people see</h3>
        <div class="rank-list" style="margin-top:8px">${d.landing.map((x) => `<div class="r-name" style="display:flex;justify-content:space-between;padding:4px 0"><span>${esc(x.page)}</span><span>${x.sessions}</span></div>`).join('') || '<div class="muted">No visits yet.</div>'}</div>
      </div>
    </div>

    <div class="panel">
      <h3>🕐 Busiest hours</h3>
      <div class="panel-sub">When visits start, Pakistan time (${label}). Post on social media just before the peaks.</div>
      <div class="chart hours-chart">${d.hours.map((n, h) => `<div class="bar-col"><div class="bar-val">${n || ''}</div><div class="bar" style="height:${n / maxH * 100}%" title="${h}:00 – ${n} visits"></div><div class="bar-label">${h % 3 === 0 ? (h === 0 ? '12a' : h < 12 ? h + 'a' : h === 12 ? '12p' : (h - 12) + 'p') : ''}</div></div>`).join('')}</div>
    </div>`;
  renderLive(d.live);
}


/* ================= WHY NO ORDERS? ================= */
// Anything stopping customers from ordering (store closed, sold out, SMS
// failing, visitors but no orders), shown at the top until it is fixed.
async function loadBlockers() {
  let box = document.getElementById('salesBlockers');
  let list = [];
  try { const res = await api('/blockers'); if (res.ok) list = await res.json(); } catch { return; }
  if (!list.length) { if (box) box.remove(); return; }
  if (!box) {
    box = document.createElement('div'); box.id = 'salesBlockers'; box.className = 'sales-blockers';
    const anchor = document.getElementById('securityWarnings') || document.querySelector('.topbar');
    anchor.parentNode.insertBefore(box, anchor.nextSibling);
  }
  const stop = list.some((b) => b.level === 'stop');
  box.classList.toggle('is-stop', stop);
  const actions = [];
  if (list.some((b) => /CLOSED/.test(b.text)) && can('settings')) actions.push('<button class="btn-sm btn-save" onclick="quickToggleStore().then(loadBlockers)">🏪 Open the store</button>');
  if (list.some((b) => /stock/i.test(b.text)) && can('products')) actions.push('<button class="btn-sm btn-toggle" onclick="restockAll().then(loadBlockers)">📦 Restock all</button>');
  box.innerHTML = '<b>' + (stop ? '⛔ Customers cannot order right now' : '🔎 Why you might be getting fewer orders') + '</b>'
    + '<ul>' + list.map((b) => `<li class="lv-${esc(b.level)}">${esc(b.text)} <span class="muted">${esc(b.fix)}</span></li>`).join('') + '</ul>'
    + (actions.length ? '<div class="inv-actions" style="margin-top:12px;max-width:420px">' + actions.join('') + '</div>' : '');
}
