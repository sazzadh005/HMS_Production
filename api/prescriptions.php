<?php
// Prescriptions. Actions: list, get, save, delete
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

// prescriptions.view_all sees everything; everyone else sees prescriptions of patients inside their own patient scope
function rx_scope() {
    if (has_perm('prescriptions.view_all')) { return array('', '', array()); }
    return patient_scope('p');
}
const RX_SELECT = 'SELECT rx.id, rx.patient_id, rx.diagnosis, rx.medications, rx.instructions, rx.created_at, rx.updated_at, rx.doctor_user_id,
        p.first_name, p.last_name, u.full_name AS doctor, u.employee_id AS doctor_licence
    FROM prescriptions rx JOIN patients p ON p.id = rx.patient_id JOIN users u ON u.id = rx.doctor_user_id';
function rx_or_fail($id) {
    list($scope, $t, $p) = rx_scope();
    $rx = q_one(RX_SELECT . ' WHERE rx.id = ?' . $scope, 'i' . $t, array_merge(array((int)$id), $p));
    if (!$rx) {
        if (q_one('SELECT id FROM prescriptions WHERE id = ?', 'i', array((int)$id))) { audit('access_denied', 'prescription', $id, 'outside the user\'s scope'); fail('You do not have access to this prescription.', 403, array('code' => 'forbidden')); }
        fail('Prescription not found.', 404);
    }
    return $rx;
}
function rx_can_change($rx, $perm) {                       // own prescriptions only, unless prescriptions.edit_all
    return has_perm($perm) && ((int)$rx['doctor_user_id'] === (int)me()['id'] || has_perm('prescriptions.edit_all'));
}

switch ($action) {
case 'list':
    need_perm('prescriptions.view');
    list($scope, $types, $params) = rx_scope();
    $where = ' WHERE 1=1' . $scope;
    if (($q = get_clean('q', 80)) !== '') { $where .= " AND (CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR rx.diagnosis LIKE ? OR CONCAT('P-', p.id) LIKE ?)"; $types .= 'sss'; array_push($params, "%$q%", "%$q%", "%$q%"); }
    if ((int)($_GET['patient_id'] ?? 0) > 0) { $where .= ' AND rx.patient_id = ?'; $types .= 'i'; $params[] = (int)$_GET['patient_id']; }
    $total = (int)q_val('SELECT COUNT(*) FROM prescriptions rx JOIN patients p ON p.id = rx.patient_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    json_out(array('ok' => true, 'prescriptions' => q_all(RX_SELECT . $where . ' ORDER BY rx.id DESC LIMIT 10 OFFSET ' . (int)$offset, $types, $params), 'total' => $total, 'page' => $page, 'pages' => $pages));

case 'get':
    need_perm('prescriptions.view');
    $rx = rx_or_fail($_GET['id'] ?? 0);
    $rx['hospital'] = hospital_name();
    $rx['can_edit'] = rx_can_change($rx, 'prescriptions.edit');
    json_out(array('ok' => true, 'prescription' => $rx));

case 'save':
    need_post();
    $id = (int)($_POST['id'] ?? 0);
    need_perm($id ? 'prescriptions.edit' : 'prescriptions.create');
    $diagnosis = clean('diagnosis', 255); $meds = clean('medications', 3000); $instr = clean('instructions', 2000);
    $errors = array();
    if ($diagnosis === '') { $errors[] = 'Enter the diagnosis.'; }
    if ($meds === '') { $errors[] = 'Enter the medications.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    if ($id) {
        $rx = rx_or_fail($id);
        if (!rx_can_change($rx, 'prescriptions.edit')) { audit('access_denied', 'prescription', $id, 'edit of another doctor\'s prescription'); fail('You can only edit your own prescriptions.', 403); }
        q_exec('UPDATE prescriptions SET diagnosis = ?, medications = ?, instructions = ? WHERE id = ?', 'sssi', array($diagnosis, $meds, $instr ?: null, $id));
        audit('prescription_updated', 'prescription', $id, 'patient ' . $rx['patient_id']);
    } else {
        $patient = patient_or_fail($_POST['patient_id'] ?? 0);
        $id = q_exec('INSERT INTO prescriptions (patient_id, doctor_user_id, diagnosis, medications, instructions) VALUES (?, ?, ?, ?, ?)', 'iisss', array($patient['id'], me()['id'], $diagnosis, $meds, $instr ?: null))['id'];
        audit('prescription_created', 'prescription', $id, 'patient ' . $patient['id']);
    }
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Prescription saved.'));

case 'delete':
    need_post(); need_perm('prescriptions.delete');
    $rx = rx_or_fail($_POST['id'] ?? 0);
    if (!rx_can_change($rx, 'prescriptions.delete')) { audit('access_denied', 'prescription', $rx['id'], 'delete of another doctor\'s prescription'); fail('You can only delete your own prescriptions.', 403); }
    q_exec('DELETE FROM prescriptions WHERE id = ?', 'i', array($rx['id']));
    audit('prescription_deleted', 'prescription', $rx['id'], 'patient ' . $rx['patient_id']);
    json_out(array('ok' => true));
}
fail('Unknown action.', 400);
