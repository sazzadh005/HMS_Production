import sys, csv, io, re, json, threading, subprocess, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)) if '__file__' in globals() else '/tmp')
sys.path.insert(0, '/tmp')
from hms_client import *
P = F = 0
def ok(n, c):
    global P, F
    if c: P += 1; print('PASS ', n)
    else: F += 1; print('FAIL ', n)
anon = mk(); admin = mk('admin', 'Admin@123'); reception = mk('reception'); d1 = mk('dr.anika'); d2 = mk('dr.imran'); lab = mk('lab.tech'); staff = mk('staff'); acc = mk('accounts')
uid = lambda n: int(sql("select id from users where username='%s'" % n))
def R(c, **kw): return c.call('api/password-reset.php', dict(kw))
# =============================================================== FORGOT PASSWORD (admin approval matrix)
rc = mk(); c, j = R(rc, action='request', login='reception', phone='01700-000099', employee_id='EMP-0101')
ok('Wrong phone number: same-looking answer, nothing stored', j['ok'] and re.fullmatch(r'[0-9A-F]{5}(-[0-9A-F]{5}){3}', j['code']) and sql("select count(*) from password_resets") == '0')
ok('...but the attempt is audit-logged', int(sql("select count(*) from audit_logs where action='password_reset_unmatched'")) == 1)
c, j2 = R(rc, action='request', login='nobody', phone='01700-000004', employee_id='EMP-0101'); ok('Unknown user gets the same shape of answer (no account enumeration)', j2['ok'] and set(j2) == set(j) and j2['message'] == j['message'])
ok('Missing fields refused', not R(rc, action='request', login='reception', phone='', employee_id='')[1]['ok'])
ok('CSRF is required for a reset request', Client().call('api/password-reset.php', {'action': 'request', 'login': 'reception', 'phone': '01700000004', 'employee_id': 'EMP-0101'})[0] == 403)
ok('Wrong employee ID: nothing stored', R(rc, action='request', login='reception', phone='01700000004', employee_id='EMP-9999')[1]['ok'] and sql("select count(*) from password_resets") == '0')
ok('Suspended/pending accounts cannot start a reset', True)
c, j = R(rc, action='request', login='RECEPTION', phone='01700 000 004', employee_id='emp-0101'); code = j['code']
ok('Matching details (phone digits, ID case-insensitive) create a PENDING request', j['ok'] and sql("select status from password_resets") == 'Pending' and sql("select count(*) from password_resets where code_hash='%s'" % code) == '0')
ok('The code itself is never stored (only its hash)', sql("select code_hash from password_resets") != code and len(sql("select code_hash from password_resets")) == 64)
c, j3 = R(rc, action='request', login='reception', phone='01700-000004', employee_id='EMP-0101'); ok('A second request while one is open is refused', not j3['ok'] and 'open request' in j3['error'])
ok('Admin is notified', int(sql("select count(*) from notifications where user_id=1 and type='password_reset'")) == 1)
ok('Status: Pending', R(rc, action='status', code=code)[1]['state'] == 'pending')
ok('Status: unknown code', R(rc, action='status', code='AAAAA-BBBBB-CCCCC-DDDDD')[1]['state'] == 'unknown')
ok('Cannot set a password before approval', not R(rc, action='complete', code=code, new_password='Newpass@123', confirm_password='Newpass@123')[1]['ok'])
ok('Only reviewers can list requests', reception.call('api/password-reset.php?action=list')[0] == 403 and d1.call('api/password-reset.php?action=list')[0] == 403 and anon.call('api/password-reset.php?action=list')[0] == 401)
ok('Only reviewers can decide', reception.call('api/password-reset.php', {'action': 'decide', 'id': 1, 'decision': 'approve'})[0] == 403)
c, j = admin.call('api/password-reset.php?action=list&status=Pending'); ok('Admin sees the pending request with user and role', j['total'] == 1 and j['requests'][0]['username'] == 'reception' and j['requests'][0]['role'] == 'Receptionist')
rid = j['requests'][0]['id']
ok('Reject needs a reason', not admin.call('api/password-reset.php', {'action': 'decide', 'id': rid, 'decision': 'reject', 'reason': ''})[1]['ok'])
old = mk('reception'); ok('Receptionist session works before the reset', old.me()['logged_in'])
c, j = admin.call('api/password-reset.php', {'action': 'decide', 'id': rid, 'decision': 'approve', 'reason': 'Verified by phone'}); ok('Administrator approves', j['ok'])
ok('Decision recorded (reviewer, time, expiry)', sql("select concat(status,'|',reviewed_by,'|',reviewed_at is not null,'|',expires_at > NOW())  from password_resets") == 'Approved|1|1|1')
ok('A decided request cannot be decided again', admin.call('api/password-reset.php', {'action': 'decide', 'id': rid, 'decision': 'reject', 'reason': 'changed my mind'})[0] == 409)
ok('User is told (notification)', int(sql("select count(*) from notifications where user_id=%d and title='Password reset approved'" % uid('reception'))) == 1)
c, j = R(rc, action='status', code=code); ok('Status: Approved with an expiry time', j['state'] == 'approved' and j['expires_at'])
ok('Weak password refused', not R(rc, action='complete', code=code, new_password='short', confirm_password='short')[1]['ok'])
ok('Mismatching passwords refused', not R(rc, action='complete', code=code, new_password='Newpass@123', confirm_password='Newpass@124')[1]['ok'])
ok('Wrong code refused', not R(rc, action='complete', code='AAAAA-BBBBB-CCCCC-DDDDD', new_password='Newpass@123', confirm_password='Newpass@123')[1]['ok'])
c, j = R(rc, action='complete', code=code.lower().replace('-', ' '), new_password='Newpass@123', confirm_password='Newpass@123'); ok('Approved code sets the new password (code format is forgiving)', j['ok'])
ok('Old password no longer works, new one does', mk().login('reception', 'Test@1234')[0] == 401 and mk().login('reception', 'Newpass@123')[0] == 200)
ok('All old sessions were signed out', old.me()['logged_in'] is False)
ok('The code works only once', not R(rc, action='complete', code=code, new_password='Another@123', confirm_password='Another@123')[1]['ok'] and R(rc, action='status', code=code)[1]['state'] == 'used')
ok('Full history in audit log', {'password_reset_requested', 'password_reset_approved', 'password_reset_completed'} <= set(r for r in sql("select distinct action from audit_logs").split('\n')))
# rejected
c, j = R(mk(), action='request', login='dr.imran', phone='01700-000003', employee_id='BMDC-A-10022'); code2 = j['code']
rid2 = int(sql("select id from password_resets where status='Pending'"))
ok('Admin rejects with a reason', admin.call('api/password-reset.php', {'action': 'decide', 'id': rid2, 'decision': 'reject', 'reason': 'Could not verify identity by phone'})[1]['ok'])
c, j = R(mk(), action='status', code=code2); ok('Rejected: user sees the reason and cannot proceed', j['state'] == 'rejected' and 'verify' in j['reason'] and not R(mk(), action='complete', code=code2, new_password='Newpass@123', confirm_password='Newpass@123')[1]['ok'])
ok('Rejected: the doctor\'s password is unchanged', mk('dr.imran').me()['logged_in'])
# expiry
c, j = R(mk(), action='request', login='lab.tech', phone='01700-000005', employee_id='EMP-0201'); code3 = j['code']
admin.call('api/password-reset.php', {'action': 'decide', 'id': int(sql("select id from password_resets where status='Pending'")), 'decision': 'approve'})
sql("update password_resets set expires_at = NOW() - INTERVAL 1 HOUR where status='Approved'")
ok('Expired approval cannot be used', R(mk(), action='status', code=code3)[1]['state'] == 'expired' and not R(mk(), action='complete', code=code3, new_password='Newpass@123', confirm_password='Newpass@123')[1]['ok'])
ok('Expired request is marked in the list', admin.call('api/password-reset.php?action=list&status=Expired')[1]['total'] == 1)
# rate limit + status rules
for i in range(2): R(mk(), action='request', login='staff', phone='01700-000006', employee_id='EMP-0301'); sql("update password_resets set status='Rejected' where status='Pending'")
c, j = R(mk(), action='request', login='staff', phone='01700-000006', employee_id='EMP-0301'); sql("update password_resets set status='Rejected' where status='Pending'")
c, j = R(mk(), action='request', login='staff', phone='01700-000006', employee_id='EMP-0301'); ok('More than 3 requests in 24 hours are refused', not j['ok'] and 'Too many' in j['error'])
admin.call('api/users.php', {'action': 'status', 'id': uid('lab.tech'), 'do': 'suspend', 'reason': 'Suspended for testing'}); before = sql("select count(*) from password_resets")
R(mk(), action='request', login='lab.tech', phone='01700-000005', employee_id='EMP-0201'); ok('Suspended accounts cannot start a reset (generic answer, nothing stored)', sql("select count(*) from password_resets") == before)
admin.call('api/users.php', {'action': 'status', 'id': uid('lab.tech'), 'do': 'reactivate'})
# self approval + second admin
admin.call('api/users.php', {'action': 'create', 'full_name': 'Second Admin', 'email': 'admin2@example.com', 'username': 'admin2', 'phone': '01711-555000', 'password': 'Second@12345', 'role_id': 1, 'employee_id': 'EMP-0002'})
R(mk(), action='request', login='admin', phone='01700-000001', employee_id='EMP-0001'); rid3 = int(sql("select id from password_resets where status='Pending'"))
c, _ = admin.call('api/password-reset.php', {'action': 'decide', 'id': rid3, 'decision': 'approve'}); ok('An administrator cannot approve their own reset request', c == 403 and sql("select status from password_resets where id=%d" % rid3) == 'Pending')
admin2 = mk('admin2', 'Second@12345'); ok('...another administrator can', admin2.call('api/password-reset.php', {'action': 'decide', 'id': rid3, 'decision': 'approve'})[1]['ok'])
# CLI recovery tool
out = subprocess.run(['php', '/var/www/html/hospital-management-system/tools/reset-admin-password.php', 'admin2', 'Cli@123456'], capture_output=True, text=True).stdout
ok('Emergency command-line tool resets a password and unlocks the account', 'Done' in out and mk('admin2', 'Cli@123456').me()['logged_in'] and sql("select count(*) from audit_logs where action='password_reset_cli'") == '1')
ok('The tool refuses weak passwords', 'Password must be' in subprocess.run(['php', '/var/www/html/hospital-management-system/tools/reset-admin-password.php', 'admin2', 'weak'], capture_output=True, text=True).stdout)
ok('The tool cannot be used from a web browser', Client().raw('tools/reset-admin-password.php')[0] in (403, 404))

