let page = 1, filled = false, rows = [];
(async function () {
  if (!await boot(['audit.view'])) { return; }
  const filters = function () { return { q: $('fQ').value, category: $('fCategory').value, log_action: $('fAction').value, user_id: $('fUser').value, from: $('fFrom').value, to: $('fTo').value }; };
  async function load() {
    const f = filters();
    const d = await getJSON('api/audit.php?' + qs(Object.assign({ page: page }, f)));
    if (!d.ok) { $('listBody').innerHTML = '<tr><td colspan="7" class="empty">' + esc(answerText(d)) + '</td></tr>'; return; }
    if (!filled) {
      filled = true;
      $('fAction').innerHTML += d.actions.map(function (a) { return '<option value="' + esc(a) + '">' + esc(a.replace(/_/g, ' ')) + '</option>'; }).join('');
      $('fUser').innerHTML += d.users.map(function (u) { return '<option value="' + u.id + '">' + esc(u.full_name) + '</option>'; }).join('');
    }
    $('auditStats').innerHTML = [['Entries in the log', d.stats.total, ''], ['Entries today', d.stats.today, ''], ['Failed sign-ins (24 h)', d.stats.failed_logins_24h, 'security'], ['Denied / blocked actions (24 h)', d.stats.denied_24h, 'security']].map(function (s) {
      return '<div class="card stat"><div class="ico">' + svg('log') + '</div><div><strong>' + s[1] + '</strong><span>' + s[0] + '</span></div></div>';
    }).join('');
    page = d.page; rows = d.logs;
    $('listBody').innerHTML = rows.length ? rows.map(function (l) {
      const sec = ['login_failed', 'login_blocked', 'login_denied', 'permission_denied', 'access_denied', 'escalation_blocked', 'password_reset_unmatched'].indexOf(l.action) !== -1;
      return '<tr><td class="nowrap">' + formatDateTime(l.created_at) + '</td><td>' + esc(l.full_name || '(none)') + '</td><td><span class="badge b-' + (sec ? 'bad' : 'mute') + '">' + esc(l.action.replace(/_/g, ' ')) + '</span></td><td>' + esc(l.entity_type || '') + ' ' + esc(l.entity_id || '') +
        '</td><td style="max-width:340px;overflow-wrap:anywhere">' + esc(l.details || '') + '</td><td class="nowrap">' + esc(l.ip_address || '') + '</td><td><button class="btn ghost sm" data-log="' + l.id + '">Details</button></td></tr>';
    }).join('') : '<tr><td colspan="7" class="empty">No entries.</td></tr>';
    renderPager('pager', 'pagerText', d, 20, function (n) { page = n; load(); });
    $('exportBox').innerHTML = exportButtons('api/audit.php?action=export', f);
  }
  $('listBody').addEventListener('click', function (e) {
    const b = e.target.closest('[data-log]'); if (!b) { return; }
    const l = rows.filter(function (x) { return x.id == b.dataset.log; })[0];
    const kv = [['Entry number', l.id], ['Time', formatDateTime(l.created_at)], ['User', (l.full_name || '(none)') + (l.username ? ' (' + l.username + ')' : '')], ['Action', l.action], ['Record', (l.entity_type || '-') + ' ' + (l.entity_id || '')], ['Details', l.details || '-'], ['IP address', l.ip_address || '-'], ['Browser', l.user_agent || '-']];
    $('logBody').innerHTML = '<dl class="kv">' + kv.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + esc(r[1]) + '</dd>'; }).join('') + '</dl>';
    openDialog('logDlg');
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); page = 1; load(); });
  load();
})();
