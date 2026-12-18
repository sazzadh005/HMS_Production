let page = 1;
(async function () {
  if (!await boot(['patients.view'])) { return; }
  $('newBtn').hidden = !can('patients.create');
  const deptList = await loadOptions('fDept', 'api/departments.php', 'departments', function (d) { return d.name; }, 'All');
  $('fDept').value = '0';
  if (can('patients.create') || can('patients.edit')) {
    await loadOptions('department_id', 'api/departments.php', 'departments', function (d) { return d.name; }, 'None');
    if (can('patients.view_all')) {
      $('doctorField').hidden = false;
      await loadOptions('assigned_doctor_id', 'api/patients.php?action=doctor_options', 'doctors', function (d) { return d.full_name; }, 'Not assigned');
    }
  }
  const params = new URLSearchParams(window.location.search);
  $('fQ').value = params.get('q') || ''; $('fStatus').value = params.get('status') || '';
  $('date_of_birth').max = todayText();

  async function load() {
    const f = { q: $('fQ').value, status: $('fStatus').value, dept: $('fDept').value };
    const data = await getJSON('api/patients.php?action=list&' + qs(Object.assign({ page: page }, f)));
    if (!data.ok) { $('listBody').innerHTML = '<tr><td colspan="7" class="empty">' + esc(answerText(data)) + '</td></tr>'; return; }
    page = data.page;
    $('listBody').innerHTML = data.patients.length ? data.patients.map(function (p) {
      return '<tr><td class="nowrap">P-' + p.id + '</td><td><div class="person">' + avatar(p.first_name + ' ' + p.last_name, p.id) + '<div><b>' + esc(p.first_name + ' ' + p.last_name) + '</b><span class="sub">' + p.age + ' / ' + esc(p.gender) + '</span></div></div></td><td class="nowrap">' + esc(p.phone) + '</td><td>' + esc(p.department || '-') + '</td><td>' + badge(p.status) + '</td><td class="nowrap">' + formatDate(p.last_visit) + '</td><td><div class="row-actions"><a class="btn ghost sm" href="patient-view.html?id=' + p.id + '">View</a>' +
        (can('patients.edit') ? '<a class="btn ghost sm" href="patient-edit.html?id=' + p.id + '">Edit</a>' : '') + (can('patients.delete') ? '<button class="btn danger sm" data-del="' + p.id + '" data-name="' + esc(p.first_name + ' ' + p.last_name) + '">Delete</button>' : '') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="7" class="empty">No patients found. Try a different search or filter.</td></tr>';
    renderPager('pager', 'pagerText', data, 8, function (n) { page = n; load(); });
    if (can('patients.export')) { $('exportBox').innerHTML = exportButtons('api/patients.php?action=export', f); }
  }
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); $('fDept').value = '0'; page = 1; load(); });
  $('newBtn').addEventListener('click', function () { $('patientForm').reset(); $('patientFormErr').innerHTML = ''; openDialog('patientDlg'); });
  if (window.location.hash === '#new' && can('patients.create')) { $('newBtn').click(); }
  $('patientForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('patientFormErr').innerHTML = '';
    const fd = new FormData(e.target); fd.append('action', 'add');
    const a = await postForm('api/patients.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'patientFormErr'); return; }
    closeDialog('patientDlg'); toast(a.message); page = 1; load();
  });
  $('listBody').addEventListener('click', async function (e) {
    const b = e.target.closest('[data-del]'); if (!b) { return; }
    const c = await confirmDialog({ title: 'Delete patient record?', message: b.dataset.name + ' will be archived and removed from all lists. The history is kept in the database.', confirmText: 'Delete patient', danger: true });
    if (!c.ok) { return; }
    const a = await postForm('api/patients.php', { action: 'delete', id: b.dataset.del });
    if (a.ok) { toast('Patient archived.'); load(); } else { handleFailure(a); }
  });
  load();
})();
