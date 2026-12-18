<?php
// Patients. Actions: list, get, add, update, delete (archive), export, photo, doctor_options
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

function patient_form() {
    $d = array();
    foreach (array('first_name', 'last_name', 'date_of_birth', 'gender', 'phone', 'blood_group', 'email', 'address', 'department_id', 'emergency_contact', 'status', 'ward', 'notes', 'assigned_doctor_id') as $n) { $d[$n] = clean($n, $n === 'notes' ? 2000 : 200); }
    return $d;
}
function patient_errors($d) {
    $e = array();
    if ($d['first_name'] === '') { $e[] = 'First name is required.'; }
    if ($d['last_name'] === '') { $e[] = 'Last name is required.'; }
    if (!valid_date($d['date_of_birth'])) { $e[] = 'Enter a valid date of birth.'; }
    elseif ($d['date_of_birth'] > date('Y-m-d')) { $e[] = 'Date of birth cannot be in the future.'; }
    if (!in_array($d['gender'], array('Male', 'Female', 'Other'), true)) { $e[] = 'Choose a gender.'; }
    if (!valid_phone($d['phone'])) { $e[] = 'Phone number must be 7-20 characters: digits, spaces, + or - only.'; }
    if ($d['emergency_contact'] !== '' && !valid_phone($d['emergency_contact'])) { $e[] = 'Emergency contact must be 7-20 characters: digits, spaces, + or - only.'; }
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) { $e[] = 'Enter a valid email address or leave it empty.'; }
    if ($d['blood_group'] !== '' && !in_array($d['blood_group'], array('A+', 'A-', 'B+', 'B-', 'O+', 'O-', 'AB+', 'AB-'), true)) { $e[] = 'Choose a valid blood group.'; }
    if (!in_array($d['status'], array('Outpatient', 'Admitted', 'Follow-up', 'Discharged'), true)) { $e[] = 'Choose a patient status.'; }
    if ($d['department_id'] !== '' && !q_one('SELECT id FROM departments WHERE id = ? AND is_active = 1', 'i', array((int)$d['department_id']))) { $e[] = 'Choose a valid department.'; }
    if ($d['assigned_doctor_id'] !== '' && !q_one("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND u.status = 'Active' AND r.portal = 'doctor'", 'i', array((int)$d['assigned_doctor_id']))) { $e[] = 'Choose a valid doctor.'; }
    return $e;
}
function nz($v) { return $v === '' ? null : $v; }

function patients_filter() {
    list($scope, $t, $p) = patient_scope('p');
    $where = ' WHERE p.archived_at IS NULL' . $scope; $types = $t; $params = $p;
    if (($q = get_clean('q', 80)) !== '') {
        $where .= " AND (CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR p.phone LIKE ? OR CONCAT('P-', p.id) LIKE ?)";
        $types .= 'sss'; array_push($params, "%$q%", "%$q%", "%$q%");
    }
    if (in_array(get_clean('status', 20), array('Outpatient', 'Admitted', 'Follow-up', 'Discharged'), true)) { $where .= ' AND p.status = ?'; $types .= 's'; $params[] = get_clean('status', 20); }
    if ((int)($_GET['dept'] ?? 0) > 0) { $where .= ' AND p.department_id = ?'; $types .= 'i'; $params[] = (int)$_GET['dept']; }
    return array($where, $types, $params);
}
const PATIENT_SELECT = 'SELECT p.id, p.first_name, p.last_name, p.gender, p.phone, p.status, p.last_visit, dep.name AS department,
        TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) AS age FROM patients p LEFT JOIN departments dep ON dep.id = p.department_id';

