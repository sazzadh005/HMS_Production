<?php
// Billing. Cash works today; bank / card / mobile / online methods are prepared in the database for the future.
// Actions: summary, list, get, patient_search, catalog, methods, save, pay, void_payment, cancel, export,
//          catalog_admin, service_save, service_toggle, method_toggle
require __DIR__ . '/bootstrap.php';
$action = $_POST['action'] ?? ($_GET['action'] ?? '');

// billing.view_all sees every invoice; everyone else only invoices of patients inside their own patient scope
function bill_scope() {
    if (has_perm('billing.view_all')) { return array('', '', array()); }
    list($cond, $t, $p) = patient_scope_cond('p');
    return array(' AND ' . $cond, $t, $p);
}
const INV_SELECT = 'SELECT i.id, i.invoice_no, i.patient_id, i.status, i.subtotal, i.discount_amount, i.total_amount, i.paid_amount, (i.total_amount - i.paid_amount) AS balance,
        i.due_date, i.notes, i.created_at, i.cancel_reason, i.cancelled_at, cu.full_name AS created_by_name, p.first_name, p.last_name, p.phone
    FROM invoices i JOIN patients p ON p.id = i.patient_id JOIN users cu ON cu.id = i.created_by';
function invoice_or_fail($id) {
    list($sc, $st, $sp) = bill_scope();
    $inv = q_one(INV_SELECT . ' WHERE i.id = ?' . $sc, 'i' . $st, array_merge(array((int)$id), $sp));
    if (!$inv) {
        if (q_one('SELECT id FROM invoices WHERE id = ?', 'i', array((int)$id))) { audit('access_denied', 'invoice', $id, 'outside the user\'s scope'); fail('You do not have access to this invoice.', 403, array('code' => 'forbidden')); }
        fail('Invoice not found.', 404);
    }
    return $inv;
}
function bill_filter() {
    list($where, $types, $params) = bill_scope();
    $where = ' WHERE 1=1' . $where;
    if (($q = get_clean('q', 80)) !== '') {
        $where .= " AND (i.invoice_no LIKE ? OR CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR CONCAT('P-', p.id) LIKE ?)"; $types .= 'sss'; array_push($params, "%$q%", "%$q%", "%$q%");
    }
    if (in_array(get_clean('status', 15), array('Unpaid', 'Partially Paid', 'Paid', 'Cancelled'), true)) { $where .= ' AND i.status = ?'; $types .= 's'; $params[] = get_clean('status', 15); }
    if (valid_date(get_clean('from', 10))) { $where .= ' AND DATE(i.created_at) >= ?'; $types .= 's'; $params[] = get_clean('from', 10); }
    if (valid_date(get_clean('to', 10))) { $where .= ' AND DATE(i.created_at) <= ?'; $types .= 's'; $params[] = get_clean('to', 10); }
    return array($where, $types, $params);
}
function money_row($r) {                                       // normalise decimals to "0.00" strings
    foreach (array('subtotal', 'discount_amount', 'total_amount', 'paid_amount', 'balance', 'amount', 'unit_price', 'line_total') as $k) {
        if (isset($r[$k])) { $r[$k] = cents_to_str(parse_money($r[$k]) ?? 0); }
    }
    return $r;
}
// Recalculate paid amount and status from the completed payments (call inside a transaction)
function recalc_invoice($invoice_id) {
    $paid = parse_money(q_val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ? AND status = 'Completed'", 'i', array($invoice_id)));
    $inv = q_one('SELECT total_amount, status FROM invoices WHERE id = ?', 'i', array($invoice_id));
    $total = parse_money($inv['total_amount']);
    $status = $inv['status'] === 'Cancelled' ? 'Cancelled' : ($paid <= 0 ? 'Unpaid' : ($paid >= $total ? 'Paid' : 'Partially Paid'));
    q_exec('UPDATE invoices SET paid_amount = ?, status = ? WHERE id = ?', 'ssi', array(cents_to_str($paid), $status, $invoice_id));
    return $status;
}
function can_bill_patient($patient_id) {                       // may this user create an invoice for this patient?
    $p = q_one('SELECT id, first_name, last_name FROM patients WHERE id = ? AND archived_at IS NULL', 'i', array((int)$patient_id));
    if (!$p) { fail('Patient not found.', 404); }
    if (!has_perm('billing.view_all') && !has_perm('patients.view_all')) { patient_or_fail($p['id']); }
    return $p;
}

switch ($action) {
case 'summary':
    need_perm('billing.view');
    list($sc, $st, $sp) = bill_scope();
    $base = "FROM payments pay JOIN invoices i ON i.id = pay.invoice_id JOIN patients p ON p.id = i.patient_id WHERE pay.status = 'Completed'" . $sc;
    json_out(array('ok' => true, 'currency' => currency_symbol(),
        'collected_today' => cents_to_str(parse_money(q_val("SELECT COALESCE(SUM(pay.amount), 0) $base AND DATE(pay.received_at) = CURDATE()", $st, $sp))),
        'collected_month' => cents_to_str(parse_money(q_val("SELECT COALESCE(SUM(pay.amount), 0) $base AND pay.received_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')", $st, $sp))),
        'outstanding' => cents_to_str(parse_money(q_val("SELECT COALESCE(SUM(i.total_amount - i.paid_amount), 0) FROM invoices i JOIN patients p ON p.id = i.patient_id WHERE i.status IN ('Unpaid','Partially Paid')" . $sc, $st, $sp))),
        'unpaid_count' => (int)q_val("SELECT COUNT(*) FROM invoices i JOIN patients p ON p.id = i.patient_id WHERE i.status IN ('Unpaid','Partially Paid')" . $sc, $st, $sp)));

case 'list':
    need_perm('billing.view');
    list($where, $types, $params) = bill_filter();
    $total = (int)q_val('SELECT COUNT(*) FROM invoices i JOIN patients p ON p.id = i.patient_id' . $where, $types, $params);
    list($page, $pages, $offset) = pager($total, 10);
    $rows = array_map('money_row', q_all(INV_SELECT . $where . ' ORDER BY i.id DESC LIMIT 10 OFFSET ' . (int)$offset, $types, $params));
    json_out(array('ok' => true, 'invoices' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'offset' => $offset, 'currency' => currency_symbol()));

case 'get':
    need_perm('billing.view');
    $inv = money_row(invoice_or_fail($_GET['id'] ?? 0));
    $items = array_map('money_row', q_all('SELECT id, service_id, description, quantity, unit_price, line_total FROM invoice_items WHERE invoice_id = ? ORDER BY id', 'i', array($inv['id'])));
    $pays = array_map('money_row', q_all('SELECT pay.id, pay.receipt_no, pay.amount, pay.reference, pay.note, pay.received_at, pay.status, pay.void_reason, pay.voided_at, pm.name AS method, u.full_name AS received_by
        FROM payments pay JOIN payment_methods pm ON pm.id = pay.method_id JOIN users u ON u.id = pay.received_by WHERE pay.invoice_id = ? ORDER BY pay.id', 'i', array($inv['id'])));
    json_out(array('ok' => true, 'invoice' => $inv, 'items' => $items, 'payments' => $pays, 'hospital' => hospital_name(), 'currency' => currency_symbol()));

case 'patient_search':                                         // minimal details only (no clinical information)
    need_perm('billing.create');
    $q = get_clean('q', 60);
    if (mb_strlen($q) < 2) { json_out(array('ok' => true, 'patients' => array())); }
    $where = " WHERE p.archived_at IS NULL AND (CONCAT(p.first_name, ' ', p.last_name) LIKE ? OR p.phone LIKE ? OR CONCAT('P-', p.id) LIKE ?)"; $types = 'sss'; $params = array("%$q%", "%$q%", "%$q%");
    if (!has_perm('billing.view_all') && !has_perm('patients.view_all')) { list($sc, $st, $sp) = patient_scope('p'); $where .= $sc; $types .= $st; $params = array_merge($params, $sp); }
    json_out(array('ok' => true, 'patients' => q_all('SELECT p.id, p.first_name, p.last_name, p.phone FROM patients p' . $where . ' ORDER BY p.id DESC LIMIT 8', $types, $params)));

case 'catalog':
    need_any_perm(array('billing.view', 'billing.create'));
    json_out(array('ok' => true, 'services' => array_map('money_row', q_all('SELECT id, name, category, unit_price FROM service_catalog WHERE is_active = 1 ORDER BY category, name'))));

case 'methods':
    need_any_perm(array('billing.view', 'billing.create', 'payments.create', 'billing.manage'));
    $all = has_perm('billing.manage');
    json_out(array('ok' => true, 'methods' => q_all('SELECT id, code, name, is_implemented, is_active, requires_reference FROM payment_methods' . ($all ? '' : ' WHERE is_active = 1 AND is_implemented = 1') . ' ORDER BY sort_order')));

case 'save':
    need_post();
    $id = (int)($_POST['id'] ?? 0);
    $me = need_perm($id ? 'billing.edit' : 'billing.create');
    $in = json_decode($_POST['items'] ?? '[]', true);
    $errors = array();
    if (!is_array($in) || count($in) < 1) { $errors[] = 'Add at least one item.'; }
    elseif (count($in) > 30) { $errors[] = 'An invoice can have at most 30 items.'; }
    $lines = array(); $subtotal = 0;
    foreach ((is_array($in) ? $in : array()) as $n => $row) {
        $label = 'Item ' . ($n + 1) . ': ';
        $qty = $row['quantity'] ?? '';
        if (!is_numeric($qty) || (int)$qty != $qty || (int)$qty < 1 || (int)$qty > 999) { $errors[] = $label . 'quantity must be a whole number from 1 to 999.'; continue; }
        $qty = (int)$qty; $desc = trim((string)($row['description'] ?? '')); $svc_id = (int)($row['service_id'] ?? 0);
        if ($svc_id > 0) {                                     // catalog items always use the catalog price (the server decides)
            $svc = q_one('SELECT id, name, unit_price FROM service_catalog WHERE id = ? AND is_active = 1', 'i', array($svc_id));
            if (!$svc) { $errors[] = $label . 'this service is not available.'; continue; }
            $price = parse_money($svc['unit_price']); if ($desc === '') { $desc = $svc['name']; }
        } else {
            $price = parse_money($row['unit_price'] ?? '');
            if ($price === null || $price <= 0) { $errors[] = $label . 'enter a price greater than zero (for example 250 or 250.50).'; continue; }
        }
        if (mb_strlen($desc) < 2 || mb_strlen($desc) > 200) { $errors[] = $label . 'description must be 2-200 characters.'; continue; }
        $line = $price * $qty; $subtotal += $line;
        $lines[] = array($svc_id > 0 ? $svc_id : null, $desc, $qty, $price, $line);
    }
    if ($subtotal > 9999999999) { $errors[] = 'The invoice total is too large.'; }
    $discount = 0;
    if (trim((string)($_POST['discount_amount'] ?? '')) !== '') {
        $discount = parse_money($_POST['discount_amount']);
        if ($discount === null) { $errors[] = 'Enter the discount as an amount, for example 100 or 100.50.'; $discount = 0; }
    }
    if ($discount > 0 && !has_perm('billing.discount')) { $errors[] = 'You do not have permission to give discounts.'; }
    if ($discount > $subtotal) { $errors[] = 'The discount cannot be larger than the subtotal.'; }
    if (!$errors && $subtotal - $discount <= 0) { $errors[] = 'The invoice total must be greater than zero.'; }
    $due = clean('due_date', 10) ?: date('Y-m-d', strtotime('+' . max(0, (int)setting('invoice_due_days', 7)) . ' days'));
    if (!valid_date($due)) { $errors[] = 'Enter a valid due date.'; }
    $notes = clean('notes', 255);
    if ($id) {
        $inv = invoice_or_fail($id);
        if ($inv['status'] !== 'Unpaid' || parse_money($inv['paid_amount']) !== 0) { $errors[] = 'Only unpaid invoices without payments can be edited.'; }
        $patient_id = (int)$inv['patient_id'];
    } else {
        $patient_id = (int)can_bill_patient($_POST['patient_id'] ?? 0)['id'];
    }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    $total = $subtotal - $discount;
    $id = in_transaction(function () use ($id, $patient_id, $subtotal, $discount, $total, $due, $notes, $lines, $me) {
        if ($id) {
            q_exec('UPDATE invoices SET subtotal = ?, discount_amount = ?, total_amount = ?, due_date = ?, notes = ? WHERE id = ?', 'sssssi', array(cents_to_str($subtotal), cents_to_str($discount), cents_to_str($total), $due, $notes ?: null, $id));
            q_exec('DELETE FROM invoice_items WHERE invoice_id = ?', 'i', array($id));
        } else {
            $id = q_exec("INSERT INTO invoices (patient_id, status, subtotal, discount_amount, total_amount, paid_amount, due_date, notes, created_by) VALUES (?, 'Unpaid', ?, ?, ?, 0, ?, ?, ?)", 'isssssi',
                         array($patient_id, cents_to_str($subtotal), cents_to_str($discount), cents_to_str($total), $due, $notes ?: null, $me['id']))['id'];
            q_exec('UPDATE invoices SET invoice_no = ? WHERE id = ?', 'si', array(sprintf('INV-%s-%06d', date('Y'), $id), $id));
        }
        foreach ($lines as $l) {
            q_exec('INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total) VALUES (?, ?, ?, ?, ?, ?)', 'iisiss', array($id, $l[0], $l[1], $l[2], cents_to_str($l[3]), cents_to_str($l[4])));
        }
        return $id;
    });
    audit(($_POST['id'] ?? '') ? 'invoice_updated' : 'invoice_created', 'invoice', $id, 'total ' . cents_to_str($total) . ' for patient ' . $patient_id);
    json_out(array('ok' => true, 'id' => $id, 'message' => 'Invoice saved.'));

case 'pay':
    need_post(); $me = need_perm('payments.create');
    $inv = invoice_or_fail($_POST['invoice_id'] ?? 0);
    $amount = parse_money($_POST['amount'] ?? '');
    if ($amount === null || $amount <= 0) { fail('Enter the amount received, for example 500 or 500.50.'); }
    $method = q_one('SELECT * FROM payment_methods WHERE id = ? AND is_active = 1 AND is_implemented = 1', 'i', array((int)($_POST['method_id'] ?? 0)));
    if (!$method) { fail('This payment method is not available.'); }
    $ref = clean('reference', 80);
    if ($method['requires_reference'] && $ref === '') { fail('Enter the payment reference.'); }
    $pid = in_transaction(function () use ($inv, $amount, $method, $ref, $me) {
        $row = q_one('SELECT total_amount, paid_amount, status FROM invoices WHERE id = ? FOR UPDATE', 'i', array($inv['id']));   // lock: two cashiers cannot pay the same invoice twice
        if ($row['status'] === 'Cancelled') { fail('This invoice is cancelled.', 409); }
        if ($row['status'] === 'Paid') { fail('This invoice is already fully paid.', 409); }
        $balance = parse_money($row['total_amount']) - parse_money($row['paid_amount']);
        if ($amount > $balance) { fail('The amount is more than the balance due (' . cents_to_str($balance) . ').'); }
        $pid = q_exec('INSERT INTO payments (invoice_id, amount, method_id, reference, note, received_by) VALUES (?, ?, ?, ?, ?, ?)', 'isissi',
                      array($inv['id'], cents_to_str($amount), $method['id'], $ref ?: null, clean('note', 255) ?: null, $me['id']))['id'];
        q_exec('UPDATE payments SET receipt_no = ? WHERE id = ?', 'si', array(sprintf('RCT-%s-%06d', date('Y'), $pid), $pid));
        recalc_invoice($inv['id']);
        return $pid;
    });
    audit('payment_received', 'payment', $pid, sprintf('RCT-%s-%06d', date('Y'), $pid) . ' ' . cents_to_str($amount) . ' ' . $method['name'] . ' for ' . $inv['invoice_no']);
    json_out(array('ok' => true, 'payment_id' => $pid, 'message' => 'Payment of ' . currency_symbol() . ' ' . cents_to_str($amount) . ' received.'));

case 'void_payment':
    need_post(); $me = need_perm('payments.void');
    $pay = q_one('SELECT * FROM payments WHERE id = ?', 'i', array((int)($_POST['id'] ?? 0)));
    if (!$pay) { fail('Payment not found.', 404); }
    invoice_or_fail($pay['invoice_id']);
    $reason = clean('reason', 255);
    if (mb_strlen($reason) < 5) { fail('Write the reason for voiding this payment (at least 5 characters).'); }
    in_transaction(function () use ($pay, $reason, $me) {
        q_one('SELECT id FROM invoices WHERE id = ? FOR UPDATE', 'i', array($pay['invoice_id']));
        $n = q_exec("UPDATE payments SET status = 'Voided', voided_by = ?, voided_at = NOW(), void_reason = ? WHERE id = ? AND status = 'Completed'", 'isi', array($me['id'], $reason, $pay['id']))['rows'];
        if ($n !== 1) { fail('This payment was already voided.', 409); }
        recalc_invoice($pay['invoice_id']);
    });
    audit('payment_voided', 'payment', $pay['id'], $pay['receipt_no'] . ' ' . $pay['amount'] . ': ' . $reason);
    notify_permission('billing.manage', 'billing', 'Payment voided', $pay['receipt_no'] . ' was voided: ' . $reason, 'billing.html', $me['id']);
    json_out(array('ok' => true, 'message' => 'Payment voided. The invoice balance was updated.'));

case 'cancel':
    need_post(); need_perm('billing.cancel');
    $inv = invoice_or_fail($_POST['id'] ?? 0);
    $reason = clean('reason', 255);
    if (mb_strlen($reason) < 5) { fail('Write the reason for cancelling this invoice (at least 5 characters).'); }
    in_transaction(function () use ($inv, $reason) {
        $row = q_one('SELECT status, paid_amount FROM invoices WHERE id = ? FOR UPDATE', 'i', array($inv['id']));
        if ($row['status'] !== 'Unpaid' || parse_money($row['paid_amount']) !== 0) { fail('Only unpaid invoices can be cancelled. Void the payments first.', 409); }
        q_exec("UPDATE invoices SET status = 'Cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ? WHERE id = ?", 'isi', array(me()['id'], $reason, $inv['id']));
    });
    audit('invoice_cancelled', 'invoice', $inv['id'], $inv['invoice_no'] . ': ' . $reason);
    json_out(array('ok' => true, 'message' => 'Invoice cancelled.'));

case 'export':
    need_perm('billing.export');
    list($where, $types, $params) = bill_filter();
    $rows = q_all(INV_SELECT . $where . ' ORDER BY i.id DESC LIMIT 5000', $types, $params);
    audit('billing_exported', 'invoice', null, count($rows) . ' rows');
    $out = array();
    foreach ($rows as $r) { $r = money_row($r); $out[] = array($r['invoice_no'], substr($r['created_at'], 0, 10), 'P-' . $r['patient_id'] . ' ' . $r['first_name'] . ' ' . $r['last_name'], $r['total_amount'], $r['paid_amount'], $r['balance'], $r['status'], $r['due_date'], $r['created_by_name']); }
    send_export(export_format(), 'Invoices', array('Invoice', 'Date', 'Patient', 'Total (' . currency_symbol() . ')', 'Paid', 'Balance', 'Status', 'Due date', 'Created by'), $out);

case 'catalog_admin':
    need_perm('billing.manage');
    json_out(array('ok' => true, 'services' => array_map('money_row', q_all('SELECT id, name, category, unit_price, is_active FROM service_catalog ORDER BY category, name')),
                   'categories' => array('Consultation', 'Laboratory', 'Radiology', 'Procedure', 'Room', 'Pharmacy', 'Other')));

case 'service_save':
    need_post(); need_perm('billing.manage');
    $id = (int)($_POST['id'] ?? 0); $name = clean('name', 120); $cat = $_POST['category'] ?? ''; $price = parse_money($_POST['unit_price'] ?? '');
    $errors = array();
    if (mb_strlen($name) < 2) { $errors[] = 'Enter the service name.'; }
    if (!in_array($cat, array('Consultation', 'Laboratory', 'Radiology', 'Procedure', 'Room', 'Pharmacy', 'Other'), true)) { $errors[] = 'Choose a category.'; }
    if ($price === null || $price <= 0) { $errors[] = 'Enter a price greater than zero.'; }
    if (!$errors && q_one('SELECT id FROM service_catalog WHERE name = ? AND id <> ?', 'si', array($name, $id))) { $errors[] = 'A service with this name already exists.'; }
    if ($errors) { json_out(array('ok' => false, 'errors' => $errors)); }
    if ($id) { q_exec('UPDATE service_catalog SET name = ?, category = ?, unit_price = ? WHERE id = ?', 'sssi', array($name, $cat, cents_to_str($price), $id)); }
    else { $id = q_exec('INSERT INTO service_catalog (name, category, unit_price) VALUES (?, ?, ?)', 'sss', array($name, $cat, cents_to_str($price)))['id']; }
    audit('service_saved', 'service', $id, $name . ' ' . cents_to_str($price));
    json_out(array('ok' => true, 'message' => 'Service saved. Existing invoices keep their old prices.'));

case 'service_toggle':
    need_post(); need_perm('billing.manage');
    $id = (int)($_POST['id'] ?? 0);
    q_exec('UPDATE service_catalog SET is_active = 1 - is_active WHERE id = ?', 'i', array($id));
    audit('service_toggled', 'service', $id);
    json_out(array('ok' => true, 'message' => 'Service status changed.'));

case 'method_toggle':
    need_post(); need_perm('billing.manage');
    $m = q_one('SELECT * FROM payment_methods WHERE id = ?', 'i', array((int)($_POST['id'] ?? 0)));
    if (!$m) { fail('Payment method not found.', 404); }
    if (!$m['is_active'] && !$m['is_implemented']) { fail('This payment method is planned for the future and cannot be switched on yet.', 409); }
    if ($m['is_active'] && (int)q_val('SELECT COUNT(*) FROM payment_methods WHERE is_active = 1 AND is_implemented = 1 AND id <> ?', 'i', array($m['id'])) < 1) { fail('At least one payment method must stay active.', 409); }
    q_exec('UPDATE payment_methods SET is_active = 1 - is_active WHERE id = ?', 'i', array($m['id']));
    audit('payment_method_toggled', 'payment_method', $m['id'], $m['name']);
    json_out(array('ok' => true, 'message' => 'Payment method updated.'));
}
fail('Unknown action.', 400);
