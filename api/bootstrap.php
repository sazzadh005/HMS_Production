<?php
// ====================================================================
// bootstrap.php - loaded first by EVERY api file.
// Database, secure session, CSRF, central permission checks, audit log,
// notifications, patient-scope rules, safe uploads and exports.
// ====================================================================
require __DIR__ . '/config.php';
date_default_timezone_set('Asia/Dhaka');

if (!defined('RAW_OUTPUT')) {
    header('Content-Type: application/json; charset=utf-8');
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// ---------- Secure session ----------
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params(array(
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
));
session_name('SUNRISEHMS');
session_start();

// ---------- Errors become friendly JSON ----------
class ApiError extends Exception {
    public $status;
    public $extra;
    public function __construct($message, $status = 200, $extra = array()) {
        parent::__construct($message);
        $this->status = $status;
        $this->extra = $extra;
    }
}
function fail($message, $status = 200, $extra = array()) {
    throw new ApiError($message, $status, $extra);
}
function json_out($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
set_exception_handler(function ($e) {
    if ($e instanceof ApiError) {
        json_out(array_merge(array('ok' => false, 'error' => $e->getMessage()), $e->extra), $e->status);
    }
    error_log('HMS error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    json_out(array('ok' => false, 'error' => 'Server problem. Check that MySQL is running and the database is imported.'), 500);
});

// ---------- Database ----------
try {
    $conn = mysqli_connect($db_host, $db_user, $db_pass, $db_name);
} catch (Exception $e) {
    json_out(array('ok' => false, 'error' => 'Cannot connect to the database. Start MySQL, import database/hospital_db.sql and check api/config.php.'), 500);
}
mysqli_set_charset($conn, 'utf8mb4');

function q_exec($sql, $types = '', $params = array()) {      // INSERT / UPDATE / DELETE
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') { mysqli_stmt_bind_param($stmt, $types, ...$params); }
    mysqli_stmt_execute($stmt);
    $result = array('id' => mysqli_insert_id($conn), 'rows' => mysqli_stmt_affected_rows($stmt));
    mysqli_stmt_close($stmt);
    return $result;
}
function q_all($sql, $types = '', $params = array()) {       // SELECT many rows
    global $conn;
    $stmt = mysqli_prepare($conn, $sql);
    if ($types !== '') { mysqli_stmt_bind_param($stmt, $types, ...$params); }
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}
function q_one($sql, $types = '', $params = array()) {       // SELECT one row or null
    $rows = q_all($sql, $types, $params);
    return $rows ? $rows[0] : null;
}
function q_val($sql, $types = '', $params = array()) {       // SELECT one value or null
    $row = q_one($sql, $types, $params);
    return $row ? array_values($row)[0] : null;
}
function in_transaction($fn) {                               // all-or-nothing
    global $conn;
    mysqli_begin_transaction($conn);
    try {
        $result = $fn();
        mysqli_commit($conn);
        return $result;
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        throw $e;
    }
}

// ---------- Settings ----------
function setting($key, $default = '') {
    static $cache = null;
    if ($cache === null) {
        $cache = array();
        foreach (q_all('SELECT setting_key, setting_value FROM system_settings') as $r) {
            $cache[$r['setting_key']] = $r['setting_value'];
        }
    }
    return isset($cache[$key]) ? $cache[$key] : $default;
}
function hospital_name() { return setting('hospital_name', 'Sunrise General Hospital'); }

// ---------- Request helpers ----------
function client_ip() { return $_SERVER['REMOTE_ADDR'] ?? ''; }
function clean($key, $max = 255) {                            // trimmed text from the form
    $v = isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
    return mb_substr($v, 0, $max);
}
function get_clean($key, $max = 100) {
    $v = isset($_GET[$key]) && is_string($_GET[$key]) ? trim($_GET[$key]) : '';
    return mb_substr($v, 0, $max);
}
function csrf_token() {
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}
function ini_bytes($v) {                                       // '8M' -> 8388608
    $v = trim((string)$v); $n = (int)$v; $u = strtolower(substr($v, -1));
    return $u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n));
}
function need_post() {                                       // every change must be a POST with a valid CSRF token
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { fail('Use the form on the page.', 405); }
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_bytes(ini_get('post_max_size'))) { fail('The upload is larger than the server allows (see post_max_size in php.ini).'); }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        fail('Security check failed. Reload the page and try again.', 403, array('code' => 'csrf'));
    }
}
function page_number() { return max(1, (int)($_GET['page'] ?? 1)); }
function pager($total, $per_page = 10) {
    $pages = max(1, (int)ceil($total / $per_page));
    $page = min(page_number(), $pages);
    return array($page, $pages, ($page - 1) * $per_page);
}

