<?php
// Appointments. Actions: list, doctors, save, status, delete, export
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

// the user may only touch appointments of their own unless they hold appointments.view_all
function appt_scope() {
    return has_perm('appointments.view_all') ? array('', '', array()) : array(' AND d.user_id = ?', 'i', array(me()['id']));
}
function appt_filter() {
    list($where, $types, $params) = appt_scope();
    $where = ' WHERE 1=1' . $where;
    if (($q = get_clean('q', 80)) !== '') { $where .= " AND (CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR CONCAT('P-', p.id) LIKE ?)"; $types .= 'ss'; array_push($params, "%$q%", "%$q%"); }
    if (valid_date(get_clean('from', 10))) { $where .= ' AND a.appointment_date >= ?'; $types .= 's'; $params[] = get_clean('from', 10); }
    if (valid_date(get_clean('to', 10))) { $where .= ' AND a.appointment_date <= ?'; $types .= 's'; $params[] = get_clean('to', 10); }
    if (in_array(get_clean('status', 15), array('Confirmed', 'Waiting', 'Checked-in', 'Completed', 'Cancelled'), true)) { $where .= ' AND a.status = ?'; $types .= 's'; $params[] = get_clean('status', 15); }
    if ((int)($_GET['doctor_id'] ?? 0) > 0) { $where .= ' AND a.doctor_id = ?'; $types .= 'i'; $params[] = (int)$_GET['doctor_id']; }
    return array($where, $types, $params);
}
const APPT_SELECT = 'SELECT a.id, a.patient_id, a.doctor_id, a.appointment_date, a.appointment_time, a.status, a.reason, a.checked_in_at,
        p.first_name, p.last_name, d.name AS doctor, dep.name AS department
    FROM appointments a JOIN patients p ON p.id = a.patient_id JOIN doctors d ON d.id = a.doctor_id LEFT JOIN departments dep ON dep.id = d.department_id';
function appt_or_fail($id) {
    $a = q_one('SELECT a.*, d.user_id AS doctor_user_id FROM appointments a JOIN doctors d ON d.id = a.doctor_id WHERE a.id = ?', 'i', array((int)$id));
    if (!$a) { fail('Appointment not found.', 404); }
    if (!has_perm('appointments.view_all') && (int)$a['doctor_user_id'] !== (int)me()['id']) {
        audit('access_denied', 'appointment', $a['id'], 'appointment of another doctor');
        fail('You do not have access to this appointment.', 403, array('code' => 'forbidden'));
    }
    return $a;
}

switch ($action) {
case 'list':
    need_perm('appointments.view');
    list($where, $types, $params) = appt_filter();
    $total = (int)q_val('SELECT COUNT(*) FROM appointments a JOIN patients p ON p.id = a.patient_id JOIN doctors d ON d.id = a.doctor_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    json_out(array('ok' => true, 'appointments' => q_all(APPT_SELECT . $where . ' ORDER BY a.appointment_date DESC, a.appointment_time DESC LIMIT 10 OFFSET ' . (int)$offset, $types, $params),
                   'total' => $total, 'page' => $page, 'pages' => $pages, 'offset' => $offset));

case 'doctors':
    need_any_perm(array('appointments.view', 'appointments.create', 'appointments.edit'));
    json_out(array('ok' => true, 'doctors' => q_all('SELECT d.id, d.user_id, d.name, d.specialization, dep.name AS department FROM doctors d LEFT JOIN departments dep ON dep.id = d.department_id ORDER BY d.name')));

