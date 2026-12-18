(async function () {
  if (!await boot(['billing.manage'])) { return; }
  let services = [], methods = [];
  async function load() {
    const s = await getJSON('api/billing.php?action=catalog_admin'); services = s.services || [];
    $('sCat').innerHTML = (s.categories || []).map(function (c) { return '<option>' + esc(c) + '</option>'; }).join('');
    $('svcBody').innerHTML = services.map(function (x) {
      return '<tr><td><b>' + esc(x.name) + '</b></td><td>' + esc(x.category) + '</td><td class="right nowrap">' + money(x.unit_price) + '</td><td>' + (x.is_active == 1 ? badge('Active') : badge('Deactivated')) + '</td><td><div class="row-actions"><button class="btn ghost sm" data-edit="' + x.id + '">Edit</button><button class="btn ' + (x.is_active == 1 ? 'danger' : 'good') + ' sm" data-toggle="' + x.id + '">' + (x.is_active == 1 ? 'Deactivate' : 'Activate') + '</button></div></td></tr>';
    }).join('');
    const m = await getJSON('api/billing.php?action=methods'); methods = m.methods || [];
    $('methodBody').innerHTML = methods.map(function (x) {
      const state = x.is_implemented == 0 ? '<span class="badge b-mute">Planned</span>' : (x.is_active == 1 ? badge('Active') : badge('Deactivated'));
      return '<tr><td><b>' + esc(x.name) + '</b>' + (x.requires_reference == 1 ? '<div class="small muted">needs a reference number</div>' : '') + '</td><td>' + state + '</td><td>' + (x.is_implemented == 1 ? '<button class="btn ghost sm" data-method="' + x.id + '">' + (x.is_active == 1 ? 'Switch off' : 'Switch on') + '</button>' : '') + '</td></tr>';
    }).join('');
  }
  function open(x) { $('svcForm').reset(); $('svcFormErr').innerHTML = ''; $('sId').value = x ? x.id : ''; $('svcDlgTitle').textContent = x ? 'Edit service' : 'New service'; if (x) { $('sName').value = x.name; $('sCat').value = x.category; $('sPrice').value = x.unit_price; } openDialog('svcDlg'); }
  $('newSvc').addEventListener('click', function () { open(null); });
  $('svcForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('svcFormErr').innerHTML = '';
    const a = await postForm('api/billing.php', { action: 'service_save', id: $('sId').value, name: $('sName').value, category: $('sCat').value, unit_price: $('sPrice').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'svcFormErr'); return; }
    closeDialog('svcDlg'); toast(a.message); load();
  });
  $('svcBody').addEventListener('click', async function (e) {
    const ed = e.target.closest('[data-edit]'), tg = e.target.closest('[data-toggle]');
    if (ed) { open(services.filter(function (x) { return x.id == ed.dataset.edit; })[0]); }
    if (tg) { const a = await postForm('api/billing.php', { action: 'service_toggle', id: tg.dataset.toggle }); if (a.ok) { toast(a.message); load(); } else { handleFailure(a); } }
  });
  $('methodBody').addEventListener('click', async function (e) {
    const b = e.target.closest('[data-method]'); if (!b) { return; }
    const c = await confirmDialog({ title: 'Change this payment method?', message: 'Cashiers will see the change immediately.', confirmText: 'Confirm' }); if (!c.ok) { return; }
    const a = await postForm('api/billing.php', { action: 'method_toggle', id: b.dataset.method }); if (a.ok) { toast(a.message); load(); } else { handleFailure(a); }
  });
  load();
})();