// ---------- Validation ----------
function valid_phone($s) { return (bool)preg_match('/^[0-9+\-\s]{7,20}$/', $s); }
function valid_date($s) { $d = DateTime::createFromFormat('Y-m-d', $s); return $d && $d->format('Y-m-d') === $s; }
function valid_time($s) { return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s); }
function valid_username($s) { return (bool)preg_match('/^[A-Za-z0-9._-]{3,30}$/', $s); }
function password_error($pw) {
    if (strlen($pw) < 8 || strlen($pw) > 72 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        return 'Password must be 8-72 characters and contain a letter and a number.';
    }
    return null;
}

// ---------- Current user, session and permissions ----------
function end_session() {
    if (!empty($_SESSION['uid'])) {
        q_exec('UPDATE user_sessions SET revoked = 1 WHERE session_hash = ?', 's', array(hash('sha256', session_id())));
    }
    unset($_SESSION['uid'], $_SESSION['last_active'], $_SESSION['seen']);
    session_regenerate_id(true);
}
function revoke_user_sessions($user_id) {                    // force a user to sign in again
    q_exec('UPDATE user_sessions SET revoked = 1 WHERE user_id = ?', 'i', array($user_id));
}
function me() {
    static $loaded = false, $user = null;
    if ($loaded) { return $user; }
    $loaded = true;
    if (empty($_SESSION['uid'])) { return null; }
    $timeout = max(5, (int)setting('session_timeout_minutes', 30)) * 60;
    if (time() - (int)($_SESSION['last_active'] ?? 0) > $timeout) { end_session(); return null; }
    $u = q_one('SELECT u.*, r.code AS role_code, r.name AS role_name, r.portal, d.name AS department
                FROM users u JOIN roles r ON r.id = u.role_id LEFT JOIN departments d ON d.id = u.department_id
                WHERE u.id = ?', 'i', array($_SESSION['uid']));
    $session = q_one('SELECT id FROM user_sessions WHERE session_hash = ? AND user_id = ? AND revoked = 0',
                     'si', array(hash('sha256', session_id()), (int)$_SESSION['uid']));
    if (!$u || $u['status'] !== 'Active' || !$session) { end_session(); return null; }
    $_SESSION['last_active'] = time();
    if (time() - (int)($_SESSION['seen'] ?? 0) > 60) {
        q_exec('UPDATE user_sessions SET last_seen = NOW() WHERE id = ?', 'i', array($session['id']));
        $_SESSION['seen'] = time();
    }
    $u['permissions'] = effective_permissions($u['id'], $u['role_id']);
    $user = $u;
    return $u;
}
// role permissions + personal grants - personal denials   (the ONE place permissions are calculated)
function effective_permissions($user_id, $role_id) {
    $set = array();
    foreach (q_all('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', 'i', array($role_id)) as $r) {
        $set[$r['code']] = true;
    }
    foreach (q_all('SELECT p.code, up.effect FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?', 'i', array($user_id)) as $r) {
        if ($r['effect'] === 'grant') { $set[$r['code']] = true; } else { unset($set[$r['code']]); }
    }
    return $set;
}
function need_login() {
    $u = me();
    if (!$u) { json_out(array('ok' => false, 'error' => 'Please sign in.', 'code' => 'auth'), 401); }
    return $u;
}
function has_perm($code) {
    $u = me();
    return $u && isset($u['permissions'][$code]);
}
function need_perm($code) {                                  // backend permission check used by every endpoint
    $u = need_login();
    if (!isset($u['permissions'][$code])) {
        audit('permission_denied', 'permission', $code, $_SERVER['SCRIPT_NAME'] ?? '');
        json_out(array('ok' => false, 'error' => 'You do not have permission to do this.', 'code' => 'forbidden'), 403);
    }
    return $u;
}
function need_any_perm($codes) {
    $u = need_login();
    foreach ($codes as $c) { if (isset($u['permissions'][$c])) { return $u; } }
    audit('permission_denied', 'permission', implode('|', $codes), $_SERVER['SCRIPT_NAME'] ?? '');
    json_out(array('ok' => false, 'error' => 'You do not have permission to do this.', 'code' => 'forbidden'), 403);
}
function portal_name($portal) {
    $names = array('admin' => 'Admin Portal', 'doctor' => 'Doctor Portal', 'reception' => 'Receptionist Portal', 'lab' => 'Laboratory Portal', 'staff' => 'Staff Portal', 'billing' => 'Billing Portal');
    return $names[$portal] ?? 'Staff Portal';
}
// never let the last administrator be removed or locked out
function ensure_another_admin($except_user_id) {
    $n = q_val("SELECT COUNT(*) FROM users u JOIN role_permissions rp ON rp.role_id = u.role_id
                JOIN permissions p ON p.id = rp.permission_id AND p.code = 'rbac.manage'
                WHERE u.status = 'Active' AND u.id <> ?", 'i', array($except_user_id));
    if ((int)$n < 1) { fail('At least one active administrator must remain.', 409); }
}

// ---------- Audit log and notifications ----------
function audit($action, $entity_type = null, $entity_id = null, $details = null, $user_id = false) {
    $name = null;
    if ($user_id === false) { $u = me(); $user_id = $u ? $u['id'] : null; $name = $u ? $u['full_name'] : null; }
    elseif ($user_id) { $name = q_val('SELECT full_name FROM users WHERE id = ?', 'i', array($user_id)); }
    q_exec('INSERT INTO audit_logs (user_id, actor_name, action, entity_type, entity_id, details, user_agent, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
           'isssssss', array($user_id, $name, $action, $entity_type, $entity_id === null ? null : (string)$entity_id,
                             $details === null ? null : mb_substr($details, 0, 500), mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), client_ip()));
}
function notify($user_id, $type, $title, $message, $link = null) {
    q_exec('INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)', 'issss',
           array($user_id, $type, mb_substr($title, 0, 120), mb_substr($message, 0, 255), $link));
}
function users_with_permission($code) {
    $rows = q_all("SELECT u.id FROM users u WHERE u.status = 'Active' AND (
        EXISTS (SELECT 1 FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = u.id AND p.code = ? AND up.effect = 'grant')
        OR (EXISTS (SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = u.role_id AND p.code = ?)
            AND NOT EXISTS (SELECT 1 FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = u.id AND p.code = ? AND up.effect = 'deny')))",
        'sss', array($code, $code, $code));
    return array_column($rows, 'id');
}
function notify_permission($code, $type, $title, $message, $link = null, $except = 0) {
    foreach (users_with_permission($code) as $id) {
        if ((int)$id !== (int)$except) { notify($id, $type, $title, $message, $link); }
    }
}

