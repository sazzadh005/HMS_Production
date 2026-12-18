<?php
// Additional access requests. Actions: options, create, mine, list (admin), decide (admin)
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

function request_rows($where, $types, $params, $limit_sql) {
    $rows = q_all("SELECT ar.id, ar.reason, ar.status, ar.created_at, ar.reviewed_at, ar.decision_reason, u.full_name, u.username, r.name AS role,
                          rv.full_name AS reviewer
                   FROM access_requests ar JOIN users u ON u.id = ar.user_id JOIN roles r ON r.id = u.role_id
                   LEFT JOIN users rv ON rv.id = ar.reviewed_by $where ORDER BY ar.id DESC $limit_sql", $types, $params);
    foreach ($rows as &$r) {
        $r['permissions'] = q_all('SELECT p.code, p.description FROM access_request_permissions x JOIN permissions p ON p.id = x.permission_id WHERE x.request_id = ? ORDER BY p.code', 'i', array($r['id']));
    }
    return $rows;
}

switch ($action) {
case 'options':
    $u = need_perm('access.request');
    $mods = array();
    $pending = array_column(q_all("SELECT p.code FROM access_request_permissions x JOIN access_requests ar ON ar.id = x.request_id JOIN permissions p ON p.id = x.permission_id WHERE ar.user_id = ? AND ar.status = 'Pending'", 'i', array($u['id'])), 'code');
    foreach (q_all('SELECT code, module, description FROM permissions WHERE requestable = 1 ORDER BY module, code') as $p) {
        if (isset($u['permissions'][$p['code']])) { continue; }          // already held
        $p['pending'] = in_array($p['code'], $pending, true);
        $mods[$p['module']][] = $p;
    }
    json_out(array('ok' => true, 'modules' => $mods));

case 'create':
    need_post(); $u = need_perm('access.request');
    $codes = isset($_POST['permissions']) && is_array($_POST['permissions']) ? array_values(array_unique(array_filter($_POST['permissions'], 'is_string'))) : array();
    $reason = clean('reason', 500);
    if (!$codes) { fail('Select at least one permission.'); }
    if (mb_strlen($reason) < 10) { fail('Explain why you need this access (at least 10 characters).'); }
    $rows = q_all('SELECT id, code FROM permissions WHERE requestable = 1 AND code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', str_repeat('s', count($codes)), $codes);
    if (count($rows) !== count($codes)) { fail('One of the selected permissions cannot be requested.', 403); }
    foreach ($rows as $p) {
        if (isset($u['permissions'][$p['code']])) { fail('You already have "' . $p['code'] . '".'); }
        if (q_val("SELECT COUNT(*) FROM access_request_permissions x JOIN access_requests ar ON ar.id = x.request_id WHERE ar.user_id = ? AND ar.status = 'Pending' AND x.permission_id = ?", 'ii', array($u['id'], $p['id']))) {
            fail('You already have a pending request for "' . $p['code'] . '".');
        }
    }
    $id = in_transaction(function () use ($u, $rows, $reason, $codes) {
        $r = q_exec('INSERT INTO access_requests (user_id, reason) VALUES (?, ?)', 'is', array($u['id'], $reason));
        foreach ($rows as $p) { q_exec('INSERT INTO access_request_permissions (request_id, permission_id) VALUES (?, ?)', 'ii', array($r['id'], $p['id'])); }
        audit('access_requested', 'access_request', $r['id'], implode(', ', $codes));
        notify_permission('access.review', 'access_request', 'New access request', $u['full_name'] . ' asked for ' . count($codes) . ' extra permission(s).', 'admin-access.html', $u['id']);
        return $r['id'];
    });
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Request sent. You will get access only after an administrator approves it.'));

case 'mine':
    $u = need_login();
    json_out(array('ok' => true, 'requests' => request_rows('WHERE ar.user_id = ?', 'i', array($u['id']), 'LIMIT 50')));

case 'list':
    need_perm('access.review');
    $status = get_clean('status', 10);
    $where = ' WHERE 1=1'; $types = ''; $params = array();
    if (in_array($status, array('Pending', 'Approved', 'Rejected'), true)) { $where .= ' AND ar.status = ?'; $types .= 's'; $params[] = $status; }
    if (($q = get_clean('q', 80)) !== '') { $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ?)'; $types .= 'ss'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $total = (int)q_val('SELECT COUNT(*) FROM access_requests ar JOIN users u ON u.id = ar.user_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    json_out(array('ok' => true, 'requests' => request_rows($where, $types, $params, 'LIMIT 10 OFFSET ' . (int)$offset), 'total' => $total, 'page' => $page, 'pages' => $pages));

case 'decide':
    need_post(); $me = need_perm('access.review');
    $req = q_one('SELECT * FROM access_requests WHERE id = ?', 'i', array((int)($_POST['id'] ?? 0)));
    if (!$req) { fail('Request not found.', 404); }
    if ((int)$req['user_id'] === (int)$me['id']) { audit('escalation_blocked', 'access_request', $req['id'], 'tried to decide own request'); fail('You cannot decide your own request.', 403); }
    if ($req['status'] !== 'Pending') { fail('This request was already decided.', 409); }
    $decision = $_POST['decision'] ?? '';
    $reason = clean('reason', 255);
    $codes = array_column(q_all('SELECT p.code FROM access_request_permissions x JOIN permissions p ON p.id = x.permission_id WHERE x.request_id = ?', 'i', array($req['id'])), 'code');
    if ($decision === 'approve') {
        if (!within_my_reach($codes)) { fail('You can only approve permissions that you hold yourself.', 403); }
        in_transaction(function () use ($req, $me, $reason, $codes) {
            q_exec("UPDATE access_requests SET status = 'Approved', reviewed_by = ?, reviewed_at = NOW(), decision_reason = ? WHERE id = ? AND status = 'Pending'", 'isi', array($me['id'], $reason ?: null, $req['id']));
            foreach (q_all('SELECT permission_id FROM access_request_permissions WHERE request_id = ?', 'i', array($req['id'])) as $p) {
                q_exec("REPLACE INTO user_permissions (user_id, permission_id, effect, granted_by, reason) VALUES (?, ?, 'grant', ?, ?)", 'iiis', array($req['user_id'], $p['permission_id'], $me['id'], 'Access request #' . $req['id']));
            }
            notify($req['user_id'], 'access_request', 'Access request approved', 'You now have: ' . implode(', ', $codes), 'profile.html');
            audit('access_approved', 'access_request', $req['id'], implode(', ', $codes));
        });
        json_out(array('ok' => true, 'message' => 'Approved. The permissions are active now.'));
    } elseif ($decision === 'reject') {
        if (mb_strlen($reason) < 5) { fail('Write a reason for the rejection (at least 5 characters).'); }
        in_transaction(function () use ($req, $me, $reason) {
            q_exec("UPDATE access_requests SET status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(), decision_reason = ? WHERE id = ? AND status = 'Pending'", 'isi', array($me['id'], $reason, $req['id']));
            notify($req['user_id'], 'access_request', 'Access request rejected', $reason, 'profile.html');
            audit('access_rejected', 'access_request', $req['id'], $reason);
        });
        json_out(array('ok' => true, 'message' => 'Request rejected.'));
    }
    fail('Unknown decision.');
}
fail('Unknown action.', 400);
