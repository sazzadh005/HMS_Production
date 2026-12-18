<?php
// System settings. Actions: get, save
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? 'get');
need_perm('settings.manage');

$rules = array(   // key => array(label, min, max) ; text settings have max = 0
    'hospital_name' => array('Hospital name', 0, 0),
    'session_timeout_minutes' => array('Session timeout (minutes)', 5, 480),
    'max_failed_logins' => array('Failed logins before lock', 3, 20),
    'lockout_minutes' => array('Lock time (minutes)', 1, 1440),
    'registration_open' => array('Registration open', 0, 1),
    'upload_max_mb' => array('Upload limit (MB)', 1, 20),
    'currency_symbol' => array('Currency symbol', 0, 0),
    'invoice_due_days' => array('Days until an invoice is due', 0, 90),
    'reset_validity_hours' => array('Password reset approval is valid for (hours)', 1, 168),
);
if ($action === 'get') {
    $out = array();
    foreach ($rules as $k => $r) { $out[$k] = array('label' => $r[0], 'value' => setting($k)); }
    json_out(array('ok' => true, 'settings' => $out));
}
need_post();
$errors = array();
foreach ($rules as $k => $r) {
    $v = clean($k, 100);
    if ($k === 'hospital_name') { if (mb_strlen($v) < 3) { $errors[] = 'Enter the hospital name.'; } }
    elseif ($k === 'currency_symbol') { if (mb_strlen($v) < 1 || mb_strlen($v) > 5) { $errors[] = 'The currency symbol must be 1-5 characters.'; } }
    elseif (!ctype_digit($v) || (int)$v < $r[1] || (int)$v > $r[2]) { $errors[] = $r[0] . ' must be a number from ' . $r[1] . ' to ' . $r[2] . '.'; }
}
if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
foreach ($rules as $k => $r) {
    $v = clean($k, 100);
    if ($v !== setting($k)) {
        q_exec('UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = ?', 'sis', array($v, me()['id'], $k));
        audit('setting_changed', 'setting', $k, setting($k) . ' -> ' . $v);
    }
}
json_out(array('ok' => true, 'message' => 'Settings saved.'));
