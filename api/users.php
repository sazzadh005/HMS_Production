<?php
// User management (administrators only). Actions: list, get, create, update, decide, status, reset_password, export
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

// ---- shared list filter ----
function users_filter($tab) {
    $tabs = array('active' => array('Active'), 'pending' => array('Pending'), 'rejected' => array('Rejected'),
                  'inactive' => array('Suspended', 'Deactivated'), 'deleted' => array('Deleted'));
    if (!isset($tabs[$tab])) { fail('Unknown list.'); }
    if ($tab === 'pending') { need_any_perm(array('users.approve', 'users.reject')); } else { need_perm('users.view'); }
    $statuses = $tabs[$tab];
    $status = get_clean('status', 20);
    if ($status !== '' && in_array($status, $statuses, true)) { $statuses = array($status); }
    $where = ' WHERE u.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
    $types = str_repeat('s', count($statuses));
    $params = $statuses;
    if (($q = get_clean('q', 80)) !== '') {
        $like = '%' . $q . '%';
        $where .= ' AND (u.full_name LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR u.employee_id LIKE ?)';
        $types .= 'sssss'; array_push($params, $like, $like, $like, $like, $like);
    }
    if ((int)($_GET['role_id'] ?? 0) > 0) { $where .= ' AND u.role_id = ?'; $types .= 'i'; $params[] = (int)$_GET['role_id']; }
    if ((int)($_GET['department_id'] ?? 0) > 0) { $where .= ' AND u.department_id = ?'; $types .= 'i'; $params[] = (int)$_GET['department_id']; }
    $from = get_clean('from', 10); $to = get_clean('to', 10);
    if ($from !== '' && valid_date($from)) { $where .= ' AND DATE(u.created_at) >= ?'; $types .= 's'; $params[] = $from; }
    if ($to !== '' && valid_date($to)) { $where .= ' AND DATE(u.created_at) <= ?'; $types .= 's'; $params[] = $to; }
    return array($where, $types, $params);
}
const USER_SELECT = 'SELECT u.id, u.username, u.full_name, u.email, u.phone, u.status, u.status_reason, u.employee_id, u.specialization, u.job_title,
        u.created_at, u.decided_at, u.deleted_at, u.last_login, r.name AS role, r.id AS role_id, rr.name AS requested_role,
        d.name AS department, d.id AS department_id, du.full_name AS decided_by_name
    FROM users u JOIN roles r ON r.id = u.role_id JOIN roles rr ON rr.id = u.requested_role_id
    LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN users du ON du.id = u.decided_by';

function load_target($id) {
    $t = q_one(USER_SELECT . ' WHERE u.id = ?', 'i', array((int)$id));
    if (!$t) { fail('User not found.', 404); }
    return $t;
}
function need_not_self($id) {
    if ((int)$id === (int)me()['id']) { fail('You cannot do this to your own account.', 403); }
}
function target_is_admin($id) {
    return (bool)q_val("SELECT COUNT(*) FROM users u JOIN role_permissions rp ON rp.role_id = u.role_id JOIN permissions p ON p.id = rp.permission_id AND p.code = 'rbac.manage' WHERE u.id = ?", 'i', array($id));
}

