let page = 1, rows = [], hours = 24;
(async function () {
  if (!await boot(['password_resets.review'])) { return; }
  async function load() {
    const d = await getJSON('api/password-reset.php?action=list&' + qs({ page: page, status: $('fStatus').value, q: $('fQ').value }));
    if (!d.ok) { $('listBody').innerHTML = '<tr><td colspan="7" class="empty">' + esc(answerText(d)) + '</td></tr>'; return; }
    page = d.page; rows = d.requests; hours = d.valid_hours;
    $('listBody').innerHTML = rows.length ? rows.map(function (r) {
      return '<tr><td class="nowrap">' + formatDateTime(r.requested_at) + '</td><td><b>' + esc(r.full_name) + '</b><div class="small muted">' + esc(r.username) + ' &middot; ' + esc(r.email) + '</div></td><td>' + esc(r.role) +
        '</td><td><span class="badge b-ok">phone + ID matched</span></td><td class="nowrap">' + esc(r.requested_ip || '') + '</td><td>' + badge(r.status) +
        (r.status !== 'Pending' ? '<div class="small muted">' + esc(r.reviewer || '') + ' ' + formatDateTime(r.reviewed_at) + (r.decision_reason ? '<br>' + esc(r.decision_reason) : '') + (r.status === 'Approved' ? '<br>valid until ' + formatDateTime(r.expires_at) : '') + '</div>' : '') +
        '</td><td>' + (r.status === 'Pending' ? '<div class="row-actions"><button class="btn good sm" data-ok="' + r.id + '">Approve</button><button class="btn danger sm" data-no="' + r.id + '">Reject</button></div>' : '<span class="muted small">-</span>') + '</td></tr>';
    }).join('') : '<tr><td colspan="7" class="empty">No requests.</td></tr>';
    renderPager('pager', 'pagerText', d, 10, function (n) { page = n; load(); });
  }
  $('listBody').addEventListener('click', async function (e) {
    const ok = e.target.closest('[data-ok]'), no = e.target.closest('[data-no]'); if (!ok && !no) { return; }
    const id = (ok || no).dataset.ok || (ok || no).dataset.no; const r = rows.filter(function (x) { return x.id == id; })[0];
    const c = await confirmDialog(ok ? { title: 'Approve this password reset?', message: r.full_name + ' (' + r.username + ') will be able to choose a new password ONCE, within ' + hours + ' hours. Make sure it really is this person (for example call the registered phone number).', reasonLabel: 'Note (optional)', confirmText: 'Approve reset' }
      : { title: 'Reject this request?', message: r.full_name + ' will see the reason.', reasonLabel: 'Reason', reasonRequired: true, confirmText: 'Reject', danger: true });
    if (!c.ok) { return; }
    const a = await postForm('api/password-reset.php', { action: 'decide', id: id, decision: ok ? 'approve' : 'reject', reason: c.reason });
    if (a.ok) { toast(a.message); load(); } else { handleFailure(a); }
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); $('fStatus').value = 'Pending'; page = 1; load(); });
  load();
})();
