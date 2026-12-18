<?php
// Anyone can ask for an account. The account is created as PENDING and cannot sign in until an administrator approves it.
require __DIR__ . '/bootstrap.php';
need_post();
if (setting('registration_open', '1') !== '1') { fail('Registration requests are currently closed.'); }

$name = clean('full_name', 100);
$email = strtolower(clean('email', 120));
$phone = clean('phone', 20);
$username = clean('username', 30);
$password = $_POST['password'] ?? '';
$confirm = $_POST['confirm_password'] ?? '';
$role_id = (int)($_POST['role_id'] ?? 0);
$dept_id = (int)($_POST['department_id'] ?? 0);
$employee_id = clean('employee_id', 40);
$specialization = clean('specialization', 100);
$job_title = clean('job_title', 100);

$errors = array();
if (mb_strlen($name) < 2) { $errors[] = 'Enter your full name.'; }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Enter a valid email address.'; }
if (!valid_phone($phone)) { $errors[] = 'Phone number must be 7-20 characters: digits, spaces, + or - only.'; }
if (!valid_username($username)) { $errors[] = 'Username must be 3-30 characters: letters, numbers, dot, dash or underscore.'; }
if ($e = password_error($password)) { $errors[] = $e; }
if ($password !== $confirm) { $errors[] = 'The two passwords do not match.'; }

// The requested role must be one that is open for self-registration (never Admin)
$role = q_one('SELECT * FROM roles WHERE id = ? AND self_register = 1', 'i', array($role_id));
if (!$role) { $errors[] = 'Choose the role you are requesting.'; }

// Role-specific information
if ($role) {
    if ($role['portal'] === 'doctor') {
        if ($employee_id === '') { $errors[] = 'Professional (licence) ID is required for doctors.'; }
        if ($specialization === '') { $errors[] = 'Specialization is required for doctors.'; }
        if ($dept_id === 0) { $errors[] = 'Choose your department.'; }
    } elseif ($employee_id === '') {
        $errors[] = 'Employee ID is required.';
    }
}
if ($dept_id > 0 && !q_one('SELECT id FROM departments WHERE id = ? AND is_active = 1', 'i', array($dept_id))) { $errors[] = 'Choose a valid department.'; }
if (!$errors) {
    if (q_one('SELECT id FROM users WHERE username = ?', 's', array(strtolower($username)))) { $errors[] = 'This username is already taken.'; }
    if (q_one('SELECT id FROM users WHERE email = ?', 's', array($email))) { $errors[] = 'An account with this email already exists.'; }
}
$photo = null;
if (!$errors && !empty($_FILES['photo']['name'])) {                 // optional profile photo
    list($stored, $mime, $size, $orig) = store_upload('photo', image_types(), 2097152, 'photos');
    $photo = $stored;
}
if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }

try {
    $new_id = in_transaction(function () use ($username, $email, $password, $name, $phone, $role, $dept_id, $employee_id, $specialization, $job_title, $photo) {
        $r = q_exec("INSERT INTO users (username, email, password_hash, full_name, phone, role_id, requested_role_id, department_id,
                                        employee_id, specialization, job_title, photo_name, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')", 'sssssiiissss',
                    array(strtolower($username), $email, password_hash($password, PASSWORD_DEFAULT), $name, $phone, $role['id'], $role['id'],
                          $dept_id ?: null, $employee_id ?: null, $specialization ?: null, $job_title ?: null, $photo));
        q_exec("INSERT INTO approval_history (user_id, action, reason) VALUES (?, 'Registered', ?)", 'is', array($r['id'], 'Requested role: ' . $role['name']));
        audit('registration_submitted', 'user', $r['id'], 'role ' . $role['name'], $r['id']);
        notify_permission('users.approve', 'registration', 'New registration request', $name . ' requested a ' . $role['name'] . ' account.', 'admin-users.html?tab=pending');
        return $r['id'];
    });
} catch (Throwable $e) {
    delete_stored_file('photos', $photo);
    if ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062) { json_out(array('ok' => false, 'errors' => array('This username or email is already registered.'))); }
    throw $e;
}
json_out(array('ok' => true, 'message' => 'Your request was submitted. You can sign in after an administrator approves it.'));
