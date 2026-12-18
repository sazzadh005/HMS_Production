(async function () {
  if (!await boot(['settings.manage'])) { return; }
  const d = await getJSON('api/settings.php?action=get');
  const hints = { session_timeout_minutes: 'Idle time before a user is signed out (5-480).', max_failed_logins: 'Wrong passwords before the account is locked (3-20).', lockout_minutes: 'How long the lock lasts (1-1440).', upload_max_mb: 'Largest allowed upload (1-20). The server limit in php.ini also applies.', currency_symbol: 'Shown before every amount, for example \u09F3 or BDT.', invoice_due_days: 'Default number of days until a new invoice is due (0-90).', reset_validity_hours: 'How long an approved password reset can be used (1-168).' };
  $('settingsFields').innerHTML = Object.keys(d.settings).map(function (k) {
    const s = d.settings[k];
    const input = k === 'registration_open' ? '<select id="s_' + k + '" name="' + k + '"><option value="1"' + (s.value === '1' ? ' selected' : '') + '>Open - anyone can request an account</option><option value="0"' + (s.value === '0' ? ' selected' : '') + '>Closed</option></select>'
      : '<input id="s_' + k + '" name="' + k + '" value="' + esc(s.value) + '"' + (k === 'hospital_name' ? ' maxlength="100"' : ' inputmode="numeric"') + ' required>';
    return '<div class="field"><label for="s_' + k + '">' + esc(s.label) + '</label>' + input + (hints[k] ? '<span class="hint">' + hints[k] + '</span>' : '') + '</div>';
  }).join('');
  $('settingsForm').addEventListener('submit', async function (e) {
    e.preventDefault(); clearMessage('formErrors');
    const fd = new FormData(e.target); fd.append('action', 'save');
    const a = await postForm('api/settings.php', fd);
    if (a.ok) { toast(a.message); await loadMe(); buildLayout(); } else { showErrors(a.errors || [a.error]); }
  });
})();
