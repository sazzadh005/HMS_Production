<?php
// Own profile. Actions: get, update, password, photo
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');
$u = need_perm('profile.view');

switch ($action) {
case 'get':
    $p = q_one('SELECT u.id, u.username, u.full_name, u.email, u.phone, u.employee_id, u.specialization, u.job_title, u.status, u.created_at, u.last_login,
                       r.name AS role, r.portal, d.name AS department, (u.photo_name IS NOT NULL) AS has_photo
                FROM users u JOIN roles r ON r.id = u.role_id LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = ?', 'i', array($u['id']));
    $p['has_photo'] = (bool)$p['has_photo'];
    $p['portal_name'] = portal_name($p['portal']);
    $p['can_edit'] = isset($u['permissions']['profile.edit']);
    json_out(array('ok' => true, 'profile' => $p, 'permissions' => array_keys($u['permissions'])));

case 'update':                                              // only name, phone and email: role/status/permissions can never be changed here
    need_post(); need_perm('profile.edit');
    $name = clean('full_name', 100); $phone = clean('phone', 20); $email = strtolower(clean('email', 120));
    $errors = array();
    if (mb_strlen($name) < 2) { $errors[] = 'Enter your full name.'; }
    if (!valid_phone($phone)) { $errors[] = 'Phone number must be 7-20 characters: digits, spaces, + or - only.'; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Enter a valid email address.'; }
    if (!$errors && q_one('SELECT id FROM users WHERE email = ? AND id <> ?', 'si', array($email, $u['id']))) { $errors[] = 'This email is used by another account.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    q_exec('UPDATE users SET full_name = ?, phone = ?, email = ? WHERE id = ?', 'sssi', array($name, $phone, $email, $u['id']));
    q_exec('UPDATE doctors SET name = ? WHERE user_id = ?', 'si', array($name, $u['id']));
    audit('profile_updated', 'user', $u['id']);
    json_out(array('ok' => true, 'message' => 'Profile saved.'));

case 'password':
    need_post(); need_perm('profile.edit');
    $cur = $_POST['current_password'] ?? ''; $new = $_POST['new_password'] ?? '';
    $hash = q_val('SELECT password_hash FROM users WHERE id = ?', 'i', array($u['id']));
    if (!password_verify($cur, $hash)) { audit('password_change_failed', 'user', $u['id']); fail('Your current password is wrong.'); }
    if ($e = password_error($new)) { fail($e); }
    if ($new !== ($_POST['confirm_password'] ?? '')) { fail('The two new passwords do not match.'); }
    q_exec('UPDATE users SET password_hash = ? WHERE id = ?', 'si', array(password_hash($new, PASSWORD_DEFAULT), $u['id']));
    q_exec('UPDATE user_sessions SET revoked = 1 WHERE user_id = ? AND session_hash <> ?', 'is', array($u['id'], hash('sha256', session_id())));
    audit('password_changed', 'user', $u['id']);
    json_out(array('ok' => true, 'message' => 'Password changed. Other devices were signed out.'));

case 'photo':
    need_post(); need_perm('profile.edit');
    list($stored, $mime, $size, $orig) = store_upload('photo', image_types(), 2097152, 'photos');
    $old = q_val('SELECT photo_name FROM users WHERE id = ?', 'i', array($u['id']));
    q_exec('UPDATE users SET photo_name = ? WHERE id = ?', 'si', array($stored, $u['id']));
    delete_stored_file('photos', $old);
    audit('profile_photo_changed', 'user', $u['id']);
    json_out(array('ok' => true, 'message' => 'Photo updated.'));
}
fail('Unknown action.', 400);