// ---------- Which patients may the current user see? (enforced in SQL) ----------
// Everyone with patients.view_all sees all. Everyone else sees patients of their own department,
// patients assigned to them, patients with one of their appointments, and (laboratory staff) patients with lab requests.
function patient_scope_cond($alias = 'p') {          // condition WITHOUT a leading AND
    $u = me();
    if (has_perm('patients.view_all')) { return array('1=1', '', array()); }
    $sql = "($alias.department_id = ? OR $alias.assigned_doctor_id = ?
             OR EXISTS (SELECT 1 FROM appointments sa JOIN doctors sd ON sd.id = sa.doctor_id WHERE sa.patient_id = $alias.id AND sd.user_id = ?)";
    if (has_perm('laboratory.view_all')) {
        $sql .= " OR EXISTS (SELECT 1 FROM lab_requests sl WHERE sl.patient_id = $alias.id)";
    }
    return array($sql . ')', 'iii', array($u['department_id'], $u['id'], $u['id']));
}
function patient_scope($alias = 'p') {               // same condition, starting with AND
    list($cond, $types, $params) = patient_scope_cond($alias);
    return array(' AND ' . $cond, $types, $params);
}
// Load a patient the current user is allowed to see, otherwise stop with 403/404.
function patient_or_fail($id) {
    $id = (int)$id;
    $exists = q_one('SELECT id FROM patients WHERE id = ? AND archived_at IS NULL', 'i', array($id));
    if (!$exists) { fail('Patient not found.', 404); }
    list($sql, $types, $params) = patient_scope('p');
    $p = q_one('SELECT p.* FROM patients p WHERE p.id = ? AND p.archived_at IS NULL' . $sql, 'i' . $types, array_merge(array($id), $params));
    if (!$p) {
        audit('access_denied', 'patient', $id, 'outside the user\'s department/assignment');
        fail('You do not have access to this patient.', 403, array('code' => 'forbidden'));
    }
    return $p;
}