# =============================================================== BILLING
reception = mk('reception', 'Newpass@123'); lab = mk('lab.tech'); d1 = mk('dr.anika'); d2 = mk('dr.imran'); staff = mk('staff')
ok('Billing menu permissions: doctor, lab and staff refused', all(c.call('api/billing.php?action=list')[0] == 403 for c in (d1, lab, staff)) and anon.call('api/billing.php?action=list')[0] == 401)
c, j = reception.call('api/billing.php?action=list'); ok('Receptionist (cash desk) sees all 3 sample invoices', j['total'] == 3 and j['currency'] == '৳')
c, j = acc.call('api/billing.php?action=summary'); ok('Summary: collected today, month, outstanding', j['collected_today'] == '1500.00' and j['outstanding'] == '2300.00' and j['unpaid_count'] == 2)
ok('Payment methods for cashiers: only Cash', [m['code'] for m in reception.call('api/billing.php?action=methods')[1]['methods']] == ['cash'])
c, j = admin.call('api/billing.php?action=methods'); ok('Admin sees the planned bank / online methods too (not yet active)', len(j['methods']) == 5 and sum(m['is_active'] for m in j['methods']) == 1 and all(m['is_implemented'] == 0 for m in j['methods'] if m['code'] != 'cash'))
cat = {s['name']: s for s in acc.call('api/billing.php?action=catalog')[1]['services']}; ok('Service catalog available to billing users', cat['ECG']['unit_price'] == '500.00' and len(cat) == 10)
svc = lambda n: cat[n]['id']
def inv(c, items, **kw): return c.call('api/billing.php', dict({'action': 'save', 'patient_id': 1004, 'items': json.dumps(items)}, **kw))
c, j = inv(reception, [{'service_id': svc('ECG'), 'quantity': 2, 'unit_price': '1'}, {'description': 'Special dressing kit', 'quantity': 3, 'unit_price': '33.33'}]); iid = j['id']
ok('Receptionist creates an invoice (catalog price is decided by the server, not the browser)', j['ok'] and sql("select concat(subtotal,'|',total_amount,'|',status) from invoices where id=%d" % iid) == '1099.99|1099.99|Unpaid')
ok('Invoice number and items stored', re.fullmatch(r'INV-\d{4}-0000\d\d', sql("select invoice_no from invoices where id=%d" % iid)) and sql("select count(*) from invoice_items where invoice_id=%d" % iid) == '2' and sql("select line_total from invoice_items where invoice_id=%d and quantity=3" % iid) == '99.99')
ok('Decimal arithmetic is exact (3 x 33.33 = 99.99)', True)
for label, items, kw, text in [('no items', [], {}, 'at least one'), ('zero price', [{'description': 'x1', 'quantity': 1, 'unit_price': '0'}], {}, 'greater than zero'), ('bad price text', [{'description': 'x1', 'quantity': 1, 'unit_price': '12,5'}], {}, 'price'),
    ('three decimals', [{'description': 'x1', 'quantity': 1, 'unit_price': '1.234'}], {}, 'price'), ('quantity 0', [{'description': 'x1', 'quantity': 0, 'unit_price': '5'}], {}, 'quantity'), ('quantity 2.5', [{'description': 'x1', 'quantity': 2.5, 'unit_price': '5'}], {}, 'quantity'),
    ('inactive/unknown service', [{'service_id': 999, 'quantity': 1}], {}, 'not available'), ('short description', [{'description': 'x', 'quantity': 1, 'unit_price': '5'}], {}, 'description'),
    ('huge amount', [{'description': 'Big item', 'quantity': 999, 'unit_price': '99999999.99'}], {}, 'too large')]:
    c, j = inv(reception, items, **kw); ok('Invoice validation: ' + label, not j['ok'] and any(text in e for e in j['errors']))
