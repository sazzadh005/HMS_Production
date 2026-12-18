(async function () {
  const data = await bootPublic();
  if (data.logged_in) { window.location.href = 'index.html'; return; }
  const params = new URLSearchParams(window.location.search);
  if (params.get('registered')) { showMessage('Request submitted. You can sign in after an administrator approves it.', 'ok'); }
  if (params.get('signedout')) { showMessage('You have been signed out.', 'ok'); }
  if (params.get('expired')) { showMessage('Your session ended. Please sign in again.', 'info'); }
  if (!App.registrationOpen) { $('regLink').hidden = true; }
  $('loginForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const btn = e.target.querySelector('button'); btn.disabled = true;
    const answer = await postForm('api/login.php', new FormData(e.target));
    if (answer.ok) { window.location.href = 'index.html'; return; }
    btn.disabled = false;
    showMessage(answer.error, 'err');
  });
})();
