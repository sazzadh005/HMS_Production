let page = 1;
(async function () {
  if (!await boot(['appointments.view'])) { return; }
  $('newBtn').hidden = !can('appointments.create');
  const doctors = (await getJSON('api/appointments.php?action=doctors')).doctors || [];
  $('fDoctor').innerHTML = '<option value="0">All</option>' + doctors.map(function (d) { return '<option value="' + d.id + '">' + esc(d.name) + '</option>'; }).join('');
  if (!can('appointments.view_all')) { $('fDoctor').closest('.f').hidden = true; }
  $('doctor_id').innerHTML = doctors.map(function (d) { return '<option value="' + d.id + '">' + esc(d.name) + ' - ' + esc(d.specialization) + '</option>'; }).join('');
  const picker = patientPicker('pSearch', 'pId', 'pResults');

  async function load() {
    const f = { q: $('fQ').value, from: $('fFrom').value, to: $('fTo').value, status: $('fStatus').value, doctor_id: $('fDoctor').value };
    const data = await getJSON('api/appointments.php?action=list&' + qs(Object.assign({ page: page }, f)));
    if (!data.ok) { $('listBody').innerHTML = '<tr><td colspan="7" class="empty">' + esc(answerText(data)) + '</td></tr>'; return; }
    page = data.page;
    $('listBody').innerHTML = data.appointments.length ? data.appointments.map(function (a) {
      const open = ['Confirmed', 'Waiting', 'Checked-in'].indexOf(a.status) !== -1;
      const acts = [];
      if (can('appointments.checkin') && (a.status === 'Confirmed' || a.status === 'Waiting')) { acts.push('<button class="btn good sm" data-do="checkin" data-id="' + a.id + '">Check in</button>'); }
      if (can('appointments.edit') && open) { acts.push('<button class="btn ghost sm" data-do="complete" data-id="' + a.id + '">Complete</button>'); acts.push('<button class="btn ghost sm" data-edit="' + a.id + '">Edit</button>'); acts.push('<button class="btn danger sm" data-do="cancel" data-id="' + a.id + '">Cancel</button>'); }
      if (can('appointments.delete')) { acts.push('<button class="btn danger sm" data-del="' + a.id + '">Delete</button>'); }
      return '<tr><td class="nowrap">' + formatDate(a.appointment_date) + '</td><td class="nowrap">' + formatTime(a.appointment_time) + '</td><td><b>' + esc(a.first_name + ' ' + a.last_name) + '</b><div class="small muted">P-' + a.patient_id + '</div></td><td>' + esc(a.doctor) +
        '</td><td>' + esc(a.reason || '-') + '</td><td>' + badge(a.status) + '</td><td><div class="row-actions">' + (acts.join('') || '<span class="muted small">-</span>') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="7" class="empty">No appointments found.</td></tr>';
    renderPager('pager', 'pagerText', data, 10, function (n) { page = n; load(); });
    $('listBody').dataset.rows = JSON.stringify(data.appointments);
    if (can('appointments.export')) { $('exportBox').innerHTML = exportButtons('api/appointments.php?action=export', f); }
  }
  function openForm(a) {
    $('apptForm').reset(); $('apptFormErr').innerHTML = ''; picker.clear();
    $('apptDlgTitle').textContent = a ? 'Edit appointment' : 'New appointment'; $('apptId').value = a ? a.id : '';
    $('appointment_date').min = a ? '' : todayText();
    if (a) { picker.set(a.patient_id, 'P-' + a.patient_id + ' ' + a.first_name + ' ' + a.last_name); $('doctor_id').value = a.doctor_id; $('appointment_date').value = a.appointment_date; $('appointment_time').value = a.appointment_time.substring(0, 5); $('reason').value = a.reason || ''; }
    else if (!can('appointments.view_all')) { const mine = doctors.filter(function (d) { return d.user_id == App.me.id; })[0]; if (mine) { $('doctor_id').value = mine.id; } }
    openDialog('apptDlg');
  }
  $('newBtn').addEventListener('click', function () { openForm(null); });
  if (window.location.hash === '#new' && can('appointments.create')) { openForm(null); }
  $('apptForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('apptFormErr').innerHTML = '';
    if (!$('pId').value) { showErrors(['Choose a patient from the search results.'], 'apptFormErr'); return; }
    const fd = new FormData(e.target); fd.append('action', 'save');
    const a = await postForm('api/appointments.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'apptFormErr'); return; }
    closeDialog('apptDlg'); toast(a.message); load();
  });
  $('listBody').addEventListener('click', async function (e) {
    const rows = JSON.parse($('listBody').dataset.rows || '[]');
    const t = e.target.closest('button'); if (!t) { return; }
    if (t.dataset.edit) { openForm(rows.filter(function (r) { return r.id == t.dataset.edit; })[0]); return; }
    if (t.dataset.do) {
      if (t.dataset.do === 'cancel') { const c = await confirmDialog({ title: 'Cancel appointment?', message: 'The appointment will be marked as cancelled.', confirmText: 'Cancel appointment', danger: true }); if (!c.ok) { return; } }
      const a = await postForm('api/appointments.php', { action: 'status', id: t.dataset.id, to: t.dataset.do });
      if (a.ok) { toast('Appointment updated.'); load(); } else { handleFailure(a); }
    }
    if (t.dataset.del) {
      const c = await confirmDialog({ title: 'Delete appointment?', message: 'This permanently removes the appointment.', confirmText: 'Delete', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/appointments.php', { action: 'delete', id: t.dataset.del });
      if (a.ok) { toast('Appointment deleted.'); load(); } else { handleFailure(a); }
    }
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); page = 1; load(); });
  load();
})();