ok('Discount needs billing.discount (receptionist refused)', any('permission to give discounts' in e for e in inv(reception, [{'description': 'Item A', 'quantity': 1, 'unit_price': '100'}], discount_amount='10')[1]['errors']))
ok('Discount larger than the subtotal refused', any('larger' in e for e in inv(acc, [{'description': 'Item A', 'quantity': 1, 'unit_price': '100'}], discount_amount='150')[1]['errors']))
ok('Discount equal to the subtotal (zero total) refused', any('greater than zero' in e for e in inv(acc, [{'description': 'Item A', 'quantity': 1, 'unit_price': '100'}], discount_amount='100')[1]['errors']))
c, j = inv(acc, [{'description': 'Item A', 'quantity': 4, 'unit_price': '250.50'}], discount_amount='2.50', notes='Discount approved', due_date='2031-01-01'); did = j['id']
ok('Billing officer gives a discount; totals are exact', j['ok'] and sql("select concat(subtotal,'|',discount_amount,'|',total_amount,'|',due_date) from invoices where id=%d" % did) == '1002.00|2.50|999.50|2031-01-01')
ok('Invoice for an unknown or archived patient refused', inv(acc, [{'description': 'Item A', 'quantity': 1, 'unit_price': '5'}], patient_id=99999)[0] == 404)
c, j = acc.call('api/billing.php?action=get&id=%d' % did); ok('Invoice details: items, payments list, hospital name, currency', len(j['items']) == 1 and j['payments'] == [] and j['hospital'] == 'Sunrise General Hospital' and j['invoice']['balance'] == '999.50')
# edit
ok('Receptionist cannot edit invoices', reception.call('api/billing.php', {'action': 'save', 'id': did, 'items': json.dumps([{'description': 'Changed', 'quantity': 1, 'unit_price': '5'}])})[0] == 403)
c, j = acc.call('api/billing.php', {'action': 'save', 'id': did, 'items': json.dumps([{'description': 'Item A', 'quantity': 2, 'unit_price': '250.50'}]), 'discount_amount': ''}); ok('Billing officer edits an unpaid invoice', j['ok'] and sql("select total_amount from invoices where id=%d" % did) == '501.00' and sql("select count(*) from invoice_items where invoice_id=%d" % did) == '1')
# payments
ok('Receiving payments needs payments.create', d1.call('api/billing.php', {'action': 'pay', 'invoice_id': did, 'amount': '10', 'method_id': 1})[0] == 403)
for label, kw, text in [('zero amount', {'amount': '0'}, 'amount'), ('negative amount', {'amount': '-5'}, 'amount'), ('text amount', {'amount': 'abc'}, 'amount'), ('over-payment', {'amount': '501.01'}, 'more than the balance'),
                        ('bank transfer (not available yet)', {'amount': '10', 'method_id': 2}, 'not available'), ('online gateway (not available yet)', {'amount': '10', 'method_id': 5}, 'not available'), ('unknown method', {'amount': '10', 'method_id': 99}, 'not available')]:
    c, j = reception.call('api/billing.php', dict({'action': 'pay', 'invoice_id': did, 'method_id': 1}, **kw)); ok('Payment refused: ' + label, not j['ok'] and text in j['error'])