switch ($action) {
case 'list':
    need_perm('patients.view');
    list($where, $types, $params) = patients_filter();
    $total = (int)q_val('SELECT COUNT(*) FROM patients p' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 8);
    $rows = q_all(PATIENT_SELECT . $where . ' ORDER BY p.id DESC LIMIT 8 OFFSET ' . (int)$offset, $types, $params);
    json_out(array('ok' => true, 'patients' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'offset' => $offset));

case 'get':
    need_perm('patients.view');
    $p = patient_or_fail($_GET['id'] ?? 0);
    $p = q_one('SELECT p.*, dep.name AS department, TIMESTAMPDIFF(YEAR, p.date_of_birth, CURDATE()) AS age, ad.full_name AS assigned_doctor, cb.full_name AS created_by_name
                FROM patients p LEFT JOIN departments dep ON dep.id = p.department_id
                LEFT JOIN users ad ON ad.id = p.assigned_doctor_id LEFT JOIN users cb ON cb.id = p.created_by WHERE p.id = ?', 'i', array($p['id']));
    $p['has_photo'] = $p['photo_name'] !== null; unset($p['photo_name']);
    $p['appointments'] = has_perm('appointments.view') ? q_all(
        'SELECT a.appointment_date, a.appointment_time, a.status, d.name AS doctor FROM appointments a JOIN doctors d ON d.id = a.doctor_id
         WHERE a.patient_id = ?' . (has_perm('appointments.view_all') ? '' : ' AND d.user_id = ' . (int)me()['id']) . ' ORDER BY a.appointment_date DESC, a.appointment_time DESC', 'i', array($p['id'])) : array();
    json_out(array('ok' => true, 'patient' => $p));

case 'add':
    need_post(); $u = need_perm('patients.create');
    $d = patient_form();
    if ($u['portal'] === 'doctor') { $d['assigned_doctor_id'] = (string)$u['id']; }          // a doctor's own registrations stay visible to that doctor
    elseif (!has_perm('patients.view_all')) { $d['assigned_doctor_id'] = ''; }
    if ($d['department_id'] === '' && $u['department_id'] && !has_perm('patients.view_all')) { $d['department_id'] = (string)$u['department_id']; }
    $errors = patient_errors($d);
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    $id = q_exec('INSERT INTO patients (first_name, last_name, date_of_birth, gender, phone, blood_group, email, address, department_id, assigned_doctor_id,
                  emergency_contact, status, ward, notes, last_visit, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?)', 'ssssssssiissssi',
        array($d['first_name'], $d['last_name'], $d['date_of_birth'], $d['gender'], $d['phone'], nz($d['blood_group']), nz($d['email']), nz($d['address']),
              nz($d['department_id']) === null ? null : (int)$d['department_id'], nz($d['assigned_doctor_id']) === null ? null : (int)$d['assigned_doctor_id'],
              nz($d['emergency_contact']), $d['status'], nz($d['ward']), nz($d['notes']), $u['id']))['id'];
    audit('patient_created', 'patient', $id, $d['first_name'] . ' ' . $d['last_name']);
    json_out(array('ok' => true, 'id' => $id, 'message' => $d['first_name'] . ' ' . $d['last_name'] . ' was registered as P-' . $id . '.'));

case 'update':
    need_post(); need_perm('patients.edit');
    $old = patient_or_fail($_POST['id'] ?? 0);
    $d = patient_form();
    if (!has_perm('patients.view_all')) { $d['assigned_doctor_id'] = (string)($old['assigned_doctor_id'] ?? ''); }     // only wide-access staff reassign doctors
    $errors = patient_errors($d);
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    q_exec('UPDATE patients SET first_name=?, last_name=?, date_of_birth=?, gender=?, phone=?, blood_group=?, email=?, address=?, department_id=?, assigned_doctor_id=?,
            emergency_contact=?, status=?, ward=?, notes=?, last_visit=CURDATE() WHERE id=?', 'ssssssssiissssi',
        array($d['first_name'], $d['last_name'], $d['date_of_birth'], $d['gender'], $d['phone'], nz($d['blood_group']), nz($d['email']), nz($d['address']),
              nz($d['department_id']) === null ? null : (int)$d['department_id'], nz($d['assigned_doctor_id']) === null ? null : (int)$d['assigned_doctor_id'],
              nz($d['emergency_contact']), $d['status'], nz($d['ward']), nz($d['notes']), $old['id']));
    audit('patient_updated', 'patient', $old['id'], $d['first_name'] . ' ' . $d['last_name'] . ' (status ' . $d['status'] . ')');
    json_out(array('ok' => true, 'id' => (int)$old['id']));

case 'delete':                                             // archive: the record and its history are kept
    need_post(); need_perm('patients.delete');
    $p = patient_or_fail($_POST['id'] ?? 0);
    q_exec('UPDATE patients SET archived_at = NOW(), archived_by = ? WHERE id = ?', 'ii', array(me()['id'], $p['id']));
    audit('patient_archived', 'patient', $p['id'], $p['first_name'] . ' ' . $p['last_name']);
    json_out(array('ok' => true));

case 'export':
    need_perm('patients.export');
    list($where, $types, $params) = patients_filter();
    $rows = q_all(PATIENT_SELECT . $where . ' ORDER BY p.id DESC LIMIT 5000', $types, $params);
    audit('patients_exported', 'patient', null, count($rows) . ' rows');
    $out = array();
    foreach ($rows as $r) { $out[] = array('P-' . $r['id'], $r['first_name'] . ' ' . $r['last_name'], $r['age'], $r['gender'], $r['phone'], $r['department'], $r['status'], $r['last_visit']); }
    send_export(export_format(), 'Patient list', array('Patient ID', 'Name', 'Age', 'Gender', 'Phone', 'Department', 'Status', 'Last visit'), $out);

case 'photo':
    need_post(); need_perm('patients.edit');
    $p = patient_or_fail($_POST['id'] ?? 0);
    list($stored) = store_upload('photo', image_types(), 2097152, 'photos');
    q_exec('UPDATE patients SET photo_name = ? WHERE id = ?', 'si', array($stored, $p['id']));
    delete_stored_file('photos', $p['photo_name']);
    audit('patient_photo_changed', 'patient', $p['id']);
    json_out(array('ok' => true, 'message' => 'Photo saved.'));

case 'doctor_options':
    need_any_perm(array('patients.create', 'patients.edit'));
    json_out(array('ok' => true, 'doctors' => q_all("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.status = 'Active' AND r.portal = 'doctor' ORDER BY u.full_name")));
}
fail('Unknown action.', 400);
