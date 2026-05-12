// M3SB API SERVER — Frontend
'use strict';

// ── Config ───────────────────────────────────────────────────────────────────
const APP_NAME = 'M3SB API SERVER';
const API_FILE = 'backend.php';

// ── State ────────────────────────────────────────────────────────────────────
const S = {
  me: null, loggedIn: false, pkgId: null,
  packages: [], plans: [], aliases: [],
  view: 'dashboard', sideOpen: false,
  keys: { items:[], total:0, limit:50, offset:0, q:'', status:'' },
  allkeys: { items:[], total:0, limit:50, offset:0, q:'', status:'', owner_email:'' },
  users: { items:[], loading:false },
  resellers: { items:[], loading:false },
  allpkgs: { items:[] },
  audit: { items:[], total:0, limit:50, offset:0 },
  myaudit: { items:[], total:0, limit:50, offset:0 },
  ipbans: { items:[] },
  credits: { balance:null, ledger:[], total:0 },
  dash: { total:0, active:0, banned:0, expired:0 },
  udid: { items:[], total:0, limit:50, offset:0, status:'' },
  _sessTimer: null, _warnTimer: null,
  _csrfToken: null,
};

// ── Helpers ──────────────────────────────────────────────────────────────────
const isMaster = () => S.me?.role === 'master_admin';
const curPkg   = () => S.packages.find(p => +p.id === +S.pkgId);
const esc = s => String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
const escAttr = s => esc(s).replace(/\\/g,'&#92;');
const fmtDate = s => { if(!s) return '—'; try { return new Date(s).toLocaleString(); } catch { return s; } };
const fmtDateShort = s => { if(!s) return '—'; try { return new Date(s).toLocaleDateString(); } catch { return s; } };
const statusBadge = s => {
  const m = { active:'good', banned:'bad', expired:'warn', inactive:'muted', completed:'good', pending:'accent' };
  return `<span class="badge ${m[s]||'muted'}">${esc(s||'—')}</span>`;
};

// ── API ───────────────────────────────────────────────────────────────────────
async function api(action, opts={}) {
  const { method='GET', qs={}, body=null } = opts;
  const url = new URL(API_FILE, location.href);
  url.searchParams.set('action', action);
  for (const [k,v] of Object.entries(qs)) {
    if (v !== null && v !== '' && v !== undefined) url.searchParams.set(k, v);
  }
  const headers = {};
  if (body) headers['Content-Type'] = 'application/json';
  if (S._csrfToken && (method === 'POST' || method === 'DELETE' || method === 'PUT' || method === 'PATCH')) headers['X-CSRF-Token'] = S._csrfToken;
  const res = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers,
    body: body ? JSON.stringify(body) : undefined,
  });
  const j = await res.json().catch(() => ({}));
  if (res.status === 401 || j.expired) {
    S.loggedIn = false; S.me = null; S.pkgId = null;
    toast('Session expired — please sign in again', 'bad');
    setTimeout(() => render(), 900);
    throw new Error(j.error || 'Session expired');
  }
  if (!res.ok) throw new Error(j.error || `HTTP ${res.status}`);
  if (j.csrf_token) S._csrfToken = j.csrf_token;
  return j;
}

// ── Session Timer ─────────────────────────────────────────────────────────────
function startSessionTimer() {
  clearInterval(S._sessTimer);
  clearTimeout(S._warnTimer);
  S._warnTimer = setTimeout(() => {
    const w = document.getElementById('sess-warn');
    if (w) { w.classList.add('show'); w.textContent = 'Session expires in 5 minutes — save your work'; }
  }, 25 * 60 * 1000);
  S._sessTimer = setInterval(async () => {
    try {
      const r = await api('session');
      if (!r.logged_in) { clearInterval(S._sessTimer); S.loggedIn=false; render(); }
    } catch {}
  }, 3 * 60 * 1000);
}

// ── Toast ─────────────────────────────────────────────────────────────────────
function toast(msg, type='') {
  let box = document.getElementById('toast');
  if (!box) { box = Object.assign(document.createElement('div'), {id:'toast'}); document.body.appendChild(box); }
  const t = Object.assign(document.createElement('div'), {
    className: `toast${type?' '+type:''}`,
    textContent: msg
  });
  box.appendChild(t);
  setTimeout(() => { t.style.transition='opacity .3s'; t.style.opacity='0'; }, 2800);
  setTimeout(() => t.remove(), 3200);
}

// ── Copy ──────────────────────────────────────────────────────────────────────
async function copy(text) {
  const value = String(text ?? '');
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(value);
      toast('Copied!', 'good'); return true;
    }
  } catch {}
  try {
    const ta = Object.assign(document.createElement('textarea'), { value, readOnly: true });
    Object.assign(ta.style, { position:'fixed', opacity:'0', pointerEvents:'none' });
    document.body.appendChild(ta);
    ta.focus(); ta.select(); ta.setSelectionRange(0, value.length);
    const ok = document.execCommand('copy');
    ta.remove();
    if (ok) { toast('Copied!', 'good'); return true; }
  } catch {}
  toast('Copy failed — hold to copy manually', 'bad');
  return false;
}

// ── Modal ─────────────────────────────────────────────────────────────────────
function openModal(html, opts={}) {
  closeModal();
  const bg = Object.assign(document.createElement('div'), {className:'modal-bg', id:'modal-bg'});
  const box = Object.assign(document.createElement('div'), {className:`modal${opts.wide?' wide':''}`});
  box.innerHTML = html;
  bg.appendChild(box);
  document.body.appendChild(bg);
  bg.addEventListener('click', e => { if (e.target===bg) closeModal(); });
  box.querySelector('.modal-x')?.addEventListener('click', closeModal);
  setTimeout(() => box.querySelector('input,textarea')?.focus(), 60);
}
function closeModal() { document.getElementById('modal-bg')?.remove(); }

// ── Render Shell ──────────────────────────────────────────────────────────────
function render() {
  const app = document.getElementById('app');
  if (!S.loggedIn) { app.innerHTML = renderLogin(); wireLogin(); return; }
  app.innerHTML = renderShell(renderView());
  wireShell();
  wireView();
}

function nav(v) { S.view=v; S.sideOpen=false; render(); loadView(); }

function renderShell(inner) {
  const me=S.me, pkg=curPkg(), av=(me?.email||'?')[0].toUpperCase();
  const navItems = [
    {id:'dashboard', ic:'&#x2B21;', lbl:'Dashboard'},
    {id:'keys',      ic:'&#x26BF;', lbl:'License Keys'},
    {id:'packages',  ic:'&#x25C8;', lbl:'Packages'},
    {id:'aliases',   ic:'&#x2606;', lbl:'Aliases'},
    {id:'myaudit',   ic:'&#x25C9;', lbl:'My Activity'},
    ...(isMaster()?[
      {id:'allkeys',   ic:'&#x25CE;', lbl:'Global Keys'},
      {id:'allpkgs',   ic:'&#x25A3;', lbl:'All Packages'},
      {id:'resellers', ic:'&#x25B7;', lbl:'Resellers'},
      {id:'users',     ic:'&#x25F7;', lbl:'Users'},
      {id:'udid',      ic:'&#x2B22;', lbl:'UDID Enrollments'},
      {id:'audit',     ic:'&#x25CD;', lbl:'Audit Log'},
      {id:'credits',   ic:'&#x25C7;', lbl:'Credits'},
      {id:'ipbans',    ic:'&#x25C9;', lbl:'IP Bans'},
    ]:[]),
  ];

  return `<div class="shell${S.sideOpen?' open':''}">
    <div class="backdrop" id="backdrop"></div>
    <aside class="sidebar">
      <div class="sb-brand">
        <div class="sb-logo">&#x2B21;</div>
        <div>
          <div class="sb-name">M3SB</div>
          <div class="sb-sub">API Server</div>
        </div>
      </div>
      <div class="sb-pkg" id="pkgBtn">
        <div class="sb-pkg-icon">&#x25C8;</div>
        <div style="flex:1;min-width:0">
          <div class="sb-pkg-label">Active Package</div>
          <div class="sb-pkg-name">${pkg ? esc(pkg.name) : 'Select a package...'}</div>
        </div>
        <div class="sb-pkg-arr">&#x2304;</div>
      </div>
      <nav class="sb-nav">
        <div class="sb-section">Navigation</div>
        ${navItems.map(n=>`<button class="sb-btn${S.view===n.id?' active':''}" data-nav="${n.id}">
          <span class="sb-ic">${n.ic}</span>
          <span class="sb-lbl">${esc(n.lbl)}</span>
        </button>`).join('')}
      </nav>
      <div class="sb-footer">
        <div class="sb-user">
          <div class="sb-av">${esc(av)}</div>
          <div class="sb-user-info">
            <div class="sb-email">${esc(me?.email||'')}</div>
            <div class="sb-role">${isMaster()?'Master Admin':'User'}</div>
          </div>
          <button class="sb-logout" id="changePwBtn" title="Change Password" style="margin-right:4px">
            &#x1F511;
          </button>
          <button class="sb-logout" id="logoutBtn" title="Sign out">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M17 7l-1.41 1.41L18.17 11H8v2h10.17l-2.58 2.58L17 17l5-5-5-5zM4 5h8V3H4c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h8v-2H4V5z"/></svg>
            Out
          </button>
        </div>
      </div>
    </aside>
    <div class="main">
      <div class="sess-warn" id="sess-warn"></div>
      <div class="topnav" id="topnav">
        <button class="topnav-menu" id="menuBtn">&#x2630;</button>
        <div class="topnav-title">${APP_NAME}</div>
        <button class="topnav-pkg" id="topPkgBtn">${pkg?`&#x25C8; ${esc(pkg.name)}`:'Select Package'}</button>
      </div>
      <div class="content">${inner}</div>
    </div>
  </div>`;
}

function wireShell() {
  document.getElementById('menuBtn')?.addEventListener('click', () => { S.sideOpen=!S.sideOpen; render(); });
  document.getElementById('backdrop')?.addEventListener('click', () => { S.sideOpen=false; render(); });
  document.querySelectorAll('[data-nav]').forEach(b => b.addEventListener('click', () => nav(b.dataset.nav)));
  document.getElementById('pkgBtn')?.addEventListener('click', openPkgPicker);
  document.getElementById('topPkgBtn')?.addEventListener('click', openPkgPicker);
  document.getElementById('logoutBtn')?.addEventListener('click', doLogout);
  document.getElementById('changePwBtn')?.addEventListener('click', changePasswordModal);
}

// ── View Router ───────────────────────────────────────────────────────────────
function renderView() {
  switch(S.view) {
    case 'dashboard':  return renderDashboard();
    case 'keys':       return renderKeys();
    case 'packages':   return renderPackages();
    case 'aliases':    return renderAliases();
    case 'myaudit':    return renderMyAudit();
    case 'allkeys':    return renderAllKeys();
    case 'allpkgs':    return renderAllPackages();
    case 'resellers':  return renderResellers();
    case 'users':      return renderUsers();
    case 'udid':       return renderUdidEnrollments();
    case 'audit':      return renderAudit();
    case 'credits':    return renderCredits();
    case 'ipbans':     return renderIpBans();
    default: return `<div class="empty"><div class="empty-ic">&#x2B21;</div><p>Unknown view.</p></div>`;
  }
}