// ---------- Safe file uploads (stored OUTSIDE public use, random names) ----------
function storage_root() {
    global $storage_path;
    return rtrim($storage_path, '/\\');
}
function storage_dir($sub) {
    $dir = storage_root() . '/' . $sub;
    if (!is_dir($dir)) { mkdir($dir, 0755, true); }
    $guard = storage_root() . '/.htaccess';                   // blocks direct URLs when the folder is inside htdocs
    if (!file_exists($guard)) { file_put_contents($guard, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"); }
    return $dir;
}
// $allowed = array('pdf' => array('application/pdf'), ...)   returns array(stored_name, mime, size, original_name)
function store_upload($field, $allowed, $max_bytes, $sub) {
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) { fail('Choose a file to upload.'); }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) { fail($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE ? 'The file is larger than the server allows (see upload_max_filesize in php.ini).' : 'The upload failed. Try again.'); }
    if ($f['size'] <= 0 || $f['size'] > $max_bytes) { fail('The file must be smaller than ' . round($max_bytes / 1048576, 1) . ' MB.'); }
    if (!is_uploaded_file($f['tmp_name'])) { fail('Invalid upload.'); }
    $original = preg_replace('/[^\p{L}\p{N}._ -]/u', '_', basename($f['name']));
    $original = mb_substr($original, 0, 150);
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) { fail('This file type is not allowed. Allowed: ' . implode(', ', array_keys($allowed)) . '.'); }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!in_array($mime, $allowed[$ext], true)) { fail('The file content does not match its type.'); }
    if (strpos($mime, 'image/') === 0 && @getimagesize($f['tmp_name']) === false) { fail('The image file is damaged.'); }
    $stored = bin2hex(random_bytes(16));                        // random name, no extension
    $path = storage_dir($sub) . '/' . $stored;
    if (!move_uploaded_file($f['tmp_name'], $path)) { fail('Could not save the file.', 500); }
    chmod($path, 0640);
    return array($stored, $mime, (int)$f['size'], $original);
}
function upload_limit_bytes() { return max(1, (int)setting('upload_max_mb', 5)) * 1048576; }
function image_types() { return array('jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'), 'png' => array('image/png')); }
function document_types() {
    return array('pdf' => array('application/pdf'), 'jpg' => array('image/jpeg'), 'jpeg' => array('image/jpeg'), 'png' => array('image/png'),
                 'doc' => array('application/msword', 'application/x-ole-storage', 'application/CDFV2'),
                 'docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'));
}
function delete_stored_file($sub, $stored) {
    $path = storage_root() . '/' . $sub . '/' . $stored;
    if ($stored && preg_match('/^[a-f0-9]{32}$/', $stored) && is_file($path)) { unlink($path); }
}
function serve_file($sub, $stored, $mime, $download_name, $inline) {
    $path = storage_root() . '/' . $sub . '/' . $stored;
    if (!preg_match('/^[a-f0-9]{32}$/', $stored) || !is_file($path)) { fail('File not found.', 404); }
    header_remove('Content-Type');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $download_name);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
    readfile($path);
    exit;
}

