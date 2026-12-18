<?php
// EMERGENCY TOOL: set a new password for an account when nobody can sign in (for example the only administrator forgot the password).
// It works ONLY from the command line, never from a web browser.
//   XAMPP:  C:\xampp\php\php.exe tools\reset-admin-password.php admin "NewStrong@123"
//   WAMP:   C:\wamp64\bin\php\php8.x.x\php.exe tools\reset-admin-password.php admin "NewStrong@123"
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('This tool can only be run from the command line.'); }
require __DIR__ . '/../api/config.php';
if ($argc < 3) { exit("Usage: php reset-admin-password.php <username-or-email> <new-password>\n"); }
list(, $login, $password) = $argv;
if (strlen($password) < 8 || strlen($password) > 72 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) { exit("Password must be 8-72 characters with a letter and a number.\n"); }
mysqli_report(MYSQLI_REPORT_OFF);
$c = @mysqli_connect($db_host, $db_user, $db_pass, $db_name);
if (!$c) { exit("Cannot connect to the database. Check api/config.php and that MySQL is running.\n"); }
$login = strtolower($login);
$stmt = mysqli_prepare($c, 'SELECT id, status FROM users WHERE username = ? OR email = ?');
mysqli_stmt_bind_param($stmt, 'ss', $login, $login);
mysqli_stmt_execute($stmt);
$u = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$u) { exit("No such user.\n"); }
if ($u['status'] === 'Deleted') { exit("This account is deleted. Restore it from the portal first.\n"); }
$hash = password_hash($password, PASSWORD_DEFAULT);
$up = mysqli_prepare($c, "UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?");
mysqli_stmt_bind_param($up, 'si', $hash, $u['id']);
mysqli_stmt_execute($up);
mysqli_query($c, 'UPDATE user_sessions SET revoked = 1 WHERE user_id = ' . (int)$u['id']);
$a = mysqli_prepare($c, "INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, ip_address) VALUES (?, 'password_reset_cli', 'user', ?, 'Password set with the command line tool', 'cli')");
$uid = (string)$u['id'];
mysqli_stmt_bind_param($a, 'is', $u['id'], $uid);
mysqli_stmt_execute($a);
echo "Done. The password was changed and the account is unlocked. Account status: " . $u['status'] . ".\n";
