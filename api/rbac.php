<?php
// Roles and permissions (RBAC management). Actions:
// catalog, roles, role_get, role_save, role_reset, role_create, role_delete, compare, user_perms, user_perms_save, user_perms_reset
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

function all_codes() { return array_column(q_all('SELECT code FROM permissions'), 'code'); }
function role_or_fail($id) {
    $r = q_one('SELECT * FROM roles WHERE id = ?', 'i', array((int)$id));
    if (!$r) { fail('Role not found.', 404); }
    return $r;
}
function perm_ids($codes) {                                   // code => id, only for real permissions
    if (!$codes) { return array(); }
    $rows = q_all('SELECT id, code FROM permissions WHERE code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', str_repeat('s', count($codes)), array_values($codes));
    $map = array();
    foreach ($rows as $r) { $map[$r['code']] = (int)$r['id']; }
    return $map;
}
// replace the permissions of a role with $codes (inside a transaction) and return the diff
function set_role_permissions($role, $codes) {
    $current = role_perm_codes($role['id']);
    $added = array_values(array_diff($codes, $current));
    $removed = array_values(array_diff($current, $codes));
    if ($added && !within_my_reach($added)) {
        audit('escalation_blocked', 'role', $role['id'], 'tried to add: ' . implode(', ', $added));
        fail('You can only add permissions that you hold yourself.', 403);
    }
    if ($role['code'] === 'admin') {
        foreach (array('rbac.manage', 'users.view') as $must) {
            if (!in_array($must, $codes, true)) { fail('The Administrator role must keep "' . $must . '".', 409); }
        }
    }
    $ids = perm_ids($codes);
    in_transaction(function () use ($role, $added, $removed, $ids) {
        q_exec('DELETE FROM role_permissions WHERE role_id = ?', 'i', array($role['id']));
        foreach ($ids as $pid) { q_exec('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)', 'ii', array($role['id'], $pid)); }
        audit('role_permissions_changed', 'role', $role['id'], $role['name'] . ' | added: ' . ($added ? implode(', ', $added) : '-') . ' | removed: ' . ($removed ? implode(', ', $removed) : '-'));
        foreach (q_all("SELECT id FROM users WHERE role_id = ? AND status = 'Active'", 'i', array($role['id'])) as $u) {
            notify($u['id'], 'permissions', 'Your access was updated', 'An administrator changed the permissions of the ' . $role['name'] . ' role.');
        }
    });
    return array($added, $removed);
}

