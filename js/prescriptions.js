let page = 1;
(async function () {
  if (!await boot(['prescriptions.view'])) { return; }
  $('newBtn').hidden = !can('prescriptions.create');
  const picker = patientPicker('pSearch', 'pId', 'pResults');
  let rows = [];
  const mine = function (r) { return r.doctor_user_id == App.me.id || can('prescriptions.edit_all'); };

  async function load() {
    const data = await getJSON('api/prescriptions.php?action=list&' + qs({ page: page, q: $('fQ').value }));
    if (!data.ok) { $('listBody').innerHTML = '<tr><td colspan="5" class="empty">' + esc(answerText(data)) + '</td></tr>'; return; }
    page = data.page; rows = data.prescriptions;
    $('listBody').innerHTML = rows.length ? rows.map(function (r) {
      return '<tr><td class="nowrap">' + formatDate(r.created_at) + '</td><td><b>' + esc(r.first_name + ' ' + r.last_name) + '</b><div class="small muted">P-' + r.patient_id + '</div></td><td>' + esc(r.diagnosis) + '</td><td>' + esc(r.doctor) +
        '</td><td><div class="row-actions"><button class="btn ghost sm" data-view="' + r.id + '">Open / print</button>' + (can('prescriptions.edit') && mine(r) ? '<button class="btn ghost sm" data-edit="' + r.id + '">Edit</button>' : '') +
        (can('prescriptions.delete') && mine(r) ? '<button class="btn danger sm" data-del="' + r.id + '">Delete</button>' : '') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="5" class="empty">No prescriptions found.</td></tr>';
    renderPager('pager', 'pagerText', data, 10, function (n) { page = n; load(); });
  }
  function openForm(r) {
    $('rxForm').reset(); $('rxFormErr').innerHTML = ''; picker.clear(); $('rxId').value = r ? r.id : '';
    $('rxDlgTitle').textContent = r ? 'Edit prescription' : 'New prescription'; $('rxPatientField').hidden = !!r;
    if (r) { $('diagnosis').value = r.diagnosis; $('medications').value = r.medications; $('instructions').value = r.instructions || ''; }
    openDialog('rxDlg');
  }
  async function view(id) {
    const d = await getJSON('api/prescriptions.php?action=get&id=' + id);
    if (!d.ok) { handleFailure(d); return; }
    const r = d.prescription;
    $('rxViewBody').innerHTML = '<div class="rx-print"><div class="rx-head"><h2>' + esc(r.hospital) + '</h2><div class="muted">Prescription #' + r.id + ' &middot; ' + formatDate(r.created_at) + '</div></div>' +
      '<p><b>Patient:</b> ' + esc(r.first_name + ' ' + r.last_name) + ' (P-' + r.patient_id + ')</p><p><b>Doctor:</b> ' + esc(r.doctor) + (r.doctor_licence ? ' &middot; Licence ' + esc(r.doctor_licence) : '') + '</p>' +
      '<h3 style="margin-top:10px">Diagnosis</h3><pre>' + esc(r.diagnosis) + '</pre><h3>Medications</h3><pre>' + esc(r.medications) + '</pre>' + (r.instructions ? '<h3>Instructions</h3><pre>' + esc(r.instructions) + '</pre>' : '') + '</div>';
    openDialog('rxView');
  }
  $('newBtn').addEventListener('click', function () { openForm(null); });
  $('rxForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('rxFormErr').innerHTML = '';
    if (!$('rxId').value && !$('pId').value) { showErrors(['Choose a patient from the search results.'], 'rxFormErr'); return; }
    const fd = new FormData(e.target); fd.append('action', 'save');
    const a = await postForm('api/prescriptions.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'rxFormErr'); return; }
    closeDialog('rxDlg'); toast(a.message); load();
  });
  $('listBody').addEventListener('click', async function (e) {
    const b = e.target.closest('button'); if (!b) { return; }
    if (b.dataset.view) { view(b.dataset.view); }
    if (b.dataset.edit) { openForm(rows.filter(function (r) { return r.id == b.dataset.edit; })[0]); }
    if (b.dataset.del) {
      const c = await confirmDialog({ title: 'Delete prescription?', message: 'This permanently removes the prescription.', confirmText: 'Delete', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/prescriptions.php', { action: 'delete', id: b.dataset.del });
      if (a.ok) { toast('Prescription deleted.'); load(); } else { handleFailure(a); }
    }
  });
  $('printBtn').addEventListener('click', function () { document.body.classList.add('printing'); window.print(); document.body.classList.remove('printing'); });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); page = 1; load(); });
  await load();
  const v = new URLSearchParams(window.location.search).get('view'); if (v) { view(v); }
})();
