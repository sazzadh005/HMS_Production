<?php
// Sign in with username OR email + password.
require __DIR__ . '/bootstrap.php';
need_post();

$login = strtolower(clean('login', 120));
$password = $_POST['password'] ?? '';
if ($login === '' || $password === '') { fail('Enter your username (or email) and password.'); }
$generic = 'Incorrect username/email or password.';

$u = q_one('SELECT * FROM users WHERE username = ? OR email = ?', 'ss', array($login, $login));
if (!$u) {
    password_hash($password, PASSWORD_DEFAULT);                  // same effort as a real check (no timing hints)
    audit('login_failed', 'user', null, 'unknown login: ' . mb_substr($login, 0, 60), null);
    fail($generic, 401);
}

$max_fail = max(1, (int)setting('max_failed_logins', 5));
$lock_min = max(1, (int)setting('lockout_minutes', 15));
$left = q_val('SELECT TIMESTAMPDIFF(MINUTE, NOW(), locked_until) + 1 FROM users WHERE id = ? AND locked_until > NOW()', 'i', array($u['id']));
if ($left) {
    audit('login_blocked', 'user', $u['id'], 'account is temporarily locked', $u['id']);
    fail('Too many failed attempts. Try again in ' . $left . ' minute(s).', 429);
}

if (!password_verify($password, $u['password_hash'])) {
    q_exec('UPDATE users SET failed_attempts = failed_attempts + 1,
                   locked_until = IF(failed_attempts >= ?, NOW() + INTERVAL ? MINUTE, locked_until),
                   failed_attempts = IF(failed_attempts >= ?, 0, failed_attempts) WHERE id = ?',
           'iiii', array($max_fail, $lock_min, $max_fail, $u['id']));
    audit('login_failed', 'user', $u['id'], 'wrong password', $u['id']);
    fail($generic, 401);
}

// Correct password - now check the account status
$messages = array(
    'Pending'     => 'Your registration is waiting for administrator approval. You will be able to sign in after it is approved.',
    'Rejected'    => 'Your registration request was rejected. Please contact the hospital administration.',
    'Suspended'   => 'Your account is suspended. Please contact the hospital administration.',
    'Deactivated' => 'Your account is deactivated. Please contact the hospital administration.',
);
if ($u['status'] === 'Deleted') { audit('login_denied', 'user', $u['id'], 'deleted account', $u['id']); fail($generic, 401); }
if ($u['status'] !== 'Active') {
    audit('login_denied', 'user', $u['id'], 'status ' . $u['status'], $u['id']);
    fail($messages[$u['status']] ?? $generic, 403, array('code' => 'status_' . strtolower($u['status'])));
}

session_regenerate_id(true);                                     // new session id after login
$_SESSION['uid'] = (int)$u['id'];
$_SESSION['last_active'] = time();
q_exec('INSERT INTO user_sessions (user_id, session_hash, ip_address, user_agent, last_seen) VALUES (?, ?, ?, ?, NOW())',
       'isss', array($u['id'], hash('sha256', session_id()), client_ip(), mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)));
q_exec('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login = NOW() WHERE id = ?', 'i', array($u['id']));
unset($_SESSION['csrf']);                                        // fresh CSRF token for the new session
audit('login', 'user', $u['id'], null, $u['id']);
json_out(array('ok' => true, 'csrf' => csrf_token()));
