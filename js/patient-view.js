(async function () {
  if (!await boot(['patients.view'])) { return; }
  const params = new URLSearchParams(window.location.search); const id = params.get('id');
  if (params.get('updated')) { showMessage('Patient record updated.', 'ok'); }
  const data = await getJSON('api/patients.php?action=get&id=' + encodeURIComponent(id));
  if (!data.ok) { $('content').innerHTML = '<div class="card"><p>' + esc(answerText(data)) + ' <a href="patients.html">Back to the list</a></p></div>'; return; }
  const p = data.patient;
  $('pageSub').textContent = 'P-' + p.id + ' - registered ' + formatDate(p.created_at);
  $('pName').textContent = p.first_name + ' ' + p.last_name; $('pCode').textContent = 'P-' + p.id; $('pBadge').innerHTML = badge(p.status);
  $('photoBox').innerHTML = p.has_photo ? '<span class="avatar lg"><img alt="" src="api/photo.php?type=patient&id=' + p.id + '"></span>' : avatar(p.first_name + ' ' + p.last_name, p.id, 'lg');
  const rows = [['Age / gender', p.age + ' years / ' + p.gender], ['Date of birth', formatDate(p.date_of_birth)], ['Blood group', p.blood_group || '-'], ['Phone', p.phone], ['Email', p.email || '-'], ['Address', p.address || '-'],
    ['Department', p.department || '-'], ['Doctor', p.assigned_doctor || '-'], ['Ward / bed', p.ward || '-'], ['Emergency contact', p.emergency_contact || '-'], ['Last visit', formatDate(p.last_visit)]];
  $('pDetails').innerHTML = rows.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + esc(r[1]) + '</dd>'; }).join('');
  $('pNotes').textContent = p.notes || 'No notes recorded.';
  $('apptBody').innerHTML = p.appointments.length ? p.appointments.map(function (a) { return '<tr><td>' + formatDate(a.appointment_date) + '</td><td>' + formatTime(a.appointment_time) + '</td><td>' + esc(a.doctor) + '</td><td>' + badge(a.status) + '</td></tr>'; }).join('') : '<tr><td colspan="4" class="empty">No appointments you can see.</td></tr>';
  if (can('patients.edit')) { $('editBtn').hidden = false; $('editBtn').href = 'patient-edit.html?id=' + p.id; $('photoForm').hidden = false; }
  if (can('patients.delete')) { $('archiveBtn').hidden = false; }

  // tabs depend on the user's permissions
  const tabs = [['overview', 'Overview', true], ['rx', 'Prescriptions', can('prescriptions.view')], ['lab', 'Laboratory', can('laboratory.view')], ['docs', 'Documents', can('documents.view')]].filter(function (t) { return t[2]; });
  $('tabs').innerHTML = tabs.map(function (t, i) { return '<button type="button" data-tab="' + t[0] + '"' + (i === 0 ? ' class="on"' : '') + '>' + t[1] + '</button>'; }).join('');
  const loaded = {};
  async function showTab(name) {
    ['overview', 'rx', 'lab', 'docs'].forEach(function (n) { $('panel-' + n).hidden = n !== name; });
    document.querySelectorAll('#tabs button').forEach(function (b) { b.classList.toggle('on', b.dataset.tab === name); });
    if (loaded[name]) { return; } loaded[name] = true;
    if (name === 'rx') {
      const r = await getJSON('api/prescriptions.php?action=list&patient_id=' + p.id);
      $('rxBody').innerHTML = r.ok && r.prescriptions.length ? r.prescriptions.map(function (x) { return '<tr><td>' + formatDate(x.created_at) + '</td><td>' + esc(x.diagnosis) + '<div class="small muted" style="white-space:pre-wrap">' + esc(x.medications) + '</div></td><td>' + esc(x.doctor) + '</td><td><a class="btn ghost sm" href="prescriptions.html?view=' + x.id + '">Open</a></td></tr>'; }).join('') : '<tr><td colspan="4" class="empty">No prescriptions.</td></tr>';
    } else if (name === 'lab') {
      const r = await getJSON('api/laboratory.php?action=list&patient_id=' + p.id);
      $('labBody').innerHTML = r.ok && r.requests.length ? r.requests.map(function (x) { return '<tr><td>' + esc(x.test_name) + '<div class="small muted">' + formatDate(x.created_at) + '</div></td><td>' + badge(x.priority) + '</td><td>' + badge(x.status) + '</td><td>' + esc(x.result_summary || '-') + '</td></tr>'; }).join('') : '<tr><td colspan="4" class="empty">No laboratory requests.</td></tr>';
    } else if (name === 'docs') { loadDocs(); }
  }
  async function loadDocs() {
    const r = await getJSON('api/documents.php?action=list&patient_id=' + p.id);
    if (!r.ok) { $('docBody').innerHTML = '<tr><td colspan="5" class="empty">' + esc(answerText(r)) + '</td></tr>'; return; }
    if (can('documents.upload')) { $('docForm').hidden = false; $('docCategory').innerHTML = r.categories.map(function (c) { return '<option>' + esc(c) + '</option>'; }).join(''); }
    $('docBody').innerHTML = r.documents.length ? r.documents.map(function (d) {
      return '<tr><td><b>' + esc(d.title) + '</b><div class="small muted">' + esc(d.original_name) + ' &middot; ' + Math.max(1, Math.round(d.file_size / 1024)) + ' KB</div></td><td>' + esc(d.category) + '</td><td class="nowrap">' + formatDateTime(d.uploaded_at) + '</td><td>' + esc(d.uploaded_by) +
        '</td><td><div class="row-actions"><a class="btn ghost sm" target="_blank" rel="noopener" href="api/documents.php?action=download&id=' + d.id + '">View</a><a class="btn ghost sm" href="api/documents.php?action=download&download=1&id=' + d.id + '">Download</a>' +
        (can('documents.delete') ? '<button class="btn danger sm" data-arch="' + d.id + '">Archive</button>' : '') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="5" class="empty">No documents uploaded.</td></tr>';
  }
  $('tabs').addEventListener('click', function (e) { const b = e.target.closest('button'); if (b) { showTab(b.dataset.tab); } });
  $('docForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('docFormErr');
    const fd = new FormData(e.target); fd.append('action', 'upload'); fd.append('patient_id', p.id);
    const a = await postForm('api/documents.php', fd);
    if (a.ok) { e.target.reset(); toast('Document uploaded.'); loadDocs(); } else { showMessage(answerText(a), 'err', 'docFormErr'); }
  });
  $('docBody').addEventListener('click', async function (e) {
    const b = e.target.closest('[data-arch]'); if (!b) { return; }
    const c = await confirmDialog({ title: 'Archive this document?', message: 'It will disappear from the list. The file and its record are kept for the hospital archive.', confirmText: 'Archive', danger: true });
    if (!c.ok) { return; }
    const a = await postForm('api/documents.php', { action: 'archive', id: b.dataset.arch });
    if (a.ok) { toast('Document archived.'); loadDocs(); } else { handleFailure(a); }
  });
  $('photoForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const fd = new FormData(e.target); fd.append('action', 'photo'); fd.append('id', p.id);
    const a = await postForm('api/patients.php', fd);
    if (a.ok) { toast('Photo saved.'); $('photoBox').innerHTML = '<span class="avatar lg"><img alt="" src="api/photo.php?type=patient&id=' + p.id + '&t=' + Date.now() + '"></span>'; e.target.reset(); } else { handleFailure(a); }
  });
  $('archiveBtn').addEventListener('click', async function () {
    const c = await confirmDialog({ title: 'Delete patient record?', message: p.first_name + ' ' + p.last_name + ' will be archived. The history is kept in the database.', confirmText: 'Delete patient', danger: true });
    if (!c.ok) { return; }
    const a = await postForm('api/patients.php', { action: 'delete', id: p.id });
    if (a.ok) { window.location.href = 'patients.html'; } else { handleFailure(a); }
  });
})();
