<?php
// Who is signed in? Also hands out the CSRF token used by every form.
require __DIR__ . '/bootstrap.php';

$out = array('ok' => true, 'logged_in' => false, 'csrf' => csrf_token(), 'hospital' => hospital_name(),
             'registration_open' => setting('registration_open', '1') === '1', 'currency' => currency_symbol());
$u = me();
if ($u) {
    $out['logged_in'] = true;
    $out['user'] = array('id' => (int)$u['id'], 'name' => $u['full_name'], 'username' => $u['username'], 'email' => $u['email'],
                         'role' => $u['role_name'], 'role_code' => $u['role_code'], 'portal' => $u['portal'],
                         'portal_name' => portal_name($u['portal']), 'department' => $u['department'],
                         'department_id' => $u['department_id'] === null ? null : (int)$u['department_id'],
                         'has_photo' => $u['photo_name'] !== null);
    $out['permissions'] = array_keys($u['permissions']);
    $out['unread'] = (int)q_val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', 'i', array($u['id']));
}
json_out($out);
