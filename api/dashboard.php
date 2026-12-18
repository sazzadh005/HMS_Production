<?php
// Dashboard numbers. Every block is added only if the user holds the matching permission.
require __DIR__ . '/bootstrap.php';
$u = need_perm('dashboard.view');
$out = array('ok' => true, 'portal' => $u['portal'], 'portal_name' => portal_name($u['portal']), 'hospital' => hospital_name(), 'stats' => array());
function add_stat(&$out, $label, $value, $note = '', $link = '', $display = null) { $out['stats'][] = array('label' => $label, 'value' => (int)$value, 'note' => $note, 'link' => $link, 'display' => $display); }

if (has_perm('users.view')) { add_stat($out, 'Active users', q_val("SELECT COUNT(*) FROM users WHERE status = 'Active'"), '', 'admin-users.html'); }
if (has_perm('users.approve') || has_perm('users.reject')) { add_stat($out, 'Pending registrations', q_val("SELECT COUNT(*) FROM users WHERE status = 'Pending'"), 'waiting for a decision', 'admin-users.html?tab=pending'); }
if (has_perm('access.review')) { add_stat($out, 'Access requests', q_val("SELECT COUNT(*) FROM access_requests WHERE status = 'Pending'"), 'pending', 'admin-access.html'); }
if (has_perm('patients.view')) {
    list($sc, $st, $sp) = patient_scope('p');
    add_stat($out, has_perm('patients.view_all') ? 'Patients' : 'My patients', q_val('SELECT COUNT(*) FROM patients p WHERE p.archived_at IS NULL' . $sc, $st, $sp), '', 'patients.html');
    $out['status_counts'] = array('Outpatient' => 0, 'Admitted' => 0, 'Follow-up' => 0, 'Discharged' => 0);
    foreach (q_all('SELECT p.status, COUNT(*) n FROM patients p WHERE p.archived_at IS NULL' . $sc . ' GROUP BY p.status', $st, $sp) as $r) { $out['status_counts'][$r['status']] = (int)$r['n']; }
}
if (has_perm('appointments.view')) {
    $own = has_perm('appointments.view_all') ? '' : ' AND d.user_id = ' . (int)$u['id'];
    $base = 'FROM appointments a JOIN doctors d ON d.id = a.doctor_id WHERE a.appointment_date = CURDATE()' . $own;
    add_stat($out, has_perm('appointments.view_all') ? 'Appointments today' : 'My appointments today', q_val('SELECT COUNT(*) ' . $base), q_val("SELECT COUNT(*) $base AND a.status IN ('Waiting','Checked-in')") . ' waiting', 'appointments.html');
    $out['upcoming'] = q_all('SELECT a.id, a.patient_id, a.appointment_date, a.appointment_time, a.status, p.first_name, p.last_name, d.name AS doctor
        FROM appointments a JOIN patients p ON p.id = a.patient_id JOIN doctors d ON d.id = a.doctor_id WHERE a.appointment_date >= CURDATE() AND a.status <> \'Cancelled\'' . $own . '
        ORDER BY a.appointment_date, a.appointment_time LIMIT 6');
}
if (has_perm('laboratory.view_all')) {
    add_stat($out, 'Lab: waiting', q_val("SELECT COUNT(*) FROM lab_requests WHERE status = 'Requested'"), '', 'laboratory.html');
    add_stat($out, 'Lab: in progress', q_val("SELECT COUNT(*) FROM lab_requests WHERE status = 'In Progress'"), '', 'laboratory.html');
    add_stat($out, 'Urgent requests', q_val("SELECT COUNT(*) FROM lab_requests WHERE priority = 'Urgent' AND status IN ('Requested','In Progress')"), '', 'laboratory.html');
} elseif (has_perm('laboratory.view')) {
    add_stat($out, 'My lab requests (open)', q_val("SELECT COUNT(*) FROM lab_requests WHERE requested_by = ? AND status IN ('Requested','In Progress')", 'i', array($u['id'])), '', 'laboratory.html');
}
if (has_perm('prescriptions.view') && !has_perm('prescriptions.view_all')) {
    add_stat($out, 'My prescriptions (30 days)', q_val('SELECT COUNT(*) FROM prescriptions WHERE doctor_user_id = ? AND created_at >= NOW() - INTERVAL 30 DAY', 'i', array($u['id'])), '', 'prescriptions.html');
}
if (has_perm('password_resets.review')) { add_stat($out, 'Password resets', q_val("SELECT COUNT(*) FROM password_resets WHERE status = 'Pending'"), 'pending', 'admin-resets.html'); }
if (has_perm('billing.view')) {
    list($bsc, $bst, $bsp) = array('', '', array());
    if (!has_perm('billing.view_all')) { list($bc, $bst, $bsp) = patient_scope_cond('p'); $bsc = ' AND ' . $bc; }
    $today = parse_money(q_val("SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay JOIN invoices i ON i.id = pay.invoice_id JOIN patients p ON p.id = i.patient_id WHERE pay.status = 'Completed' AND DATE(pay.received_at) = CURDATE()" . $bsc, $bst, $bsp));
    $due = parse_money(q_val("SELECT COALESCE(SUM(i.total_amount - i.paid_amount), 0) FROM invoices i JOIN patients p ON p.id = i.patient_id WHERE i.status IN ('Unpaid','Partially Paid')" . $bsc, $bst, $bsp));
    add_stat($out, 'Collected today', intdiv($today, 100), '', 'billing.html', currency_symbol() . ' ' . number_format($today / 100, 2));
    add_stat($out, 'Outstanding balance', intdiv($due, 100), 'unpaid invoices', 'billing.html', currency_symbol() . ' ' . number_format($due / 100, 2));
}
if (has_perm('departments.manage')) { add_stat($out, 'Departments', q_val('SELECT COUNT(*) FROM departments WHERE is_active = 1'), 'active', 'admin-departments.html'); }
if (has_perm('audit.view')) {
    $out['recent_activity'] = q_all('SELECT a.created_at, a.action, a.details, u.full_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 8');
}
json_out($out);
