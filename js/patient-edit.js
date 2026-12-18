(async function () {
  if (!await boot(['patients.edit'])) { return; }
  const id = new URLSearchParams(window.location.search).get('id');
  await loadOptions('department_id', 'api/departments.php', 'departments', function (d) { return d.name; }, 'None');
  if (can('patients.view_all')) { $('doctorField').hidden = false; await loadOptions('assigned_doctor_id', 'api/patients.php?action=doctor_options', 'doctors', function (d) { return d.full_name; }, 'Not assigned'); }
  $('date_of_birth').max = todayText();
  const data = await getJSON('api/patients.php?action=get&id=' + encodeURIComponent(id));
  if (!data.ok) { $('content').innerHTML = '<div class="card"><p>' + esc(answerText(data)) + ' <a href="patients.html">Back to the list</a></p></div>'; return; }
  const p = data.patient; const form = $('patientForm');
  Array.prototype.forEach.call(form.elements, function (el) { if (el.name && p[el.name] !== undefined && p[el.name] !== null) { el.value = p[el.name]; } });
  $('pageSub').textContent = 'Update P-' + p.id + ' - ' + p.first_name + ' ' + p.last_name;
  $('cancelLink').href = 'patient-view.html?id=' + p.id;
  form.addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('formErrors');
    const fd = new FormData(form); fd.append('action', 'update'); fd.append('id', p.id);
    const a = await postForm('api/patients.php', fd);
    if (a.ok) { window.location.href = 'patient-view.html?id=' + p.id + '&updated=1'; } else { showErrors(a.errors || [a.error]); window.scrollTo(0, 0); }
  });
})();