case 'save':                                               // create (no id) or edit (id)
    need_post();
    $id = (int)($_POST['id'] ?? 0);
    need_perm($id ? 'appointments.edit' : 'appointments.create');
    $old = $id ? appt_or_fail($id) : null;
    $patient_id = (int)($_POST['patient_id'] ?? 0); $doctor_id = (int)($_POST['doctor_id'] ?? 0);
    $date = clean('appointment_date', 10); $time = clean('appointment_time', 5); $reason = clean('reason', 255);
    $errors = array();
    if (!valid_date($date)) { $errors[] = 'Choose a valid date.'; }
    elseif (!$id && $date < date('Y-m-d')) { $errors[] = 'The date cannot be in the past.'; }
    if (!valid_time($time)) { $errors[] = 'Choose a valid time.'; }
    if (!q_one('SELECT id FROM doctors WHERE id = ?', 'i', array($doctor_id))) { $errors[] = 'Choose a doctor.'; }
    if (!$errors && !has_perm('appointments.view_all') && (int)q_val('SELECT user_id FROM doctors WHERE id = ?', 'i', array($doctor_id)) !== (int)me()['id']) { $errors[] = 'You can only schedule your own appointments.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    patient_or_fail($patient_id);                           // the patient must exist and be visible to this user
    if (q_one("SELECT id FROM appointments WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ? AND status <> 'Cancelled' AND id <> ?", 'issi', array($doctor_id, $date, $time . ':00', $id))) {
        json_out(array('ok' => false, 'errors' => array('This doctor already has an appointment at that time.')));
    }
    if ($id) {
        q_exec('UPDATE appointments SET patient_id = ?, doctor_id = ?, appointment_date = ?, appointment_time = ?, reason = ? WHERE id = ?', 'iisssi', array($patient_id, $doctor_id, $date, $time, $reason ?: null, $id));
        audit('appointment_updated', 'appointment', $id, "$date $time");
    } else {
        $id = q_exec("INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, status, created_by) VALUES (?, ?, ?, ?, ?, 'Confirmed', ?)", 'iisssi', array($patient_id, $doctor_id, $date, $time, $reason ?: null, me()['id']))['id'];
        audit('appointment_created', 'appointment', $id, "patient $patient_id with doctor $doctor_id on $date $time");
        $du = q_val('SELECT user_id FROM doctors WHERE id = ?', 'i', array($doctor_id));
        if ($du) { notify($du, 'appointment', 'New appointment', "$date $time was booked with you.", 'appointments.html'); }
    }
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Appointment saved.'));

case 'status':                                             // checkin | complete | cancel
    need_post();
    $a = appt_or_fail($_POST['id'] ?? 0);
    $to = $_POST['to'] ?? '';
    if ($to === 'checkin') {
        need_perm('appointments.checkin');
        if (!in_array($a['status'], array('Confirmed', 'Waiting'), true)) { fail('Only confirmed or waiting appointments can be checked in.', 409); }
        q_exec("UPDATE appointments SET status = 'Checked-in', checked_in_at = NOW() WHERE id = ?", 'i', array($a['id']));
        if ($a['doctor_user_id']) { notify($a['doctor_user_id'], 'appointment', 'Patient checked in', 'Patient P-' . $a['patient_id'] . ' has arrived.', 'appointments.html'); }
    } elseif ($to === 'complete') {
        need_perm('appointments.edit');
        if (!in_array($a['status'], array('Confirmed', 'Waiting', 'Checked-in'), true)) { fail('This appointment cannot be completed.', 409); }
        q_exec("UPDATE appointments SET status = 'Completed' WHERE id = ?", 'i', array($a['id']));
    } elseif ($to === 'cancel') {
        need_perm('appointments.edit');
        if (in_array($a['status'], array('Completed', 'Cancelled'), true)) { fail('This appointment cannot be cancelled.', 409); }
        q_exec("UPDATE appointments SET status = 'Cancelled' WHERE id = ?", 'i', array($a['id']));
    } else { fail('Unknown action.'); }
    audit('appointment_' . $to, 'appointment', $a['id']);
    json_out(array('ok' => true));

case 'delete':
    need_post(); need_perm('appointments.delete');
    $a = appt_or_fail($_POST['id'] ?? 0);
    q_exec('DELETE FROM appointments WHERE id = ?', 'i', array($a['id']));
    audit('appointment_deleted', 'appointment', $a['id'], 'patient ' . $a['patient_id'] . ' ' . $a['appointment_date']);
    json_out(array('ok' => true));

case 'export':
    need_perm('appointments.export');
    list($where, $types, $params) = appt_filter();
    $rows = q_all(APPT_SELECT . $where . ' ORDER BY a.appointment_date DESC, a.appointment_time DESC LIMIT 5000', $types, $params);
    audit('appointments_exported', 'appointment', null, count($rows) . ' rows');
    $out = array();
    foreach ($rows as $r) { $out[] = array($r['id'], $r['appointment_date'], substr($r['appointment_time'], 0, 5), 'P-' . $r['patient_id'] . ' ' . $r['first_name'] . ' ' . $r['last_name'], $r['doctor'], $r['department'], $r['status'], $r['reason']); }
    send_export(export_format(), 'Appointments', array('ID', 'Date', 'Time', 'Patient', 'Doctor', 'Department', 'Status', 'Reason'), $out);
}
fail('Unknown action.', 400);