need_perm('rbac.manage');
switch ($action) {
case 'catalog':
    $mods = array();
    foreach (q_all('SELECT code, module, description FROM permissions ORDER BY module, code') as $p) { $mods[$p['module']][] = $p; }
    json_out(array('ok' => true, 'modules' => $mods));

case 'roles':
    json_out(array('ok' => true, 'roles' => q_all(
        'SELECT r.id, r.code, r.name, r.portal, r.description, r.is_system, r.self_register,
                (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permission_count,
                (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.status <> \'Deleted\') AS user_count
         FROM roles r ORDER BY r.id')));

case 'role_get':
    $r = role_or_fail($_GET['id'] ?? 0);
    $defaults = array_column(q_all('SELECT p.code FROM role_default_permissions d JOIN permissions p ON p.id = d.permission_id WHERE d.role_id = ?', 'i', array($r['id'])), 'code');
    json_out(array('ok' => true, 'role' => $r, 'permissions' => role_perm_codes($r['id']), 'defaults' => $defaults));

case 'role_save':
    need_post();
    $r = role_or_fail($_POST['id'] ?? 0);
    $codes = isset($_POST['permissions']) && is_array($_POST['permissions']) ? array_values(array_unique(array_filter($_POST['permissions'], 'is_string'))) : array();
    $codes = array_values(array_intersect($codes, all_codes()));
    list($added, $removed) = set_role_permissions($r, $codes);
    if (isset($_POST['self_register']) && $r['portal'] !== 'admin') {
        q_exec('UPDATE roles SET self_register = ? WHERE id = ?', 'ii', array($_POST['self_register'] === '1' ? 1 : 0, $r['id']));
    }
    json_out(array('ok' => true, 'message' => 'Saved. ' . count($added) . ' added, ' . count($removed) . ' removed. The change is effective immediately.'));

case 'role_reset':
    need_post();
    $r = role_or_fail($_POST['id'] ?? 0);
    $defaults = array_column(q_all('SELECT p.code FROM role_default_permissions d JOIN permissions p ON p.id = d.permission_id WHERE d.role_id = ?', 'i', array($r['id'])), 'code');
    set_role_permissions($r, $defaults);
    audit('role_reset', 'role', $r['id'], $r['name']);
    json_out(array('ok' => true, 'message' => 'Default permissions of ' . $r['name'] . ' were restored.'));

case 'role_create':
    need_post();
    $name = clean('name', 60);
    $portal = $_POST['portal'] ?? '';
    $copy = (int)($_POST['copy_from'] ?? 0);
    if (mb_strlen($name) < 3) { fail('Enter a role name (at least 3 characters).'); }
    if (!in_array($portal, array('doctor', 'reception', 'lab', 'staff', 'billing'), true)) { fail('Choose a portal type.'); }
    $code = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
    if ($code === '' || q_one('SELECT id FROM roles WHERE code = ? OR name = ?', 'ss', array($code, $name))) { fail('A role with this name already exists.'); }
    $codes = array();
    if ($copy) { $codes = role_perm_codes(role_or_fail($copy)['id']); if (!within_my_reach($codes)) { fail('You cannot copy a role with more permissions than you hold.', 403); } }
    $id = in_transaction(function () use ($name, $code, $portal, $codes) {
        $r = q_exec('INSERT INTO roles (code, name, portal, description, is_system, self_register) VALUES (?, ?, ?, ?, 0, ?)', 'ssssi',
                    array($code, $name, $portal, clean('description', 200) ?: null, ($_POST['self_register'] ?? '') === '1' ? 1 : 0));
        foreach (perm_ids($codes) as $pid) {
            q_exec('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)', 'ii', array($r['id'], $pid));
            q_exec('INSERT INTO role_default_permissions (role_id, permission_id) VALUES (?, ?)', 'ii', array($r['id'], $pid));
        }
        audit('role_created', 'role', $r['id'], $name);
        return $r['id'];
    });
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Role created.'));

case 'role_delete':
    need_post();
    $r = role_or_fail($_POST['id'] ?? 0);
    if ($r['is_system']) { fail('System roles cannot be deleted.', 409); }
    if ((int)q_val('SELECT COUNT(*) FROM users WHERE role_id = ? OR requested_role_id = ?', 'ii', array($r['id'], $r['id'])) > 0) { fail('This role is used by existing accounts, so it cannot be deleted.', 409); }
    q_exec('DELETE FROM roles WHERE id = ?', 'i', array($r['id']));
    audit('role_deleted', 'role', $r['id'], $r['name']);
    json_out(array('ok' => true, 'message' => 'Role deleted.'));

case 'compare':
    $a = role_or_fail($_GET['a'] ?? 0); $b = role_or_fail($_GET['b'] ?? 0);
    $pa = role_perm_codes($a['id']); $pb = role_perm_codes($b['id']);
    $rows = array();
    foreach (q_all('SELECT code, module, description FROM permissions ORDER BY module, code') as $p) {
        $p['a'] = in_array($p['code'], $pa, true); $p['b'] = in_array($p['code'], $pb, true);
        $rows[] = $p;
    }
    json_out(array('ok' => true, 'a' => $a['name'], 'b' => $b['name'], 'rows' => $rows));

case 'user_perms':
    $t = q_one('SELECT u.id, u.full_name, u.username, u.status, u.role_id, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', 'i', array((int)($_GET['user_id'] ?? 0)));
    if (!$t) { fail('User not found.', 404); }
    $role = array_flip(role_perm_codes($t['role_id']));
    $over = array();
    foreach (q_all('SELECT p.code, up.effect FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?', 'i', array($t['id'])) as $o) { $over[$o['code']] = $o['effect']; }
    $rows = array();
    foreach (q_all('SELECT code, module, description FROM permissions ORDER BY module, code') as $p) {
        $p['from_role'] = isset($role[$p['code']]);
        $p['override'] = $over[$p['code']] ?? null;
        $p['effective'] = $p['override'] === 'grant' || ($p['from_role'] && $p['override'] !== 'deny');
        $rows[] = $p;
    }
    json_out(array('ok' => true, 'user' => $t, 'permissions' => $rows));

case 'user_perms_save':
    need_post();
    $t = q_one('SELECT id, full_name, status, role_id FROM users WHERE id = ?', 'i', array((int)($_POST['user_id'] ?? 0)));
    if (!$t) { fail('User not found.', 404); }
    if ((int)$t['id'] === (int)me()['id']) { audit('escalation_blocked', 'user', $t['id'], 'tried to change own permissions'); fail('You cannot change your own permissions.', 403); }
    if ($t['status'] === 'Deleted') { fail('This account is deleted.'); }
    $wanted = json_decode($_POST['overrides'] ?? '{}', true);
    if (!is_array($wanted)) { fail('Invalid data.'); }
    $ids = perm_ids(array_keys($wanted));
    $current = array();
    foreach (q_all('SELECT p.code, up.effect FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?', 'i', array($t['id'])) as $o) { $current[$o['code']] = $o['effect']; }
    $changes = array();
    foreach ($wanted as $code => $effect) {
        if (!isset($ids[$code]) || !in_array($effect, array('grant', 'deny', 'inherit'), true)) { continue; }
        $old = $current[$code] ?? 'inherit';
        if ($old === $effect) { continue; }
        if ($effect === 'grant' && !has_perm($code)) { audit('escalation_blocked', 'user', $t['id'], 'tried to grant ' . $code); fail('You cannot grant "' . $code . '" because you do not hold it yourself.', 403); }
        $changes[$code] = $effect;
    }
    if (isset($changes['rbac.manage']) && $changes['rbac.manage'] === 'deny') { ensure_another_admin($t['id']); }
    in_transaction(function () use ($t, $changes, $ids) {
        foreach ($changes as $code => $effect) {
            if ($effect === 'inherit') { q_exec('DELETE FROM user_permissions WHERE user_id = ? AND permission_id = ?', 'ii', array($t['id'], $ids[$code])); }
            else { q_exec('REPLACE INTO user_permissions (user_id, permission_id, effect, granted_by) VALUES (?, ?, ?, ?)', 'iisi', array($t['id'], $ids[$code], $effect, me()['id'])); }
            audit($effect === 'grant' ? 'permission_granted' : ($effect === 'deny' ? 'permission_denied_override' : 'permission_revoked'), 'user', $t['id'], $code);
        }
        if ($changes) { notify($t['id'], 'permissions', 'Your access was updated', 'An administrator changed your permissions.'); }
    });
    json_out(array('ok' => true, 'message' => $changes ? count($changes) . ' change(s) saved. They are effective immediately.' : 'No changes.'));

case 'user_perms_reset':
    need_post();
    $t = q_one('SELECT id, status FROM users WHERE id = ?', 'i', array((int)($_POST['user_id'] ?? 0)));
    if (!$t) { fail('User not found.', 404); }
    if ((int)$t['id'] === (int)me()['id']) { fail('You cannot change your own permissions.', 403); }
    if (q_val("SELECT COUNT(*) FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ? AND p.code = 'rbac.manage' AND up.effect = 'grant'", 'i', array($t['id']))) { ensure_another_admin($t['id']); }
    q_exec('DELETE FROM user_permissions WHERE user_id = ?', 'i', array($t['id']));
    audit('permissions_reset', 'user', $t['id'], 'back to the role defaults');
    notify($t['id'], 'permissions', 'Your access was updated', 'Your personal permission changes were removed.');
    json_out(array('ok' => true, 'message' => 'Personal permissions were removed. The role permissions apply.'));
}
fail('Unknown action.', 400);
