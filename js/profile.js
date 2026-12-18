(async function () {
  if (!await boot(['profile.view'])) { return; }
  async function loadProfile() {
    const d = await getJSON('api/profile.php?action=get'); const p = d.profile;
    $('pName').textContent = p.full_name; $('pRole').textContent = p.role + ' - ' + (p.department || 'no department'); $('pPortal').innerHTML = '<span class="portal-pill">' + esc(p.portal_name) + '</span> ' + badge(p.status);
    $('photoBox').innerHTML = p.has_photo ? '<span class="avatar lg"><img alt="" src="api/photo.php?type=user&id=' + p.id + '&t=' + Date.now() + '"></span>' : avatar(p.full_name, p.id, 'lg');
    const rows = [['Username', p.username], ['Email', p.email], ['Phone', p.phone], ['Role', p.role], ['Department', p.department || '-'], ['Employee / professional ID', p.employee_id || '-'],
      ['Specialization', p.specialization || '-'], ['Job title', p.job_title || '-'], ['Account status', p.status], ['Account created', formatDate(p.created_at)], ['Last sign-in', formatDateTime(p.last_login)]];
    $('pDetails').innerHTML = rows.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + esc(r[1]) + '</dd>'; }).join('');
    $('full_name').value = p.full_name; $('phone').value = p.phone || ''; $('email').value = p.email;
    $('editCard').hidden = !p.can_edit; $('pwCard').hidden = !p.can_edit; $('photoForm').hidden = !p.can_edit;
    const perms = d.permissions; $('permCount').textContent = perms.length;
    const mods = {}; perms.forEach(function (c) { (mods[c.split('.')[0]] = mods[c.split('.')[0]] || []).push(c); });
    $('permList').innerHTML = Object.keys(mods).sort().map(function (m) { return '<div><b style="text-transform:capitalize">' + esc(m) + '</b><div class="small">' + mods[m].map(function (c) { return '<code>' + esc(c) + '</code>'; }).join(' ') + '</div></div>'; }).join('');
  }
  async function loadRequests() {
    const d = await getJSON('api/access.php?action=mine');
    $('reqBody').innerHTML = d.ok && d.requests.length ? d.requests.map(function (r) {
      return '<tr><td class="nowrap">' + formatDate(r.created_at) + '</td><td>' + r.permissions.map(function (p) { return '<code class="small">' + esc(p.code) + '</code>'; }).join('<br>') + '</td><td>' + esc(r.reason) + '</td><td>' + badge(r.status) + '</td><td>' +
        (r.status === 'Pending' ? '<span class="muted small">Waiting for an administrator</span>' : esc(r.reviewer || '') + '<div class="small muted">' + formatDate(r.reviewed_at) + (r.decision_reason ? ' - ' + esc(r.decision_reason) : '') + '</div>') + '</td></tr>';
    }).join('') : '<tr><td colspan="5" class="empty">You have not requested additional access.</td></tr>';
  }
  $('reqBtn').hidden = !can('access.request');
  $('profileForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('profErr');
    const fd = new FormData(e.target); fd.append('action', 'update');
    const a = await postForm('api/profile.php', fd);
    if (a.ok) { toast(a.message); loadProfile(); $('userName').textContent = $('full_name').value; } else { showErrors(a.errors || [a.error], 'profErr'); }
  });
  $('pwForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('pwErr');
    const fd = new FormData(e.target); fd.append('action', 'password');
    const a = await postForm('api/profile.php', fd);
    if (a.ok) { toast(a.message); e.target.reset(); } else { showErrors(a.errors || [a.error], 'pwErr'); }
  });
  $('photoForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const fd = new FormData(e.target); fd.append('action', 'photo');
    const a = await postForm('api/profile.php', fd);
    if (a.ok) { toast(a.message); e.target.reset(); loadProfile(); } else { handleFailure(a); }
  });
  $('reqBtn').addEventListener('click', async function () {
    const d = await getJSON('api/access.php?action=options');
    $('reqForm').reset(); $('reqFormErr').innerHTML = '';
    $('reqPerms').innerHTML = Object.keys(d.modules).map(function (m) {
      return '<div class="perm-mod">' + esc(m) + '</div>' + d.modules[m].map(function (p) {
        return '<label class="perm-item"><input type="checkbox" value="' + esc(p.code) + '"' + (p.pending ? ' disabled' : '') + '><span><code>' + esc(p.code) + '</code>' + (p.pending ? ' <span class="badge b-warn">requested</span>' : '') + '<span class="d">' + esc(p.description) + '</span></span></label>';
      }).join('');
    }).join('') || '<p class="muted">There is nothing more you can request.</p>';
    openDialog('reqDlg');
  });
  $('reqForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('reqFormErr').innerHTML = '';
    const codes = Array.prototype.map.call($('reqPerms').querySelectorAll('input:checked'), function (c) { return c.value; });
    const a = await postForm('api/access.php', { action: 'create', permissions: codes, reason: $('reqReason').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'reqFormErr'); return; }
    closeDialog('reqDlg'); toast(a.message); loadRequests();
  });
  loadProfile(); loadRequests();
})();
