/* Shared helpers for every page: API calls (with CSRF), permission-aware layout, dialogs, toasts, pagination. */
'use strict';
const App = { me: null, permissions: [], csrf: '', hospital: 'Sunrise General Hospital' };

function esc(text) {
  if (text === null || text === undefined) { return ''; }
  return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function can(code) { return App.permissions.indexOf(code) !== -1; }
function canAny(codes) { return codes.some(can); }
function $(id) { return document.getElementById(id); }

// ---------- talking to the PHP files ----------
function showServerProblem() {
  document.body.classList.remove('loading');
  if ($('serverProblem')) { return; }
  const box = document.createElement('div');
  box.id = 'serverProblem'; box.className = 'server-problem';
  box.innerHTML = '<b>Cannot reach the server.</b> Start Apache and MySQL (XAMPP / WampServer) and open the site from ' +
    '<code>http://localhost/hospital-management-system/login.html</code> (not by double-clicking a file and not with VS Code Live Server).';
  document.body.prepend(box);
}
function toFormData(data) {
  if (data instanceof FormData) { return data; }
  const fd = new FormData();
  Object.keys(data || {}).forEach(function (key) {
    const v = data[key];
    if (Array.isArray(v)) { v.forEach(function (x) { fd.append(key + '[]', x); }); }
    else if (v !== null && v !== undefined) { fd.append(key, v); }
  });
  return fd;
}
async function request(url, options, retried) {
  let response, text;
  try { response = await fetch(url, options); text = await response.text(); }
  catch (error) { showServerProblem(); throw error; }
  let data;
  try { data = JSON.parse(text); } catch (error) { showServerProblem(); throw error; }
  if (data.code === 'csrf' && !retried) {                       // token expired: get a new one and try once more
    await loadMe();
    options.headers = Object.assign({}, options.headers, { 'X-CSRF-Token': App.csrf });
    return request(url, options, true);
  }
  if (response.status === 401 && data.code === 'auth' && !document.body.dataset.public) {
    window.location.href = 'login.html?expired=1';
    throw new Error('signed out');
  }
  data.httpStatus = response.status;
  return data;
}
function getJSON(url) { return request(url, {}); }
function postForm(url, data) { return request(url, { method: 'POST', body: toFormData(data), headers: { 'X-CSRF-Token': App.csrf } }); }
function qs(params) {
  const p = new URLSearchParams();
  Object.keys(params).forEach(function (k) { if (params[k] !== '' && params[k] !== null && params[k] !== undefined && params[k] !== '0') { p.set(k, params[k]); } });
  return p.toString();
}
async function loadMe() {
  const data = await request('api/me.php', {}, true);
  App.csrf = data.csrf; App.hospital = data.hospital || App.hospital;
  App.me = data.logged_in ? data.user : null; App.permissions = data.permissions || []; App.unread = data.unread || 0;
  App.registrationOpen = data.registration_open; App.currency = data.currency || '\u09F3';
  return data;
}

// ---------- formatting ----------
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
function formatDate(text) {
  if (!text) { return '-'; }
  const p = text.substring(0, 10).split('-');
  return p[2] + ' ' + MONTHS[parseInt(p[1], 10) - 1] + ' ' + p[0];
}
function formatTime(text) {
  if (!text) { return ''; }
  const p = text.split(':'); let h = parseInt(p[0], 10);
  const ampm = h >= 12 ? 'PM' : 'AM'; h = h % 12 === 0 ? 12 : h % 12;
  return String(h).padStart(2, '0') + ':' + p[1] + ' ' + ampm;
}
function formatDateTime(text) { return text ? formatDate(text) + ' ' + formatTime(text.substring(11, 16)) : '-'; }
function statusClass(status) {
  const map = { Admitted: 'info', Outpatient: 'ok', 'Follow-up': 'warn', Discharged: 'mute', Confirmed: 'ok', Waiting: 'warn', 'Checked-in': 'info',
    Completed: 'info', Cancelled: 'bad', Active: 'ok', Pending: 'warn', Rejected: 'bad', Suspended: 'warn', Deactivated: 'mute', Deleted: 'bad',
    Requested: 'warn', 'In Progress': 'info', Approved: 'ok', Urgent: 'bad', Routine: 'mute', Unpaid: 'warn', 'Partially Paid': 'info', Paid: 'ok', Voided: 'bad', Used: 'mute', Expired: 'mute' };
  return map[status] || 'mute';
}
function badge(status) { return '<span class="badge b-' + statusClass(status) + '">' + esc(status) + '</span>'; }
function nameParts(fullName) {
  const words = String(fullName || '').trim().split(/\s+/).filter(function (w) { return !/^(dr|mr|mrs|ms|prof)\.?$/i.test(w); });
  if (!words.length) { return { first: fullName || '', last: '' }; }
  return { first: words[0], last: words.length > 1 ? words[words.length - 1] : '' };
}
function initials(fullName) { const n = nameParts(fullName); return ((n.first.charAt(0) || '') + (n.last.charAt(0) || '')).toUpperCase(); }
function avatar(fullName, index, size) { return '<span class="avatar av' + (((index || 0) % 5) + 1) + (size ? ' ' + size : '') + '">' + esc(initials(fullName)) + '</span>'; }
function money(v) { const n = parseFloat(v || 0); return (App.currency || '\u09F3') + ' ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
function todayText() { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
function debounce(fn, ms) { let t; return function () { const a = arguments; clearTimeout(t); t = setTimeout(function () { fn.apply(null, a); }, ms); }; }

// ---------- messages, toasts, dialogs ----------
function showMessage(text, type, boxId) { $(boxId || 'msg').innerHTML = '<div class="alert ' + (type || 'ok') + '" role="status">' + esc(text) + '</div>'; }
function showErrors(errors, boxId) {
  $(boxId || 'formErrors').innerHTML = '<div class="alert err" role="alert"><b>Please fix the following:</b><ul>' +
    errors.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul></div>';
}
function clearMessage(boxId) { $(boxId || 'msg').innerHTML = ''; }
function toast(text, type) {
  let wrap = $('toasts');
  if (!wrap) { wrap = document.createElement('div'); wrap.id = 'toasts'; wrap.className = 'toast-wrap'; wrap.setAttribute('aria-live', 'polite'); document.body.appendChild(wrap); }
  const t = document.createElement('div'); t.className = 'toast ' + (type || 'ok'); t.textContent = text; wrap.appendChild(t);
  setTimeout(function () { t.remove(); }, 4500);
}
function answerText(answer) { return answer.error || (answer.errors && answer.errors.join(' ')) || 'Something went wrong.'; }
function handleFailure(answer) { toast(answerText(answer), 'err'); }
function openDialog(id) { const d = $(id); if (!d.open) { d.showModal(); } return d; }
function closeDialog(id) { const d = $(id); if (d.open) { d.close(); } }
document.addEventListener('click', function (e) {
  const closer = e.target.closest('[data-close]');
  if (closer) { const d = closer.closest('dialog'); if (d) { d.close(); } }
});
// Confirmation for sensitive actions. Returns a Promise of { ok, reason }.
function confirmDialog(opts) {
  return new Promise(function (resolve) {
    let d = $('confirmDlg');
    if (!d) {
      d = document.createElement('dialog'); d.id = 'confirmDlg';
      d.innerHTML = '<form method="dialog"><div class="dlg-head"><h2 id="cdTitle"></h2><button type="button" class="x" data-close aria-label="Close">&times;</button></div>' +
        '<div class="dlg-body"><p id="cdText"></p><div class="field" id="cdReasonWrap" style="margin-top:10px"><label id="cdReasonLabel" for="cdReason"></label><textarea id="cdReason" maxlength="255"></textarea></div><div id="cdErr" class="alert err" hidden></div></div>' +
        '<div class="dlg-foot"><button type="button" class="btn ghost" data-close>Cancel</button><button type="button" class="btn" id="cdOk">Confirm</button></div></form>';
      document.body.appendChild(d);
    }
    $('cdTitle').textContent = opts.title; $('cdText').textContent = opts.message || '';
    $('cdReasonWrap').hidden = !opts.reasonLabel; $('cdReasonLabel').textContent = opts.reasonLabel || ''; $('cdReason').value = ''; $('cdErr').hidden = true;
    const ok = $('cdOk'); ok.textContent = opts.confirmText || 'Confirm'; ok.className = 'btn ' + (opts.danger ? 'danger' : '');
    let done = false;
    ok.onclick = function () {
      const reason = $('cdReason').value.trim();
      if (opts.reasonLabel && opts.reasonRequired && reason.length < 5) { $('cdErr').textContent = 'Please write a reason (at least 5 characters).'; $('cdErr').hidden = false; return; }
      done = true; d.close(); resolve({ ok: true, reason: reason });
    };
    d.onclose = function () { if (!done) { resolve({ ok: false }); } };
    d.showModal();
  });
}

// ---------- pagination ----------
function renderPager(boxId, textId, data, offsetCount, callback) {
  if (textId) {
    const from = data.total === 0 ? 0 : (data.offset !== undefined ? data.offset + 1 : (data.page - 1) * offsetCount + 1);
    const to = (data.offset !== undefined ? data.offset : (data.page - 1) * offsetCount) + offsetCount;
    $(textId).textContent = 'Showing ' + from + '\u2013' + Math.min(to, data.total) + ' of ' + data.total;
  }
  let html = '';
  if (data.page > 1) { html += '<a href="#" data-page="' + (data.page - 1) + '">Prev</a>'; }
  const start = Math.max(1, data.page - 2), end = Math.min(data.pages, data.page + 2);
  for (let n = start; n <= end; n++) { html += '<a href="#" data-page="' + n + '"' + (n === data.page ? ' class="on"' : '') + '>' + n + '</a>'; }
  if (data.page < data.pages) { html += '<a href="#" data-page="' + (data.page + 1) + '">Next</a>'; }
  const box = $(boxId); box.innerHTML = html;
  box.onclick = function (e) { const a = e.target.closest('a'); if (a) { e.preventDefault(); callback(parseInt(a.dataset.page, 10)); } };
}
// Export links keep the current filters (the server applies them again together with the user's permissions)
function exportButtons(base, params) {
  const q = qs(params || {});
  return '<a class="btn ghost sm" href="' + base + '&format=csv' + (q ? '&' + q : '') + '">Export CSV</a> <a class="btn ghost sm" href="' + base + '&format=xls' + (q ? '&' + q : '') + '">Export Excel</a>';
}
// Search-as-you-type patient chooser: input (text), hidden (id), results (div)
function patientPicker(inputId, hiddenId, resultsId, searchUrl) {
  searchUrl = searchUrl || 'api/patients.php?action=list&q=';
  const input = $(inputId), hidden = $(hiddenId), results = $(resultsId);
  const search = debounce(async function () {
    hidden.value = '';
    if (input.value.trim().length < 2) { results.innerHTML = ''; return; }
    const data = await getJSON(searchUrl + encodeURIComponent(input.value.trim()));
    results.innerHTML = data.ok ? '<div class="picker-results">' + (data.patients.length ? data.patients.map(function (p) {
      return '<button type="button" data-id="' + p.id + '" data-name="P-' + p.id + ' ' + esc(p.first_name + ' ' + p.last_name) + '">P-' + p.id + ' ' + esc(p.first_name + ' ' + p.last_name) + ' <span class="muted small">' + esc(p.phone) + '</span></button>';
    }).join('') : '<div class="empty small">No patient found in your scope.</div>') + '</div>' : '';
  }, 250);
  input.addEventListener('input', search);
  results.addEventListener('click', function (e) {
    const b = e.target.closest('button'); if (!b) { return; }
    hidden.value = b.dataset.id; input.value = b.dataset.name; results.innerHTML = '';
  });
  return { set: function (id, name) { hidden.value = id; input.value = name; results.innerHTML = ''; }, clear: function () { hidden.value = ''; input.value = ''; results.innerHTML = ''; } };
}
async function loadOptions(selectId, url, key, labelFn, firstLabel) {
  const data = await getJSON(url); const s = $(selectId);
  s.innerHTML = firstLabel !== null && firstLabel !== undefined ? '<option value="">' + esc(firstLabel) + '</option>' : '';
  (data[key] || []).forEach(function (row) { const o = document.createElement('option'); o.value = row.id; o.textContent = labelFn(row); s.appendChild(o); });
  return data[key] || [];
}

// ---------- layout (menu is built from the permissions of the signed-in user; the server checks them again) ----------
const ICONS = {
  home: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
  users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.4c2.2.6 3.5 2.5 3.5 5.6"/>',
  cal: '<rect x="3" y="5" width="18" height="16" rx="2.5"/><path d="M3 10h18M8 3v4M16 3v4"/>',
  rx: '<path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h4"/>',
  flask: '<path d="M9 3h6M10 3v6L4.5 19a2 2 0 0 0 1.8 3h11.4a2 2 0 0 0 1.8-3L14 9V3"/>',
  chart: '<path d="M4 20V10M10 20V4M16 20v-8M22 20H2"/>',
  shield: '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
  key: '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
  inbox: '<path d="M3 13l3-8h12l3 8v6H3z"/><path d="M3 13h5l1 3h6l1-3h5"/>',
  build: '<path d="M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M2 21h20M8 7h4M8 11h4M8 15h4"/>',
  log: '<path d="M5 4h14v16H5z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
  gear: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/>',
  bell: '<path d="M6 9a6 6 0 0 1 12 0c0 6 2.5 7.5 2.5 7.5h-17S6 15 6 9z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
  card: '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M6 15h4"/>', lock: '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
  menu: '<path d="M4 7h16M4 12h16M4 17h16"/>', search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>'
};
function svg(name) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICONS[name] + '</svg>'; }
const NAV = [
  { group: 'Hospital', items: [
    ['index.html', 'Dashboard', 'home', ['dashboard.view']], ['patients.html', 'Patients', 'users', ['patients.view']],
    ['appointments.html', 'Appointments', 'cal', ['appointments.view']], ['prescriptions.html', 'Prescriptions', 'rx', ['prescriptions.view']],
    ['laboratory.html', 'Laboratory', 'flask', ['laboratory.view']], ['billing.html', 'Billing', 'card', ['billing.view']], ['reports.html', 'Reports', 'chart', ['reports.view']] ] },
  { group: 'Administration', items: [
    ['admin-users.html', 'Users', 'shield', ['users.view', 'users.approve', 'users.reject']], ['admin-access.html', 'Access requests', 'inbox', ['access.review']], ['admin-resets.html', 'Password resets', 'lock', ['password_resets.review']],
    ['admin-rbac.html', 'Roles & permissions', 'key', ['rbac.manage']], ['admin-departments.html', 'Departments', 'build', ['departments.manage']],
    ['billing-setup.html', 'Billing setup', 'card', ['billing.manage']], ['admin-audit.html', 'Audit log', 'log', ['audit.view']], ['admin-settings.html', 'Settings', 'gear', ['settings.manage']] ] },
  { group: 'My account', items: [
    ['profile.html', 'My profile', 'user', ['profile.view']], ['notifications.html', 'Notifications', 'bell', ['notifications.view']] ] }
];
function buildLayout() {
  const page = document.body.dataset.page || '';
  let html = '';
  NAV.forEach(function (g) {
    const items = g.items.filter(function (i) { return canAny(i[3]); });
    if (!items.length) { return; }
    html += '<div class="nav-group">' + g.group + '</div>';
    items.forEach(function (i) { html += '<a href="' + i[0] + '"' + (i[0] === page ? ' class="active" aria-current="page"' : '') + '>' + svg(i[2]) + i[1] + '</a>'; });
  });
  $('navList').innerHTML = html;
  const u = App.me;
  document.querySelectorAll('.js-hospital').forEach(function (e) { e.textContent = App.hospital; });
  document.querySelectorAll('.js-portal').forEach(function (e) { e.textContent = u.portal_name; });
  $('userName').textContent = u.name; $('userRole').textContent = u.role; $('userAvatar').textContent = initials(u.name);
  const bell = $('bellCount'); if (App.unread > 0) { bell.textContent = App.unread > 99 ? '99+' : App.unread; bell.hidden = false; } else { bell.hidden = true; }
  document.title = (document.body.dataset.title || 'HMS') + ' | ' + u.portal_name + ' | ' + App.hospital;
  $('logoutBtn').addEventListener('click', signOut);
  const q = $('globalSearch'); if (q) { q.closest('form').hidden = !can('patients.view'); }
}
async function signOut() {
  const answer = await postForm('api/logout.php', {});
  if (!answer.ok) { toast(answerText(answer), 'err'); return; }
  window.location.href = 'login.html?signedout=1';
}
// Every private page starts here: sign-in check -> page permission check -> menu.
async function boot(requiredAny) {
  const data = await loadMe();
  if (!data.logged_in) { window.location.href = 'login.html'; return null; }
  buildLayout();
  document.body.classList.remove('loading');
  if (requiredAny && !canAny(requiredAny)) {
    $('content').innerHTML = '<div class="card forbidden"><h2>Access denied</h2><p class="muted" style="margin:8px 0 14px">Your account does not have permission to open this page. If you need it, ask an administrator using <b>Additional access</b> in your profile.</p><a class="btn" href="index.html">Back to dashboard</a> <a class="btn ghost" href="profile.html">My profile</a></div>';
    return null;
  }
  return App.me;
}
// Public pages (login, register) only need the CSRF token and the hospital name.
async function bootPublic() {
  document.body.dataset.public = '1';
  const data = await loadMe();
  document.querySelectorAll('.js-hospital').forEach(function (e) { e.textContent = App.hospital; });
  document.title = (document.body.dataset.title || '') + ' | ' + App.hospital;
  return data;
}
window.addEventListener('pageshow', function (event) { if (event.persisted) { window.location.reload(); } });