// ---------- CSV / Excel-compatible export ----------
function export_cell($v) {                                   // stops spreadsheet formula injection
    $v = (string)$v;
    if (preg_match('/^[=@\t\r]|^[+\-][^0-9 .\-]/', $v)) { $v = "'" . $v; }
    return $v;
}
function send_export($format, $title, $headers, $rows) {
    $u = me();
    $base = preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) . '-' . date('Ymd-His');
    $meta1 = hospital_name() . ' - ' . $title;
    $meta2 = 'Generated ' . date('d M Y H:i') . ' by ' . ($u ? $u['full_name'] : 'system');
    header_remove('Content-Type');
    if ($format === 'xls') {
        header('Content-Type: application/vnd.ms-excel; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $base . '.xls"');
        echo '<html><head><meta charset="utf-8"></head><body><table border="1">';
        echo '<tr><td colspan="' . count($headers) . '"><b>' . htmlspecialchars($meta1) . '</b></td></tr>';
        echo '<tr><td colspan="' . count($headers) . '">' . htmlspecialchars($meta2) . '</td></tr>';
        echo '<tr>' . implode('', array_map(function ($h) { return '<th>' . htmlspecialchars($h) . '</th>'; }, $headers)) . '</tr>';
        foreach ($rows as $r) {
            echo '<tr>' . implode('', array_map(function ($c) { return '<td style="mso-number-format:\'@\'">' . htmlspecialchars(export_cell($c)) . '</td>'; }, $r)) . '</tr>';
        }
        echo '</table></body></html>';
    } else {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $base . '.csv"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, array($meta1), ',', '"', '');
        fputcsv($out, array($meta2), ',', '"', '');
        fputcsv($out, $headers, ',', '"', '');
        foreach ($rows as $r) { fputcsv($out, array_map('export_cell', $r), ',', '"', ''); }
        fclose($out);
    }
    exit;
}
function export_format() { return get_clean('format', 5) === 'xls' ? 'xls' : 'csv'; }

// ---------- Privilege-escalation safeguards ----------
// An administrator can only hand out permissions that he or she holds personally.
function role_perm_codes($role_id) {
    return array_column(q_all('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', 'i', array($role_id)), 'code');
}
function within_my_reach($codes) {
    $u = me();
    foreach ($codes as $c) { if (!isset($u['permissions'][$c])) { return false; } }
    return true;
}
function need_role_in_reach($role_id) {
    if (!within_my_reach(role_perm_codes($role_id))) {
        audit('escalation_blocked', 'role', $role_id, 'tried to assign a role with permissions the user does not hold');
        fail('You cannot assign a role that has more permissions than you have yourself.', 403);
    }
}
// A doctor login needs a row in "doctors" so appointments can be booked for it.
function ensure_doctor_row($user_id) {
    if (q_one('SELECT id FROM doctors WHERE user_id = ?', 'i', array($user_id))) { return; }
    $u = q_one('SELECT full_name, specialization, department_id FROM users WHERE id = ?', 'i', array($user_id));
    q_exec('INSERT INTO doctors (user_id, name, specialization, department_id) VALUES (?, ?, ?, ?)', 'issi',
           array($user_id, $u['full_name'], $u['specialization'] ?: 'General Practitioner', $u['department_id']));
}

// ---------- Money: all calculations use whole cents (no floating point errors) ----------
function parse_money($text) {                                 // "1250.50" -> 125050 ; returns null if it is not a valid amount
    $text = trim((string)$text);
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $text)) { return null; }
    $parts = explode('.', $text);
    return (int)$parts[0] * 100 + (isset($parts[1]) ? (int)str_pad($parts[1], 2, '0') : 0);
}
function cents_to_str($cents) { return sprintf('%d.%02d', intdiv((int)$cents, 100), abs((int)$cents) % 100); }
function currency_symbol() { return setting('currency_symbol', '৳'); }
