let page = 1, rows = [];
(async function () {
  if (!await boot(['access.review'])) { return; }
  async function load() {
    const d = await getJSON('api/access.php?action=list&' + qs({ page: page, status: $('fStatus').value, q: $('fQ').value }));
    if (!d.ok) { $('listBody').innerHTML = '<tr><td colspan="6" class="empty">' + esc(answerText(d)) + '</td></tr>'; return; }
    page = d.page; rows = d.requests;
    $('listBody').innerHTML = rows.length ? rows.map(function (r) {
      return '<tr><td class="nowrap">' + formatDate(r.created_at) + '</td><td><b>' + esc(r.full_name) + '</b><div class="small muted">' + esc(r.username) + ' &middot; ' + esc(r.role) + '</div></td><td>' + r.permissions.map(function (p) { return '<code class="small" title="' + esc(p.description) + '">' + esc(p.code) + '</code>'; }).join('<br>') +
        '</td><td style="max-width:260px">' + esc(r.reason) + '</td><td>' + badge(r.status) + (r.status !== 'Pending' ? '<div class="small muted">' + esc(r.reviewer || '') + ' ' + formatDate(r.reviewed_at) + (r.decision_reason ? '<br>' + esc(r.decision_reason) : '') + '</div>' : '') + '</td><td>' +
        (r.status === 'Pending' ? '<div class="row-actions"><button class="btn good sm" data-ok="' + r.id + '">Approve</button><button class="btn danger sm" data-no="' + r.id + '">Reject</button></div>' : '<span class="muted small">Decided</span>') + '</td></tr>';
    }).join('') : '<tr><td colspan="6" class="empty">No requests.</td></tr>';
    renderPager('pager', 'pagerText', d, 10, function (n) { page = n; load(); });
  }
  $('listBody').addEventListener('click', async function (e) {
    const ok = e.target.closest('[data-ok]'), no = e.target.closest('[data-no]'); if (!ok && !no) { return; }
    const id = (ok || no).dataset.ok || (ok || no).dataset.no; const r = rows.filter(function (x) { return x.id == id; })[0];
    const codes = r.permissions.map(function (p) { return p.code; }).join(', ');
    const c = await confirmDialog(ok ? { title: 'Approve this request?', message: r.full_name + ' receives: ' + codes + '. It becomes active immediately.', reasonLabel: 'Note (optional)', confirmText: 'Approve' }
      : { title: 'Reject this request?', message: r.full_name + ' does not receive: ' + codes, reasonLabel: 'Reason (shown to the user)', reasonRequired: true, confirmText: 'Reject', danger: true });
    if (!c.ok) { return; }
    const a = await postForm('api/access.php', { action: 'decide', id: id, decision: ok ? 'approve' : 'reject', reason: c.reason });
    if (a.ok) { toast(a.message); load(); } else { handleFailure(a); }
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); $('fStatus').value = 'Pending'; page = 1; load(); });
  load();
})();
