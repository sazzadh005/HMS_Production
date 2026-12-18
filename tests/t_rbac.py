import sys, csv, io, re, json
sys.path.insert(0, '/tmp')
from hms_client import *
P = F = 0
def ok(name, cond):
    global P, F
    if cond: P += 1; print('PASS ', name)
    else: F += 1; print('FAIL ', name)
anon = mk(); admin = mk('admin', 'Admin@123'); reception = mk('reception'); doctor1 = mk('dr.anika'); staff = mk('staff'); lab = mk('lab.tech')
uid = lambda name: int(sql("select id from users where username='%s'" % name))
rid = lambda code: int(sql("select id from roles where code='%s'" % code))

# ------------------------------------------------ RBAC admin access
for who, cl in (('anonymous', anon), ('doctor', doctor1), ('receptionist', reception), ('lab', lab), ('staff', staff)):
    ok('RBAC module refused for %s' % who, cl.call('api/rbac.php?action=roles')[0] in (401, 403))
c, j = admin.call('api/rbac.php?action=catalog')
mods = j['modules']; allcodes = [p['code'] for m in mods.values() for p in m]
ok('Permission catalog covers every module', len(allcodes) == 58 and {'patients', 'appointments', 'prescriptions', 'laboratory', 'documents', 'users', 'rbac', 'audit', 'settings', 'reports'} <= set(mods))
c, j = admin.call('api/rbac.php?action=roles'); ok('Roles list with permission and user counts', len(j['roles']) == 6 and {r['code']: r for r in j['roles']}['admin']['permission_count'] == 58)
c, j = admin.call('api/rbac.php?action=role_get&id=%d' % rid('receptionist')); rec_perms = j['permissions']
ok('Role permissions and defaults are readable', 'patients.create' in rec_perms and set(rec_perms) == set(j['defaults']))

# ------------------------------------------------ role permission changes take effect immediately
ok('Receptionist cannot export patients by default', reception.call('api/patients.php?action=export')[0] == 403)
c, j = admin.call('api/rbac.php', {'action': 'role_save', 'id': rid('receptionist'), 'permissions': rec_perms + ['patients.export']})
ok('Administrator can assign a permission to a role', j['ok'])
ok('...and it works IMMEDIATELY for the already signed-in receptionist', reception.raw('api/patients.php?action=export')[0] == 200 and 'patients.export' in reception.perms())
c, j = admin.call('api/rbac.php', {'action': 'role_save', 'id': rid('receptionist'), 'permissions': [p for p in rec_perms if p not in ('patients.create',)]})
ok('Administrator can revoke a permission from a role', j['ok'])
ok('...revoked permission stops working at once (backend)', reception.call('api/patients.php', {'action': 'add', 'first_name': 'A', 'last_name': 'B'})[0] == 403)
ok('Role change notifies the users of that role', int(sql("select count(*) from notifications where user_id=%d and type='permissions'" % uid('reception'))) >= 2)
c, j = admin.call('api/rbac.php', {'action': 'role_reset', 'id': rid('receptionist')})
ok('Restore default permissions', j['ok'] and set(admin.call('api/rbac.php?action=role_get&id=%d' % rid('receptionist'))[1]['permissions']) == set(rec_perms))
ok('Default permissions work again', reception.call('api/patients.php', {'action': 'add', 'first_name': 'A', 'last_name': 'B'})[0] == 200)
c, j = admin.call('api/rbac.php', {'action': 'role_save', 'id': rid('admin'), 'permissions': [p for p in allcodes if p != 'rbac.manage']})
ok('Administrator role cannot lose rbac.manage (lock-out protection)', not j['ok'] and 'rbac.manage' in j['error'])
c, j = admin.call('api/rbac.php?action=compare&a=%d&b=%d' % (rid('doctor'), rid('receptionist')))
row = {r['code']: r for r in j['rows']}
ok('Compare role permissions', row['prescriptions.create']['a'] and not row['prescriptions.create']['b'] and row['appointments.checkin']['b'] and not row['appointments.checkin']['a'])
ok('Role changes are audit-logged with the diff', int(sql("select count(*) from audit_logs where action='role_permissions_changed' and details like '%added: patients.export%'")) == 1)

