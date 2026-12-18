(async function () {
  if (!await boot(['departments.manage'])) { return; }
  let rows = [];
  async function load() {
    const d = await getJSON('api/departments.php?action=admin_list'); rows = d.departments || [];
    $('listBody').innerHTML = rows.map(function (r) {
      return '<tr><td><b>' + esc(r.name) + '</b></td><td>' + esc(r.head_name || '-') + '</td><td>' + esc(r.description || '-') + '</td><td>' + r.staff_count + '</td><td>' + r.patient_count + '</td><td>' + (r.is_active == 1 ? badge('Active') : badge('Deactivated')) +
        '</td><td><div class="row-actions"><button class="btn ghost sm" data-edit="' + r.id + '">Edit</button><button class="btn ' + (r.is_active == 1 ? 'danger' : 'good') + ' sm" data-toggle="' + r.id + '">' + (r.is_active == 1 ? 'Deactivate' : 'Activate') + '</button></div></td></tr>';
    }).join('');
  }
  function open(r) { $('deptForm').reset(); $('deptFormErr').innerHTML = ''; $('dId').value = r ? r.id : ''; $('deptDlgTitle').textContent = r ? 'Edit department' : 'New department'; if (r) { $('dName').value = r.name; $('dHead').value = r.head_name || ''; $('dDesc').value = r.description || ''; } openDialog('deptDlg'); }
  $('newBtn').addEventListener('click', function () { open(null); });
  $('deptForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('deptFormErr').innerHTML = '';
    const a = await postForm('api/departments.php', { action: 'save', id: $('dId').value, name: $('dName').value, head_name: $('dHead').value, description: $('dDesc').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'deptFormErr'); return; }
    closeDialog('deptDlg'); toast(a.message); load();
  });
  $('listBody').addEventListener('click', async function (e) {
    const ed = e.target.closest('[data-edit]'), tg = e.target.closest('[data-toggle]');
    if (ed) { open(rows.filter(function (r) { return r.id == ed.dataset.edit; })[0]); }
    if (tg) {
      const c = await confirmDialog({ title: 'Change department status?', message: 'Departments are deactivated, never deleted, so history stays intact.', confirmText: 'Confirm' }); if (!c.ok) { return; }
      const a = await postForm('api/departments.php', { action: 'toggle', id: tg.dataset.toggle }); if (a.ok) { toast(a.message); load(); } else { handleFailure(a); }
    }
  });
  load();
})();
