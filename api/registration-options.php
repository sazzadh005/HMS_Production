<?php
// Public list used by the registration form (roles open for self-registration + active departments).
require __DIR__ . '/bootstrap.php';
json_out(array('ok' => true, 'csrf' => csrf_token(), 'hospital' => hospital_name(),
               'open' => setting('registration_open', '1') === '1',
               'roles' => q_all('SELECT id, name, portal FROM roles WHERE self_register = 1 ORDER BY id'),
               'departments' => q_all('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name')));