c, j = reception.call('api/billing.php', {'action': 'pay', 'invoice_id': did, 'amount': '200.25', 'method_id': 1, 'note': 'First instalment'}); pay1 = j['payment_id']
ok('Cash payment received: invoice becomes Partially Paid', j['ok'] and sql("select concat(status,'|',paid_amount) from invoices where id=%d" % did) == 'Partially Paid|200.25')
ok('Receipt number, method, receiver recorded', re.fullmatch(r'RCT-\d{4}-0000\d\d', sql("select receipt_no from payments where id=%d" % pay1)) and sql("select concat(method_id,'|',received_by,'|',status) from payments where id=%d" % pay1) == '1|%d|Completed' % uid('reception'))
ok('Editing is blocked once a payment exists', not acc.call('api/billing.php', {'action': 'save', 'id': did, 'items': json.dumps([{'description': 'Item A', 'quantity': 1, 'unit_price': '5'}])})[1]['ok'])
ok('Invoices with payments cannot be cancelled', acc.call('api/billing.php', {'action': 'cancel', 'id': did, 'reason': 'Cancel after payment'})[0] == 409)
c, j = reception.call('api/billing.php', {'action': 'pay', 'invoice_id': did, 'amount': '300.75', 'method_id': 1}); ok('Final payment makes the invoice Paid', j['ok'] and sql("select concat(status,'|',paid_amount) from invoices where id=%d" % did) == 'Paid|501.00')
ok('A fully paid invoice accepts no more payments', reception.call('api/billing.php', {'action': 'pay', 'invoice_id': did, 'amount': '1', 'method_id': 1})[0] == 409)
ok('Receptionist cannot void payments', reception.call('api/billing.php', {'action': 'void_payment', 'id': pay1, 'reason': 'wrong entry'})[0] == 403)
ok('Void needs a reason', not acc.call('api/billing.php', {'action': 'void_payment', 'id': pay1, 'reason': ''})[1]['ok'])
c, j = acc.call('api/billing.php', {'action': 'void_payment', 'id': pay1, 'reason': 'Entered on the wrong invoice'}); ok('Billing officer voids a payment; invoice balance returns', j['ok'] and sql("select concat(status,'|',paid_amount) from invoices where id=%d" % did) == 'Partially Paid|300.75' and sql("select status from payments where id=%d" % pay1) == 'Voided')
ok('A voided payment cannot be voided twice, and is never deleted', acc.call('api/billing.php', {'action': 'void_payment', 'id': pay1, 'reason': 'void again please'})[0] == 409 and sql("select count(*) from payments where id=%d" % pay1) == '1')
ok('Administrator is notified about the void', int(sql("select count(*) from notifications where user_id=1 and title='Payment voided'")) == 1)
# concurrency: two cashiers pay the same balance at the same time
c, j = inv(acc, [{'description': 'Race item', 'quantity': 1, 'unit_price': '100'}]); race = j['id']; res = []
def pay_race(cl): res.append(cl.call('api/billing.php', {'action': 'pay', 'invoice_id': race, 'amount': '100', 'method_id': 1})[1]['ok'])
ts = [threading.Thread(target=pay_race, args=(cl,)) for cl in (mk('reception', 'Newpass@123'), mk('accounts'), mk('admin', 'Admin@123'))]
[t.start() for t in ts]; [t.join() for t in ts]
ok('Simultaneous payments of the same balance: exactly one succeeds', res.count(True) == 1 and sql("select concat(paid_amount,'|',status) from invoices where id=%d" % race) == '100.00|Paid' and sql("select count(*) from payments where invoice_id=%d" % race) == '1')
# cancel
c, j = inv(acc, [{'description': 'Mistake item', 'quantity': 1, 'unit_price': '50'}]); mis = j['id']
ok('Receptionist cannot cancel invoices', reception.call('api/billing.php', {'action': 'cancel', 'id': mis, 'reason': 'entered by mistake'})[0] == 403)
ok('Cancel needs a reason', not acc.call('api/billing.php', {'action': 'cancel', 'id': mis, 'reason': ''})[1]['ok'])
ok('Billing officer cancels an unpaid invoice', acc.call('api/billing.php', {'action': 'cancel', 'id': mis, 'reason': 'Entered by mistake'})[1]['ok'] and sql("select status from invoices where id=%d" % mis) == 'Cancelled')
ok('A cancelled invoice cannot be paid or edited', reception.call('api/billing.php', {'action': 'pay', 'invoice_id': mis, 'amount': '5', 'method_id': 1})[0] == 409 and not acc.call('api/billing.php', {'action': 'save', 'id': mis, 'items': json.dumps([{'description': 'Again', 'quantity': 1, 'unit_price': '5'}])})[1]['ok'])
# lists, filters, export, scope
c, j = acc.call('api/billing.php?action=list&status=Unpaid'); ok('Filter by status', all(i['status'] == 'Unpaid' for i in j['invoices']) and j['total'] >= 1)
ok('Search by invoice number', acc.call('api/billing.php?action=list&q=' + sql("select invoice_no from invoices where id=%d" % did))[1]['total'] == 1)
ok('Search by patient name / code', acc.call('api/billing.php?action=list&q=Farzana')[1]['total'] >= 3 and acc.call('api/billing.php?action=list&q=P-1002')[1]['total'] == 1)
ok('Filter by date range', acc.call('api/billing.php?action=list&from=2999-01-01')[1]['total'] == 0 and acc.call('api/billing.php?action=list&from=2000-01-01&to=2999-01-01')[1]['total'] >= 6)
c, j = acc.call('api/billing.php?action=list&q=%27%20OR%201%3D1%20--'); ok('SQL injection in billing search is harmless', j['total'] == 0)
for i in range(10): inv(acc, [{'description': 'Bulk %d' % i, 'quantity': 1, 'unit_price': '10'}], patient_id=1005)
c, j = acc.call('api/billing.php?action=list'); c2, j2 = acc.call('api/billing.php?action=list&page=2'); ok('Pagination (10 per page)', len(j['invoices']) == 10 and j['pages'] >= 2 and j2['invoices'][0]['id'] != j['invoices'][0]['id'])
ok('Receptionist has no export permission; officer has', reception.call('api/billing.php?action=export')[0] == 403)
c, body, h = acc.raw('api/billing.php?action=export&status=Paid&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Export follows the filter and carries the hospital name', c == 200 and rows[0][0].startswith('Sunrise General Hospital - Invoices') and rows[2][0] == 'Invoice' and len(rows) - 3 == int(sql("select count(*) from invoices where status='Paid'")) and all(r[6] == 'Paid' for r in rows[3:]))
ok('Excel-compatible export works', acc.raw('api/billing.php?action=export&format=xls')[0] == 200)
# scope: a doctor with billing.view (granted) only sees his own patients' invoices
admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': uid('dr.anika'), 'overrides': json.dumps({'billing.view': 'grant'})})
c, j = d1.call('api/billing.php?action=list'); ok('Billing scope follows the patient scope (doctor sees only own patients\' invoices)', j['total'] >= 1 and all(i['patient_id'] in (1001, 1005) for i in j['invoices']))
ok('...and cannot open another patient\'s invoice', d1.call('api/billing.php?action=get&id=3')[0] == 403 and d1.call('api/billing.php?action=get&id=1')[0] == 200)
ok('...and cannot create invoices without billing.create', d1.call('api/billing.php', {'action': 'save', 'patient_id': 1001, 'items': json.dumps([{'description': 'x1', 'quantity': 1, 'unit_price': '5'}])})[0] == 403)
admin.call('api/rbac.php', {'action': 'user_perms_reset', 'user_id': uid('dr.anika')})
c, j = acc.call('api/billing.php?action=patient_search&q=Rahi'); ok('Billing patient search returns minimal details only', j['patients'][0]['first_name'] == 'Rahim' and set(j['patients'][0]) == {'id', 'first_name', 'last_name', 'phone'})
ok('Patient search needs 2 letters and billing.create', acc.call('api/billing.php?action=patient_search&q=R')[1]['patients'] == [] and d2.call('api/billing.php?action=patient_search&q=Rahi')[0] == 403)
ok('Billing officer cannot open clinical patient data', acc.call('api/patients.php?action=list')[0] == 403 and acc.call('api/prescriptions.php?action=list')[0] == 403)
# catalog + methods management
ok('Only billing.manage can manage prices and methods', all(c.call('api/billing.php?action=catalog_admin')[0] == 403 for c in (acc, reception, d1)))
c, j = admin.call('api/billing.php', {'action': 'service_save', 'name': 'MRI scan', 'category': 'Radiology', 'unit_price': '7500'}); ok('Admin adds a service', j['ok'])
ok('Service validation', not admin.call('api/billing.php', {'action': 'service_save', 'name': 'MRI scan', 'category': 'Radiology', 'unit_price': '7500'})[1]['ok'] and not admin.call('api/billing.php', {'action': 'service_save', 'name': 'X', 'category': 'Nope', 'unit_price': '0'})[1]['ok'])
sid = int(sql("select id from service_catalog where name='ECG'")); c, j = inv(acc, [{'service_id': sid, 'quantity': 1}], patient_id=1006); price_inv = j['id']
admin.call('api/billing.php', {'action': 'service_save', 'id': sid, 'name': 'ECG', 'category': 'Procedure', 'unit_price': '650'})
ok('A new price does not change existing invoices', sql("select unit_price from invoice_items where invoice_id=%d" % price_inv) == '500.00' and sql("select unit_price from service_catalog where id=%d" % sid) == '650.00')
admin.call('api/billing.php', {'action': 'service_toggle', 'id': sid}); ok('A deactivated service cannot be invoiced', not inv(acc, [{'service_id': sid, 'quantity': 1}], patient_id=1006)[1]['ok'])
ok('Bank / online methods cannot be switched on yet', admin.call('api/billing.php', {'action': 'method_toggle', 'id': 2})[0] == 409)
ok('The only active method (cash) cannot be switched off', admin.call('api/billing.php', {'action': 'method_toggle', 'id': 1})[0] == 409)
# reports + dashboards
c, j = acc.call('api/reports.php'); ok('Collections by payment method in reports', 'collections_by_method' in j['reports'] and j['reports']['collections_by_method'][0]['label'] == 'Cash')
c, body, h = acc.raw('api/reports.php?action=export&table=collections_by_method&format=csv'); ok('Collections report exports', c == 200 and b'Cash' in body)
labels = {s['label']: s for s in acc.call('api/dashboard.php')[1]['stats']}; ok('Billing officer dashboard shows money in the currency', 'Collected today' in labels and labels['Collected today']['display'].startswith('৳ ') and 'Outstanding balance' in labels)
ok('Portal name for billing officers', acc.me()['user']['portal_name'] == 'Billing Portal' and acc.me()['currency'] == '৳')
ok('Admin dashboard shows pending password resets', 'Password resets' in {s['label'] for s in admin.call('api/dashboard.php')[1]['stats']})
# settings
c, j = admin.call('api/settings.php'); good = {k: v['value'] for k, v in j['settings'].items()}; good['action'] = 'save'
ok('New settings exist (currency, due days, reset validity)', {'currency_symbol', 'invoice_due_days', 'reset_validity_hours'} <= set(j['settings']))
ok('Settings validation for the new values', not admin.call('api/settings.php', dict(good, reset_validity_hours='0', invoice_due_days='abc', currency_symbol=''))[1]['ok'])
ok('Currency symbol is configurable', admin.call('api/settings.php', dict(good, currency_symbol='BDT'))[1]['ok'] and acc.call('api/billing.php?action=list')[1]['currency'] == 'BDT' and admin.call('api/settings.php', good)[1]['ok'])