switch ($action) {
case 'list':
    list($where, $types, $params) = users_filter(get_clean('tab', 12));
    $total = (int)q_val('SELECT COUNT(*) FROM users u' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    $rows = q_all(USER_SELECT . $where . ' ORDER BY u.created_at DESC, u.id DESC LIMIT 10 OFFSET ' . (int)$offset, $types, $params);
    json_out(array('ok' => true, 'users' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'offset' => $offset));

case 'roles':
    need_any_perm(array('users.view', 'users.approve', 'users.create', 'users.edit'));
    json_out(array('ok' => true, 'roles' => q_all('SELECT id, name, portal FROM roles ORDER BY id')));

case 'counts':
    need_any_perm(array('users.view', 'users.approve', 'users.reject'));
    $c = array('active' => 0, 'pending' => 0, 'rejected' => 0, 'inactive' => 0, 'deleted' => 0);
    foreach (q_all('SELECT status, COUNT(*) n FROM users GROUP BY status') as $r) {
        $k = array('Active' => 'active', 'Pending' => 'pending', 'Rejected' => 'rejected', 'Suspended' => 'inactive', 'Deactivated' => 'inactive', 'Deleted' => 'deleted')[$r['status']];
        $c[$k] += (int)$r['n'];
    }
    json_out(array('ok' => true, 'counts' => $c));

case 'get':
    need_any_perm(array('users.view', 'users.approve', 'users.reject'));
    $t = load_target($_GET['id'] ?? 0);
    $t['history'] = q_all('SELECT h.action, h.reason, h.created_at, a.full_name AS by_name FROM approval_history h
                           LEFT JOIN users a ON a.id = h.performed_by WHERE h.user_id = ? ORDER BY h.id DESC', 'i', array($t['id']));
    $t['has_photo'] = (bool)q_val('SELECT photo_name FROM users WHERE id = ?', 'i', array($t['id']));
    $t['overrides'] = (int)q_val('SELECT COUNT(*) FROM user_permissions WHERE user_id = ?', 'i', array($t['id']));
    json_out(array('ok' => true, 'user' => $t));

case 'export':
    need_perm('users.export');
    list($where, $types, $params) = users_filter(get_clean('tab', 12));
    $rows = q_all(USER_SELECT . $where . ' ORDER BY u.created_at DESC, u.id DESC', $types, $params);
    audit('users_exported', 'user', null, get_clean('tab', 12) . ' list, ' . count($rows) . ' rows');
    $out = array();
    foreach ($rows as $r) {
        $out[] = array($r['id'], $r['full_name'], $r['username'], $r['email'], $r['phone'], $r['role'], $r['department'], $r['employee_id'],
                       $r['status'], $r['created_at'], $r['decided_at'], $r['status_reason']);
    }
    send_export(export_format(), 'User list (' . get_clean('tab', 12) . ')',
        array('ID', 'Full name', 'Username', 'Email', 'Phone', 'Role', 'Department', 'Employee ID', 'Status', 'Created', 'Decision date', 'Reason'), $out);

case 'create':
    need_post(); need_perm('users.create');
    $name = clean('full_name', 100); $email = strtolower(clean('email', 120)); $username = strtolower(clean('username', 30));
    $phone = clean('phone', 20); $password = $_POST['password'] ?? '';
    $role_id = (int)($_POST['role_id'] ?? 0); $dept = (int)($_POST['department_id'] ?? 0);
    $errors = array();
    if (mb_strlen($name) < 2) { $errors[] = 'Enter the full name.'; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Enter a valid email address.'; }
    if (!valid_username($username)) { $errors[] = 'Username must be 3-30 characters: letters, numbers, dot, dash or underscore.'; }
    if (!valid_phone($phone)) { $errors[] = 'Enter a valid phone number.'; }
    if ($e = password_error($password)) { $errors[] = $e; }
    if (!q_one('SELECT id FROM roles WHERE id = ?', 'i', array($role_id))) { $errors[] = 'Choose a role.'; }
    if ($dept && !q_one('SELECT id FROM departments WHERE id = ?', 'i', array($dept))) { $errors[] = 'Choose a valid department.'; }
    if (!$errors && q_one('SELECT id FROM users WHERE username = ? OR email = ?', 'ss', array($username, $email))) { $errors[] = 'This username or email is already used.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    need_role_in_reach($role_id);
    $id = in_transaction(function () use ($username, $email, $password, $name, $phone, $role_id, $dept) {
        $me = me();
        $r = q_exec("INSERT INTO users (username, email, password_hash, full_name, phone, role_id, requested_role_id, department_id, employee_id, specialization, job_title, status, decided_by, decided_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?, NOW())", 'sssssiiisssi',
            array($username, $email, password_hash($password, PASSWORD_DEFAULT), $name, $phone, $role_id, $role_id, $dept ?: null,
                  clean('employee_id', 40) ?: null, clean('specialization', 100) ?: null, clean('job_title', 100) ?: null, $me['id']));
        q_exec("INSERT INTO approval_history (user_id, action, performed_by, reason) VALUES (?, 'Created', ?, 'Created by an administrator')", 'ii', array($r['id'], $me['id']));
        if (q_val('SELECT portal FROM roles WHERE id = ?', 'i', array($role_id)) === 'doctor') { ensure_doctor_row($r['id']); }
        audit('user_created', 'user', $r['id'], $username);
        return $r['id'];
    });
    json_out(array('ok' => true, 'id' => $id, 'message' => $name . ' was created.'));

case 'update':
    need_post(); need_perm('users.edit');
    $t = load_target($_POST['id'] ?? 0);
    if ($t['status'] === 'Deleted') { fail('Restore the account before editing it.'); }
    $name = clean('full_name', 100); $email = strtolower(clean('email', 120)); $phone = clean('phone', 20);
    $dept = (int)($_POST['department_id'] ?? 0); $role_id = (int)($_POST['role_id'] ?? $t['role_id']);
    $errors = array();
    if (mb_strlen($name) < 2) { $errors[] = 'Enter the full name.'; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Enter a valid email address.'; }
    if (!valid_phone($phone)) { $errors[] = 'Enter a valid phone number.'; }
    if ($dept && !q_one('SELECT id FROM departments WHERE id = ?', 'i', array($dept))) { $errors[] = 'Choose a valid department.'; }
    if (q_one('SELECT id FROM users WHERE email = ? AND id <> ?', 'si', array($email, $t['id']))) { $errors[] = 'This email is used by another account.'; }
    if (!q_one('SELECT id FROM roles WHERE id = ?', 'i', array($role_id))) { $errors[] = 'Choose a role.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    if ($role_id !== (int)$t['role_id']) {                    // changing a role is a permission change
        need_perm('rbac.manage'); need_not_self($t['id']); need_role_in_reach($role_id);
        if (target_is_admin($t['id'])) { ensure_another_admin($t['id']); }
    }
    in_transaction(function () use ($t, $name, $email, $phone, $dept, $role_id) {
        q_exec('UPDATE users SET full_name = ?, email = ?, phone = ?, department_id = ?, employee_id = ?, specialization = ?, job_title = ?, role_id = ? WHERE id = ?',
               'sssisssii', array($name, $email, $phone, $dept ?: null, clean('employee_id', 40) ?: null, clean('specialization', 100) ?: null, clean('job_title', 100) ?: null, $role_id, $t['id']));
        if ($role_id !== (int)$t['role_id']) {
            q_exec("INSERT INTO approval_history (user_id, action, performed_by, reason) VALUES (?, 'Role changed', ?, ?)", 'iis', array($t['id'], me()['id'], $t['role'] . ' -> ' . q_val('SELECT name FROM roles WHERE id = ?', 'i', array($role_id))));
            audit('role_changed', 'user', $t['id'], $t['role'] . ' -> role id ' . $role_id);
            if (q_val('SELECT portal FROM roles WHERE id = ?', 'i', array($role_id)) === 'doctor') { ensure_doctor_row($t['id']); }
            notify($t['id'], 'permissions', 'Your role was changed', 'An administrator changed your role. Your access has been updated.');
        }
        audit('user_updated', 'user', $t['id'], $t['username']);
    });
    json_out(array('ok' => true, 'message' => 'User updated.'));

case 'reset_password':
    need_post(); need_perm('users.edit');
    $t = load_target($_POST['id'] ?? 0);
    need_not_self($t['id']);
    $pw = $_POST['new_password'] ?? '';
    if ($e = password_error($pw)) { fail($e); }
    q_exec('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', 'si', array(password_hash($pw, PASSWORD_DEFAULT), $t['id']));
    revoke_user_sessions($t['id']);
    audit('password_reset', 'user', $t['id'], $t['username']);
    json_out(array('ok' => true, 'message' => 'Password was reset and the user was signed out everywhere.'));

case 'decide':                                             // approve or reject a registration request
    need_post();
    $t = load_target($_POST['id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    if ($t['status'] !== 'Pending') { fail('This request has already been decided.', 409); }
    $reason = clean('reason', 255);
    if ($decision === 'approve') {
        need_perm('users.approve');
        $role_id = (int)($_POST['role_id'] ?? $t['role_id']);
        $dept = (int)($_POST['department_id'] ?? 0);
        if (!q_one('SELECT id FROM roles WHERE id = ?', 'i', array($role_id))) { fail('Choose a role.'); }
        if ($dept && !q_one('SELECT id FROM departments WHERE id = ?', 'i', array($dept))) { fail('Choose a valid department.'); }
        need_role_in_reach($role_id);
        in_transaction(function () use ($t, $role_id, $dept, $reason) {
            q_exec("UPDATE users SET status = 'Active', role_id = ?, department_id = ?, decided_by = ?, decided_at = NOW(), status_reason = NULL WHERE id = ? AND status = 'Pending'",
                   'iiii', array($role_id, $dept ?: $t['department_id'], me()['id'], $t['id']));
            q_exec("INSERT INTO approval_history (user_id, action, performed_by, reason) VALUES (?, 'Approved', ?, ?)", 'iis', array($t['id'], me()['id'], $reason ?: 'Approved'));
            if (q_val('SELECT portal FROM roles WHERE id = ?', 'i', array($role_id)) === 'doctor') { ensure_doctor_row($t['id']); }
            notify($t['id'], 'account', 'Your account was approved', 'Welcome to ' . hospital_name() . '. You can now use the portal.');
            audit('registration_approved', 'user', $t['id'], $t['username'] . ' as role id ' . $role_id);
        });
        json_out(array('ok' => true, 'message' => $t['full_name'] . ' was approved.'));
    } elseif ($decision === 'reject') {
        need_perm('users.reject');
        if (mb_strlen($reason) < 5) { fail('Write a reason for the rejection (at least 5 characters).'); }
        in_transaction(function () use ($t, $reason) {
            q_exec("UPDATE users SET status = 'Rejected', decided_by = ?, decided_at = NOW(), status_reason = ? WHERE id = ? AND status = 'Pending'", 'isi', array(me()['id'], $reason, $t['id']));
            q_exec("INSERT INTO approval_history (user_id, action, performed_by, reason) VALUES (?, 'Rejected', ?, ?)", 'iis', array($t['id'], me()['id'], $reason));
            notify($t['id'], 'account', 'Your registration was rejected', $reason);
            audit('registration_rejected', 'user', $t['id'], $t['username'] . ': ' . $reason);
        });
        json_out(array('ok' => true, 'message' => $t['full_name'] . ' was rejected.'));
    }
    fail('Unknown decision.');

case 'status':                                             // suspend, deactivate, reactivate, delete, restore
    need_post();
    $t = load_target($_POST['id'] ?? 0);
    $do = $_POST['do'] ?? '';
    $reason = clean('reason', 255);
    need_not_self($t['id']);
    $rules = array(   // action => array(permission, allowed current statuses, new status, needs reason)
        'suspend'    => array('users.suspend', array('Active'), 'Suspended', true),
        'deactivate' => array('users.suspend', array('Active', 'Suspended'), 'Deactivated', true),
        'reactivate' => array('users.suspend', array('Suspended', 'Deactivated'), 'Active', false),
        'delete'     => array('users.delete', array('Active', 'Suspended', 'Deactivated', 'Rejected', 'Pending'), 'Deleted', true),
        'restore'    => array('users.restore', array('Deleted'), null, false),
    );
    if (!isset($rules[$do])) { fail('Unknown action.'); }
    list($perm, $from, $new, $needs_reason) = $rules[$do];
    need_perm($perm);
    if (!in_array($t['status'], $from, true)) { fail('This account is ' . $t['status'] . ', so you cannot ' . $do . ' it.', 409); }
    if ($needs_reason && mb_strlen($reason) < 5) { fail('Write a reason (at least 5 characters).'); }
    if (in_array($do, array('suspend', 'deactivate', 'delete'), true) && target_is_admin($t['id']) && $t['status'] === 'Active') { ensure_another_admin($t['id']); }
    if ($do === 'restore') {
        $new = q_val('SELECT status_before_delete FROM users WHERE id = ?', 'i', array($t['id']));
        $new = in_array($new, array('Active', 'Suspended', 'Deactivated', 'Rejected', 'Pending'), true) ? $new : 'Deactivated';
    }
    in_transaction(function () use ($t, $do, $new, $reason) {
        $me = me()['id'];
        if ($do === 'delete') {
            q_exec("UPDATE users SET status = 'Deleted', status_before_delete = ?, status_reason = ?, deleted_at = NOW(), deleted_by = ? WHERE id = ?", 'ssii', array($t['status'], $reason, $me, $t['id']));
        } elseif ($do === 'restore') {
            q_exec('UPDATE users SET status = ?, status_before_delete = NULL, status_reason = NULL, deleted_at = NULL, deleted_by = NULL WHERE id = ?', 'si', array($new, $t['id']));
        } else {
            q_exec('UPDATE users SET status = ?, status_reason = ? WHERE id = ?', 'ssi', array($new, $do === 'reactivate' ? null : $reason, $t['id']));
        }
        $label = array('suspend' => 'Suspended', 'deactivate' => 'Deactivated', 'reactivate' => 'Reactivated', 'delete' => 'Deleted', 'restore' => 'Restored');
        q_exec('INSERT INTO approval_history (user_id, action, performed_by, reason) VALUES (?, ?, ?, ?)', 'isis', array($t['id'], $label[$do], $me, $reason ?: null));
        if ($do !== 'restore' && $do !== 'reactivate') { revoke_user_sessions($t['id']); }          // signed out immediately
        $texts = array('suspend' => 'Your account was suspended.', 'deactivate' => 'Your account was deactivated.', 'reactivate' => 'Your account was reactivated.',
                       'delete' => 'Your account was removed.', 'restore' => 'Your account was restored.');
        notify($t['id'], 'account', ucfirst($do) . ' - ' . hospital_name(), $texts[$do] . ($reason ? ' Reason: ' . $reason : ''));
        audit('user_' . $do, 'user', $t['id'], $t['username'] . ($reason ? ': ' . $reason : ''));
    });
    json_out(array('ok' => true, 'message' => $t['full_name'] . ': ' . $do . ' done.'));
}
fail('Unknown action.', 400);
