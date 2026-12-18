# Upgrade tests. Usage: python3 t_mig3.py        (needs tests/v2_install.sql and tests/v1_sample_database.sql)
import sys, os, subprocess, json
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__))); sys.path.insert(0, '/tmp')
from hms_client import *
HERE = os.path.dirname(os.path.abspath(__file__))
P = F = 0
def ok(n, c):
    global P, F
    if c: P += 1; print('PASS ', n)
    else: F += 1; print('FAIL ', n)
def run(file):
    subprocess.run('mysql -uroot -e "DROP DATABASE IF EXISTS hospital_db"', shell=True)      # start from an empty server
    r = subprocess.run('mysql -uroot < "%s"' % file, shell=True, capture_output=True, text=True); return r.returncode == 0, r.stderr
def runin(file):
    r = subprocess.run('mysql -uroot hospital_db < "%s"' % file, shell=True, capture_output=True, text=True); return r.returncode == 0, r.stderr
def verify(tag):
    a = Client(); a.get_csrf(); c, j = a.login('admin@hospital.test', 'Admin@123')
    ok(tag + ': existing administrator still signs in', c == 200 and a.me()['user']['role_code'] == 'admin')
    ok(tag + ': existing patients and appointments are intact', a.call('api/patients.php?action=list')[1]['total'] >= 3 and a.call('api/appointments.php?action=list')[1]['total'] >= 2)
    perms = a.perms(); ok(tag + ': administrator received the new permissions', {'billing.manage', 'payments.create', 'password_resets.review'} <= perms)
    ok(tag + ': role list now includes Billing Officer', 'accountant' in sql("select group_concat(code) from roles") and sql("select portal from roles where code='accountant'") == 'billing')
    ok(tag + ': payment methods and services were added', sql("select count(*) from payment_methods") == '5' and sql("select count(*) from service_catalog") == '10')
    c, j = a.call('api/billing.php?action=catalog'); svc = j['services'][0]['id']
    c, j = a.call('api/billing.php', {'action': 'save', 'patient_id': 1001, 'items': json.dumps([{'service_id': svc, 'quantity': 2}])}); iid = j.get('id')
    ok(tag + ': billing works (create invoice)', j['ok'])
    c, j = a.call('api/billing.php', {'action': 'pay', 'invoice_id': iid, 'amount': '100', 'method_id': 1}); ok(tag + ': cash payment works', j['ok'])
    ok(tag + ': audit log has the new columns filled', sql("select count(*) from audit_logs where actor_name is not null and user_agent is not null") != '0' and 'database_migrated' in sql("select group_concat(action) from audit_logs"))
    ok(tag + ': audit page works', a.call('api/audit.php')[1]['stats']['total'] > 0)
    # password reset flow on migrated data
    u = sql("select concat(username,'|',phone,'|',employee_id) from users where username<>'admin1' and employee_id is not null limit 1")
    ok(tag + ': password-reset table exists and accepts requests', a.call('api/password-reset.php?action=list')[1]['ok'])
    r = Client(); r.get_csrf(); c, j = r.call('api/register.php', {'full_name': 'Accountant Applicant', 'email': 'acc.app@example.com', 'phone': '01711-000111', 'username': 'acc.app', 'password': 'Acct@12345', 'confirm_password': 'Acct@12345', 'role_id': sql("select id from roles where code='accountant'"), 'employee_id': 'E9'})
    ok(tag + ': Billing Officer can be requested at registration and approved', j['ok'] and a.call('api/users.php', {'action': 'decide', 'id': int(sql("select id from users where username='acc.app'")), 'decision': 'approve'})[1]['ok'] and r.login('acc.app', 'Acct@12345')[0] == 200 and r.call('api/billing.php?action=list')[0] == 200)
# (a) version 2 -> 3
ok_, err = run(os.path.join(HERE, 'v2_install.sql')); ok('v2 sample database installed', ok_)
sql("update users set phone='01711-000222' where username='reception'")
ok_, err = runin(os.path.join(HERE, '..', 'database', 'migrate_v2_to_v3.sql')); ok('Migration v2 -> v3 runs without errors', ok_); 
if not ok_: print(err)
verify('v2->v3')
# (b) version 1 -> 2 -> 3
ok_, err = run(os.path.join(HERE, 'v1_sample_database.sql')); ok('v1 sample database installed', ok_)
ok_, err = runin(os.path.join(HERE, '..', 'database', 'migrate_v1_to_v2.sql')); ok('Migration v1 -> v2 runs', ok_)
ok_, err = runin(os.path.join(HERE, '..', 'database', 'migrate_v2_to_v3.sql')); ok('Then migration v2 -> v3 runs (chain)', ok_)
if not ok_: print(err)
verify('v1->v2->v3')
# (c) version 1 -> 3 with the single combined file
ok_, err = run(os.path.join(HERE, 'v1_sample_database.sql')); ok('v1 sample database installed again', ok_)
ok_, err = runin(os.path.join(HERE, '..', 'database', 'migrate_v1_to_v3.sql')); ok('Single-file migration v1 -> v3 runs', ok_)
if not ok_: print(err)
verify('v1->v3')
print('\nMIGRATION3 RESULT: %d passed, %d failed' % (P, F))
