let page = 1;
(async function () {
  if (!await boot(['laboratory.view'])) { return; }
  $('newBtn').hidden = !can('laboratory.create');
  const picker = patientPicker('pSearch', 'pId', 'pResults');
  let rows = [];
  async function load() {
    const data = await getJSON('api/laboratory.php?action=list&' + qs({ page: page, q: $('fQ').value, status: $('fStatus').value }));
    if (!data.ok) { $('listBody').innerHTML = '<tr><td colspan="7" class="empty">' + esc(answerText(data)) + '</td></tr>'; return; }
    page = data.page; rows = data.requests;
    $('listBody').innerHTML = rows.length ? rows.map(function (r) {
      const acts = [];
      if (can('laboratory.edit') && (r.status === 'Requested' || r.status === 'In Progress')) { acts.push('<button class="btn good sm" data-proc="' + r.id + '">' + (r.status === 'Requested' ? 'Start / process' : 'Complete / update') + '</button>'); }
      if (can('documents.upload') && r.status !== 'Cancelled' && can('laboratory.edit')) { acts.push('<button class="btn ghost sm" data-rep="' + r.id + '">Upload report</button>'); }
      if (can('laboratory.create') && r.requested_by == App.me.id && r.status === 'Requested') { acts.push('<button class="btn danger sm" data-cancel="' + r.id + '">Cancel</button>'); }
      if (r.report_count > 0 && can('documents.view')) { acts.push('<a class="btn ghost sm" href="patient-view.html?id=' + r.patient_id + '">' + r.report_count + ' report(s)</a>'); }
      return '<tr><td class="nowrap">' + formatDate(r.created_at) + '</td><td><b>' + esc(r.first_name + ' ' + r.last_name) + '</b><div class="small muted">P-' + r.patient_id + '</div></td><td>' + esc(r.test_name) +
        (r.notes ? '<div class="small muted">' + esc(r.notes) + '</div>' : '') + (r.result_summary ? '<div class="small"><b>Result:</b> ' + esc(r.result_summary) + '</div>' : '') + '</td><td>' + badge(r.priority) + '</td><td>' + badge(r.status) + '</td><td>' + esc(r.requested_by_name) +
        '</td><td><div class="row-actions">' + (acts.join('') || '<span class="muted small">-</span>') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="7" class="empty">No laboratory requests found.</td></tr>';
    renderPager('pager', 'pagerText', data, 10, function (n) { page = n; load(); });
  }
  $('newBtn').addEventListener('click', function () { $('labForm').reset(); picker.clear(); $('labFormErr').innerHTML = ''; openDialog('labDlg'); });
  $('labForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('labFormErr').innerHTML = '';
    if (!$('pId').value) { showErrors(['Choose a patient from the search results.'], 'labFormErr'); return; }
    const fd = new FormData(e.target); fd.append('action', 'create');
    const a = await postForm('api/laboratory.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'labFormErr'); return; }
    closeDialog('labDlg'); toast(a.message); load();
  });
  $('listBody').addEventListener('click', async function (e) {
    const b = e.target.closest('button'); if (!b) { return; }
    if (b.dataset.proc) {
      const r = rows.filter(function (x) { return x.id == b.dataset.proc; })[0];
      $('procForm').reset(); $('procFormErr').innerHTML = ''; $('procId').value = r.id; $('procInfo').textContent = r.test_name + ' - P-' + r.patient_id + ' (' + r.status + ')';
      const next = r.status === 'Requested' ? ['In Progress', 'Cancelled'] : ['In Progress', 'Completed', 'Cancelled'];
      $('procStatus').innerHTML = next.map(function (s) { return '<option>' + s + '</option>'; }).join(''); $('result_summary').value = r.result_summary || '';
      openDialog('procDlg');
    }
    if (b.dataset.rep) {
      const r = rows.filter(function (x) { return x.id == b.dataset.rep; })[0];
      $('reportForm').reset(); $('reportFormErr').innerHTML = ''; $('repPatient').value = r.patient_id; $('repLab').value = r.id; $('repInfo').textContent = r.test_name + ' - P-' + r.patient_id; $('repTitle').value = r.test_name + ' report';
      openDialog('reportDlg');
    }
    if (b.dataset.cancel) {
      const c = await confirmDialog({ title: 'Cancel this request?', message: 'The laboratory will not process it.', confirmText: 'Cancel request', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/laboratory.php', { action: 'cancel', id: b.dataset.cancel });
      if (a.ok) { toast('Request cancelled.'); load(); } else { handleFailure(a); }
    }
  });
  $('procForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('procFormErr').innerHTML = '';
    const fd = new FormData(e.target); fd.append('action', 'update');
    const a = await postForm('api/laboratory.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'procFormErr'); return; }
    closeDialog('procDlg'); toast(a.message); load();
  });
  $('reportForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('reportFormErr').innerHTML = '';
    const fd = new FormData(e.target); fd.append('action', 'upload');
    const a = await postForm('api/documents.php', fd);
    if (!a.ok) { showErrors(a.errors || [a.error], 'reportFormErr'); return; }
    closeDialog('reportDlg'); toast('Report uploaded.'); load();
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); page = 1; load(); });
  load();
})();
