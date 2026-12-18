let tab = 'active', page = 1, roles = [], depts = [], counts = {};
(async function () {
  if (!await boot(['users.view', 'users.approve', 'users.reject'])) { return; }
  const meId = App.me.id;
  roles = (await getJSON('api/users.php?action=roles')).roles || [];
  depts = (await getJSON('api/departments.php')).departments || [];
  const opt = function (list, first) { return (first ? '<option value="">' + first + '</option>' : '') + list.map(function (r) { return '<option value="' + r.id + '">' + esc(r.name) + '</option>'; }).join(''); };
  $('fRole').innerHTML = opt(roles, 'All').replace('value=""', 'value="0"'); $('fDept').innerHTML = opt(depts, 'All').replace('value=""', 'value="0"');
  $('apRole').innerHTML = opt(roles); $('apDept').innerHTML = opt(depts, 'Keep requested'); $('uRole').innerHTML = opt(roles); $('uDept').innerHTML = opt(depts, 'None');
  $('newBtn').hidden = !can('users.create');
  const defs = [['active', 'Active', can('users.view')], ['pending', 'Pending', can('users.approve') || can('users.reject')], ['rejected', 'Rejected', can('users.view')], ['inactive', 'Suspended / Deactivated', can('users.view')], ['deleted', 'Deleted', can('users.view')]].filter(function (t) { return t[2]; });
  const want = new URLSearchParams(window.location.search).get('tab');
  tab = defs.some(function (t) { return t[0] === want; }) ? want : defs[0][0];

  async function loadCounts() {
    const c = await getJSON('api/users.php?action=counts'); counts = c.counts || {};
    $('tabs').innerHTML = defs.map(function (t) { return '<button type="button" data-tab="' + t[0] + '" class="' + (t[0] === tab ? 'on' : '') + '">' + t[1] + '<span class="n' + (t[0] === 'pending' && counts.pending ? ' alert' : '') + '">' + (counts[t[0]] || 0) + '</span></button>'; }).join('');
  }
  function heads() {
    const h = { active: ['User', 'Role', 'Department', 'Contact', 'Created', 'Status', 'Actions'], pending: ['Applicant', 'Requested role', 'Department', 'Contact', 'Employee ID', 'Requested', 'Actions'],
      rejected: ['Applicant', 'Requested role', 'Rejected on', 'Reason', 'Decided by', 'Actions'], inactive: ['User', 'Role', 'Status', 'Reason', 'Created', 'Actions'], deleted: ['User', 'Role', 'Deleted on', 'Reason', 'Actions'] };
    $('listHead').innerHTML = '<tr>' + h[tab].map(function (x) { return '<th>' + x + '</th>'; }).join('') + '</tr>';
    $('statusWrap').hidden = tab !== 'inactive';
  }
  function person(u, i) { return '<div class="person">' + avatar(u.full_name, i) + '<div><b>' + esc(u.full_name) + '</b><span class="sub">' + esc(u.username) + '</span></div></div>'; }
  function actions(u) {
    const a = ['<button class="btn ghost sm" data-act="view" data-id="' + u.id + '">View</button>'];
    const self = u.id == meId;
    if (tab === 'pending') {
      if (can('users.approve')) { a.push('<button class="btn good sm" data-act="approve" data-id="' + u.id + '">Approve</button>'); }
      if (can('users.reject')) { a.push('<button class="btn danger sm" data-act="reject" data-id="' + u.id + '">Reject</button>'); }
    } else if (tab === 'active') {
      if (can('users.edit')) { a.push('<button class="btn ghost sm" data-act="edit" data-id="' + u.id + '">Edit</button>'); }
      const more = [];
      if (can('rbac.manage') && !self) { more.push('<a href="admin-rbac.html?user=' + u.id + '">Permissions</a>'); }
      if (can('users.edit') && !self) { more.push('<button type="button" data-act="password" data-id="' + u.id + '">Reset password</button>'); }
      if (can('users.suspend') && !self) { more.push('<button type="button" data-act="suspend" data-id="' + u.id + '">Suspend</button>'); more.push('<button type="button" data-act="deactivate" data-id="' + u.id + '">Deactivate</button>'); }
      if (can('users.delete') && !self) { more.push('<button type="button" class="dangerous" data-act="delete" data-id="' + u.id + '">Delete</button>'); }
      if (more.length) { a.push('<details class="more"><summary class="btn ghost sm">More &#9662;</summary><div class="menu">' + more.join('') + '</div></details>'); }
    } else if (tab === 'inactive') {
      if (can('users.suspend')) { a.push('<button class="btn good sm" data-act="reactivate" data-id="' + u.id + '">Reactivate</button>'); }
      if (can('users.delete')) { a.push('<button class="btn danger sm" data-act="delete" data-id="' + u.id + '">Delete</button>'); }
    } else if (tab === 'rejected') {
      if (can('users.delete')) { a.push('<button class="btn danger sm" data-act="delete" data-id="' + u.id + '">Delete</button>'); }
    } else if (tab === 'deleted') {
      if (can('users.restore')) { a.push('<button class="btn good sm" data-act="restore" data-id="' + u.id + '">Restore</button>'); }
    }
    return '<div class="row-actions">' + a.join('') + '</div>';
  }
  function row(u, i) {
    const contact = esc(u.email) + '<div class="small muted">' + esc(u.phone || '') + '</div>';
    const cells = { active: [person(u, i), esc(u.role), esc(u.department || '-'), contact, formatDate(u.created_at), badge(u.status)],
      pending: [person(u, i), esc(u.requested_role), esc(u.department || '-'), contact, esc(u.employee_id || '-'), formatDate(u.created_at)],
      rejected: [person(u, i), esc(u.requested_role), formatDate(u.decided_at), esc(u.status_reason || '-'), esc(u.decided_by_name || '-')],
      inactive: [person(u, i), esc(u.role), badge(u.status), esc(u.status_reason || '-'), formatDate(u.created_at)],
      deleted: [person(u, i), esc(u.role), formatDate(u.deleted_at), esc(u.status_reason || '-')] };
    return '<tr>' + cells[tab].map(function (c) { return '<td>' + c + '</td>'; }).join('') + '<td>' + actions(u) + '</td></tr>';
  }
  function filters() { return { q: $('fQ').value, role_id: $('fRole').value, department_id: $('fDept').value, status: $('fStatus').value, from: $('fFrom').value, to: $('fTo').value }; }
  async function load() {
    heads();
    const f = filters();
    const d = await getJSON('api/users.php?action=list&tab=' + tab + '&' + qs(Object.assign({ page: page }, f)));
    if (!d.ok) { $('listBody').innerHTML = '<tr><td colspan="9" class="empty">' + esc(answerText(d)) + '</td></tr>'; return; }
    page = d.page; $('listBody').dataset.users = JSON.stringify(d.users);
    $('listBody').innerHTML = d.users.length ? d.users.map(row).join('') : '<tr><td colspan="9" class="empty">No accounts in this list.</td></tr>';
    renderPager('pager', 'pagerText', d, 10, function (n) { page = n; load(); });
    $('exportBox').innerHTML = can('users.export') ? exportButtons('api/users.php?action=export&tab=' + tab, f) : '';
  }
  async function refresh() { $('listBody').innerHTML = '<tr><td colspan="9" class="empty">Loading...</td></tr>'; await loadCounts(); await load(); }
  const find = function (id) { return JSON.parse($('listBody').dataset.users || '[]').filter(function (u) { return u.id == id; })[0]; };

  async function detail(id) {
    const d = await getJSON('api/users.php?action=get&id=' + id); if (!d.ok) { handleFailure(d); return; }
    const u = d.user;
    const rows = [['Username', u.username], ['Email', u.email], ['Phone', u.phone], ['Role', u.role], ['Requested role', u.requested_role], ['Department', u.department || '-'], ['Employee / professional ID', u.employee_id || '-'],
      ['Specialization', u.specialization || '-'], ['Job title', u.job_title || '-'], ['Status', u.status], ['Reason', u.status_reason || '-'], ['Created', formatDateTime(u.created_at)], ['Decision', u.decided_at ? formatDateTime(u.decided_at) + ' by ' + (u.decided_by_name || '-') : '-'], ['Last sign-in', formatDateTime(u.last_login)], ['Personal permission overrides', u.overrides]];
    $('detailBody').innerHTML = '<div style="display:flex;gap:12px;align-items:center;margin-bottom:10px">' + (u.has_photo ? '<span class="avatar lg"><img alt="" src="api/photo.php?type=user&id=' + u.id + '"></span>' : avatar(u.full_name, u.id, 'lg')) + '<div><h2>' + esc(u.full_name) + '</h2>' + badge(u.status) + '</div></div>' +
      '<dl class="kv">' + rows.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + esc(r[1]) + '</dd>'; }).join('') + '</dl><h3 style="margin:12px 0 6px">History</h3><ul class="timeline">' +
      u.history.map(function (h) { return '<li><b>' + esc(h.action) + '</b> <span class="muted small">' + formatDateTime(h.created_at) + (h.by_name ? ' by ' + esc(h.by_name) : '') + '</span>' + (h.reason ? '<div class="small">' + esc(h.reason) + '</div>' : '') + '</li>'; }).join('') + '</ul>';
    openDialog('detailDlg');
  }
  function openUser(u) {
    $('userForm').reset(); $('userFormErr').innerHTML = ''; $('uId').value = u ? u.id : '';
    $('userDlgTitle').textContent = u ? 'Edit account' : 'Create user'; $('uUserWrap').hidden = !!u; $('uPassWrap').hidden = !!u; $('uUsername').required = !u; $('uPass').required = !u;
    $('uRole').disabled = !!u && !can('rbac.manage');
    if (u) { $('uName').value = u.full_name; $('uEmail').value = u.email; $('uPhone').value = u.phone || ''; $('uRole').value = u.role_id; $('uDept').value = u.department_id || ''; $('uEmp').value = u.employee_id || ''; $('uSpec').value = u.specialization || ''; $('uJob').value = u.job_title || ''; }
    openDialog('userDlg');
  }
  $('userForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('userFormErr').innerHTML = '';
    const id = $('uId').value;
    const data = { action: id ? 'update' : 'create', id: id, full_name: $('uName').value, email: $('uEmail').value, phone: $('uPhone').value, role_id: $('uRole').value, department_id: $('uDept').value, employee_id: $('uEmp').value, specialization: $('uSpec').value, job_title: $('uJob').value };
    if (!id) { data.username = $('uUsername').value; data.password = $('uPass').value; }
    const a = await postForm('api/users.php', data);
    if (!a.ok) { showErrors(a.errors || [a.error], 'userFormErr'); return; }
    closeDialog('userDlg'); toast(a.message); refresh();
  });
  $('pwForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('pwFormErr').innerHTML = '';
    const a = await postForm('api/users.php', { action: 'reset_password', id: $('pwId').value, new_password: $('pwNew').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'pwFormErr'); return; }
    closeDialog('pwDlg'); toast(a.message);
  });
  $('approveForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('approveFormErr').innerHTML = '';
    const a = await postForm('api/users.php', { action: 'decide', decision: 'approve', id: $('apId').value, role_id: $('apRole').value, department_id: $('apDept').value, reason: $('apNote').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'approveFormErr'); return; }
    closeDialog('approveDlg'); toast(a.message); refresh();
  });
  const statusTexts = { suspend: ['Suspend this account?', 'The user is signed out immediately and cannot sign in until reactivated.', 'Suspend', true], deactivate: ['Deactivate this account?', 'The user is signed out immediately and cannot sign in.', 'Deactivate', true],
    reactivate: ['Reactivate this account?', 'The user can sign in again with the same permissions.', 'Reactivate', false], delete: ['Delete this account?', 'The account moves to the Deleted list. History is kept and it can be restored.', 'Delete account', true],
    restore: ['Restore this account?', 'The account returns to the status it had before deletion.', 'Restore', false] };
  $('listBody').addEventListener('click', async function (e) {
    const b = e.target.closest('button[data-act]'); if (!b) { return; }
    const u = find(b.dataset.id), act = b.dataset.act;
    if (act === 'view') { detail(u.id); }
    else if (act === 'edit') { openUser(u); }
    else if (act === 'password') { $('pwForm').reset(); $('pwFormErr').innerHTML = ''; $('pwId').value = u.id; $('pwInfo').textContent = u.full_name + ' (' + u.username + ')'; openDialog('pwDlg'); }
    else if (act === 'approve') { $('approveForm').reset(); $('approveFormErr').innerHTML = ''; $('apId').value = u.id; $('apRole').value = u.role_id; $('apDept').value = u.department_id || ''; $('apInfo').textContent = u.full_name + ' requested the role "' + u.requested_role + '".'; openDialog('approveDlg'); }
    else if (act === 'reject') {
      const c = await confirmDialog({ title: 'Reject this request?', message: u.full_name + ' will not be able to sign in.', reasonLabel: 'Reason for rejection (shown to the applicant)', reasonRequired: true, confirmText: 'Reject request', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/users.php', { action: 'decide', decision: 'reject', id: u.id, reason: c.reason }); if (a.ok) { toast(a.message); refresh(); } else { handleFailure(a); }
    } else if (statusTexts[act]) {
      const t = statusTexts[act];
      const c = await confirmDialog({ title: t[0], message: u.full_name + ': ' + t[1], reasonLabel: t[3] ? 'Reason' : 'Note (optional)', reasonRequired: t[3], confirmText: t[2], danger: t[3] }); if (!c.ok) { return; }
      const a = await postForm('api/users.php', { action: 'status', do: act, id: u.id, reason: c.reason }); if (a.ok) { toast(a.message); refresh(); } else { handleFailure(a); }
    }
  });
  $('tabs').addEventListener('click', function (e) { const b = e.target.closest('button'); if (b) { tab = b.dataset.tab; page = 1; $('filterForm').reset(); $('fRole').value = '0'; $('fDept').value = '0'; refresh(); } });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); $('fRole').value = '0'; $('fDept').value = '0'; page = 1; load(); });
  $('newBtn').addEventListener('click', function () { openUser(null); });
  refresh();
})();
