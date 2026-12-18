let page = 1;
(async function () {
  if (!await boot(['notifications.view'])) { return; }
  async function load() {
    const d = await getJSON('api/notifications.php?action=list&' + qs({ page: page, unread: $('fUnread').value }));
    if (!d.ok) { $('listBox').innerHTML = '<div class="empty">' + esc(answerText(d)) + '</div>'; return; }
    page = d.page;
    $('listBox').innerHTML = d.notifications.length ? d.notifications.map(function (n) {
      return '<div class="notif ' + (n.is_read == 1 ? 'read' : 'unread') + '"><span class="dot"></span><div style="flex:1"><b>' + esc(n.title) + '</b><div>' + esc(n.message) + '</div><div class="small muted">' + formatDateTime(n.created_at) + '</div></div>' +
        '<div class="row-actions">' + (n.link ? '<a class="btn ghost sm" data-go="' + n.id + '" href="' + esc(n.link) + '">Open</a>' : '') + (n.is_read == 1 ? '' : '<button class="btn ghost sm" data-read="' + n.id + '">Mark read</button>') + '</div></div>';
    }).join('') : '<div class="empty">No notifications.</div>';
    renderPager('pager', 'pagerText', d, 15, function (n) { page = n; load(); });
    const bell = $('bellCount'); bell.hidden = d.unread === 0; bell.textContent = d.unread;
  }
  $('listBox').addEventListener('click', async function (e) {
    const r = e.target.closest('[data-read]'); const g = e.target.closest('[data-go]');
    if (r) { await postForm('api/notifications.php', { action: 'read', id: r.dataset.read }); load(); }
    if (g) { await postForm('api/notifications.php', { action: 'read', id: g.dataset.go }); }
  });
  $('readAll').addEventListener('click', async function () { await postForm('api/notifications.php', { action: 'read', id: 'all' }); load(); });
  $('fUnread').addEventListener('change', function () { page = 1; load(); });
  load();
})();
