<?php
// Serves profile photos after a permission check (photos are never publicly reachable).
define('RAW_OUTPUT', true);
require __DIR__ . '/bootstrap.php';
$u = need_login();
$id = (int)($_GET['id'] ?? 0);
if (($_GET['type'] ?? '') === 'patient') {
    need_perm('patients.view');
    $p = patient_or_fail($id);
    $stored = $p['photo_name'];
} else {
    if ($id !== (int)$u['id'] && !has_perm('users.view') && !has_perm('users.approve')) { fail('You do not have permission to do this.', 403); }
    $stored = q_val('SELECT photo_name FROM users WHERE id = ?', 'i', array($id));
}
if (!$stored) { fail('No photo.', 404); }
$path = storage_root() . '/photos/' . $stored;
$mime = is_file($path) ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : 'application/octet-stream';
serve_file('photos', $stored, $mime, 'photo', true);
