<?php
// Basic reports. Actions: summary, export (table = patients_by_department | patients_by_status | appointments_by_status)
require __DIR__ . '/bootstrap.php';
$action = $_GET['action'] ?? 'summary';
need_perm('reports.view');

function report_data($from, $to) {
    list($ps, $pt, $pp) = patient_scope('p');
    $pw = ' WHERE p.archived_at IS NULL' . $ps; $ptypes = $pt; $pparams = $pp;
    if ($from) { $pw .= ' AND DATE(p.created_at) >= ?'; $ptypes .= 's'; $pparams[] = $from; }
    if ($to) { $pw .= ' AND DATE(p.created_at) <= ?'; $ptypes .= 's'; $pparams[] = $to; }
    $aw = ' WHERE 1=1'; $at = ''; $ap = array();
    if (!has_perm('appointments.view_all')) { $aw .= ' AND d.user_id = ?'; $at .= 'i'; $ap[] = me()['id']; }
    if ($from) { $aw .= ' AND a.appointment_date >= ?'; $at .= 's'; $ap[] = $from; }
    if ($to) { $aw .= ' AND a.appointment_date <= ?'; $at .= 's'; $ap[] = $to; }
    $bw = " WHERE pay.status = 'Completed'"; $bt = ''; $bp = array();
    if (!has_perm('billing.view_all')) { list($bc, $bt, $bp) = patient_scope_cond('p'); $bw .= ' AND ' . $bc; }
    if ($from) { $bw .= ' AND DATE(pay.received_at) >= ?'; $bt .= 's'; $bp[] = $from; }
    if ($to) { $bw .= ' AND DATE(pay.received_at) <= ?'; $bt .= 's'; $bp[] = $to; }
    return array(
        'patients_by_department' => q_all("SELECT COALESCE(dep.name, '(none)') AS label, COUNT(*) AS total FROM patients p LEFT JOIN departments dep ON dep.id = p.department_id $pw GROUP BY label ORDER BY total DESC", $ptypes, $pparams),
        'patients_by_status' => q_all("SELECT p.status AS label, COUNT(*) AS total FROM patients p $pw GROUP BY p.status ORDER BY total DESC", $ptypes, $pparams),
        'collections_by_method' => has_perm('billing.view') ? q_all("SELECT pm.name AS label, SUM(pay.amount) AS total FROM payments pay JOIN payment_methods pm ON pm.id = pay.method_id JOIN invoices i ON i.id = pay.invoice_id JOIN patients p ON p.id = i.patient_id" . $bw . " GROUP BY pm.name ORDER BY total DESC", $bt, $bp) : array(),
        'appointments_by_status' => has_perm('appointments.view') ? q_all("SELECT a.status AS label, COUNT(*) AS total FROM appointments a JOIN doctors d ON d.id = a.doctor_id $aw GROUP BY a.status ORDER BY total DESC", $at, $ap) : array(),
    );
}
$from = valid_date(get_clean('from', 10)) ? get_clean('from', 10) : '';
$to = valid_date(get_clean('to', 10)) ? get_clean('to', 10) : '';
$data = report_data($from, $to);

if ($action === 'export') {
    need_perm('reports.export');
    $table = get_clean('table', 40);
    if (!isset($data[$table])) { fail('Unknown report.'); }
    audit('report_exported', 'report', $table, ($from ?: '...') . ' to ' . ($to ?: '...'));
    $rows = array_map(function ($r) { return array($r['label'], $r['total']); }, $data[$table]);
    send_export(export_format(), ucfirst(str_replace('_', ' ', $table)), array('Group', 'Total'), $rows);
}
json_out(array('ok' => true, 'hospital' => hospital_name(), 'generated' => date('d M Y H:i'), 'generated_by' => me()['full_name'], 'from' => $from, 'to' => $to, 'reports' => $data));
