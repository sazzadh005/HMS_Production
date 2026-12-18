<?php
// Own notifications. Actions: list, read
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');
$u = need_perm('notifications.view');

if ($action === 'list') {
    $unread_only = ($_GET['unread'] ?? '') === '1';
    $where = ' WHERE user_id = ?' . ($unread_only ? ' AND is_read = 0' : '');
    $total = (int)q_val('SELECT COUNT(*) FROM notifications' . $where, 'i', array($u['id']));
    list($page, $pages, $offset) = pager($total, 15);
    $rows = q_all('SELECT id, type, title, message, link, is_read, created_at FROM notifications' . $where . ' ORDER BY id DESC LIMIT 15 OFFSET ' . (int)$offset, 'i', array($u['id']));
    json_out(array('ok' => true, 'notifications' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages,
                   'unread' => (int)q_val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', 'i', array($u['id']))));
}
if ($action === 'read') {                                    // only the owner's notifications can be changed
    need_post();
    if (($_POST['id'] ?? '') === 'all') { q_exec('UPDATE notifications SET is_read = 1 WHERE user_id = ?', 'i', array($u['id'])); }
    else { q_exec('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', 'ii', array((int)($_POST['id'] ?? 0), $u['id'])); }
    json_out(array('ok' => true));
}
fail('Unknown action.', 400);
