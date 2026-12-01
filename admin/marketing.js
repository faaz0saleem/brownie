/* ================= DISCOUNT CODES & CREATORS =================
   Loaded after admin.js and uses its helpers (api, esc, RS, toast, showModal,
   closeModal, fmtDate, can). Everything here needs the "marketing" section.

   A discount code takes money off an order. A creator is someone promoting
   Fudgio with their own code: their audience gets a discount and they earn a
   commission on each order. Changing a creator's deal here emails them and
   shows them a pop-up on their dashboard. */

VIEW_META.codes = ['Discount codes', 'Create codes, set their rules and see what each one brings in'];
VIEW_META.creators = ['Creators', 'Your referral program: codes, deals, orders and payouts per creator'];
VIEW_META.messages = ['Messages', 'What people sent from the contact page'];

const SITE_URL = API_BASE.replace(/\/api$/, '') || location.origin;
const dateIn = (ms) => { if (!ms) return ''; const d = new Date(ms); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const dayOnly = (ms) => new Date(ms).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
async function jsonOf(res) { return res.json().catch(() => ({})); }
function copyAdmin(text, msg) {
  const done = () => toast(msg || 'Copied');
  if (navigator.clipboard) navigator.clipboard.writeText(text).then(done, done); else done();
}

/* ---------------- Discount codes ---------------- */
let CODES = [];
const codeGives = (c) => c.kind === 'percent' ? c.value + '% off' : c.kind === 'fixed' ? RS(c.value) + ' off' : 'Free delivery';
function codeState(c) {
  if (!c.active) return ['Off', 'b-cancelled'];
  if (c.expiresAt && c.expiresAt < Date.now()) return ['Expired', 'b-cancelled'];
  if (c.maxUses && c.uses >= c.maxUses) return ['Used up', 'b-out'];
  return ['Active', 'b-delivered'];
}
async function loadCodes() {
  const el = document.getElementById('codesBody'); if (!el || !can('marketing')) return;
  const res = await api('/codes');
  if (!res.ok) { el.innerHTML = '<div class="panel muted">Could not load the discount codes. Try Refresh.</div>'; return; }
  CODES = await res.json();
  renderCodes();
}
function codeFields(prefix, c) {
  c = c || { code: '', kind: 'percent', value: 10, minSubtotal: 0, maxUses: 0, oncePerCustomer: false, expiresAt: null, note: '' };
  const lock = !!c.creatorId;
  return `
    <div class="inv-row"><label style="width:150px" for="${prefix}Code">Code</label><input id="${prefix}Code" maxlength="30" value="${esc(c.code)}" placeholder="e.g. EID20" style="text-transform:uppercase" autocomplete="off">
      ${lock ? '' : `<button class="mini" type="button" onclick="suggestCode('${prefix}Code')">Make one</button>`}</div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Kind">Gives</label>
      <select id="${prefix}Kind" onchange="document.getElementById('${prefix}ValRow').hidden=this.value==='freeship'" ${lock ? 'disabled' : ''}>
        <option value="percent" ${c.kind === 'percent' ? 'selected' : ''}>A percentage off</option>
        <option value="fixed" ${c.kind === 'fixed' ? 'selected' : ''}>A fixed amount off (${CUR})</option>
        <option value="freeship" ${c.kind === 'freeship' ? 'selected' : ''}>Free delivery</option></select></div>
    <div class="inv-row" id="${prefix}ValRow" ${c.kind === 'freeship' ? 'hidden' : ''}><label style="width:150px" for="${prefix}Val">Amount (% or ${CUR})</label><input id="${prefix}Val" type="number" min="1" value="${c.value}"></div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Min">Minimum order (${CUR})</label><input id="${prefix}Min" type="number" min="0" value="${c.minSubtotal}" placeholder="0 = any order"></div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Max">Total uses allowed</label><input id="${prefix}Max" type="number" min="0" value="${c.maxUses}" placeholder="0 = unlimited"></div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Exp">Last day it works</label><input id="${prefix}Exp" type="date" value="${dateIn(c.expiresAt)}"></div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Once">One use per customer</label><input id="${prefix}Once" type="checkbox" ${c.oncePerCustomer ? 'checked' : ''} style="width:auto"></div>
    <div class="inv-row"><label style="width:150px" for="${prefix}Note">Note (only you see it)</label><input id="${prefix}Note" maxlength="200" value="${esc(c.note || '')}" placeholder="e.g. Eid campaign on Instagram"></div>`;
}
function readCodeFields(prefix) {
  const v = (id) => document.getElementById(prefix + id);
  return { code: v('Code').value, kind: v('Kind').value, value: Number(v('Val').value || 0), minSubtotal: Number(v('Min').value || 0),
    maxUses: Number(v('Max').value || 0), expiresAt: v('Exp').value || null, oncePerCustomer: v('Once').checked, note: v('Note').value };
}
function suggestCode(id) {
  const abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  document.getElementById(id).value = 'FUDGIO' + Array.from(crypto.getRandomValues(new Uint8Array(4)), (b) => abc[b % abc.length]).join('');
}
function renderCodes() {
  const el = document.getElementById('codesBody');
  const q = (document.getElementById('codeSearch')?.value || '').toUpperCase();
  const list = CODES.filter((c) => !q || (c.code + ' ' + (c.creatorName || '') + ' ' + c.note).toUpperCase().includes(q));
  const totals = CODES.reduce((t, c) => ({ orders: t.orders + c.orders, revenue: t.revenue + c.revenue, given: t.given + c.given }), { orders: 0, revenue: 0, given: 0 });
  const rows = list.map((c) => {
    const [state, cls] = codeState(c);
    const rules = [c.minSubtotal ? 'Min ' + RS(c.minSubtotal) : '', c.expiresAt ? 'Until ' + dayOnly(c.expiresAt) : '', c.oncePerCustomer ? 'Once per customer' : ''].filter(Boolean).join(' · ') || '<span class="muted">No limits</span>';
    return `<tr>
      <td><b class="mono">${esc(c.code)}</b>${c.creatorId ? `<br><span class="muted" style="font-size:.78rem">👤 ${esc(c.creatorName)}</span>` : ''}${c.note && !c.creatorId ? `<br><span class="muted" style="font-size:.78rem">${esc(c.note)}</span>` : ''}</td>
      <td>${codeGives(c)}</td>
      <td style="font-size:.85rem">${rules}</td>
      <td class="mono">${c.uses}${c.maxUses ? ' / ' + c.maxUses : ''}</td>
      <td class="mono">${c.orders}</td>
      <td class="mono">${RS(c.revenue)}</td>
      <td class="mono">${RS(c.given)}</td>
      <td><span class="badge ${cls}">${state}</span></td>
      <td style="white-space:nowrap">
        ${c.creatorId ? `<button class="mini" onclick="showView('creators');setTimeout(()=>editCreator('${esc(c.creatorId)}'),300)">Edit creator</button>`
          : `<button class="mini" onclick="editCode('${esc(c.id)}')">Edit</button>
             <button class="mini" onclick="toggleCode('${esc(c.id)}')">${c.active ? 'Turn off' : 'Turn on'}</button>`}
        <button class="mini" title="Copy a link that applies this code" onclick="copyAdmin('${esc(SITE_URL)}/?code=${esc(c.code)}','Link copied')">🔗</button>
        ${c.creatorId ? '' : `<button class="mini danger" onclick="deleteCode('${esc(c.id)}')">Delete</button>`}
      </td></tr>`;
  }).join('');
  el.innerHTML = `
    <div class="kpi-grid">
      <div class="kpi"><span class="ico">🏷️</span><div class="label">Codes</div><div class="value">${CODES.length}</div><div class="foot">${CODES.filter((c) => codeState(c)[0] === 'Active').length} working now</div></div>
      <div class="kpi"><span class="ico">🧾</span><div class="label">Orders with a code</div><div class="value">${totals.orders}</div><div class="foot">not counting cancelled</div></div>
      <div class="kpi"><span class="ico">💰</span><div class="label">Revenue from them</div><div class="value">${RS(totals.revenue)}</div><div class="foot">what those customers paid</div></div>
      <div class="kpi"><span class="ico">🎁</span><div class="label">Discount given</div><div class="value">${RS(totals.given)}</div><div class="foot">taken off those orders</div></div>
    </div>
    <div class="panel">
      <h3>🏷️ Discount codes</h3>
      <div class="panel-sub">Customers type a code in the cart or at checkout — or open its 🔗 link and it applies itself. Creator codes are managed on the Creators page.</div>
      <div class="order-toolbar"><input id="codeSearch" placeholder="🔎 Search codes" value="${esc(q)}" oninput="renderCodes()"></div>
      <div class="table-wrap"><table>
        <thead><tr><th>Code</th><th>Gives</th><th>Rules</th><th>Used</th><th>Orders</th><th>Revenue</th><th>Given away</th><th>Status</th><th></th></tr></thead>
        <tbody>${rows || '<tr><td colspan="9"><div class="empty-state"><div class="em">🏷️</div>No discount codes yet. Make your first one below.</div></td></tr>'}</tbody>
      </table></div>
    </div>
    <div class="panel" style="max-width:640px">
      <h3>➕ New discount code</h3>
      <div class="panel-sub">The discount comes off the brownies, not the delivery fee — unless you choose free delivery.</div>
      ${codeFields('nc')}
      <div class="login-err" id="ncErr"></div>
      <button class="btn-sm btn-save" style="max-width:220px" onclick="createCode()">➕ Create code</button>
    </div>`;
  const s = document.getElementById('codeSearch'); if (q && s) { s.focus(); s.setSelectionRange(q.length, q.length); }
}
async function createCode() {
  const err = document.getElementById('ncErr'); err.textContent = '';
  const res = await api('/codes', { method: 'POST', body: JSON.stringify(readCodeFields('nc')) });
  const d = await jsonOf(res);
  if (!res.ok) { err.textContent = d.error || 'Could not create the code.'; return; }
  toast(d.code + ' created ✓'); loadCodes();
}
function editCode(id) {
  const c = CODES.find((x) => x.id === id); if (!c) return;
  showModal(`<h3 style="font-size:1.3rem;margin-bottom:6px">Edit ${esc(c.code)}</h3>
    <p class="muted" style="font-size:.85rem;margin-bottom:12px">Used ${c.uses} time(s) so far. Changes apply to new orders only.</p>
    ${codeFields('ec', c)}
    <div class="inv-row"><label style="width:150px" for="ecActive">Working</label><input id="ecActive" type="checkbox" ${c.active ? 'checked' : ''} style="width:auto"></div>
    <div class="login-err" id="ecErr"></div>
    <button class="btn-sm btn-save" style="max-width:180px" onclick="saveCode('${esc(c.id)}')">💾 Save</button>`);
}
async function saveCode(id) {
  const body = readCodeFields('ec'); body.active = document.getElementById('ecActive').checked;
  const res = await api('/codes/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify(body) });
  const d = await jsonOf(res);
  if (!res.ok) { document.getElementById('ecErr').textContent = d.error || 'Could not save.'; return; }
  closeModal(); toast('Saved ✓'); loadCodes();
}
async function toggleCode(id) {
  const c = CODES.find((x) => x.id === id); if (!c) return;
  const res = await api('/codes/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify({ active: !c.active }) });
  toast(res.ok ? (c.active ? c.code + ' turned off' : c.code + ' turned on') : 'Could not change that'); loadCodes();
}
async function deleteCode(id) {
  const c = CODES.find((x) => x.id === id); if (!c) return;
  if (!confirm(`Delete ${c.code}? It stops working at once. Orders that used it keep showing it.`)) return;
  const res = await api('/codes/' + encodeURIComponent(id), { method: 'DELETE' });
  toast(res.ok ? c.code + ' deleted' : 'Delete failed'); loadCodes();
}

/* ---------------- Creators ---------------- */
let CREATORS = { summary: {}, creators: [], program: {} };
const CREATOR_STATUS = { active: ['Active', 'b-delivered'], pending: ['Waiting for approval', 'b-pending'], paused: ['Paused', 'b-out'], rejected: ['Rejected', 'b-cancelled'] };
async function loadCreators() {
  const el = document.getElementById('creatorsBody'); if (!el || !can('marketing')) return;
  const res = await api('/creators');
  if (!res.ok) { el.innerHTML = '<div class="panel muted">Could not load the creators. Try Refresh.</div>'; return; }
  CREATORS = await res.json();
  renderCreators();
}
function renderCreators() {
  const el = document.getElementById('creatorsBody');
  const s = CREATORS.summary, p = CREATORS.program;
  const q = (document.getElementById('crSearch')?.value || '').toLowerCase();
  const f = document.getElementById('crFilter')?.value || '';
  const list = CREATORS.creators.filter((c) => (!f || c.status === f) && (!q || (c.name + ' ' + c.email + ' ' + c.code + ' ' + (c.handle || '')).toLowerCase().includes(q)));
  const rows = list.map((c) => {
    const [st, cls] = CREATOR_STATUS[c.status] || [c.status, 'b-pending'];
    const unseen = c.termsVersion > c.termsSeen ? ' <span class="badge b-pending" title="They have not opened their dashboard since the last change">Change not seen yet</span>' : '';
    return `<tr>
      <td><b>${esc(c.name)}</b>${unseen}<br><span class="muted" style="font-size:.8rem">${esc(c.handle || '')}${c.audience ? ' · ' + esc(c.audience) : ''}</span></td>
      <td><b class="mono">${esc(c.code)}</b></td>
      <td style="white-space:nowrap">${c.discountPct}% off<br><span class="muted">${c.commissionPct}% to them</span></td>
      <td class="mono">${c.clicks}</td>
      <td class="mono">${c.stats.orders}</td>
      <td class="mono">${RS(c.stats.sales)}</td>
      <td class="mono">${RS(c.stats.earned)}<br><span class="muted" style="font-size:.76rem">+${RS(c.stats.pending)} pending</span></td>
      <td class="mono">${RS(c.stats.paid)}</td>
      <td class="mono"><b>${RS(c.stats.balance)}</b></td>
      <td><span class="badge ${cls}">${st}</span></td>
      <td style="white-space:nowrap">
        <button class="mini" onclick="creatorDetail('${esc(c.id)}')">View</button>
        <button class="mini" onclick="editCreator('${esc(c.id)}')">Edit deal</button>
        ${c.status === 'pending' ? `<button class="mini" onclick="setCreatorStatus('${esc(c.id)}','active')">Approve</button>` : ''}
        ${c.status === 'active' ? `<button class="mini" onclick="setCreatorStatus('${esc(c.id)}','paused')">Pause</button>` : ''}
        ${c.status === 'paused' ? `<button class="mini" onclick="setCreatorStatus('${esc(c.id)}','active')">Turn on</button>` : ''}
        ${c.stats.balance > 0 ? `<button class="mini" onclick="payCreator('${esc(c.id)}')">Pay</button>` : ''}
      </td></tr>`;
  }).join('');
  el.innerHTML = `
    <div class="kpi-grid">
      <div class="kpi"><span class="ico">🤝</span><div class="label">Creators</div><div class="value">${s.active}</div><div class="foot">active · ${s.pending} waiting for approval</div></div>
      <div class="kpi"><span class="ico">🔗</span><div class="label">Link visits</div><div class="value">${s.clicks}</div><div class="foot">people who opened a creator link</div></div>
      <div class="kpi"><span class="ico">🧾</span><div class="label">Orders via creators</div><div class="value">${s.orders}</div><div class="foot">${RS(s.sales)} in brownie sales</div></div>
      <div class="kpi"><span class="ico">💸</span><div class="label">You owe creators</div><div class="value">${RS(s.owed)}</div><div class="foot">${RS(s.pendingCommission)} more once orders deliver · ${RS(s.paid)} paid so far</div></div>
    </div>
    <div class="panel">
      <h3>🤝 Creators</h3>
      <div class="panel-sub">People sign up at <a href="${esc(SITE_URL)}/creators" target="_blank" rel="noopener">${esc(SITE_URL.replace(/^https?:\/\//, ''))}/creators</a> and get their own code. Commission counts once an order is delivered.</div>
      <div class="order-toolbar">
        <input id="crSearch" placeholder="🔎 Search name, email or code" value="${esc(q)}" oninput="renderCreators()">
        <select id="crFilter" onchange="renderCreators()"><option value="">Everyone</option>${Object.entries(CREATOR_STATUS).map(([k, v]) => `<option value="${k}" ${f === k ? 'selected' : ''}>${v[0]}</option>`).join('')}</select>
        <button class="refresh-btn" onclick="addCreator()">➕ Add a creator</button>
      </div>
      <div class="table-wrap"><table>
        <thead><tr><th>Creator</th><th>Code</th><th>Deal</th><th>Visits</th><th>Orders</th><th>Sales</th><th>Earned</th><th>Paid</th><th>Owed</th><th>Status</th><th></th></tr></thead>
        <tbody>${rows || `<tr><td colspan="11"><div class="empty-state"><div class="em">🤝</div>${CREATORS.creators.length ? 'No one matches.' : 'No creators yet. Share your creators page, or add one yourself.'}</div></td></tr>`}</tbody>
      </table></div>
    </div>
    <div class="panel" style="max-width:700px">
      <h3>⚙️ Program settings</h3>
      <div class="panel-sub">The deal new creators get when they sign up. Each creator's own deal can be changed with “Edit deal”.</div>
      <div class="inv-row"><label style="width:220px" for="prOpen">Taking new sign-ups</label><select id="prOpen"><option value="1" ${p.enabled ? 'selected' : ''}>Yes</option><option value="0" ${!p.enabled ? 'selected' : ''}>No — and creator codes stop working</option></select></div>
      <div class="inv-row"><label style="width:220px" for="prDisc">Discount for their audience (%)</label><input id="prDisc" type="number" min="0" max="90" value="${p.discountPct}"></div>
      <div class="inv-row"><label style="width:220px" for="prComm">Commission for the creator (%)</label><input id="prComm" type="number" min="0" max="90" value="${p.commissionPct}"></div>
      <div class="inv-row"><label style="width:220px" for="prAuto">New sign-ups</label><select id="prAuto"><option value="1" ${p.autoApprove ? 'selected' : ''}>Get a working code straight away</option><option value="0" ${!p.autoApprove ? 'selected' : ''}>Wait for my approval</option></select></div>
      <div class="inv-row"><label style="width:220px" for="prMin">Minimum payout (${CUR})</label><input id="prMin" type="number" min="0" value="${p.minPayout}"></div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px">
        <button class="btn-sm btn-save" style="max-width:200px" onclick="saveProgram(false)">💾 Save settings</button>
        <button class="btn-sm" style="max-width:320px" onclick="saveProgram(true)" title="Changes every creator's deal to these numbers and tells each of them">Save and apply to every creator</button>
      </div>
    </div>`;
  const si = document.getElementById('crSearch'); if (q && si) { si.focus(); si.setSelectionRange(q.length, q.length); }
}
async function saveProgram(applyAll) {
  const body = { enabled: document.getElementById('prOpen').value === '1', autoApprove: document.getElementById('prAuto').value === '1',
    discountPct: Number(document.getElementById('prDisc').value), commissionPct: Number(document.getElementById('prComm').value), minPayout: Number(document.getElementById('prMin').value) };
  const targets = applyAll ? CREATORS.creators.filter((c) => c.discountPct !== body.discountPct || c.commissionPct !== body.commissionPct) : [];
  if (applyAll && targets.length && !confirm(`Change the deal for ${targets.length} creator(s) to ${body.discountPct}% off / ${body.commissionPct}% commission? Each of them is emailed and sees a pop-up on their dashboard. Orders already placed keep their old rate.`)) return;
  const res = await api('/creators/program', { method: 'PATCH', body: JSON.stringify(body) });
  if (!res.ok) { toast('Could not save'); return; }
  let failed = 0;
  for (const c of targets) {
    const r = await api('/creators/' + encodeURIComponent(c.id), { method: 'PATCH', body: JSON.stringify({ discountPct: body.discountPct, commissionPct: body.commissionPct }) });
    if (!r.ok) failed++;
  }
  toast(failed ? `Saved, but ${failed} creator(s) could not be updated` : applyAll ? `Saved and applied to ${targets.length} creator(s) ✓` : 'Program settings saved ✓');
  loadCreators();
}
async function setCreatorStatus(id, status) {
  const c = CREATORS.creators.find((x) => x.id === id); if (!c) return;
  if (status === 'paused' && !confirm(`Pause ${c.name}? Their code stops working at checkout until you turn it back on. They are told by email and on their dashboard.`)) return;
  const res = await api('/creators/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify({ status }) });
  const d = await jsonOf(res);
  toast(res.ok ? `${c.name}: ${CREATOR_STATUS[status][0]}` : (d.error || 'Could not change that')); loadCreators();
}
function editCreator(id) {
  const c = CREATORS.creators.find((x) => x.id === id); if (!c) { toast('Creator not found'); return; }
  showModal(`<h3 style="font-size:1.3rem;margin-bottom:6px">${esc(c.name)} — deal &amp; details</h3>
    <p class="muted" style="font-size:.85rem;margin-bottom:12px">Changing the discount, commission, code or status <b>emails ${esc(c.name.split(' ')[0])} and shows a pop-up</b> on their dashboard. Orders already placed keep the commission they were placed at.</p>
    <div class="inv-row"><label style="width:170px" for="ecrDisc">Audience discount (%)</label><input id="ecrDisc" type="number" min="0" max="90" value="${c.discountPct}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrComm">Their commission (%)</label><input id="ecrComm" type="number" min="0" max="90" value="${c.commissionPct}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrCode">Code</label><input id="ecrCode" maxlength="30" value="${esc(c.code)}" style="text-transform:uppercase"></div>
    <div class="inv-row"><label style="width:170px" for="ecrStatus">Status</label><select id="ecrStatus">${Object.entries(CREATOR_STATUS).map(([k, v]) => `<option value="${k}" ${c.status === k ? 'selected' : ''}>${v[0]}</option>`).join('')}</select></div>
    <div class="inv-row" style="align-items:flex-start"><label style="width:170px" for="ecrMsg">Message for the pop-up</label><textarea id="ecrMsg" rows="2" maxlength="600" style="flex:1" placeholder="Optional — e.g. Thanks for a great month! Here's a bigger cut for Eid."></textarea></div>
    <div class="field-label" style="margin-top:14px">Their details</div>
    <div class="inv-row"><label style="width:170px" for="ecrName">Name</label><input id="ecrName" maxlength="80" value="${esc(c.name)}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrEmail">Email</label><input id="ecrEmail" maxlength="191" value="${esc(c.email)}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrPhone">Phone</label><input id="ecrPhone" maxlength="30" value="${esc(c.phone || '')}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrHandle">Where they post</label><input id="ecrHandle" maxlength="200" value="${esc(c.handle || '')}"></div>
    <div class="inv-row"><label style="width:170px" for="ecrPayM">Payout method</label><select id="ecrPayM">${['', 'JazzCash', 'Easypaisa', 'Bank transfer'].map((m) => `<option value="${m}" ${(c.payoutMethod || '') === m ? 'selected' : ''}>${m || '—'}</option>`).join('')}</select></div>
    <div class="inv-row"><label style="width:170px" for="ecrPayD">Payout account</label><input id="ecrPayD" maxlength="200" value="${esc(c.payoutDetails || '')}"></div>
    <div class="login-err" id="ecrErr"></div>
    <button class="btn-sm btn-save" style="max-width:200px" onclick="saveCreator('${esc(c.id)}')">💾 Save</button>`);
}
async function saveCreator(id) {
  const v = (x) => document.getElementById(x).value;
  const body = { discountPct: Number(v('ecrDisc')), commissionPct: Number(v('ecrComm')), code: v('ecrCode'), status: v('ecrStatus'), message: v('ecrMsg'),
    name: v('ecrName'), email: v('ecrEmail'), phone: v('ecrPhone'), handle: v('ecrHandle'), payoutMethod: v('ecrPayM'), payoutDetails: v('ecrPayD') };
  const res = await api('/creators/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify(body) });
  const d = await jsonOf(res);
  if (!res.ok) { document.getElementById('ecrErr').textContent = d.error || 'Could not save.'; return; }
  closeModal();
  toast(d.termsVersion > d.termsSeen ? 'Saved ✓ — they will see the change when they next open their dashboard' : 'Saved ✓');
  loadCreators(); if (document.getElementById('codesBody')?.innerHTML) loadCodes();
}
async function creatorDetail(id) {
  const res = await api('/creators/' + encodeURIComponent(id));
  if (!res.ok) { toast('Could not load that creator'); return; }
  const c = await res.json(), s = c.stats;
  const [st, cls] = CREATOR_STATUS[c.status] || [c.status, 'b-pending'];
  const orders = c.orders.length ? c.orders.map((o) => `<tr><td>${fmtDate(o.createdAt)}</td><td class="mono">${esc(o.id)}</td><td>${esc(o.customer || '')}</td><td class="mono">${RS(o.amount)}</td>
      <td><span class="badge ${STATUS_CLASS[o.status] || ''}">${esc(o.status)}</span></td><td class="mono">${o.status === 'Cancelled' ? '—' : RS(o.commission)}</td></tr>`).join('')
    : '<tr><td colspan="6" class="muted">No orders yet.</td></tr>';
  const payouts = c.payouts.length ? c.payouts.map((p) => `<tr><td>${dayOnly(p.createdAt)}</td><td class="mono"><b>${RS(p.amount)}</b></td><td>${esc(p.note || '')}</td>
      <td><button class="mini danger" onclick="deletePayout('${esc(c.id)}','${esc(p.id)}')">Remove</button></td></tr>`).join('')
    : '<tr><td colspan="4" class="muted">Nothing paid yet.</td></tr>';
  showModal(`<h3 style="font-size:1.35rem;margin-bottom:4px">${esc(c.name)} <span class="badge ${cls}">${st}</span></h3>
    <p class="muted" style="margin-bottom:12px">${esc(c.email)} · ${esc(c.phone || '')}<br>${esc(c.handle || '')}${c.audience ? ' · ' + esc(c.audience) : ''} · joined ${dayOnly(c.createdAt)}${c.lastLoginAt ? ' · last signed in ' + fmtDate(c.lastLoginAt) : ''}</p>
    ${c.pitch ? `<p style="margin-bottom:12px;font-style:italic">“${esc(c.pitch)}”</p>` : ''}
    <p style="margin-bottom:12px"><b class="mono">${esc(c.code)}</b> · ${c.discountPct}% off for their audience · ${c.commissionPct}% for them
      <button class="mini" onclick="copyAdmin('${esc(c.link)}','Link copied')">Copy their link</button></p>
    <div class="kpi-grid" style="grid-template-columns:repeat(4,1fr)">
      <div class="kpi"><div class="label">Visits</div><div class="value">${c.clicks}</div></div>
      <div class="kpi"><div class="label">Orders</div><div class="value">${s.orders}</div><div class="foot">${s.delivered} delivered · ${s.cancelled} cancelled</div></div>
      <div class="kpi"><div class="label">Earned</div><div class="value">${RS(s.earned)}</div><div class="foot">+${RS(s.pending)} pending</div></div>
      <div class="kpi"><div class="label">Owed</div><div class="value">${RS(s.balance)}</div><div class="foot">${RS(s.paid)} paid</div></div>
    </div>
    <h4 style="margin:14px 0 6px">Orders</h4>
    <div class="table-wrap" style="max-height:260px;overflow:auto"><table><thead><tr><th>Placed</th><th>Order</th><th>Customer</th><th>Amount</th><th>Status</th><th>Commission</th></tr></thead><tbody>${orders}</tbody></table></div>
    <h4 style="margin:14px 0 6px">Payouts</h4>
    <p class="muted" style="font-size:.85rem;margin-bottom:6px">Send to: ${c.payoutMethod ? esc(c.payoutMethod) + ' — ' + esc(c.payoutDetails || '') : 'they have not added payout details yet'}</p>
    <div class="table-wrap"><table><tbody>${payouts}</tbody></table></div>
    <div class="inv-row" style="margin-top:10px"><label style="width:110px" for="poAmt">Record a payout</label><input id="poAmt" type="number" min="1" value="${Math.max(0, s.balance)}" style="max-width:140px"><input id="poNote" maxlength="200" placeholder="e.g. JazzCash ref 12345"><button class="mini" onclick="addPayout('${esc(c.id)}')">Save</button></div>
    <div class="login-err" id="poErr"></div>
    <h4 style="margin:16px 0 6px">Account</h4>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button class="mini" onclick="editCreator('${esc(c.id)}')">Edit deal &amp; details</button>
      <button class="mini" onclick="resetCreatorPassword('${esc(c.id)}')">Set a new password</button>
      <button class="mini danger" onclick="deleteCreator('${esc(c.id)}')">Delete creator</button>
    </div>`, true);
}
async function addPayout(id) {
  const body = { amount: Number(document.getElementById('poAmt').value), note: document.getElementById('poNote').value };
  const res = await api('/creators/' + encodeURIComponent(id) + '/payouts', { method: 'POST', body: JSON.stringify(body) });
  const d = await jsonOf(res);
  if (!res.ok) { document.getElementById('poErr').textContent = d.error || 'Could not save.'; return; }
  toast('Payout recorded ✓ — they have been emailed'); creatorDetail(id); loadCreators();
}
function payCreator(id) { creatorDetail(id).then(() => setTimeout(() => document.getElementById('poNote')?.focus(), 50)); }
async function deletePayout(id, pid) {
  if (!confirm('Remove this payout record? Their balance goes back up by that amount.')) return;
  const res = await api('/creators/' + encodeURIComponent(id) + '/payouts/' + encodeURIComponent(pid), { method: 'DELETE' });
  toast(res.ok ? 'Payout removed' : 'Could not remove it'); creatorDetail(id); loadCreators();
}
async function resetCreatorPassword(id) {
  const abc = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  const suggestion = Array.from(crypto.getRandomValues(new Uint8Array(10)), (b) => abc[b % abc.length]).join('');
  const pass = prompt('New password for this creator (give it to them yourself):', suggestion);
  if (!pass) return;
  const res = await api('/creators/' + encodeURIComponent(id) + '/password', { method: 'POST', body: JSON.stringify({ password: pass }) });
  const d = await jsonOf(res);
  toast(res.ok ? 'Password changed ✓' : (d.error || 'Could not change it'));
}
async function deleteCreator(id) {
  const c = CREATORS.creators.find((x) => x.id === id);
  if (!confirm(`Delete ${c ? c.name : 'this creator'}? Their code stops working and their account is removed. Past orders stay in your Orders list.`)) return;
  const res = await api('/creators/' + encodeURIComponent(id), { method: 'DELETE' });
  closeModal(); toast(res.ok ? 'Creator deleted' : 'Delete failed'); loadCreators();
}
/* Adding a creator by hand (someone the owner signed up over WhatsApp, say):
   uses the same sign-up rules, so they get a code and a dashboard login. */
function addCreator() {
  const p = CREATORS.program;
  showModal(`<h3 style="font-size:1.3rem;margin-bottom:6px">Add a creator</h3>
    <p class="muted" style="font-size:.85rem;margin-bottom:12px">They get a code at once (${p.discountPct}% off / ${p.commissionPct}% for them — change it after with “Edit deal”) and can sign in at /creators with the password you set.</p>
    <div class="inv-row"><label style="width:140px" for="acName">Name</label><input id="acName" maxlength="80"></div>
    <div class="inv-row"><label style="width:140px" for="acEmail">Email</label><input id="acEmail" maxlength="191"></div>
    <div class="inv-row"><label style="width:140px" for="acPhone">Phone</label><input id="acPhone" maxlength="30"></div>
    <div class="inv-row"><label style="width:140px" for="acHandle">Where they post</label><input id="acHandle" maxlength="200" placeholder="@handle or profile link"></div>
    <div class="inv-row"><label style="width:140px" for="acCode">Code</label><input id="acCode" maxlength="20" placeholder="Optional — made from their name" style="text-transform:uppercase"></div>
    <div class="inv-row"><label style="width:140px" for="acPass">Password</label><input id="acPass" autocomplete="new-password"><button class="mini" type="button" onclick="suggestPassword('acPass')">Make one</button></div>
    <div class="login-err" id="acErr"></div>
    <button class="btn-sm btn-save" style="max-width:200px" onclick="submitCreator()">➕ Add creator</button>`);
}
async function submitCreator() {
  const v = (x) => document.getElementById(x).value;
  const body = { name: v('acName'), email: v('acEmail'), phone: v('acPhone'), handle: v('acHandle'), code: v('acCode'), password: v('acPass') };
  const res = await api('/creators', { method: 'POST', body: JSON.stringify(body) });
  const d = await jsonOf(res);
  if (!res.ok) { document.getElementById('acErr').textContent = d.error || 'Could not add them.'; return; }
  closeModal(); toast(d.name + ' added with code ' + d.code + ' ✓'); loadCreators();
}

/* ---------------- Contact-page messages ---------------- */
let MESSAGES = [];
async function loadMessages() {
  if (!can('customers')) return;
  const res = await api('/messages');
  if (!res.ok) return;
  MESSAGES = await res.json();
  const open = MESSAGES.filter((m) => !m.handled).length, badge = document.getElementById('msgCount');
  if (badge) { badge.textContent = open; badge.hidden = !open; }
  if (document.getElementById('view-messages')?.classList.contains('active')) renderMessages();
}
function renderMessages() {
  const el = document.getElementById('messagesBody');
  const show = document.getElementById('msgShow')?.value || 'open';
  const list = MESSAGES.filter((m) => show === 'all' || !m.handled);
  const card = (m) => {
    const wa = (m.phone || '').replace(/\D/g, '').replace(/^0/, '92');
    return `<div class="msg-card ${m.handled ? 'is-done' : ''}">
      <div class="msg-top"><div><b>${esc(m.name)}</b> <span class="badge b-confirmed">${esc(m.topic || '')}</span>${m.handled ? ' <span class="badge b-delivered">Done</span>' : ''}</div><span class="muted">${fmtDate(m.createdAt)}</span></div>
      <div class="msg-body">${esc(m.body)}</div>
      <div class="msg-actions">
        <a class="mini" href="mailto:${esc(m.email)}?subject=${encodeURIComponent('Re: your message to Fudgio')}">✉️ ${esc(m.email)}</a>
        ${m.phone ? `<a class="mini" href="tel:${esc(m.phone)}">📞 ${esc(m.phone)}</a>${wa.length >= 11 ? `<a class="mini" target="_blank" rel="noopener" href="https://wa.me/${wa}">💬 WhatsApp</a>` : ''}` : ''}
        <button class="mini" onclick="markMessage('${esc(m.id)}', ${!m.handled})">${m.handled ? 'Mark as not done' : '✓ Mark as done'}</button>
        <button class="mini danger" onclick="deleteMessage('${esc(m.id)}')">Delete</button>
      </div></div>`;
  };
  el.innerHTML = `<div class="panel">
    <h3>💌 Messages</h3>
    <div class="panel-sub">Sent from the contact page. Each one is also emailed to you. Mark it done once you have replied.</div>
    <div class="order-toolbar"><select id="msgShow" onchange="renderMessages()"><option value="open" ${show === 'open' ? 'selected' : ''}>Waiting for a reply</option><option value="all" ${show === 'all' ? 'selected' : ''}>All messages</option></select></div>
    ${list.length ? list.map(card).join('') : `<div class="empty-state"><div class="em">💌</div>${show === 'open' && MESSAGES.length ? 'All caught up — every message is marked done.' : 'No messages yet.'}</div>`}
  </div>`;
}
async function markMessage(id, handled) {
  const res = await api('/messages/' + encodeURIComponent(id), { method: 'PATCH', body: JSON.stringify({ handled }) });
  toast(res.ok ? (handled ? 'Marked as done ✓' : 'Moved back to waiting') : 'Could not change that'); loadMessages();
}
async function deleteMessage(id) {
  if (!confirm('Delete this message?')) return;
  const res = await api('/messages/' + encodeURIComponent(id), { method: 'DELETE' });
  toast(res.ok ? 'Message deleted' : 'Delete failed'); loadMessages();
}
