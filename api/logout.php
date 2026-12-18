<?php
// Sign out (POST + CSRF).
require __DIR__ . '/bootstrap.php';
need_post();
$u = me();
if ($u) { audit('logout', 'user', $u['id']); }
end_session();
unset($_SESSION['csrf']);
json_out(array('ok' => true));