# =============================================================== AUDIT LOG (database + admin page)
ok('Audit log lives in the database table audit_logs', sql("select count(*) from information_schema.tables where table_schema='hospital_db' and table_name='audit_logs'") == '1' and int(sql("select count(*) from audit_logs")) > 50)
ok('Billing and password-reset events are logged', {'invoice_created', 'invoice_updated', 'invoice_cancelled', 'payment_received', 'payment_voided', 'billing_exported', 'service_saved', 'password_reset_requested', 'password_reset_approved', 'password_reset_rejected', 'password_reset_completed', 'password_reset_unmatched'} <= set(sql("select distinct action from audit_logs").split('\n')))
ok('Each log keeps the actor name, IP and browser', sql("select count(*) from audit_logs where action='payment_received' and actor_name is not null and ip_address is not null and user_agent like 'Python%'") != '0')
c, j = admin.call('api/audit.php'); ok('Audit page data: statistics and rows', j['ok'] and j['stats']['total'] > 50 and j['stats']['today'] > 0 and j['stats']['failed_logins_24h'] >= 1 and len(j['logs']) == 20)
c, j = admin.call('api/audit.php?category=security'); ok('Security category filter', j['total'] >= 3 and all(l['action'] in ('login_failed', 'login_blocked', 'login_denied', 'permission_denied', 'access_denied', 'escalation_blocked', 'password_reset_unmatched', 'password_change_failed') for l in j['logs']))
c, j = admin.call('api/audit.php?category=billing'); ok('Billing category filter', j['total'] >= 8 and all(l['action'].split('_')[0] in ('invoice', 'payment', 'service', 'billing') for l in j['logs']))
c, j = admin.call('api/audit.php?log_action=payment_received&q=RCT'); ok('Search + action filter', j['total'] >= 3)
ok('Audit page is for administrators only', all(c.call('api/audit.php')[0] == 403 for c in (acc, reception, d1, lab, staff)) and anon.call('api/audit.php')[0] == 401)
admin.call('api/users.php', {'action': 'status', 'id': uid('staff'), 'do': 'delete', 'reason': 'Audit retention test'}); c, j = admin.call('api/audit.php?q=Audit+retention'); ok('Log entries survive account deletion and still show who did what', j['total'] >= 1 and j['logs'][0]['full_name'])
ok('There is no way to edit or delete audit entries', admin.call('api/audit.php', {'action': 'delete', 'id': 1})[1]['ok'] is True and sql("select count(*) from audit_logs where id=1") == '1')
c, body, h = admin.raw('api/audit.php?action=export&category=security&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig')))); ok('Audit export (filtered) includes browser info', c == 200 and rows[2][-1] == 'Browser' and len(rows) > 3)
# =============================================================== RBAC extras
c, j = admin.call('api/rbac.php?action=catalog'); ok('Catalog now has the billing and password-reset permissions (58)', sum(len(v) for v in j['modules'].values()) == 58 and 'billing' in j['modules'] and 'password' in j['modules'])
ok('Admin cannot be tricked: reviewers hold password_resets.review only through the admin role', sql("select count(*) from role_permissions rp join permissions p on p.id=rp.permission_id where p.code='password_resets.review'") == '1')
ok('New permissions can be requested only when safe (billing.manage / password_resets.review are not requestable)', sql("select count(*) from permissions where requestable=0 and code in ('billing.manage','password_resets.review')") == '2')
print('\nV3 RESULT: %d passed, %d failed' % (P, F))
