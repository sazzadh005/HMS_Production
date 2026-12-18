<?php
// Forgot password, approved by an administrator.
//   request  (public)  the person proves who they are (login + registered phone + employee ID) and gets a one-time REQUEST CODE
//   status   (public)  the person checks the request with the code
//   complete (public)  once an administrator APPROVED the request, the code lets the person choose a new password (once, within the time limit)
//   list / decide      administrators (password_resets.review)
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

function new_code() {                                         // 20 random hex characters, shown as AAAAA-BBBBB-CCCCC-DDDDD
    return strtoupper(implode('-', str_split(bin2hex(random_bytes(10)), 5)));
}
function code_hash($code) { return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code))); }
function digits($s) { return preg_replace('/\D/', '', (string)$s); }
function expire_old() { q_exec("UPDATE password_resets SET status = 'Expired' WHERE status = 'Approved' AND expires_at < NOW()"); }
function reset_by_code($code) {
    expire_old();
    return q_one('SELECT pr.*, u.full_name, u.username, u.status AS user_status FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.code_hash = ?', 's', array(code_hash($code)));
}

switch ($action) {
case 'request':
    need_post();
    $login = strtolower(clean('login', 120)); $phone = clean('phone', 20); $emp = clean('employee_id', 40);
    if ($login === '' || $phone === '' || $emp === '') { fail('Fill in your username or email, your registered phone number and your employee / professional ID.'); }
    $code = new_code();                                       // the same kind of answer is given whether or not the details match
    $u = q_one('SELECT id, status, phone, employee_id FROM users WHERE username = ? OR email = ?', 'ss', array($login, $login));
    $match = $u && $u['status'] === 'Active' && strlen(digits($phone)) >= 7 && digits($u['phone']) === digits($phone) && $u['employee_id'] !== null && strcasecmp(trim($u['employee_id']), $emp) === 0;
    if (!$match) {
        audit('password_reset_unmatched', 'user', $u ? $u['id'] : null, 'details did not match for login ' . mb_substr($login, 0, 60), $u ? $u['id'] : null);
        json_out(array('ok' => true, 'code' => $code, 'message' => 'Your request was recorded. Keep the request code safe. If your details were correct, an administrator will review it.'));
    }
    if ((int)q_val("SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND status IN ('Pending','Approved')", 'i', array($u['id'])) > 0) {
        fail('You already have an open request. Use the request code you received earlier, or ask an administrator.');
    }
    if ((int)q_val('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND requested_at > NOW() - INTERVAL 24 HOUR', 'i', array($u['id'])) >= 3) {
        fail('Too many requests in 24 hours. Please contact the hospital administration.');
    }
    $id = q_exec('INSERT INTO password_resets (user_id, code_hash, requested_ip) VALUES (?, ?, ?)', 'iss', array($u['id'], code_hash($code), client_ip()))['id'];
    audit('password_reset_requested', 'password_reset', $id, null, $u['id']);
    notify_permission('password_resets.review', 'password_reset', 'Password reset request', 'A user asked for a password reset.', 'admin-resets.html', $u['id']);
    json_out(array('ok' => true, 'code' => $code, 'message' => 'Your request was recorded. Keep the request code safe. If your details were correct, an administrator will review it.'));

case 'status':
    need_post();
    $r = reset_by_code(clean('code', 40));
    if (!$r) { json_out(array('ok' => true, 'state' => 'unknown', 'message' => 'This request code was not recognised.')); }
    $msgs = array('Pending' => 'Your request is waiting for an administrator to review it.', 'Approved' => 'Approved. You can now choose a new password.', 'Rejected' => 'Your request was rejected.',
                  'Used' => 'This code was already used to change the password.', 'Expired' => 'The approval expired. Please send a new request.');
    json_out(array('ok' => true, 'state' => strtolower($r['status']), 'message' => $msgs[$r['status']], 'reason' => $r['status'] === 'Rejected' ? $r['decision_reason'] : null,
                   'expires_at' => $r['status'] === 'Approved' ? $r['expires_at'] : null));

case 'complete':
    need_post();
    $code = clean('code', 40); $pw = $_POST['new_password'] ?? ''; $confirm = $_POST['confirm_password'] ?? '';
    if ($e = password_error($pw)) { fail($e); }
    if ($pw !== $confirm) { fail('The two passwords do not match.'); }
    in_transaction(function () use ($code, $pw) {
        $r = q_one("SELECT pr.id, pr.user_id, pr.status, pr.expires_at, u.status AS user_status FROM password_resets pr JOIN users u ON u.id = pr.user_id
                    WHERE pr.code_hash = ? FOR UPDATE", 's', array(code_hash($code)));
        if (!$r) { fail('This request code was not recognised.'); }
        if ($r['status'] !== 'Approved' || strtotime($r['expires_at']) < time()) {
            if ($r['status'] === 'Approved') { q_exec("UPDATE password_resets SET status = 'Expired' WHERE id = ?", 'i', array($r['id'])); }
            fail($r['status'] === 'Pending' ? 'An administrator has not approved this request yet.' : 'This request cannot be used (it was rejected, used or has expired).');
        }
        if ($r['user_status'] !== 'Active') { fail('This account cannot change its password right now. Contact the administration.'); }
        q_exec('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', 'si', array(password_hash($pw, PASSWORD_DEFAULT), $r['user_id']));
        q_exec("UPDATE password_resets SET status = 'Used', used_at = NOW() WHERE id = ?", 'i', array($r['id']));
        revoke_user_sessions($r['user_id']);
        audit('password_reset_completed', 'password_reset', $r['id'], null, $r['user_id']);
        notify($r['user_id'], 'account', 'Password changed', 'Your password was changed using an approved reset request.');
    });
    json_out(array('ok' => true, 'message' => 'Your password was changed. You can sign in now.'));

case 'list':
    need_perm('password_resets.review');
    expire_old();
    $where = ' WHERE 1=1'; $types = ''; $params = array();
    if (in_array(get_clean('status', 10), array('Pending', 'Approved', 'Rejected', 'Used', 'Expired'), true)) { $where .= ' AND pr.status = ?'; $types .= 's'; $params[] = get_clean('status', 10); }
    if (($q = get_clean('q', 80)) !== '') { $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ?)'; $types .= 'ss'; $params[] = "%$q%"; $params[] = "%$q%"; }
    $total = (int)q_val('SELECT COUNT(*) FROM password_resets pr JOIN users u ON u.id = pr.user_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    $rows = q_all('SELECT pr.id, pr.status, pr.requested_at, pr.requested_ip, pr.reviewed_at, pr.decision_reason, pr.expires_at, pr.used_at, u.id AS user_id, u.full_name, u.username, u.email, r.name AS role, rv.full_name AS reviewer
                   FROM password_resets pr JOIN users u ON u.id = pr.user_id JOIN roles r ON r.id = u.role_id LEFT JOIN users rv ON rv.id = pr.reviewed_by' . $where . ' ORDER BY pr.id DESC LIMIT 10 OFFSET ' . (int)$offset, $types, $params);
    json_out(array('ok' => true, 'requests' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'valid_hours' => (int)setting('reset_validity_hours', 24)));

case 'decide':
    need_post(); $me = need_perm('password_resets.review');
    $req = q_one('SELECT * FROM password_resets WHERE id = ?', 'i', array((int)($_POST['id'] ?? 0)));
    if (!$req) { fail('Request not found.', 404); }
    if ((int)$req['user_id'] === (int)$me['id']) { audit('escalation_blocked', 'password_reset', $req['id'], 'tried to approve own password reset'); fail('You cannot decide your own password reset request. Ask another administrator.', 403); }
    if ($req['status'] !== 'Pending') { fail('This request was already decided.', 409); }
    $decision = $_POST['decision'] ?? ''; $reason = clean('reason', 255);
    if ($decision === 'approve') {
        $hours = max(1, (int)setting('reset_validity_hours', 24));
        q_exec("UPDATE password_resets SET status = 'Approved', reviewed_by = ?, reviewed_at = NOW(), decision_reason = ?, expires_at = NOW() + INTERVAL ? HOUR WHERE id = ? AND status = 'Pending'", 'isii', array($me['id'], $reason ?: null, $hours, $req['id']));
        notify($req['user_id'], 'account', 'Password reset approved', 'Use your request code to choose a new password within ' . $hours . ' hours.', 'forgot-password.html');
        audit('password_reset_approved', 'password_reset', $req['id'], 'valid for ' . $hours . ' hours');
        json_out(array('ok' => true, 'message' => 'Approved. The user can now set a new password with the request code (valid ' . $hours . ' hours).'));
    } elseif ($decision === 'reject') {
        if (mb_strlen($reason) < 5) { fail('Write a reason for the rejection (at least 5 characters).'); }
        q_exec("UPDATE password_resets SET status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(), decision_reason = ? WHERE id = ? AND status = 'Pending'", 'isi', array($me['id'], $reason, $req['id']));
        notify($req['user_id'], 'account', 'Password reset rejected', $reason, 'forgot-password.html');
        audit('password_reset_rejected', 'password_reset', $req['id'], $reason);
        json_out(array('ok' => true, 'message' => 'Request rejected.'));
    }
    fail('Unknown decision.');
}
fail('Unknown action.', 400);