function wireView() {
  switch(S.view) {
    case 'keys':      wireKeys();      break;
    case 'packages':  wirePackages();  break;
    case 'users':     wireUsers();     break;
    case 'resellers': wireResellers(); break;
  }
}

async function loadView() {
  switch(S.view) {
    case 'dashboard':  await loadDashboard(); break;
    case 'keys':       await loadKeys();      break;
    case 'packages':   await loadPackages();  break;
    case 'aliases':    await loadAliases();   break;
    case 'myaudit':    await loadMyAudit();   break;
    case 'allkeys':    await loadAllKeys();   break;
    case 'allpkgs':    await loadAllPackages(); break;
    case 'resellers':  await loadResellers(); break;
    case 'users':      await loadUsers();     break;
    case 'udid':       await loadUdidEnrollments(); break;
    case 'audit':      await loadAudit();     break;
    case 'credits':    await loadCredits();   break;
    case 'ipbans':     await loadIpBans();    break;
  }
}

// ── Logout ────────────────────────────────────────────────────────────────────
async function doLogout() {
  try { await api('logout', {method:'POST'}); } catch {}
  S.loggedIn=false; S.me=null; S.pkgId=null; S.packages=[];
  clearInterval(S._sessTimer); clearTimeout(S._warnTimer);
  toast('Signed out successfully');
  render();
}