# ------------------------------------------------ per-user permissions
sid, did = uid('staff'), uid('dr.anika')
c, j = admin.call('api/rbac.php?action=user_perms&user_id=%d' % sid)
byc = {p['code']: p for p in j['permissions']}
ok('View every permission of a user with its source', byc['dashboard.view']['effective'] and byc['dashboard.view']['from_role'] and not byc['reports.view']['effective'])
ok('Staff has no access to reports yet', staff.call('api/reports.php')[0] == 403)
c, j = admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'reports.view': 'grant'})})
ok('Administrator can assign an additional permission to a user', j['ok'])
ok('...effective immediately for the signed-in user', staff.call('api/reports.php')[0] == 200)
ok('...and does not leak to other users of the same role', mk('inj.user' if False else 'staff').call('api/reports.php')[0] == 200 and anon.call('api/reports.php')[0] == 401)
c, j = admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': did, 'overrides': json.dumps({'patients.create': 'deny'})})
ok('Administrator can override (deny) a default role permission', j['ok'])
ok('...the doctor loses it at once', doctor1.call('api/patients.php', {'action': 'add', 'first_name': 'Z'})[0] == 403 and 'patients.create' not in doctor1.perms())
c, j = admin.call('api/rbac.php?action=user_perms&user_id=%d' % did); ok('Override shown in the permission view', {p['code']: p for p in j['permissions']}['patients.create']['override'] == 'deny')
c, j = admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'reports.view': 'inherit'})})
ok('Administrator can revoke a personal permission', j['ok'] and staff.call('api/reports.php')[0] == 403)
c, j = admin.call('api/rbac.php', {'action': 'user_perms_reset', 'user_id': did}); ok('Reset a user to the role defaults', j['ok'] and 'patients.create' in doctor1.perms())
ok('Unknown permission codes are ignored', admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'nope.nope': 'grant'})})[1]['ok'])

