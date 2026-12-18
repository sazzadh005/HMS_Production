<?php
// Audit log (read-only). Actions: list, export
require __DIR__ . '/bootstrap.php';
$action = $_GET['action'] ?? 'list';
need_perm('audit.view');

$where = ' WHERE 1=1'; $types = ''; $params = array();
if (($q = get_clean('q', 80)) !== '') { $where .= ' AND (a.details LIKE ? OR a.entity_id = ? OR a.action LIKE ?)'; $types .= 'sss'; array_push($params, "%$q%", $q, "%$q%"); }
$SECURITY = array('login_failed', 'login_blocked', 'login_denied', 'permission_denied', 'access_denied', 'escalation_blocked', 'password_reset_unmatched', 'password_change_failed');
if (get_clean('category', 12) === 'security') { $where .= " AND a.action IN ('" . implode("','", $SECURITY) . "')"; }
if (get_clean('category', 12) === 'billing') { $where .= " AND (a.action LIKE 'invoice\\_%' OR a.action LIKE 'payment\\_%' OR a.action LIKE 'service\\_%' OR a.action = 'billing_exported')"; }
if (($act = get_clean('log_action', 50)) !== '') { $where .= ' AND a.action = ?'; $types .= 's'; $params[] = $act; }
if ((int)($_GET['user_id'] ?? 0) > 0) { $where .= ' AND a.user_id = ?'; $types .= 'i'; $params[] = (int)$_GET['user_id']; }
if (valid_date(get_clean('from', 10))) { $where .= ' AND DATE(a.created_at) >= ?'; $types .= 's'; $params[] = get_clean('from', 10); }
if (valid_date(get_clean('to', 10))) { $where .= ' AND DATE(a.created_at) <= ?'; $types .= 's'; $params[] = get_clean('to', 10); }
$select = 'SELECT a.id, a.created_at, a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.user_agent, COALESCE(u.full_name, a.actor_name) AS full_name, u.username
           FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id' . $where . ' ORDER BY a.id DESC';

if ($action === 'export') {
    need_perm('audit.view');
    $rows = q_all($select . ' LIMIT 5000', $types, $params);
    audit('audit_exported', 'audit', null, count($rows) . ' rows');
    $out = array();
    foreach ($rows as $r) { $out[] = array($r['id'], $r['created_at'], $r['full_name'] ?? '(none)', $r['action'], $r['entity_type'], $r['entity_id'], $r['details'], $r['ip_address'], $r['user_agent']); }
    send_export(export_format(), 'Audit log', array('ID', 'Time', 'User', 'Action', 'Entity', 'Entity ID', 'Details', 'IP', 'Browser'), $out);
}
$total = (int)q_val('SELECT COUNT(*) FROM audit_logs a' . $where, $types, $params);
list($page, $pages, $offset) = pager($total, 20);
$stats = array('total' => (int)q_val('SELECT COUNT(*) FROM audit_logs'), 'today' => (int)q_val('SELECT COUNT(*) FROM audit_logs WHERE DATE(created_at) = CURDATE()'),
    'failed_logins_24h' => (int)q_val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('login_failed','login_blocked') AND created_at > NOW() - INTERVAL 24 HOUR"),
    'denied_24h' => (int)q_val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('permission_denied','access_denied','escalation_blocked') AND created_at > NOW() - INTERVAL 24 HOUR"));
json_out(array('ok' => true, 'stats' => $stats, 'logs' => q_all($select . ' LIMIT 20 OFFSET ' . (int)$offset, $types, $params), 'total' => $total, 'page' => $page, 'pages' => $pages,
               'actions' => array_column(q_all('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action'),
               'users' => q_all('SELECT id, full_name FROM users ORDER BY full_name')));
