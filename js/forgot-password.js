(async function () {
  const data = await bootPublic();
  if (data.logged_in) { window.location.href = 'index.html'; return; }
  let currentCode = '';
  $('requestForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('formErrors');
    const btn = e.target.querySelector('button'); btn.disabled = true;
    const fd = new FormData(e.target); fd.append('action', 'request');
    const a = await postForm('api/password-reset.php', fd);
    btn.disabled = false;
    if (!a.ok) { showErrors([a.error || (a.errors || []).join(' ')]); return; }
    e.target.reset();
    $('codeResult').hidden = false; $('codeMsg').textContent = a.message; $('codeBox').textContent = a.code; $('code').value = a.code;
  });
  $('codeForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('statusBox').innerHTML = ''; $('newPwForm').hidden = true;
    currentCode = $('code').value.trim();
    const a = await postForm('api/password-reset.php', { action: 'status', code: currentCode });
    if (!a.ok) { $('statusBox').innerHTML = '<div class="alert err">' + esc(a.error) + '</div>'; return; }
    const type = a.state === 'approved' ? 'ok' : (a.state === 'pending' ? 'info' : 'err');
    $('statusBox').innerHTML = '<div class="alert ' + type + '">' + esc(a.message) + (a.reason ? ' Reason: ' + esc(a.reason) : '') + (a.expires_at ? '<br><span class="small">Valid until ' + esc(formatDateTime(a.expires_at)) + '</span>' : '') + '</div>';
    $('newPwForm').hidden = a.state !== 'approved';
  });
  $('newPwForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('pwErrors');
    const a = await postForm('api/password-reset.php', { action: 'complete', code: currentCode, new_password: $('new_password').value, confirm_password: $('confirm_password').value });
    if (!a.ok) { showErrors([a.error], 'pwErrors'); return; }
    e.target.hidden = true; $('statusBox').innerHTML = '<div class="alert ok">' + esc(a.message) + ' <a href="login.html">Sign in</a></div>';
  });
})();