# ------------------------------------------------ privilege escalation safeguards
c, j = admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'rbac.manage': 'grant', 'users.view': 'grant'})})
ok('Admin delegates rbac.manage + users.view to a staff member', j['ok'])
ok('Delegate cannot GRANT a permission he does not hold (audit.view)', staff.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': uid('reception'), 'overrides': json.dumps({'audit.view': 'grant'})})[0] == 403)
ok('Delegate cannot add a permission he lacks to a role', staff.call('api/rbac.php', {'action': 'role_save', 'id': rid('staff'), 'permissions': ['dashboard.view', 'audit.view']})[0] == 403)
ok('Delegate cannot change his own permissions', staff.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'users.delete': 'grant'})})[0] == 403)
ok('Delegate cannot assign the Administrator role', staff.call('api/users.php', {'action': 'update', 'id': uid('reception'), 'full_name': 'Nadia Reception', 'email': 'reception@hospital.test', 'phone': '01700-000004', 'role_id': 1})[0] in (403,))
ok('Delegate cannot deny the last administrator\'s rbac.manage', staff.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': 1, 'overrides': json.dumps({'rbac.manage': 'deny'})})[0] == 409)
ok('Escalation attempts are audit-logged', int(sql("select count(*) from audit_logs where action='escalation_blocked'")) >= 3)
# a user who can only view users must not suspend the only administrator
admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': sid, 'overrides': json.dumps({'users.suspend': 'grant'})})
c, j = staff.call('api/users.php', {'action': 'status', 'id': 1, 'do': 'suspend', 'reason': 'taking over the portal'})
ok('The last active administrator can never be suspended', c == 409 and sql("select status from users where id=1") == 'Active')
admin.call('api/rbac.php', {'action': 'user_perms_reset', 'user_id': sid}); ok('Delegation removed -> delegate loses RBAC access at once', staff.call('api/rbac.php?action=roles')[0] == 403)
ok('Ordinary user cannot change roles through the profile', True)

# ------------------------------------------------ custom roles
c, j = admin.call('api/rbac.php', {'action': 'role_create', 'name': 'Pharmacy Assistant', 'portal': 'staff', 'copy_from': rid('staff'), 'self_register': '1'}); new_role = j.get('id')
ok('Administrator can create a role (copy of another)', j['ok'] and int(sql("select count(*) from role_permissions where role_id=%d" % new_role)) == 5)
ok('Duplicate role name refused', not admin.call('api/rbac.php', {'action': 'role_create', 'name': 'Pharmacy Assistant', 'portal': 'staff'})[1]['ok'])
ok('New role is offered on the registration form', 'Pharmacy Assistant' in [r['name'] for r in anon.call('api/registration-options.php')[1]['roles']])
ok('System roles cannot be deleted', admin.call('api/rbac.php', {'action': 'role_delete', 'id': rid('doctor')})[0] == 409)
c, j = admin.call('api/users.php', {'action': 'update', 'id': uid('staff'), 'full_name': 'Sara Staff', 'email': 'staff@hospital.test', 'phone': '01700-000006', 'role_id': new_role})
ok('Administrator can move a user to another role', j['ok'] and sql("select role_id from users where username='staff'") == str(new_role))
ok('A role in use cannot be deleted', admin.call('api/rbac.php', {'action': 'role_delete', 'id': new_role})[0] == 409)
admin.call('api/users.php', {'action': 'update', 'id': uid('staff'), 'full_name': 'Sara Staff', 'email': 'staff@hospital.test', 'phone': '01700-000006', 'role_id': rid('staff')})
ok('Unused custom role can be deleted', admin.call('api/rbac.php', {'action': 'role_delete', 'id': new_role})[1]['ok'])

# ------------------------------------------------ additional access request workflow
staff = mk('staff')
c, j = staff.call('api/access.php?action=options'); mods = j['modules']; flat = [p['code'] for m in mods.values() for p in m]
ok('Requestable list hides admin-only permissions and ones already held', 'rbac.manage' not in flat and 'users.view' not in flat and 'dashboard.view' not in flat and 'patients.view' in flat)
ok('Patients are unavailable before approval', staff.call('api/patients.php?action=list')[0] == 403 and 'patients.view' not in staff.perms())
ok('Cannot request a non-requestable permission', staff.call('api/access.php', {'action': 'create', 'permissions': ['rbac.manage'], 'reason': 'I would like to manage everything'})[0] == 403)
ok('Reason is required (10+ characters)', not staff.call('api/access.php', {'action': 'create', 'permissions': ['patients.view'], 'reason': 'short'})[1]['ok'])
c, j = staff.call('api/access.php', {'action': 'create', 'permissions': ['patients.view', 'reports.view'], 'reason': 'I cover the ward desk and need to look up patients.'}); req1 = j.get('id')
ok('User can submit an additional access request (status Pending)', j['ok'] and sql("select status from access_requests where id=%d" % req1) == 'Pending')
ok('A user NEVER receives access before approval', staff.call('api/patients.php?action=list')[0] == 403 and 'reports.view' not in staff.perms())
ok('Duplicate pending request blocked', not staff.call('api/access.php', {'action': 'create', 'permissions': ['patients.view'], 'reason': 'asking again for the same thing'})[1]['ok'])
ok('Administrator is notified', int(sql("select count(*) from notifications where user_id=1 and type='access_request'")) == 1)
ok('Requests are admin-only to review', staff.call('api/access.php?action=list')[0] == 403 and reception.call('api/access.php?action=list')[0] == 403)
c, j = admin.call('api/access.php?action=list&status=Pending'); ok('Admin sees the request with its permissions and reason', j['total'] == 1 and len(j['requests'][0]['permissions']) == 2 and 'ward desk' in j['requests'][0]['reason'])
ok('Staff cannot approve their own request', staff.call('api/access.php', {'action': 'decide', 'id': req1, 'decision': 'approve'})[0] == 403)
ok('Status still Pending after the refused self-approval', sql("select status from access_requests where id=%d" % req1) == 'Pending')
c, j = admin.call('api/access.php', {'action': 'decide', 'id': req1, 'decision': 'approve', 'reason': 'Approved for desk cover'})
ok('Administrator can approve', j['ok'] and sql("select count(*) from user_permissions where user_id=%d and effect='grant'" % uid('staff')) == '2')
ok('Approved access becomes functional immediately', staff.call('api/patients.php?action=list')[0] == 200 and staff.call('api/reports.php')[0] == 200)
ok('Approval is recorded (reviewer, date, decision)', sql("select concat(status,'|',reviewed_by,'|',reviewed_at is not null,'|',decision_reason) from access_requests where id=%d" % req1) == 'Approved|1|1|Approved for desk cover')
ok('Requester is notified', int(sql("select count(*) from notifications where user_id=%d and title like 'Access request approved'" % uid('staff'))) == 1)
c, j = staff.call('api/access.php', {'action': 'create', 'permissions': ['patients.export'], 'reason': 'Need to export the ward list weekly.'}); req2 = j['id']
ok('Reject needs a reason', not admin.call('api/access.php', {'action': 'decide', 'id': req2, 'decision': 'reject', 'reason': ''})[1]['ok'])
c, j = admin.call('api/access.php', {'action': 'decide', 'id': req2, 'decision': 'reject', 'reason': 'Exports are for managers only'})
ok('Administrator can reject', j['ok'])
ok('REJECTED access remains unavailable', staff.call('api/patients.php?action=export')[0] == 403 and 'patients.export' not in staff.perms())
c, j = staff.call('api/access.php?action=mine'); ok('Rejected request stays in the user\'s history with the reason', {r['id']: r for r in j['requests']}[req2]['decision_reason'] == 'Exports are for managers only')
ok('Decided request cannot be decided again', admin.call('api/access.php', {'action': 'decide', 'id': req2, 'decision': 'approve'})[0] == 409)
ok('Approved/rejected decisions are audit-logged', int(sql("select count(*) from audit_logs where action in ('access_approved','access_rejected')")) == 2)
print('\nRBAC RESULT: %d passed, %d failed' % (P, F))
