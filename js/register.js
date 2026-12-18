(async function () {
  const data = await bootPublic();
  if (data.logged_in) { window.location.href = 'index.html'; return; }
  const opts = await getJSON('api/registration-options.php');
  if (!opts.open) { showMessage('Registration requests are currently closed.', 'err'); $('registerForm').hidden = true; return; }
  const portals = {};
  opts.roles.forEach(function (r) { portals[r.id] = r.portal; $('role_id').insertAdjacentHTML('beforeend', '<option value="' + r.id + '">' + esc(r.name) + '</option>'); });
  opts.departments.forEach(function (d) { $('department_id').insertAdjacentHTML('beforeend', '<option value="' + d.id + '">' + esc(d.name) + '</option>'); });
  // role-specific information
  function adapt() {
    const portal = portals[$('role_id').value] || '';
    const doctor = portal === 'doctor';
    $('specWrap').hidden = !doctor; $('specialization').required = doctor;
    $('jobWrap').hidden = doctor; $('department_id').required = doctor;
    $('deptLabel').className = doctor ? 'req' : '';
    $('empLabel').textContent = doctor ? 'Professional (licence) ID' : 'Employee ID';
    $('employee_id').required = true;
  }
  $('role_id').addEventListener('change', adapt); adapt();
  $('registerForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('formErrors');
    const btn = e.target.querySelector('button[type=submit]'); btn.disabled = true;
    const answer = await postForm('api/register.php', new FormData(e.target));
    btn.disabled = false;
    if (answer.ok) {
      $('formErrors').innerHTML = ''; e.target.hidden = true;
      showMessage('Your request was submitted and is PENDING. An administrator will review it. You will be able to sign in after approval.', 'ok');
      return;
    }
    showErrors(answer.errors || [answer.error], 'formErrors');
    window.scrollTo(0, 0);
  });
})();
