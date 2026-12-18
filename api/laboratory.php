<?php
// Laboratory / diagnostic requests. Actions: list, create, update, cancel
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

const LAB_SELECT = 'SELECT lr.id, lr.patient_id, lr.test_name, lr.priority, lr.status, lr.notes, lr.result_summary, lr.created_at, lr.updated_at,
        p.first_name, p.last_name, rb.full_name AS requested_by_name, lr.requested_by, at.full_name AS assigned_name,
        (SELECT COUNT(*) FROM patient_documents d WHERE d.lab_request_id = lr.id AND d.archived_at IS NULL) AS report_count
    FROM lab_requests lr JOIN patients p ON p.id = lr.patient_id JOIN users rb ON rb.id = lr.requested_by LEFT JOIN users at ON at.id = lr.assigned_to';
// laboratory.view_all: every request. Others: requests they ordered or requests of patients inside their scope.
function lab_scope() {
    if (has_perm('laboratory.view_all')) { return array('', '', array()); }
    list($cond, $t, $p) = patient_scope_cond('p');
    return array(' AND (lr.requested_by = ? OR ' . $cond . ')', 'i' . $t, array_merge(array(me()['id']), $p));
}
function lab_or_fail($id) {
    list($scope, $t, $p) = lab_scope();
    $r = q_one(LAB_SELECT . ' WHERE lr.id = ?' . $scope, 'i' . $t, array_merge(array((int)$id), $p));
    if (!$r) {
        if (q_one('SELECT id FROM lab_requests WHERE id = ?', 'i', array((int)$id))) { audit('access_denied', 'lab_request', $id, 'outside the user\'s scope'); fail('You do not have access to this request.', 403, array('code' => 'forbidden')); }
        fail('Request not found.', 404);
    }
    return $r;
}

switch ($action) {
case 'list':
    need_perm('laboratory.view');
    list($scope, $types, $params) = lab_scope();
    $where = ' WHERE 1=1' . $scope;
    if (in_array(get_clean('status', 15), array('Requested', 'In Progress', 'Completed', 'Cancelled'), true)) { $where .= ' AND lr.status = ?'; $types .= 's'; $params[] = get_clean('status', 15); }
    if (($q = get_clean('q', 80)) !== '') { $where .= " AND (CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR lr.test_name LIKE ? OR CONCAT('P-', p.id) LIKE ?)"; $types .= 'sss'; array_push($params, "%$q%", "%$q%", "%$q%"); }
    if ((int)($_GET['patient_id'] ?? 0) > 0) { $where .= ' AND lr.patient_id = ?'; $types .= 'i'; $params[] = (int)$_GET['patient_id']; }
    $total = (int)q_val('SELECT COUNT(*) FROM lab_requests lr JOIN patients p ON p.id = lr.patient_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    json_out(array('ok' => true, 'requests' => q_all(LAB_SELECT . $where . " ORDER BY FIELD(lr.status, 'Requested', 'In Progress', 'Completed', 'Cancelled'), lr.priority = 'Urgent' DESC, lr.id DESC LIMIT 10 OFFSET " . (int)$offset, $types, $params),
                   'total' => $total, 'page' => $page, 'pages' => $pages));

case 'create':
    need_post(); $u = need_perm('laboratory.create');
    $patient = patient_or_fail($_POST['patient_id'] ?? 0);
    $test = clean('test_name', 120); $prio = $_POST['priority'] ?? 'Routine';
    if (mb_strlen($test) < 2) { json_out(array('ok' => false, 'errors' => array('Enter the test name.'))); }
    if (!in_array($prio, array('Routine', 'Urgent'), true)) { $prio = 'Routine'; }
    $id = q_exec('INSERT INTO lab_requests (patient_id, requested_by, test_name, priority, notes) VALUES (?, ?, ?, ?, ?)', 'iisss', array($patient['id'], $u['id'], $test, $prio, clean('notes', 255) ?: null))['id'];
    audit('lab_requested', 'lab_request', $id, $test . ' for patient ' . $patient['id']);
    notify_permission('laboratory.edit', 'lab', ($prio === 'Urgent' ? 'URGENT ' : '') . 'New lab request', $test . ' for P-' . $patient['id'], 'laboratory.html', $u['id']);
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Request sent to the laboratory.'));

case 'update':                                             // laboratory staff: start, complete, cancel + result summary
    need_post(); $u = need_perm('laboratory.edit');
    $r = lab_or_fail($_POST['id'] ?? 0);
    $to = $_POST['status'] ?? '';
    $flow = array('Requested' => array('In Progress', 'Cancelled'), 'In Progress' => array('Completed', 'Cancelled', 'In Progress'));
    if (!isset($flow[$r['status']]) || !in_array($to, $flow[$r['status']], true)) { fail('A ' . $r['status'] . ' request cannot be changed to ' . $to . '.', 409); }
    $summary = clean('result_summary', 2000);
    if ($to === 'Completed' && $summary === '') { json_out(array('ok' => false, 'errors' => array('Enter a result summary before completing the request.'))); }
    q_exec('UPDATE lab_requests SET status = ?, assigned_to = ?, result_summary = COALESCE(NULLIF(?, \'\'), result_summary) WHERE id = ?', 'sisi', array($to, $u['id'], $summary, $r['id']));
    audit('lab_' . strtolower(str_replace(' ', '_', $to)), 'lab_request', $r['id'], $r['test_name']);
    if ($to === 'Completed') { notify($r['requested_by'], 'lab', 'Lab result ready', $r['test_name'] . ' for P-' . $r['patient_id'] . ' is completed.', 'laboratory.html'); }
    json_out(array('ok' => true, 'message' => 'Request updated.'));

case 'cancel':                                             // the person who ordered it may cancel while it is still waiting
    need_post(); $u = need_perm('laboratory.create');
    $r = lab_or_fail($_POST['id'] ?? 0);
    if ((int)$r['requested_by'] !== (int)$u['id'] || $r['status'] !== 'Requested') { fail('Only your own waiting requests can be cancelled.', 403); }
    q_exec("UPDATE lab_requests SET status = 'Cancelled' WHERE id = ?", 'i', array($r['id']));
    audit('lab_cancelled', 'lab_request', $r['id']);
    json_out(array('ok' => true));
}
fail('Unknown action.', 400);
