<?php
// Departments. Default (no action): active departments for drop-down lists.
// Admin actions: admin_list, save, toggle
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? 'options');

if ($action === 'options') {
    need_login();
    json_out(array('ok' => true, 'departments' => q_all('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name')));
}
need_perm('departments.manage');
switch ($action) {
case 'admin_list':
    json_out(array('ok' => true, 'departments' => q_all(
        'SELECT d.id, d.name, d.head_name, d.description, d.is_active,
                (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND u.status = \'Active\') AS staff_count,
                (SELECT COUNT(*) FROM patients p WHERE p.department_id = d.id AND p.archived_at IS NULL) AS patient_count
         FROM departments d ORDER BY d.name')));
case 'save':
    need_post();
    $id = (int)($_POST['id'] ?? 0); $name = clean('name', 80);
    if (mb_strlen($name) < 2) { fail('Enter the department name.'); }
    if (q_one('SELECT id FROM departments WHERE name = ? AND id <> ?', 'si', array($name, $id))) { fail('A department with this name already exists.'); }
    if ($id) {
        q_exec('UPDATE departments SET name = ?, head_name = ?, description = ? WHERE id = ?', 'sssi', array($name, clean('head_name', 100) ?: null, clean('description', 255) ?: null, $id));
        audit('department_updated', 'department', $id, $name);
    } else {
        $id = q_exec('INSERT INTO departments (name, head_name, description) VALUES (?, ?, ?)', 'sss', array($name, clean('head_name', 100) ?: null, clean('description', 255) ?: null))['id'];
        audit('department_created', 'department', $id, $name);
    }
    json_out(array('ok' => true, 'message' => 'Department saved.'));
case 'toggle':                                             // departments are deactivated, never deleted (history stays intact)
    need_post();
    $id = (int)($_POST['id'] ?? 0);
    q_exec('UPDATE departments SET is_active = 1 - is_active WHERE id = ?', 'i', array($id));
    audit('department_toggled', 'department', $id);
    json_out(array('ok' => true, 'message' => 'Department status changed.'));
}
fail('Unknown action.', 400);
