(async function () {
  if (!await boot(['rbac.manage'])) { return; }
  const cat = (await getJSON('api/rbac.php?action=catalog')).modules; let roles = [];
  let cur = null;   // { role, perms:Set, defaults:Set }
  const mods = Object.keys(cat).sort();

  // ---- tabs
  $('tabs').addEventListener('click', function (e) {
    const b = e.target.closest('button'); if (!b) { return; }
    document.querySelectorAll('#tabs button').forEach(function (x) { x.classList.toggle('on', x === b); });
    ['roles', 'users', 'compare'].forEach(function (t) { $('tab-' + t).hidden = t !== b.dataset.tab; });
  });
  // ---- roles
  async function loadRoles(selectId) {
    roles = (await getJSON('api/rbac.php?action=roles')).roles;
    $('roleList').innerHTML = roles.map(function (r) { return '<button type="button" class="btn ghost block" style="justify-content:space-between;margin-bottom:5px" data-role="' + r.id + '"><span>' + esc(r.name) + '</span><span class="muted small">' + r.permission_count + ' perms &middot; ' + r.user_count + ' users</span></button>'; }).join('');
    const opts = roles.map(function (r) { return '<option value="' + r.id + '">' + esc(r.name) + '</option>'; }).join('');
    $('cmpA').innerHTML = opts; $('cmpB').innerHTML = opts; $('cmpB').selectedIndex = Math.min(1, roles.length - 1); $('rCopy').innerHTML = '<option value="0">Start empty</option>' + opts;
    if (selectId) { openRole(selectId); }
  }
  function permBox(code, desc, checked, disabled, changed, extra) {
    return '<label class="perm-item' + (changed ? ' changed' : '') + '"><input type="checkbox" value="' + esc(code) + '"' + (checked ? ' checked' : '') + (disabled ? ' disabled' : '') + '><span><code>' + esc(code) + '</code>' + (extra || '') + '<span class="d">' + esc(desc) + '</span></span></label>';
  }
  function renderRole() {
    const r = cur.role;
    const diff = [].concat(Array.from(cur.perms).filter(function (c) { return !cur.defaults.has(c); }), Array.from(cur.defaults).filter(function (c) { return !cur.perms.has(c); })).length;
    let html = '<div class="card-head"><div><h2>' + esc(r.name) + '</h2><span class="muted small">' + esc(r.description || '') + ' &middot; portal: ' + esc(r.portal) + (r.is_system == 1 ? ' &middot; system role' : '') + '</span></div><div>' + (diff ? '<span class="badge b-warn">' + diff + ' differ from default</span>' : '<span class="badge b-ok">default permissions</span>') + '</div></div>';
    if (r.portal !== 'admin') { html += '<label style="font-weight:600;display:block;margin-bottom:6px"><input type="checkbox" id="selfReg"' + (r.self_register == 1 ? ' checked' : '') + '> Can be chosen on the registration form</label>'; }
    mods.forEach(function (m) {
      html += '<div class="perm-mod"><span>' + esc(m) + '</span><span class="small"><a href="#" data-all="' + esc(m) + '">all</a> / <a href="#" data-none="' + esc(m) + '">none</a></span></div><div class="perm-grid">' +
        cat[m].map(function (p) {
          const locked = (r.portal === 'admin' && (p.code === 'rbac.manage' || p.code === 'users.view')) || (!cur.perms.has(p.code) && !can(p.code));
          return permBox(p.code, p.description, cur.perms.has(p.code), locked, cur.perms.has(p.code) !== cur.defaults.has(p.code), !can(p.code) ? ' <span class="badge b-mute">you do not hold it</span>' : '');
        }).join('') + '</div>';
    });
    html += '<div class="form-actions" style="margin-top:12px"><button class="btn" id="saveRole" type="button">Save permissions</button><button class="btn ghost" id="resetRole" type="button">Restore defaults</button>' + (r.is_system != 1 ? '<button class="btn danger" id="delRole" type="button">Delete role</button>' : '') + '</div>';
    $('roleEditor').innerHTML = html;
  }
  async function openRole(id) {
    const d = await getJSON('api/rbac.php?action=role_get&id=' + id);
    cur = { role: d.role, perms: new Set(d.permissions), defaults: new Set(d.defaults) }; renderRole();
  }
  $('roleList').addEventListener('click', function (e) { const b = e.target.closest('[data-role]'); if (b) { openRole(b.dataset.role); } });
  $('roleEditor').addEventListener('change', function (e) {
    const c = e.target; if (c.type !== 'checkbox' || !c.value) { return; }
    if (c.checked) { cur.perms.add(c.value); } else { cur.perms.delete(c.value); }
    const scroll = $('roleEditor').scrollTop; renderRole(); $('roleEditor').scrollTop = scroll;
  });
  $('roleEditor').addEventListener('click', async function (e) {
    const all = e.target.closest('[data-all]'), none = e.target.closest('[data-none]');
    if (all || none) {
      e.preventDefault(); const m = (all || none).dataset.all || (all || none).dataset.none;
      cat[m].forEach(function (p) { if (all) { if (can(p.code)) { cur.perms.add(p.code); } } else if (!(cur.role.portal === 'admin' && (p.code === 'rbac.manage' || p.code === 'users.view'))) { cur.perms.delete(p.code); } });
      renderRole(); return;
    }
    if (e.target.id === 'saveRole') {
      const c = await confirmDialog({ title: 'Save permission changes?', message: 'All users with the role "' + cur.role.name + '" are affected immediately.', confirmText: 'Save permissions' }); if (!c.ok) { return; }
      const data = { action: 'role_save', id: cur.role.id, permissions: Array.from(cur.perms) }; if ($('selfReg')) { data.self_register = $('selfReg').checked ? '1' : '0'; }
      const a = await postForm('api/rbac.php', data); if (a.ok) { toast(a.message); loadRoles(cur.role.id); } else { handleFailure(a); }
    }
    if (e.target.id === 'resetRole') {
      const c = await confirmDialog({ title: 'Restore default permissions?', message: 'The role "' + cur.role.name + '" goes back to its factory permissions.', confirmText: 'Restore defaults', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/rbac.php', { action: 'role_reset', id: cur.role.id }); if (a.ok) { toast(a.message); loadRoles(cur.role.id); } else { handleFailure(a); }
    }
    if (e.target.id === 'delRole') {
      const c = await confirmDialog({ title: 'Delete this role?', message: 'Only roles without users can be deleted.', confirmText: 'Delete role', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/rbac.php', { action: 'role_delete', id: cur.role.id }); if (a.ok) { toast(a.message); $('roleEditor').innerHTML = '<p class="muted">Select a role.</p>'; loadRoles(); } else { handleFailure(a); }
    }
  });
  $('newRoleBtn').addEventListener('click', function () { $('roleForm').reset(); $('roleFormErr').innerHTML = ''; openDialog('roleDlg'); });
  $('roleForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('roleFormErr').innerHTML = '';
    const a = await postForm('api/rbac.php', { action: 'role_create', name: $('rName').value, portal: $('rPortal').value, copy_from: $('rCopy').value, self_register: $('rSelf').checked ? '1' : '0' });
    if (!a.ok) { showErrors(a.errors || [a.error], 'roleFormErr'); return; }
    closeDialog('roleDlg'); toast(a.message); loadRoles(a.id);
  });
  // ---- compare
  async function compare() {
    const d = await getJSON('api/rbac.php?action=compare&a=' + $('cmpA').value + '&b=' + $('cmpB').value); if (!d.ok) { return; }
    const diffs = d.rows.filter(function (r) { return r.a !== r.b; }).length;
    $('cmpOut').innerHTML = '<p class="muted small" style="margin:6px 0">' + diffs + ' permission(s) differ.</p><div class="table-wrap"><table><thead><tr><th>Permission</th><th>' + esc(d.a) + '</th><th>' + esc(d.b) + '</th></tr></thead><tbody>' +
      d.rows.map(function (r) { return '<tr style="' + (r.a !== r.b ? 'background:#FFF8E1' : '') + '"><td><code>' + esc(r.code) + '</code><div class="small muted">' + esc(r.description) + '</div></td><td>' + (r.a ? '&#10003;' : '&ndash;') + '</td><td>' + (r.b ? '&#10003;' : '&ndash;') + '</td></tr>'; }).join('') + '</tbody></table></div>';
  }
  $('cmpA').addEventListener('change', compare); $('cmpB').addEventListener('change', compare);
  document.querySelector('#tabs [data-tab=compare]').addEventListener('click', compare);
  // ---- user permissions
  let target = null, original = {};
  async function openUser(id) {
    const d = await getJSON('api/rbac.php?action=user_perms&user_id=' + id); if (!d.ok) { handleFailure(d); return; }
    target = d.user; original = {}; d.permissions.forEach(function (p) { original[p.code] = p.override || 'inherit'; });
    const self = target.id == App.me.id;
    let html = '<div class="card-head" style="margin-top:10px"><div><h2>' + esc(target.full_name) + '</h2><span class="muted small">' + esc(target.username) + ' &middot; role ' + esc(target.role_name) + ' &middot; ' + esc(target.status) + '</span></div></div>' +
      (self ? '<div class="alert info">You cannot change your own permissions.</div>' : '<p class="hint" style="margin-bottom:6px">"Inherit" uses the role. "Grant" adds a permission, "Deny" removes one the role gives. You can only grant permissions that you hold yourself.</p>') +
      '<div class="table-wrap"><table><thead><tr><th>Permission</th><th>From role</th><th>Personal setting</th><th>Effective</th></tr></thead><tbody>';
    mods.forEach(function (m) {
      html += '<tr><td colspan="4" style="background:#F7FAFB;font-weight:800;text-transform:capitalize">' + esc(m) + '</td></tr>';
      d.permissions.filter(function (p) { return p.module === m; }).forEach(function (p) {
        html += '<tr><td><code>' + esc(p.code) + '</code><div class="small muted">' + esc(p.description) + '</div></td><td>' + (p.from_role ? '&#10003;' : '&ndash;') + '</td><td><select data-code="' + esc(p.code) + '"' + (self ? ' disabled' : '') + ' style="width:auto"><option value="inherit">Inherit</option><option value="grant"' + (can(p.code) ? '' : ' disabled') + '>Grant</option><option value="deny">Deny</option></select></td><td>' + (p.effective ? badge('Active') : '<span class="muted">no</span>') + '</td></tr>';
      });
    });
    html += '</tbody></table></div>' + (self ? '' : '<div class="form-actions" style="margin-top:10px"><button class="btn" id="saveUser" type="button">Save changes</button><button class="btn ghost" id="resetUser" type="button">Remove all personal settings</button></div>');
    $('userEditor').innerHTML = html;
    document.querySelectorAll('#userEditor select[data-code]').forEach(function (s) { s.value = original[s.dataset.code]; });
  }
  const search = debounce(async function () {
    const q = $('uSearch').value.trim(); if (q.length < 2) { $('uResults').innerHTML = ''; return; }
    const d = await getJSON('api/users.php?action=list&tab=active&q=' + encodeURIComponent(q));
    $('uResults').innerHTML = d.ok ? '<div class="picker-results">' + (d.users.length ? d.users.map(function (u) { return '<button type="button" data-uid="' + u.id + '">' + esc(u.full_name) + ' <span class="muted small">' + esc(u.username) + ' &middot; ' + esc(u.role) + '</span></button>'; }).join('') : '<div class="empty small">No active user found.</div>') + '</div>' : '';
  }, 250);
  $('uSearch').addEventListener('input', search);
  $('uResults').addEventListener('click', function (e) { const b = e.target.closest('[data-uid]'); if (b) { $('uResults').innerHTML = ''; $('uSearch').value = b.textContent.trim(); openUser(b.dataset.uid); } });
  $('userEditor').addEventListener('click', async function (e) {
    if (e.target.id === 'saveUser') {
      const changes = {}; document.querySelectorAll('#userEditor select[data-code]').forEach(function (s) { if (s.value !== original[s.dataset.code]) { changes[s.dataset.code] = s.value; } });
      if (!Object.keys(changes).length) { toast('No changes to save.'); return; }
      const c = await confirmDialog({ title: 'Change permissions?', message: Object.keys(changes).length + ' personal permission change(s) for ' + target.full_name + ' take effect immediately.', confirmText: 'Save changes' }); if (!c.ok) { return; }
      const a = await postForm('api/rbac.php', { action: 'user_perms_save', user_id: target.id, overrides: JSON.stringify(changes) }); if (a.ok) { toast(a.message); openUser(target.id); } else { handleFailure(a); }
    }
    if (e.target.id === 'resetUser') {
      const c = await confirmDialog({ title: 'Remove personal permission settings?', message: target.full_name + ' goes back to the permissions of the role.', confirmText: 'Remove', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/rbac.php', { action: 'user_perms_reset', user_id: target.id }); if (a.ok) { toast(a.message); openUser(target.id); } else { handleFailure(a); }
    }
  });
  await loadRoles();
  const preset = new URLSearchParams(window.location.search).get('user');
  if (preset) { document.querySelector('#tabs [data-tab=users]').click(); openUser(preset); }
})();