// ── Package Picker ────────────────────────────────────────────────────────────
function openPkgPicker() {
  const pkgs = S.packages;
  openModal(`<div class="modal-head">
    <h3>Select Package</h3>
    <button class="modal-x">&#x2715;</button>
  </div>
  <div class="modal-body">
    ${!pkgs.length
      ? `<div class="empty" style="padding:30px"><div class="empty-ic">&#x25C8;</div><p>No packages yet. Create one first.</p></div>`
      : `<div class="pkg-grid">
          ${pkgs.map(p=>`<div class="pkg-card${+p.id===+S.pkgId?' selected':''}" data-pid="${p.id}">
            <div class="pkg-card-name">${esc(p.name)}</div>
            <div class="pkg-card-meta">${p.license_count||0} keys &middot; ${statusBadge(p.status)}</div>
          </div>`).join('')}
        </div>`
    }
  </div>`, {wide: pkgs.length > 2});
  document.querySelectorAll('[data-pid]').forEach(el => {
    el.addEventListener('click', async () => {
      const pid = +el.dataset.pid;
      S.pkgId = pid;
      try { await api('package_set', {method:'POST', body:{package_id:pid}}); } catch {}
      closeModal(); toast(`Package: ${curPkg()?.name||pid}`, 'good');
      render(); loadView();
    });
  });
}

// ── Dashboard ─────────────────────────────────────────────────────────────────
function renderDashboard() {
  const { total, active, banned, expired } = S.dash;
  const pkg = curPkg();
  return `<div class="page-head">
    <div>
      <h2>Dashboard</h2>
      <div class="page-sub">${pkg ? `Package: ${esc(pkg.name)}` : 'Select a package to see stats'}</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadDashboard()">&#x21BA; Refresh</button>
      ${pkg ? `<button class="btn pri" onclick="nav('keys')">&#x26BF; Manage Keys</button>` : ''}
    </div>
  </div>
  ${!pkg ? `<div class="info-box"><div class="info-ic">&#x2139;</div><div>Select a package from the sidebar to see license statistics.</div></div>` : ''}
  <div class="stats-grid">
    <div class="stat-card">
      <div class="stat-icon accent">&#x2B21;</div>
      <div class="stat-val">${total}</div>
      <div class="stat-label">Total Keys</div>
    </div>
    <div class="stat-card">
      <div class="stat-icon green">&#x2713;</div>
      <div class="stat-val">${active}</div>
      <div class="stat-label">Active</div>
    </div>
    <div class="stat-card">
      <div class="stat-icon red">&#x2717;</div>
      <div class="stat-val">${banned}</div>
      <div class="stat-label">Banned</div>
    </div>
    <div class="stat-card">
      <div class="stat-icon warn">&#x23F1;</div>
      <div class="stat-val">${expired}</div>
      <div class="stat-label">Expired</div>
    </div>
  </div>
  ${pkg ? `
  <div class="dash-grid">
    <div class="dash-card">
      <div class="dash-card-title">&#x25C8; Package Info</div>
      <table>
        <tr><td style="color:var(--text2);width:110px">Name</td><td class="mono">${esc(pkg.name)}</td></tr>
        <tr><td style="color:var(--text2)">Status</td><td>${statusBadge(pkg.status)}</td></tr>
        <tr><td style="color:var(--text2)">Token</td><td><button class="btn xs" onclick="revealPkgToken(${pkg.id})">Show Token</button></td></tr>
        <tr><td style="color:var(--text2)">Device Mode</td><td><span class="badge accent">${esc(pkg.device_id_mode||'udid')}</span></td></tr>
        <tr><td style="color:var(--text2)">Inject</td><td>${pkg.allow_inject ? '<span class="badge good">Allowed</span>' : '<span class="badge muted">Disabled</span>'}</td></tr>
      </table>
    </div>
    <div class="dash-card">
      <div class="dash-card-title">&#x2B21; SDK Endpoints</div>
      <div style="display:flex;flex-direction:column;gap:8px">
        <div>
          <div style="font-size:11px;color:var(--text2);margin-bottom:4px">Verify License</div>
          <div class="code-block" style="font-size:11px">POST /backend.php?action=sdk_verify</div>
        </div>
        <div>
          <div style="font-size:11px;color:var(--text2);margin-bottom:4px">Quick Check</div>
          <div class="code-block" style="font-size:11px">GET /backend.php?action=sdk_check</div>
        </div>
        <div>
          <div style="font-size:11px;color:var(--text2);margin-bottom:4px">Heartbeat</div>
          <div class="code-block" style="font-size:11px">POST /backend.php?action=sdk_heartbeat</div>
        </div>
        <div>
          <div style="font-size:11px;color:var(--text2);margin-bottom:4px">UDID Enrollment</div>
          <div class="code-block" style="font-size:11px">GET /enroll.php</div>
        </div>
        <div>
          <div style="font-size:11px;color:var(--text2);margin-bottom:4px">License Status Page</div>
          <div class="code-block" style="font-size:11px">GET /key_status.php?key=XXX</div>
        </div>
      </div>
    </div>
  </div>` : ''}`;
}

async function loadDashboard() {
  try {
    const r = await api('dashboard_stats');
    S.dash = { total:+r.total||0, active:+r.active||0, banned:+r.banned||0, expired:+r.expired||0 };
    render();
  } catch(e) { /* silent */ }
}

window.revealPkgToken = async (id) => {
  const pkg = S.packages.find(p=>+p.id===+id);
  if (!pkg) return;
  openModal(`<div class="modal-head"><h3>Package Token</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="info-box"><div class="info-ic">&#x26A0;</div><div>Keep this token secret. It's used by your SDK to authenticate.</div></div>
    <div class="field"><label>Package: ${esc(pkg.name)}</label>
      <div class="key-preview">
        <span style="flex:1;word-break:break-all" id="ptVal">${esc(pkg.token||'Token not loaded')}</span>
        <button class="key-copy-btn" onclick="copy(document.getElementById('ptVal').textContent)">&#x2398;</button>
      </div>
    </div>
  </div>`);
};

// ── Keys ──────────────────────────────────────────────────────────────────────
function renderKeys() {
  const { items, total, limit, offset, q, status } = S.keys;
  const pages = Math.max(1, Math.ceil(total/limit));
  const cp = Math.floor(offset/limit)+1;
  const pkg = curPkg();

  return `<div class="page-head">
    <div>
      <h2>License Keys</h2>
      <div class="page-sub">${pkg ? esc(pkg.name) : 'No package selected'} &middot; ${total} total</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadKeys()">&#x21BA;</button>
      <button class="btn" onclick="bulkExportKeys()">&#x2B73; Export</button>
      <button class="btn" onclick="bulkCreateModal()">&#x2295; Bulk</button>
      <button class="btn pri" onclick="createKeyModal()">+ New Key</button>
    </div>
  </div>
  ${!pkg ? `<div class="info-box"><div class="info-ic">&#x2139;</div><div>Please select a package first.</div></div>` : ''}
  <div class="filters">
    <div class="search-box">
      <span class="search-icon">&#x2315;</span>
      <input id="keysQ" type="search" placeholder="Search keys or notes..." value="${esc(q)}">
    </div>
    <select class="select-native" id="keysStatus">
      <option value="" ${!status?'selected':''}>All Status</option>
      <option value="active" ${status==='active'?'selected':''}>Active</option>
      <option value="banned" ${status==='banned'?'selected':''}>Banned</option>
      <option value="expired" ${status==='expired'?'selected':''}>Expired</option>
    </select>
  </div>
  <div class="tbl-wrap">
    <table>
      <thead><tr>
        <th>Key</th>
        <th>Status</th>
        <th>Devices</th>
        <th>Expires</th>
        <th>Note</th>
        <th>Actions</th>
      </tr></thead>
      <tbody>
        ${!items.length ? `<tr><td colspan="6"><div class="empty" style="padding:30px"><div class="empty-ic">&#x26BF;</div><p>No keys found.</p></div></td></tr>` : ''}
        ${items.map(k=>`<tr>
          <td>
            <div style="display:flex;align-items:center;gap:6px">
              <span class="mono" style="font-size:12px">${esc(k.alias||k.license_key?.substring(0,12)+'...')}</span>
              <button class="key-copy-btn" title="Copy key" onclick="copyKey(${k.id})">&#x2398;</button>
            </div>
          </td>
          <td>${statusBadge(k.status)}</td>
          <td><span style="font-size:12px">${k.devices_used||0}/${k.max_devices||1}</span></td>
          <td style="font-size:12px">${k.expires_at ? fmtDateShort(k.expires_at) : '<span style="color:var(--text3)">Never</span>'}</td>
          <td style="font-size:12px;color:var(--text2);max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(k.note||'—')}</td>
          <td>
            <div class="actions">
              <button class="btn xs" onclick="viewDevices(${k.id})">Devices</button>
              <button class="btn xs" onclick="addDaysModal(${k.id})">+Days</button>
              ${k.status==='banned'
                ? `<button class="btn xs good" onclick="unbanKey(${k.id})">Unban</button>`
                : `<button class="btn xs bad"  onclick="banKeyModal(${k.id})">Ban</button>`}
              <button class="btn xs" onclick="resetDevices(${k.id})" title="Reset devices">&#x21BA;</button>
              <button class="btn xs bad" onclick="deleteKey(${k.id})" title="Delete">&#x2717;</button>
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
    ${total > limit ? `<div class="pager">
      <div class="pager-info">${offset+1}–${Math.min(offset+limit,total)} of ${total}</div>
      <button class="btn sm" onclick="keysPage(-1)" ${cp<=1?'disabled':''}>&#x2039;</button>
      <button class="btn sm" onclick="keysPage(1)"  ${cp>=pages?'disabled':''}>&#x203A;</button>
    </div>` : ''}
  </div>`;
}

function wireKeys() {
  let t;
  const q = document.getElementById('keysQ');
  const st = document.getElementById('keysStatus');
  q?.addEventListener('input', () => {
    clearTimeout(t);
    t = setTimeout(() => { S.keys.q=q.value; S.keys.offset=0; loadKeys(); }, 350);
  });
  st?.addEventListener('change', () => { S.keys.status=st.value; S.keys.offset=0; loadKeys(); });
}

async function loadKeys() {
  if (!S.pkgId) return;
  try {
    const { q, status, limit, offset } = S.keys;
    const r = await api('licenses_list', {qs:{q, status, limit, offset}});
    S.keys.items = r.items || [];
    S.keys.total = r.total || S.keys.items.length;
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.keysPage = d => { S.keys.offset = Math.max(0, S.keys.offset + d*S.keys.limit); loadKeys(); };

window.copyKey = async (id) => {
  try {
    const r = await api('license_reveal', {qs:{id}});
    await copy(r.license_key);
  } catch(e) { toast(e.message,'bad'); }
};

window.viewDevices = async (id) => {
  try {
    const r = await api('license_devices', {qs:{id}});
    const devs = r.devices || [];
    openModal(`<div class="modal-head"><h3>Devices (${devs.length})</h3><button class="modal-x">&#x2715;</button></div>
    <div class="modal-body">
      ${!devs.length ? `<div class="empty" style="padding:20px"><div class="empty-ic">&#x25CE;</div><p>No devices registered.</p></div>` : `
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Device Hash</th><th>UDID</th><th>First Seen</th><th>Last Seen</th></tr></thead>
          <tbody>
            ${devs.map(d=>`<tr>
              <td class="mono" style="font-size:11px">${esc((d.device_id_hash||'').substring(0,16)+'...')}</td>
              <td class="mono" style="font-size:11px">${esc(d.real_udid||'—')}</td>
              <td style="font-size:11px">${fmtDate(d.first_seen_at)}</td>
              <td style="font-size:11px">${fmtDate(d.last_seen_at)}</td>
            </tr>`).join('')}
          </tbody>
        </table>
      </div>`}
    </div>`, {wide:true});
  } catch(e) { toast(e.message,'bad'); }
};

window.addDaysModal = (id) => {
  openModal(`<div class="modal-head"><h3>Add Days</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Days to Add</label>
      <input id="adDays" type="number" value="30" min="1" max="9999">
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="adBtn">Add Days</button>
  </div>`);
  document.getElementById('adBtn')?.addEventListener('click', async () => {
    const days = +document.getElementById('adDays').value;
    if (!days || days < 1) return toast('Enter valid days','bad');
    try {
      await api('license_add_days', {method:'POST', qs:{id}, body:{days}});
      closeModal(); toast(`+${days} days added`, 'good'); loadKeys();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.banKeyModal = (id) => {
  const key = S.keys.items.find(k => +k.id === +id);
  openModal(`<div class="modal-head"><h3>&#x2717; Ban Key</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="info-box" style="border-color:var(--red);background:var(--red-dim);margin-bottom:16px">
      <div class="info-ic" style="color:var(--red)">&#x26A0;</div>
      <div style="color:var(--red)">This will immediately block the key from being used. The user will see a <strong>BANNED</strong> status when they check their license.</div>
    </div>
    ${key ? `<div class="field"><label>Key</label><input value="${esc(key.alias || key.license_key || '')}" readonly style="opacity:.6"></div>` : ''}
    <div class="field"><label>Ban Reason</label>
      <input id="banReason" type="text" placeholder="e.g. Violation of Terms of Service">
      <div class="field-hint">Users can see this reason on the key status page</div>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn bad" id="banBtn">&#x2717; Ban Key</button>
  </div>`);
  document.getElementById('banBtn')?.addEventListener('click', async () => {
    try {
      await api('license_ban', {method:'POST', qs:{id}, body:{reason: document.getElementById('banReason').value}});
      closeModal(); toast('Key banned','bad'); loadKeys();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.unbanKey = async (id) => {
  try { await api('license_unban', {method:'POST', qs:{id}}); toast('Key unbanned','good'); loadKeys(); }
  catch(e) { toast(e.message,'bad'); }
};

window.resetDevices = async (id) => {
  if (!confirm('Reset all registered devices for this key?')) return;
  try { await api('license_reset_devices', {method:'POST', qs:{id}}); toast('Devices reset','good'); loadKeys(); }
  catch(e) { toast(e.message,'bad'); }
};

window.deleteKey = async (id) => {
  if (!confirm('Delete this key permanently?')) return;
  try { await api('license_delete', {method:'DELETE', qs:{id}}); toast('Key deleted'); loadKeys(); }
  catch(e) { toast(e.message,'bad'); }
};

async function createKeyModal() {
  // Load aliases for the dropdown
  let aliasOptions = '<option value="0">M3SBAPI (default)</option>';
  try {
    const ar = await api('aliases_list');
    (ar.aliases||[]).forEach(a => { aliasOptions += `<option value="${a.id}">${esc(a.alias_name)}</option>`; });
  } catch {}

  openModal(`<div class="modal-head"><h3>Create License Key</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Alias (key prefix)</label>
      <select id="ckAliasId">${aliasOptions}</select>
      <div class="field-hint">Key format: ALIAS-duration-RANDOM</div>
    </div>
    <div class="field-row">
      <div class="field"><label>Max Devices</label>
        <input id="ckDevices" type="number" value="1" min="0">
        <div class="field-hint">0 = unlimited</div>
      </div>
      <div class="field"><label>Duration (days)</label>
        <input id="ckDays" type="number" placeholder="Leave blank = never expires">
      </div>
    </div>
    <div class="field"><label>HWID Lock (optional)</label>
      <input id="ckHwid" type="text" placeholder="Device UDID to lock to...">
      <div class="field-hint">Pre-bind this key to a specific device.</div>
    </div>
    <div class="field"><label>Note</label>
      <input id="ckNote" type="text" placeholder="Optional note...">
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="ckBtn">Create Key</button>
  </div>`);
  document.getElementById('ckBtn')?.addEventListener('click', async () => {
    const alias_id = +document.getElementById('ckAliasId').value || 0;
    const devices  = +document.getElementById('ckDevices').value || 1;
    const days     = +document.getElementById('ckDays').value || null;
    const note     = document.getElementById('ckNote').value.trim();
    const hwid     = document.getElementById('ckHwid').value.trim();
    try {
      const r = await api('licenses_create', {method:'POST', body:{alias_id, max_devices:devices, add_days:days, note, hwid_lock:hwid}});
      closeModal();
      openModal(`<div class="modal-head"><h3>Key Created</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>Your New Key</label>
          <div class="key-preview">
            <span style="flex:1;word-break:break-all" id="newKeyVal">${esc(r.license_key||r.key)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('newKeyVal').textContent)">&#x2398;</button>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn pri" onclick="copy(document.getElementById('newKeyVal').textContent)">&#x2398; Copy Key</button>
        <button class="btn" onclick="closeModal()">Close</button>
      </div>`);
      loadKeys();
    } catch(e) { toast(e.message,'bad'); }
  });
}

async function bulkCreateModal() {
  let aliasOptions = '<option value="0">M3SBAPI (default)</option>';
  try {
    const ar = await api('aliases_list');
    (ar.aliases||[]).forEach(a => { aliasOptions += `<option value="${a.id}">${esc(a.alias_name)}</option>`; });
  } catch {}

  openModal(`<div class="modal-head"><h3>Bulk Create Keys</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Alias (key prefix)</label>
      <select id="bcAliasId">${aliasOptions}</select>
    </div>
    <div class="field-row">
      <div class="field"><label>Count</label>
        <input id="bcCount" type="number" value="10" min="1" max="500">
      </div>
      <div class="field"><label>Max Devices Each</label>
        <input id="bcDevices" type="number" value="1" min="0">
      </div>
    </div>
    <div class="field"><label>Duration (days, blank = never)</label>
      <input id="bcDays" type="number" placeholder="e.g. 30">
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="bcBtn">Create Keys</button>
  </div>`);
  document.getElementById('bcBtn')?.addEventListener('click', async () => {
    const alias_id = +document.getElementById('bcAliasId').value || 0;
    const count   = +document.getElementById('bcCount').value || 10;
    const devices = +document.getElementById('bcDevices').value || 1;
    const days    = +document.getElementById('bcDays').value || null;
    try {
      const r = await api('licenses_bulk_create', {method:'POST', body:{alias_id, count, max_devices:devices, add_days:days}});
      closeModal();
      const keysText = (r.keys||[]).join('\n');
      openModal(`<div class="modal-head"><h3>${r.count} Keys Created</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>All Keys</label>
          <textarea id="bulkKeysVal" style="height:200px;resize:none;font-size:12px;font-family:monospace" readonly>${esc(keysText)}</textarea>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn pri" onclick="copy(document.getElementById('bulkKeysVal').value)">&#x2398; Copy All</button>
        <button class="btn" onclick="closeModal()">Close</button>
      </div>`, {wide:true});
      loadKeys();
    } catch(e) { toast(e.message,'bad'); }
  });
}

async function bulkExportKeys() {
  try {
    const r = await api('licenses_list', {qs:{limit:9999, offset:0, q:S.keys.q, status:S.keys.status}});
    const items = r.items || [];
    const keys = [];
    for (const k of items) {
      const rk = await api('license_reveal', {qs:{id:k.id}});
      keys.push(rk.license_key);
    }
    const blob = new Blob([keys.join('\n')], {type:'text/plain'});
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `m3sb_keys_${Date.now()}.txt`;
    a.click();
    toast(`Exported ${keys.length} keys`, 'good');
  } catch(e) { toast(e.message,'bad'); }
}

// ── Packages ──────────────────────────────────────────────────────────────────
function renderPackages() {
  const pkgs = S.packages;
  return `<div class="page-head">
    <div>
      <h2>Packages</h2>
      <div class="page-sub">${pkgs.length} package${pkgs.length!==1?'s':''}</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadPackages()">&#x21BA;</button>
      <button class="btn pri" onclick="createPackageModal()">+ New Package</button>
    </div>
  </div>
  ${!pkgs.length ? `<div class="empty"><div class="empty-ic">&#x25C8;</div><p>No packages yet. Create your first package.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr>
        <th>Name</th>
        <th>Status</th>
        <th>Keys</th>
        <th>Active</th>
        <th>Banned</th>
        <th>Mode</th>
        <th>Inject</th>
        ${isMaster()?'<th>Owner</th>':''}
        <th>Actions</th>
      </tr></thead>
      <tbody>
        ${pkgs.map(p=>`<tr>
          <td><span style="font-weight:600">${esc(p.name)}</span></td>
          <td>${statusBadge(p.status)}</td>
          <td>${p.license_count||0}</td>
          <td><span class="badge good">${p.active_license_count||0}</span></td>
          <td><span class="badge ${(p.banned_license_count||0)>0?'bad':'muted'}">${p.banned_license_count||0}</span></td>
          <td><span class="badge accent">${esc(p.device_id_mode||'udid')}</span></td>
          <td>${p.allow_inject ? '<span class="badge accent">Yes</span>' : '<span class="badge muted">No</span>'}</td>
          ${isMaster()?`<td class="mono" style="font-size:11px">${esc(p.owner_email||'—')}</td>`:''}
          <td>
            <div class="actions">
              <button class="btn xs" onclick="editPackageModal(${p.id})">Edit</button>
              <button class="btn xs bad" onclick="deletePackage(${p.id})">&#x2717;</button>
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

function wirePackages() {}

async function loadPackages() {
  try {
    const r = await api('packages_list');
    S.packages = r.packages || [];
    render();
  } catch(e) { toast(e.message,'bad'); }
}

function createPackageModal() {
  openModal(`<div class="modal-head"><h3>New Package</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Package Name</label>
      <input id="cpName" type="text" placeholder="My App v1.0">
    </div>
    <label class="toggle" style="margin-top:8px">
      <input type="checkbox" id="cpInject">
      <div class="toggle-track"></div>
      <span class="toggle-label">Allow Inject</span>
    </label>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="cpBtn">Create</button>
  </div>`);
  document.getElementById('cpBtn')?.addEventListener('click', async () => {
    const name = document.getElementById('cpName').value.trim();
    const allow_inject = document.getElementById('cpInject').checked;
    if (!name) return toast('Enter a package name','bad');
    try {
      const r = await api('packages_create', {method:'POST', body:{name, allow_inject}});
      closeModal();
      toast('Package created', 'good');
      await loadPackages();
      if (r.package_id) {
        S.pkgId = r.package_id;
        try { await api('package_set', {method:'POST', body:{package_id:r.package_id}}); } catch {}
      }
      render();
    } catch(e) { toast(e.message,'bad'); }
  });
}

window.editPackageModal = (id) => {
  const pkg = S.packages.find(p=>+p.id===+id);
  if (!pkg) return;
  openModal(`<div class="modal-head"><h3>Edit Package</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Name</label>
      <input id="epName" type="text" value="${esc(pkg.name)}">
    </div>
    <div class="field-row">
      <div class="field"><label>Status</label>
        <select id="epStatus">
          <option value="active" ${pkg.status==='active'?'selected':''}>Active</option>
          <option value="inactive" ${pkg.status==='inactive'?'selected':''}>Inactive</option>
        </select>
      </div>
      <div class="field"><label>Device Mode</label>
        <select id="epMode">
          <option value="udid" ${pkg.device_id_mode==='udid'?'selected':''}>UDID</option>
          <option value="container" ${pkg.device_id_mode==='container'?'selected':''}>Container</option>
        </select>
      </div>
    </div>
    <div class="field"><label>Latest Version</label>
      <input id="epVer" type="text" placeholder="1.0.0" value="${esc(pkg.latest_version||'')}">
    </div>
    <div class="field"><label>Update URL</label>
      <input id="epUrl" type="url" placeholder="https://..." value="${esc(pkg.update_url||'')}">
    </div>
    <label class="toggle" style="margin:10px 0">
      <input type="checkbox" id="epInject" ${pkg.allow_inject?'checked':''}>
      <div class="toggle-track"></div>
      <span class="toggle-label">Allow Inject</span>
    </label>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="epBtn">Save</button>
  </div>`);
  document.getElementById('epBtn')?.addEventListener('click', async () => {
    try {
      await api('packages_update', {method:'POST', qs:{id}, body:{
        name: document.getElementById('epName').value.trim(),
        status: document.getElementById('epStatus').value,
        device_id_mode: document.getElementById('epMode').value,
        allow_inject: document.getElementById('epInject').checked,
        latest_version: document.getElementById('epVer').value.trim(),
        update_url: document.getElementById('epUrl').value.trim(),
      }});
      closeModal(); toast('Package updated','good'); loadPackages();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.deletePackage = async (id) => {
  const pkg = S.packages.find(p=>+p.id===+id);
  if (!confirm(`Delete "${pkg?.name||id}" and ALL its keys? This cannot be undone.`)) return;
  try {
    await api('packages_delete', {method:'DELETE', qs:{id}});
    if (+S.pkgId === +id) { S.pkgId=null; }
    toast('Package deleted'); loadPackages();
  } catch(e) { toast(e.message,'bad'); }
};

// ── My Audit ──────────────────────────────────────────────────────────────────
function renderMyAudit() {
  const { items, total, limit, offset } = S.myaudit;
  const pages = Math.max(1, Math.ceil(total/limit));
  const cp = Math.floor(offset/limit)+1;
  return `<div class="page-head">
    <div><h2>My Activity</h2><div class="page-sub">Your recent actions</div></div>
    <div class="page-actions"><button class="btn" onclick="loadMyAudit()">&#x21BA;</button></div>
  </div>
  ${!items.length ? `<div class="empty"><div class="empty-ic">&#x25C9;</div><p>No activity yet.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Time</th><th>Action</th><th>Entity</th><th>ID</th></tr></thead>
      <tbody>
        ${items.map(a=>`<tr>
          <td style="font-size:11px;white-space:nowrap">${fmtDate(a.created_at)}</td>
          <td><span class="badge accent">${esc(a.action)}</span></td>
          <td>${esc(a.entity_type||'—')}</td>
          <td class="mono">${esc(a.entity_id||'—')}</td>
        </tr>`).join('')}
      </tbody>
    </table>
    ${total > limit ? `<div class="pager">
      <div class="pager-info">p${cp}/${pages}</div>
      <button class="btn sm" onclick="myAuditPage(-1)" ${cp<=1?'disabled':''}>&#x2039;</button>
      <button class="btn sm" onclick="myAuditPage(1)"  ${cp>=pages?'disabled':''}>&#x203A;</button>
    </div>` : ''}
  </div>`}`;
}

async function loadMyAudit() {
  try {
    const r = await api('myaudit_list', {qs:{limit:S.myaudit.limit, offset:S.myaudit.offset}});
    S.myaudit.items = r.items || r.logs || [];
    S.myaudit.total = r.total || S.myaudit.items.length;
    render();
  } catch(e) { toast(e.message,'bad'); }
}
window.myAuditPage = d => { S.myaudit.offset=Math.max(0,S.myaudit.offset+d*S.myaudit.limit); loadMyAudit(); };

// ── All Keys (Master) ─────────────────────────────────────────────────────────
function renderAllKeys() {
  const { items, total, limit, offset } = S.allkeys;
  const pages = Math.max(1, Math.ceil(total/limit));
  const cp = Math.floor(offset/limit)+1;
  return `<div class="page-head">
    <div><h2>Global Keys</h2><div class="page-sub">All keys across all packages &middot; ${total} total</div></div>
    <div class="page-actions"><button class="btn" onclick="loadAllKeys()">&#x21BA;</button></div>
  </div>
  <div class="filters">
    <div class="search-box">
      <span class="search-icon">&#x2315;</span>
      <input id="akQ" type="search" placeholder="Search key..." value="${esc(S.allkeys.q)}">
    </div>
    <input class="select-native" id="akEmail" type="text" placeholder="Owner email..." value="${esc(S.allkeys.owner_email)}" style="min-width:180px;padding:8px 12px;border-radius:8px">
    <select class="select-native" id="akStatus">
      <option value="">All</option>
      <option value="active" ${S.allkeys.status==='active'?'selected':''}>Active</option>
      <option value="banned" ${S.allkeys.status==='banned'?'selected':''}>Banned</option>
      <option value="expired" ${S.allkeys.status==='expired'?'selected':''}>Expired</option>
    </select>
  </div>
  ${!items.length ? `<div class="empty"><div class="empty-ic">&#x25CE;</div><p>No keys found.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Key</th><th>Package</th><th>Status</th><th>Devices</th><th>Expires</th></tr></thead>
      <tbody>
        ${items.map(k=>`<tr>
          <td class="mono" style="font-size:12px">${esc(k.key_prefix||'—')}</td>
          <td>${esc(k.package_name||'—')}</td>
          <td>${statusBadge(k.status)}</td>
          <td>${k.devices_used||0}/${k.max_devices||1}</td>
          <td style="font-size:12px">${k.expires_at?fmtDateShort(k.expires_at):'Never'}</td>
        </tr>`).join('')}
      </tbody>
    </table>
    ${total>limit?`<div class="pager">
      <div class="pager-info">p${cp}/${pages}</div>
      <button class="btn sm" onclick="allKeysPage(-1)" ${cp<=1?'disabled':''}>&#x2039;</button>
      <button class="btn sm" onclick="allKeysPage(1)"  ${cp>=pages?'disabled':''}>&#x203A;</button>
    </div>`:''}
  </div>`}`;
}

async function loadAllKeys() {
  if (!isMaster()) return;
  try {
    const { q, status, owner_email, limit, offset } = S.allkeys;
    const r = await api('licenses_search_global', {qs:{q, status, owner_email, limit, offset}});
    S.allkeys.items = r.items || [];
    S.allkeys.total = r.total || S.allkeys.items.length;
    render();
    let t;
    document.getElementById('akQ')?.addEventListener('input', e => {
      clearTimeout(t); t=setTimeout(()=>{S.allkeys.q=e.target.value;S.allkeys.offset=0;loadAllKeys();},350);
    });
    document.getElementById('akEmail')?.addEventListener('input', e => {
      clearTimeout(t); t=setTimeout(()=>{S.allkeys.owner_email=e.target.value;S.allkeys.offset=0;loadAllKeys();},350);
    });
    document.getElementById('akStatus')?.addEventListener('change', e => {
      S.allkeys.status=e.target.value; S.allkeys.offset=0; loadAllKeys();
    });
  } catch(e) { toast(e.message,'bad'); }
}
window.allKeysPage = d => { S.allkeys.offset=Math.max(0,S.allkeys.offset+d*S.allkeys.limit); loadAllKeys(); };

// ── Users (Master) ────────────────────────────────────────────────────────────
function renderUsers() {
  const { items } = S.users;
  return `<div class="page-head">
    <div><h2>Users</h2><div class="page-sub">${items.length} users</div></div>
    <div class="page-actions">
      <button class="btn" onclick="loadUsers()">&#x21BA;</button>
      <button class="btn pri" onclick="createUserModal()">+ New User</button>
    </div>
  </div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Email</th><th>Role</th><th>Status</th><th>Credits</th><th>Plan</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
        ${!items.length ? `<tr><td colspan="7"><div class="empty" style="padding:30px"><div class="empty-ic">&#x25F7;</div><p>No users.</p></div></td></tr>` : ''}
        ${items.map(u=>`<tr>
          <td class="mono" style="font-size:12px">${esc(u.email)}</td>
          <td><span class="badge ${u.role==='master_admin'?'purple':'muted'}">${esc(u.role)}</span></td>
          <td>${statusBadge(u.status)}</td>
          <td>${u.credits_unlimited ? '<span class="badge accent">Unlimited</span>' : u.credits||0}</td>
          <td>${u.plan_id||'—'}</td>
          <td style="font-size:11px">${fmtDateShort(u.created_at)}</td>
          <td>
            <div class="actions">
              <button class="btn xs" onclick="editUserModal(${u.id})">Edit</button>
              <button class="btn xs warn" onclick="resetPwModal(${u.id})">Reset PW</button>
              <button class="btn xs bad" data-delete-user="${u.id}" data-email="${esc(u.email)}">&#x2717;</button>
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`;
}

function wireUsers() {
  document.querySelectorAll('[data-delete-user]').forEach(btn => {
    btn.addEventListener('click', () => {
      const id = btn.dataset.deleteUser;
      const email = btn.dataset.email;
      deleteUser(id, email);
    });
  });
}

async function loadUsers() {
  if (!isMaster()) return;
  try {
    S.users.loading = true;
    const r = await api('users_list');
    S.users.items = r.users || [];
    S.users.loading = false;
    render();
  } catch(e) { toast(e.message,'bad'); }
}

function createUserModal() {
  openModal(`<div class="modal-head"><h3>Create User</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Email</label><input id="cuEmail" type="email" placeholder="user@example.com"></div>
    <div class="field-row">
      <div class="field"><label>Role</label>
        <select id="cuRole"><option value="user">User</option><option value="master_admin">Master Admin</option></select>
      </div>
      <div class="field"><label>Status</label>
        <select id="cuStatus"><option value="active">Active</option><option value="inactive">Inactive</option></select>
      </div>
    </div>
    <div class="field-row">
      <div class="field"><label>Credits</label><input id="cuCredits" type="number" value="0" min="0"></div>
      <div class="field"><label>Max Packages</label><input id="cuMaxPkg" type="number" placeholder="Plan default"></div>
    </div>
    <label class="toggle" style="margin-top:4px">
      <input type="checkbox" id="cuUnlimited"><div class="toggle-track"></div>
      <span class="toggle-label">Unlimited Credits</span>
    </label>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="cuBtn">Create</button>
  </div>`);
  document.getElementById('cuBtn')?.addEventListener('click', async () => {
    const email = document.getElementById('cuEmail').value.trim();
    if (!email) return toast('Enter email','bad');
    try {
      const r = await api('users_create', {method:'POST', body:{
        email,
        role: document.getElementById('cuRole').value,
        status: document.getElementById('cuStatus').value,
        credits: +document.getElementById('cuCredits').value || 0,
        max_packages_override: +document.getElementById('cuMaxPkg').value || null,
        credits_unlimited: document.getElementById('cuUnlimited').checked,
      }});
      closeModal();
      openModal(`<div class="modal-head"><h3>User Created</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="info-box" style="margin-bottom:16px">
          <div class="info-ic">&#x2709;</div>
          <div>An email with login credentials has been sent to <strong>${esc(email)}</strong></div>
        </div>
        <div class="field"><label>Temporary Password</label>
          <div class="key-preview">
            <span id="tmpPw">${esc(r.temp_password)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('tmpPw').textContent)">&#x2398;</button>
          </div>
          <div class="field-hint">The user will receive this via email. They should change it immediately.</div>
        </div>
      </div>
      <div class="modal-foot"><button class="btn pri" onclick="closeModal()">Done</button></div>`);
      loadUsers();
    } catch(e) { toast(e.message,'bad'); }
  });
}

window.editUserModal = (id) => {
  const u = S.users.items.find(x=>+x.id===+id);
  if (!u) return;
  openModal(`<div class="modal-head"><h3>Edit User</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Email</label><input value="${esc(u.email)}" readonly style="opacity:.6"></div>
    <div class="field-row">
      <div class="field"><label>Role</label>
        <select id="euRole">
          <option value="user" ${u.role==='user'?'selected':''}>User</option>
          <option value="master_admin" ${u.role==='master_admin'?'selected':''}>Master Admin</option>
        </select>
      </div>
      <div class="field"><label>Status</label>
        <select id="euStatus">
          <option value="active" ${u.status==='active'?'selected':''}>Active</option>
          <option value="inactive" ${u.status==='inactive'?'selected':''}>Inactive</option>
        </select>
      </div>
    </div>
    <div class="field-row">
      <div class="field"><label>Credits</label><input id="euCredits" type="number" value="${u.credits||0}"></div>
      <div class="field"><label>Max Packages</label><input id="euMaxPkg" type="number" value="${u.max_packages_override||''}"></div>
    </div>
    <label class="toggle" style="margin-top:4px">
      <input type="checkbox" id="euUnlimited" ${u.credits_unlimited?'checked':''}><div class="toggle-track"></div>
      <span class="toggle-label">Unlimited Credits</span>
    </label>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="euBtn">Save</button>
  </div>`);
  document.getElementById('euBtn')?.addEventListener('click', async () => {
    try {
      await api('users_patch', {method:'POST', qs:{id}, body:{
        role: document.getElementById('euRole').value,
        status: document.getElementById('euStatus').value,
        credits: +document.getElementById('euCredits').value || 0,
        max_packages_override: +document.getElementById('euMaxPkg').value || null,
        credits_unlimited: document.getElementById('euUnlimited').checked,
      }});
      closeModal(); toast('User updated','good'); loadUsers();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.resetPwModal = (id) => {
  if (!confirm('Reset password for this user?')) return;
  api('users_patch', {method:'POST', qs:{id}, body:{reset_password:true}})
    .then(r => {
      openModal(`<div class="modal-head"><h3>Password Reset</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>New Temporary Password</label>
          <div class="key-preview">
            <span id="newPw">${esc(r.temp_password)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('newPw').textContent)">&#x2398;</button>
          </div>
        </div>
      </div>
      <div class="modal-foot"><button class="btn pri" onclick="closeModal()">Done</button></div>`);
    })
    .catch(e => toast(e.message,'bad'));
};

window.deleteUser = async (id, email) => {
  if (!confirm(`Delete user "${email}"?`)) return;
  try { await api('users_delete', {method:'DELETE', qs:{id}}); toast('User deleted'); loadUsers(); }
  catch(e) { toast(e.message,'bad'); }
};

// ── UDID Enrollments (Master) ─────────────────────────────────────────────────
function renderUdidEnrollments() {
  const { items, total, limit, offset } = S.udid;
  const pages = Math.max(1, Math.ceil(total/limit));
  const cp = Math.floor(offset/limit)+1;
  return `<div class="page-head">
    <div>
      <h2>UDID Enrollments</h2>
      <div class="page-sub">Device enrollment records &middot; ${total} total</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadUdidEnrollments()">&#x21BA;</button>
      <button class="btn pri" onclick="copyEnrollUrl()">&#x2398; Copy Enrollment URL</button>
    </div>
  </div>
  <div class="info-box">
    <div class="info-ic">&#x2B22;</div>
    <div>
      <strong>UDID Enrollment URL:</strong> <code style="color:var(--accent)">${esc(location.origin)}/enroll.php</code><br>
      Send this URL to users on iOS Safari. They install the profile, and the UDID appears here.
    </div>
  </div>
  <div class="filters">
    <select class="select-native" id="udidStatus">
      <option value="">All Status</option>
      <option value="completed" ${S.udid.status==='completed'?'selected':''}>Completed</option>
      <option value="pending" ${S.udid.status==='pending'?'selected':''}>Pending</option>
      <option value="expired" ${S.udid.status==='expired'?'selected':''}>Expired</option>
    </select>
  </div>
  ${!items.length ? `<div class="empty"><div class="empty-ic">&#x2B22;</div><p>No UDID enrollments yet.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>UDID</th><th>Serial</th><th>Product</th><th>Status</th><th>IP</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        ${items.map(e=>`<tr>
          <td class="mono" style="font-size:11px;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(e.udid||'—')}</td>
          <td class="mono" style="font-size:11px">${esc(e.serial||'—')}</td>
          <td style="font-size:12px">${esc(e.product||'—')}</td>
          <td>${statusBadge(e.status)}</td>
          <td class="mono" style="font-size:11px">${esc(e.ip_address||'—')}</td>
          <td style="font-size:11px">${fmtDate(e.created_at)}</td>
          <td>
            <div class="actions">
              ${e.udid ? `<button class="btn xs" data-copy-udid="${esc(e.udid)}">&#x2398; Copy</button>` : ''}
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
    ${total>limit?`<div class="pager">
      <div class="pager-info">p${cp}/${pages}</div>
      <button class="btn sm" onclick="udidPage(-1)" ${cp<=1?'disabled':''}>&#x2039;</button>
      <button class="btn sm" onclick="udidPage(1)"  ${cp>=pages?'disabled':''}>&#x203A;</button>
    </div>`:''}
  </div>`}`;
}

async function loadUdidEnrollments() {
  if (!isMaster()) return;
  try {
    const { limit, offset, status } = S.udid;
    const r = await api('udid_list_admin', {qs:{limit, offset, status}});
    S.udid.items = r.items || [];
    S.udid.total = r.total || S.udid.items.length;
    render();
    document.getElementById('udidStatus')?.addEventListener('change', e => {
      S.udid.status=e.target.value; S.udid.offset=0; loadUdidEnrollments();
    });
    document.querySelectorAll('[data-copy-udid]').forEach(btn => {
      btn.addEventListener('click', () => copy(btn.dataset.copyUdid));
    });
  } catch(e) { toast(e.message,'bad'); }
}
window.udidPage = d => { S.udid.offset=Math.max(0,S.udid.offset+d*S.udid.limit); loadUdidEnrollments(); };

window.copyEnrollUrl = () => {
  copy(location.origin + '/enroll.php');
};

// ── Audit Log (Master) ────────────────────────────────────────────────────────
function renderAudit() {
  const { items, total, limit, offset } = S.audit;
  const pages=Math.max(1,Math.ceil(total/limit)), cp=Math.floor(offset/limit)+1;
  return `<div class="page-head">
    <div><h2>Audit Log</h2><div class="page-sub">All admin actions &middot; ${total} entries</div></div>
    <div class="page-actions"><button class="btn" onclick="loadAudit()">&#x21BA;</button></div>
  </div>
  ${!items.length ? `<div class="empty"><div class="empty-ic">&#x25CD;</div><p>No audit entries yet.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>ID</th></tr></thead>
      <tbody>
        ${items.map(a=>`<tr>
          <td style="font-size:11px;white-space:nowrap">${fmtDate(a.created_at)}</td>
          <td class="mono" style="font-size:11px">${esc(a.actor_email||a.actor_user_id||'—')}</td>
          <td><span class="badge accent">${esc(a.action)}</span></td>
          <td>${esc(a.entity_type||'—')}</td>
          <td class="mono">${esc(a.entity_id||'—')}</td>
        </tr>`).join('')}
      </tbody>
    </table>
    ${total>limit?`<div class="pager">
      <div class="pager-info">p${cp}/${pages}</div>
      <button class="btn sm" onclick="auditPage(-1)" ${cp<=1?'disabled':''}>&#x2039;</button>
      <button class="btn sm" onclick="auditPage(1)"  ${cp>=pages?'disabled':''}>&#x203A;</button>
    </div>`:''}
  </div>`}`;
}

async function loadAudit() {
  if (!isMaster()) return;
  try {
    const r = await api('audit_list', {qs:{limit:S.audit.limit, offset:S.audit.offset}});
    S.audit.items = r.logs || r.items || [];
    S.audit.total = r.total || S.audit.items.length;
    render();
  } catch(e) { toast(e.message,'bad'); }
}
window.auditPage = d => { S.audit.offset=Math.max(0,S.audit.offset+d*S.audit.limit); loadAudit(); };

// ── IP Bans (Master) ──────────────────────────────────────────────────────────
function renderIpBans() {
  const { items } = S.ipbans;
  return `<div class="page-head">
    <div><h2>IP Bans</h2><div class="page-sub">${items.length} banned IPs</div></div>
    <div class="page-actions">
      <button class="btn" onclick="loadIpBans()">&#x21BA;</button>
      <button class="btn pri" onclick="addIpBanModal()">+ Ban IP</button>
    </div>
  </div>
  ${!items.length ? `<div class="empty"><div class="empty-ic">&#x25C9;</div><p>No IP bans.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>IP Address</th><th>Reason</th><th>Expires</th><th>Actions</th></tr></thead>
      <tbody>
        ${items.map(b=>`<tr>
          <td class="mono">${esc(b.ip)}</td>
          <td>${esc(b.reason||'—')}</td>
          <td style="font-size:12px">${b.expires_at?fmtDate(b.expires_at):'Permanent'}</td>
          <td><button class="btn xs good" onclick="unbanIp(${b.id})">Unban</button></td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

async function loadIpBans() {
  if (!isMaster()) return;
  try {
    const r = await api('ip_bans_list');
    S.ipbans.items = r.items || r.bans || [];
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.unbanIp = async (id) => {
  try { await api('ip_ban_delete',{method:'DELETE',qs:{id}}); toast('IP unbanned','good'); loadIpBans(); }
  catch(e) { toast(e.message,'bad'); }
};

window.addIpBanModal = () => {
  openModal(`<div class="modal-head"><h3>Ban IP Address</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>IP Address</label><input id="banIp" type="text" placeholder="e.g. 192.168.1.100"></div>
    <div class="field"><label>Reason</label><input id="banRs" type="text" placeholder="Reason for ban..."></div>
    <div class="field"><label>Duration (hours, 0 = permanent)</label><input id="banHrs" type="number" value="24" min="0"></div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn bad" id="banIpBtn">Ban IP</button>
  </div>`);
  document.getElementById('banIpBtn')?.addEventListener('click', async () => {
    const ip = document.getElementById('banIp').value.trim();
    if (!ip) return toast('Enter IP address','bad');
    if (!/^(\d{1,3}\.){3}\d{1,3}$/.test(ip) && !/^([0-9a-fA-F:]+)$/.test(ip)) return toast('Invalid IP address format','bad');
    try {
      await api('ip_ban_create', {method:'POST', body:{
        ip,
        reason: document.getElementById('banRs').value.trim(),
        hours: +document.getElementById('banHrs').value || 0,
      }});
      closeModal(); toast('IP banned','bad'); loadIpBans();
    } catch(e) { toast(e.message,'bad'); }
  });
};

// ── Credits (Master) ──────────────────────────────────────────────────────────
function renderCredits() {
  const { balance, ledger, total } = S.credits;
  return `<div class="page-head">
    <div><h2>Credits</h2><div class="page-sub">Balance &amp; transactions</div></div>
    <div class="page-actions">
      <button class="btn" onclick="loadCredits()">&#x21BA;</button>
      <button class="btn pri" onclick="grantCreditsModal()">+ Grant Credits</button>
    </div>
  </div>
  <div class="stats-grid" style="margin-bottom:20px">
    <div class="stat-card">
      <div class="stat-icon warn">&#x25C7;</div>
      <div class="stat-val">${balance?.balance ?? '—'}</div>
      <div class="stat-label">Total Balance</div>
    </div>
    <div class="stat-card">
      <div class="stat-icon accent">&#x25C8;</div>
      <div class="stat-val">${total}</div>
      <div class="stat-label">Transactions</div>
    </div>
  </div>
  ${!ledger.length ? `<div class="empty"><div class="empty-ic">&#x25C7;</div><p>No transactions yet.</p></div>` : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Time</th><th>User</th><th>Amount</th><th>Type</th><th>Note</th></tr></thead>
      <tbody>
        ${ledger.map(e=>`<tr>
          <td style="font-size:12px">${fmtDate(e.created_at)}</td>
          <td class="mono" style="font-size:11px">${esc(e.user_email||e.user_id||'—')}</td>
          <td><span class="badge ${e.amount>0?'good':'bad'}">${e.amount>0?'+':''}${e.amount}</span></td>
          <td><span class="badge muted">${esc(e.type||'—')}</span></td>
          <td style="font-size:12px">${esc(e.note||'—')}</td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

async function loadCredits() {
  if (!isMaster()) return;
  try {
    const [b,l] = await Promise.all([api('credits_balance'), api('credits_ledger',{qs:{limit:50,offset:0}})]);
    S.credits.balance = b;
    S.credits.ledger = l.items || l.ledger || [];
    S.credits.total = l.total || S.credits.ledger.length;
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.grantCreditsModal = () => {
  openModal(`<div class="modal-head"><h3>Grant Credits</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>User Email or ID</label><input id="gcUser" type="text" placeholder="user@example.com"></div>
    <div class="field-row">
      <div class="field"><label>Amount</label><input id="gcAmt" type="number" value="100" min="1"></div>
      <div class="field"><label>Note</label><input id="gcNote" type="text" placeholder="Reason..."></div>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="gcBtn">Grant</button>
  </div>`);
  document.getElementById('gcBtn')?.addEventListener('click', async () => {
    try {
      await api('credits_grant', {method:'POST', body:{
        user: document.getElementById('gcUser').value,
        amount: +document.getElementById('gcAmt').value,
        note: document.getElementById('gcNote').value,
      }});
      closeModal(); toast('Credits granted','good'); loadCredits();
    } catch(e) { toast(e.message,'bad'); }
  });
};

// ── Login ─────────────────────────────────────────────────────────────────────
function renderLogin() {
  return `<div class="login-page">
    <div class="login-particles" id="loginParticles"></div>
    <div class="login-card" id="loginCard">
      <div class="login-logo">&#x2B21;</div>
      <div class="login-welcome">Welcome back</div>
      <div class="login-sub">Sign in to your dashboard</div>
      <div class="login-field">
        <label for="liEmail">Email</label>
        <div class="login-input-wrap">
          <svg class="login-input-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="16" rx="3"/><path d="M22 7l-10 7L2 7"/></svg>
          <input id="liEmail" type="email" placeholder="admin@example.com" autocomplete="username">
        </div>
      </div>
      <div class="login-field">
        <label for="liPass">Password</label>
        <div class="login-input-wrap">
          <svg class="login-input-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
          <input id="liPass" type="password" placeholder="Enter your password" autocomplete="current-password">
        </div>
      </div>
      <div class="login-options">
        <a href="#" id="forgotPwLink" class="login-forgot">Forgot password?</a>
      </div>
      <button class="login-btn" id="liBtn">
        <span>Sign In</span>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
      </button>
      <div id="liErr" class="login-err" style="display:none"></div>
    </div>
  </div>`;
}

let _loginAttempts = 0;
let _loginLockout = 0;

function wireLogin() {
  // Create login particles
  const pc = document.getElementById('loginParticles');
  if (pc) {
    for (let i = 0; i < 20; i++) {
      const p = document.createElement('div');
      p.className = 'login-particle';
      const size = 1 + Math.random() * 3;
      p.style.width = size + 'px';
      p.style.height = size + 'px';
      p.style.left = Math.random() * 100 + '%';
      p.style.animationDuration = (6 + Math.random() * 8) + 's';
      p.style.animationDelay = '-' + (Math.random() * 10) + 's';
      pc.appendChild(p);
    }
  }

  const doLogin = async () => {
    const btn = document.getElementById('liBtn');
    const err = document.getElementById('liErr');
    const email = document.getElementById('liEmail').value.trim();
    const pass  = document.getElementById('liPass').value;
    if (!email || !pass) {
      err.textContent = 'Please enter your email and password.';
      err.style.display = '';
      return;
    }
    if (Date.now() < _loginLockout) {
      const secs = Math.ceil((_loginLockout - Date.now()) / 1000);
      err.textContent = 'Too many attempts. Try again in ' + secs + 's';
      err.style.display = '';
      return;
    }
    btn.textContent = 'Signing in...'; btn.disabled = true;
    err.style.display = 'none';
    try {
      await api('login', {method:'POST', body:{email, password:pass}});
      const sess = await api('session');
      S.loggedIn = sess.logged_in; S.me = sess.me; S.pkgId = sess.package_id;
      if (!S.packages.length) {
        const p = await api('packages_list');
        S.packages = p.packages || [];
      }
      startSessionTimer();
      render();
      loadView();
      _loginAttempts = 0;
    } catch(e) {
      _loginAttempts++;
      if (_loginAttempts >= 5) {
        _loginLockout = Date.now() + 30000;
        _loginAttempts = 0;
        err.textContent = 'Too many failed attempts. Please wait 30 seconds.';
      } else {
        err.textContent = e.message;
      }
      err.style.display = '';
      btn.textContent = 'Sign In';
      btn.disabled = false;
    }
  };
  document.getElementById('liBtn')?.addEventListener('click', doLogin);
  document.getElementById('liPass')?.addEventListener('keydown', e => { if(e.key==='Enter') doLogin(); });
  document.getElementById('liEmail')?.addEventListener('keydown', e => { if(e.key==='Enter') document.getElementById('liPass')?.focus(); });
  document.getElementById('forgotPwLink')?.addEventListener('click', e => { e.preventDefault(); showForgotPassword(); });
}

// ── Forgot Password Flow ──────────────────────────────────────────────────────
function showForgotPassword() {
  const card = document.getElementById('loginCard') || document.querySelector('.login-card');
  if (!card) return;
  card.innerHTML = `
    <div class="login-logo">&#x1F512;</div>
    <div class="login-title">Reset Password</div>
    <div class="login-sub">Enter your email to receive a verification code</div>
    <div id="resetStep1">
      <div class="field" style="margin-top:24px">
        <label>Email Address</label>
        <input id="rpEmail" type="email" placeholder="your@email.com" autocomplete="username">
      </div>
      <button class="login-btn" id="rpSendBtn">Send Reset Code</button>
      <div id="rpErr" class="login-err" style="display:none"></div>
    </div>
    <div id="resetStep2" style="display:none">
      <div class="field" style="margin-top:24px">
        <label>Verification Code</label>
        <input id="rpCode" type="text" placeholder="123456" maxlength="6" autocomplete="one-time-code" style="letter-spacing:4px;font-size:18px;text-align:center">
      </div>
      <div class="field" style="margin-top:12px">
        <label>New Password</label>
        <input id="rpNewPw" type="password" placeholder="Minimum 8 characters" autocomplete="new-password">
      </div>
      <div class="field" style="margin-top:12px">
        <label>Confirm Password</label>
        <input id="rpConfPw" type="password" placeholder="Repeat new password" autocomplete="new-password">
      </div>
      <button class="login-btn" id="rpResetBtn">Reset Password</button>
      <div id="rpErr2" class="login-err" style="display:none"></div>
    </div>
    <div style="text-align:center;margin-top:16px">
      <a href="#" id="backToLogin" style="color:var(--accent);font-size:13px;text-decoration:none;">&#x2190; Back to Sign In</a>
    </div>
  `;

  document.getElementById('backToLogin')?.addEventListener('click', e => { e.preventDefault(); render(); wireLogin(); });

  document.getElementById('rpSendBtn')?.addEventListener('click', async () => {
    const email = document.getElementById('rpEmail').value.trim();
    const err = document.getElementById('rpErr');
    if (!email) { err.textContent='Enter your email'; err.style.display=''; return; }
    const btn = document.getElementById('rpSendBtn');
    btn.textContent='Sending...'; btn.disabled=true; err.style.display='none';
    try {
      await api('request_password_reset', {method:'POST', body:{email}});
      document.getElementById('resetStep1').style.display='none';
      document.getElementById('resetStep2').style.display='';
      toast('Verification code sent to your email','good');
    } catch(e) { err.textContent=e.message; err.style.display=''; btn.textContent='Send Reset Code'; btn.disabled=false; }
  });

  document.getElementById('rpResetBtn')?.addEventListener('click', async () => {
    const email = document.getElementById('rpEmail').value.trim();
    const code = document.getElementById('rpCode').value.trim();
    const pw1 = document.getElementById('rpNewPw').value;
    const pw2 = document.getElementById('rpConfPw').value;
    const err = document.getElementById('rpErr2');
    if (!code || !pw1) { err.textContent='Enter code and new password'; err.style.display=''; return; }
    if (pw1.length < 8) { err.textContent='Password must be at least 8 characters'; err.style.display=''; return; }
    if (!/[A-Z]/.test(pw1)) { err.textContent='Password must contain at least one uppercase letter'; err.style.display=''; return; }
    if (!/[a-z]/.test(pw1)) { err.textContent='Password must contain at least one lowercase letter'; err.style.display=''; return; }
    if (!/[0-9]/.test(pw1)) { err.textContent='Password must contain at least one number'; err.style.display=''; return; }
    if (pw1 !== pw2) { err.textContent='Passwords do not match'; err.style.display=''; return; }
    const btn = document.getElementById('rpResetBtn');
    btn.textContent='Resetting...'; btn.disabled=true; err.style.display='none';
    try {
      await api('verify_reset_code', {method:'POST', body:{email, code, new_password:pw1}});
      toast('Password reset successfully! Please sign in.','good');
      render(); wireLogin();
    } catch(e) { err.textContent=e.message; err.style.display=''; btn.textContent='Reset Password'; btn.disabled=false; }
  });
}

// ── Change Password Modal (Authenticated) ─────────────────────────────────────
window.changePasswordModal = () => {
  openModal(`<div class="modal-head"><h3>Change Password</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div id="cpStep1">
      <div class="field"><label>Current Password</label>
        <input id="cpCurPw" type="password" placeholder="Enter current password" autocomplete="current-password">
      </div>
      <button class="btn pri" id="cpSendCode" style="width:100%">Send Verification Code</button>
      <div class="field-hint" style="margin-top:8px">A code will be sent to your email: <strong>${esc(S.me?.email||'')}</strong></div>
    </div>
    <div id="cpStep2" style="display:none">
      <div class="field"><label>Verification Code</label>
        <input id="cpCode" type="text" placeholder="123456" maxlength="6" autocomplete="one-time-code" style="letter-spacing:4px;font-size:16px;text-align:center">
      </div>
      <div class="field"><label>New Password</label>
        <input id="cpNewPw" type="password" placeholder="Minimum 8 characters" autocomplete="new-password">
      </div>
      <div class="field"><label>Confirm New Password</label>
        <input id="cpConfPw" type="password" placeholder="Repeat new password" autocomplete="new-password">
      </div>
    </div>
  </div>
  <div class="modal-foot" id="cpFoot">
    <button class="btn" onclick="closeModal()">Cancel</button>
  </div>`);

  document.getElementById('cpSendCode')?.addEventListener('click', async () => {
    const curPw = document.getElementById('cpCurPw').value;
    if (!curPw) return toast('Enter current password','bad');
    const btn = document.getElementById('cpSendCode');
    btn.textContent='Sending...'; btn.disabled=true;
    try {
      await api('request_password_change', {method:'POST', body:{current_password: curPw}});
      document.getElementById('cpStep1').style.display='none';
      document.getElementById('cpStep2').style.display='';
      const foot = document.getElementById('cpFoot');
      foot.innerHTML = `<button class="btn" onclick="closeModal()">Cancel</button><button class="btn pri" id="cpConfirmBtn">Change Password</button>`;
      document.getElementById('cpConfirmBtn')?.addEventListener('click', doConfirmPwChange);
      toast('Verification code sent to your email','good');
    } catch(e) { toast(e.message,'bad'); btn.textContent='Send Verification Code'; btn.disabled=false; }
  });
};

async function doConfirmPwChange() {
  const code = document.getElementById('cpCode').value.trim();
  const pw1 = document.getElementById('cpNewPw').value;
  const pw2 = document.getElementById('cpConfPw').value;
  if (!code) return toast('Enter the verification code','bad');
  if (!pw1 || pw1.length < 8) return toast('Password must be at least 8 characters','bad');
  if (!/[A-Z]/.test(pw1)) return toast('Password must contain at least one uppercase letter','bad');
  if (!/[a-z]/.test(pw1)) return toast('Password must contain at least one lowercase letter','bad');
  if (!/[0-9]/.test(pw1)) return toast('Password must contain at least one number','bad');
  if (pw1 !== pw2) return toast('Passwords do not match','bad');
  try {
    await api('confirm_password_change', {method:'POST', body:{code, new_password:pw1}});
    closeModal();
    toast('Password changed successfully!','good');
  } catch(e) { toast(e.message,'bad'); }
}

// ── Aliases ──────────────────────────────────────────────────────────────────
function renderAliases() {
  const items = S.aliases || [];
  return `<div class="page-head">
    <div>
      <h2>Aliases</h2>
      <div class="page-sub">${items.length} alias${items.length!==1?'es':''} &middot; Used as key prefixes</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadAliases()">&#x21BA;</button>
      <button class="btn pri" onclick="createAliasModal()">+ New Alias</button>
    </div>
  </div>
  <div class="info-box" style="margin-bottom:16px">
    <div class="info-ic">&#x2139;</div>
    <div>When creating a license key, select an alias to use as prefix. Keys will be formatted as: <strong>ALIAS-duration-RANDOM</strong><br>If no alias is selected, the default <strong>M3SBAPI</strong> is used.</div>
  </div>
  ${!items.length ? '<div class="empty"><div class="empty-ic">&#x2606;</div><p>No aliases yet. Create your first alias.</p></div>' : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Alias Name</th><th>Key Preview</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
        ${items.map(a=>`<tr>
          <td><span style="font-weight:600;font-size:14px">${esc(a.alias_name)}</span></td>
          <td class="mono" style="font-size:12px;color:var(--text2)">${esc(a.alias_name)}-month-XXXXXXXXXXX</td>
          <td style="font-size:12px">${fmtDateShort(a.created_at)}</td>
          <td><button class="btn xs bad" onclick="deleteAlias(${a.id})">&#x2717;</button></td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

async function loadAliases() {
  try {
    const r = await api('aliases_list');
    S.aliases = r.aliases || [];
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.createAliasModal = () => {
  openModal(`<div class="modal-head"><h3>Create Alias</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Alias Name</label>
      <input id="caName" type="text" placeholder="e.g. M3SB" maxlength="50" style="text-transform:uppercase">
      <div class="field-hint">2-50 alphanumeric characters. Will be used as key prefix.</div>
    </div>
    <div class="field" style="margin-top:12px">
      <label>Preview</label>
      <div class="key-preview" style="font-size:13px">
        <span id="caPreview" class="mono">M3SBAPI-month-XXXXXXXXXXX</span>
      </div>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="caBtn">Create</button>
  </div>`);
  document.getElementById('caName')?.addEventListener('input', () => {
    const v = document.getElementById('caName').value.trim().toUpperCase().replace(/[^A-Z0-9]/g,'');
    document.getElementById('caPreview').textContent = (v||'M3SBAPI') + '-month-XXXXXXXXXXX';
  });
  document.getElementById('caBtn')?.addEventListener('click', async () => {
    const name = document.getElementById('caName').value.trim();
    if (!name || name.length < 2) return toast('Alias must be at least 2 characters','bad');
    try {
      await api('aliases_create', {method:'POST', body:{alias_name:name}});
      closeModal(); toast('Alias created','good'); loadAliases();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.deleteAlias = async (id) => {
  if (!confirm('Delete this alias?')) return;
  try { await api('aliases_delete', {method:'DELETE', qs:{id}}); toast('Alias deleted'); loadAliases(); }
  catch(e) { toast(e.message,'bad'); }
};

// ── All Packages (Master) ────────────────────────────────────────────────────
function renderAllPackages() {
  const items = S.allpkgs.items || [];
  return `<div class="page-head">
    <div>
      <h2>All Packages</h2>
      <div class="page-sub">${items.length} package${items.length!==1?'s':''} across all users</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadAllPackages()">&#x21BA;</button>
    </div>
  </div>
  ${!items.length ? '<div class="empty"><div class="empty-ic">&#x25A3;</div><p>No packages found.</p></div>' : `
  <div class="tbl-wrap">
    <table>
      <thead><tr>
        <th>Name</th>
        <th>Owner</th>
        <th>Status</th>
        <th>Keys</th>
        <th>Active</th>
        <th>Banned</th>
        <th>Actions</th>
      </tr></thead>
      <tbody>
        ${items.map(p=>`<tr>
          <td><span style="font-weight:600">${esc(p.name)}</span></td>
          <td class="mono" style="font-size:11px">${esc(p.owner_email||'\u2014')}</td>
          <td>${statusBadge(p.status)}</td>
          <td>${p.license_count||0}</td>
          <td><span class="badge good">${p.active_license_count||0}</span></td>
          <td><span class="badge ${(p.banned_license_count||0)>0?'bad':'muted'}">${p.banned_license_count||0}</span></td>
          <td>
            <div class="actions">
              <button class="btn xs" onclick="revealPkgToken(${p.id})">Token</button>
              <button class="btn xs pri" onclick="adminGenKeyModal(${p.id}, '${escAttr(p.name)}')">+ Key</button>
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

async function loadAllPackages() {
  if (!isMaster()) return;
  try {
    const r = await api('all_packages_list');
    S.allpkgs.items = r.packages || [];
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.revealPkgToken = async (id) => {
  try {
    const r = await api('all_packages_reveal_token', {qs:{id}});
    openModal(`<div class="modal-head"><h3>Package Token</h3><button class="modal-x">&#x2715;</button></div>
    <div class="modal-body">
      <div class="field"><label>Token</label>
        <div class="key-preview">
          <span style="flex:1;word-break:break-all;font-size:12px" id="ptkVal">${esc(r.token)}</span>
          <button class="key-copy-btn" onclick="copy(document.getElementById('ptkVal').textContent)">&#x2398;</button>
        </div>
      </div>
    </div>
    <div class="modal-foot">
      <button class="btn pri" onclick="copy(document.getElementById('ptkVal').textContent)">&#x2398; Copy</button>
      <button class="btn" onclick="closeModal()">Close</button>
    </div>`);
  } catch(e) { toast(e.message,'bad'); }
};

window.adminGenKeyModal = (pkgId, pkgName) => {
  openModal(`<div class="modal-head"><h3>Generate Key \u2014 ${esc(pkgName)}</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Duration</label>
      <select id="agDuration">
        <option value="1">1 Day</option>
        <option value="7">1 Week</option>
        <option value="30" selected>1 Month</option>
        <option value="90">3 Months</option>
        <option value="365">1 Year</option>
      </select>
    </div>
    <div class="field"><label>Max Devices</label>
      <input id="agDevices" type="number" value="1" min="1">
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="agBtn">Generate</button>
  </div>`);
  document.getElementById('agBtn')?.addEventListener('click', async () => {
    const days = +document.getElementById('agDuration').value;
    const devices = +document.getElementById('agDevices').value || 1;
    try {
      const r = await api('all_packages_generate_key', {method:'POST', body:{package_id:pkgId, add_days:days, max_devices:devices}});
      closeModal();
      openModal(`<div class="modal-head"><h3>Key Generated</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>License Key</label>
          <div class="key-preview">
            <span style="flex:1;word-break:break-all" id="agKeyVal">${esc(r.key)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('agKeyVal').textContent)">&#x2398;</button>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn pri" onclick="copy(document.getElementById('agKeyVal').textContent)">&#x2398; Copy</button>
        <button class="btn" onclick="closeModal()">Close</button>
      </div>`);
    } catch(e) { toast(e.message,'bad'); }
  });
};

// ── Resellers (Master) ───────────────────────────────────────────────────────
function renderResellers() {
  const { items } = S.resellers;
  return `<div class="page-head">
    <div>
      <h2>Resellers</h2>
      <div class="page-sub">${items.length} reseller${items.length!==1?'s':''}</div>
    </div>
    <div class="page-actions">
      <button class="btn" onclick="loadResellers()">&#x21BA;</button>
      <button class="btn pri" onclick="createResellerModal()">+ New Reseller</button>
    </div>
  </div>
  <div class="info-box" style="margin-bottom:16px">
    <div class="info-ic">&#x2139;</div>
    <div>Resellers can generate license keys from their assigned package using credits.<br>
    Credit costs: <strong>1 Day = 1 credit</strong> &middot; <strong>1 Week = 3 credits</strong> &middot; <strong>1 Month = 5 credits</strong></div>
  </div>
  ${!items.length ? '<div class="empty"><div class="empty-ic">&#x25B7;</div><p>No resellers yet.</p></div>' : `
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Email</th><th>Package</th><th>Credits</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
        ${items.map(r=>`<tr>
          <td class="mono" style="font-size:12px">${esc(r.email)}</td>
          <td><span class="badge accent">${esc(r.package_name||'\u2014')}</span></td>
          <td><span style="font-weight:600">${r.credits||0}</span></td>
          <td>${statusBadge(r.status)}</td>
          <td style="font-size:11px">${fmtDateShort(r.created_at)}</td>
          <td>
            <div class="actions">
              <button class="btn xs pri" onclick="resellerGenKeyModal(${r.id}, '${escAttr(r.email)}', ${r.credits||0})">+ Key</button>
              <button class="btn xs" onclick="editResellerModal(${r.id})">Edit</button>
              <button class="btn xs warn" onclick="resetResellerPw(${r.id})">Reset PW</button>
              <button class="btn xs bad" data-del-reseller="${r.id}">&#x2717;</button>
            </div>
          </td>
        </tr>`).join('')}
      </tbody>
    </table>
  </div>`}`;
}

function wireResellers() {
  document.querySelectorAll('[data-del-reseller]').forEach(btn => {
    btn.addEventListener('click', () => deleteReseller(btn.dataset.delReseller));
  });
}

async function loadResellers() {
  if (!isMaster()) return;
  try {
    const r = await api('resellers_list');
    S.resellers.items = r.resellers || [];
    render();
  } catch(e) { toast(e.message,'bad'); }
}

window.createResellerModal = async () => {
  let pkgOptions = '';
  try {
    const r = await api('all_packages_list');
    (r.packages||[]).forEach(p => { pkgOptions += `<option value="${p.id}">${esc(p.name)} (${esc(p.owner_email||'\u2014')})</option>`; });
  } catch {}

  openModal(`<div class="modal-head"><h3>Create Reseller</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Email</label><input id="crEmail" type="email" placeholder="reseller@example.com"></div>
    <div class="field"><label>Assign Package</label>
      <select id="crPackage">${pkgOptions}</select>
      <div class="field-hint">The reseller will generate keys from this package</div>
    </div>
    <div class="field"><label>Initial Credits</label>
      <input id="crCredits" type="number" value="10" min="0">
      <div class="field-hint">1 day = 1 credit, 1 week = 3, 1 month = 5</div>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="crBtn">Create</button>
  </div>`);
  document.getElementById('crBtn')?.addEventListener('click', async () => {
    const email = document.getElementById('crEmail').value.trim();
    const package_id = +document.getElementById('crPackage').value;
    const credits = +document.getElementById('crCredits').value || 0;
    if (!email) return toast('Enter email','bad');
    if (!package_id) return toast('Select a package','bad');
    try {
      const r = await api('resellers_create', {method:'POST', body:{email, package_id, credits}});
      closeModal();
      openModal(`<div class="modal-head"><h3>Reseller Created</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>Temporary Password</label>
          <div class="key-preview">
            <span id="crPw">${esc(r.temp_password)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('crPw').textContent)">&#x2398;</button>
          </div>
          <div class="field-hint">Share this password with the reseller. They should change it.</div>
        </div>
      </div>
      <div class="modal-foot"><button class="btn pri" onclick="closeModal()">Done</button></div>`);
      loadResellers();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.editResellerModal = async (id) => {
  const reseller = S.resellers.items.find(r => +r.id === +id);
  if (!reseller) return;

  let pkgOptions = '';
  try {
    const r = await api('all_packages_list');
    (r.packages||[]).forEach(p => {
      pkgOptions += `<option value="${p.id}" ${+p.id===+reseller.package_id?'selected':''}>${esc(p.name)}</option>`;
    });
  } catch {}

  openModal(`<div class="modal-head"><h3>Edit Reseller</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="field"><label>Email</label><input value="${esc(reseller.email)}" readonly style="opacity:.6"></div>
    <div class="field"><label>Package</label>
      <select id="erPkg">${pkgOptions}</select>
    </div>
    <div class="field-row">
      <div class="field"><label>Credits</label>
        <input id="erCredits" type="number" value="${reseller.credits||0}" min="0">
      </div>
      <div class="field"><label>Status</label>
        <select id="erStatus">
          <option value="active" ${reseller.status==='active'?'selected':''}>Active</option>
          <option value="inactive" ${reseller.status==='inactive'?'selected':''}>Inactive</option>
        </select>
      </div>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="erBtn">Save</button>
  </div>`);
  document.getElementById('erBtn')?.addEventListener('click', async () => {
    try {
      await api('resellers_patch', {method:'POST', qs:{id}, body:{
        package_id: +document.getElementById('erPkg').value,
        credits: +document.getElementById('erCredits').value,
        status: document.getElementById('erStatus').value,
      }});
      closeModal(); toast('Reseller updated','good'); loadResellers();
    } catch(e) { toast(e.message,'bad'); }
  });
};

window.resetResellerPw = async (id) => {
  if (!confirm('Reset this reseller\'s password?')) return;
  try {
    const r = await api('resellers_patch', {method:'POST', qs:{id}, body:{reset_password:true}});
    openModal(`<div class="modal-head"><h3>Password Reset</h3><button class="modal-x">&#x2715;</button></div>
    <div class="modal-body">
      <div class="field"><label>New Temporary Password</label>
        <div class="key-preview">
          <span id="rrPw">${esc(r.temp_password)}</span>
          <button class="key-copy-btn" onclick="copy(document.getElementById('rrPw').textContent)">&#x2398;</button>
        </div>
      </div>
    </div>
    <div class="modal-foot"><button class="btn pri" onclick="closeModal()">Done</button></div>`);
  } catch(e) { toast(e.message,'bad'); }
};

window.deleteReseller = async (id) => {
  if (!confirm('Delete this reseller permanently?')) return;
  try { await api('resellers_delete', {method:'DELETE', qs:{id}}); toast('Reseller deleted'); loadResellers(); }
  catch(e) { toast(e.message,'bad'); }
};

window.resellerGenKeyModal = (resellerId, email, credits) => {
  openModal(`<div class="modal-head"><h3>Generate Key \u2014 ${esc(email)}</h3><button class="modal-x">&#x2715;</button></div>
  <div class="modal-body">
    <div class="info-box" style="margin-bottom:16px">
      <div class="info-ic">&#x25C7;</div>
      <div>Available credits: <strong>${credits}</strong></div>
    </div>
    <div class="field"><label>Duration</label>
      <select id="rgDuration">
        <option value="day">1 Day (1 credit)</option>
        <option value="week">1 Week (3 credits)</option>
        <option value="month" selected>1 Month (5 credits)</option>
      </select>
    </div>
  </div>
  <div class="modal-foot">
    <button class="btn" onclick="closeModal()">Cancel</button>
    <button class="btn pri" id="rgBtn">Generate Key</button>
  </div>`);
  document.getElementById('rgBtn')?.addEventListener('click', async () => {
    const duration = document.getElementById('rgDuration').value;
    try {
      const r = await api('reseller_generate_key', {method:'POST', body:{reseller_id:resellerId, duration}});
      closeModal();
      openModal(`<div class="modal-head"><h3>Key Generated</h3><button class="modal-x">&#x2715;</button></div>
      <div class="modal-body">
        <div class="field"><label>License Key</label>
          <div class="key-preview">
            <span style="flex:1;word-break:break-all" id="rgKeyVal">${esc(r.key)}</span>
            <button class="key-copy-btn" onclick="copy(document.getElementById('rgKeyVal').textContent)">&#x2398;</button>
          </div>
        </div>
        <div class="info-box" style="margin-top:12px">
          <div class="info-ic">&#x25C7;</div>
          <div>Cost: <strong>${r.cost}</strong> credits &middot; Remaining: <strong>${r.remaining_credits}</strong></div>
        </div>
      </div>
      <div class="modal-foot">
        <button class="btn pri" onclick="copy(document.getElementById('rgKeyVal').textContent)">&#x2398; Copy</button>
        <button class="btn" onclick="closeModal()">Close</button>
      </div>`);
      loadResellers();
    } catch(e) { toast(e.message,'bad'); }
  });
};

// ── Init ──────────────────────────────────────────────────────────────────────
async function init() {
  try {
    const sess = await api('session');
    S.loggedIn = sess.logged_in;
    S.me = sess.me;
    S.pkgId = sess.package_id;
    if (S.loggedIn) {
      const p = await api('packages_list');
      S.packages = p.packages || [];
      startSessionTimer();
    }
  } catch {}
  render();
  if (S.loggedIn) loadView();
}

init();
