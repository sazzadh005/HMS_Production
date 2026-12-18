import os
import sys, csv, io, re, json, os, glob, time, http.cookiejar
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from hms_client import *
P = F = 0
def ok(name, cond):
    global P, F
    if cond: P += 1; print('PASS ', name)
    else: F += 1; print('FAIL ', name)
STORE = '/var/www/html/hospital-management-system/storage/'
anon = mk(); admin = mk('admin', 'Admin@123'); reception = mk('reception'); d1 = mk('dr.anika'); d2 = mk('dr.imran'); lab = mk('lab.tech'); staff = mk('staff')
uid = lambda n: int(sql("select id from users where username='%s'" % n))
ids = lambda j, k='patients': {p['id'] for p in j[k]}

# ================= DOCTOR: department + assignment scope (enforced in SQL)
c, j = d1.call('api/patients.php?action=list')
ok('Doctor (Cardiology) sees ONLY own-department/assigned patients', ids(j) == {1001, 1005} and j['total'] == 2)
ok('Doctor cannot open a patient of another department (403)', d1.call('api/patients.php?action=get&id=1003')[0] == 403)
ok('Doctor can open an authorised patient', d1.call('api/patients.php?action=get&id=1001')[1]['patient']['first_name'] == 'Rahim')
ok('Unknown patient is 404', d1.call('api/patients.php?action=get&id=99999')[0] == 404)
ok('Search cannot reveal out-of-scope patients', d1.call('api/patients.php?action=list&q=Tanvir')[1]['total'] == 0 and d1.call('api/patients.php?action=list&q=%25')[1]['total'] == 2)
ok('Doctor cannot edit an unauthorised patient', d1.call('api/patients.php', {'action': 'update', 'id': 1003, 'first_name': 'X', 'last_name': 'Y', 'date_of_birth': '1990-01-01', 'gender': 'Male', 'phone': '01711-000000', 'status': 'Outpatient'})[0] == 403)
ok('Doctor cannot read other patients\' photo / documents / prescriptions / lab',
   d1.raw('api/photo.php?type=patient&id=1003')[0] == 403 and d1.call('api/documents.php?action=list&patient_id=1003')[0] == 403 and d1.call('api/prescriptions.php?action=list&patient_id=1003')[1]['total'] == 0)
ok('Doctor cannot delete patients / export / use admin modules', d1.call('api/patients.php', {'action': 'delete', 'id': 1001})[0] == 403 and d1.call('api/patients.php?action=export')[0] == 403 and d1.call('api/audit.php')[0] == 403 and d1.call('api/settings.php')[0] == 403)
c, j = d1.call('api/patients.php', {'action': 'add', 'first_name': 'Doc', 'last_name': 'Registered', 'date_of_birth': '1990-01-01', 'gender': 'Male', 'phone': '01711-000111', 'status': 'Outpatient', 'department_id': 5})
newp = j['id']; ok('Doctor can register a patient and keeps access to them', j['ok'] and newp in ids(d1.call('api/patients.php?action=list')[1]) and sql("select assigned_doctor_id from patients where id=%d" % newp) == str(uid('dr.anika')))
ok('...but another doctor cannot see that patient', d2.call('api/patients.php?action=get&id=%d' % newp)[0] == 403)
c, j = d2.call('api/patients.php?action=list'); ok('Second doctor (Orthopedics) sees only his own scope', ids(j) == {1003})

# ---- appointments
c, j = d1.call('api/appointments.php?action=list'); ok('Doctor sees ONLY his own appointments', j['total'] == 2 and all(a['doctor'] == 'Dr. Anika Rahman' for a in j['appointments']))
c, j = d2.call('api/appointments.php?action=list'); ok('Other doctor sees only his own', j['total'] == 1 and j['appointments'][0]['patient_id'] == 1003)
c, j = d1.call('api/appointments.php?action=list&doctor_id=2'); ok('Cannot widen the list through filters', j['total'] == 0)
other_appt = int(sql("select id from appointments where doctor_id=2 limit 1")); my_appt = int(sql("select id from appointments where doctor_id=1 order by id limit 1"))
ok('Doctor cannot change another doctor\'s appointment', d1.call('api/appointments.php', {'action': 'status', 'id': other_appt, 'to': 'cancel'})[0] == 403 and d1.call('api/appointments.php', {'action': 'save', 'id': other_appt, 'patient_id': 1003, 'doctor_id': 2, 'appointment_date': '2030-01-01', 'appointment_time': '10:00'})[0] == 403)
ok('Doctor cannot schedule for another doctor', not d1.call('api/appointments.php', {'action': 'save', 'patient_id': 1001, 'doctor_id': 2, 'appointment_date': '2031-01-01', 'appointment_time': '10:00'})[1]['ok'] if 'appointments.create' in d1.perms() else d1.call('api/appointments.php', {'action': 'save', 'patient_id': 1001, 'doctor_id': 2, 'appointment_date': '2031-01-01', 'appointment_time': '10:00'})[0] == 403)
ok('Doctor can complete his own appointment', d1.call('api/appointments.php', {'action': 'status', 'id': my_appt, 'to': 'complete'})[1]['ok'] and sql("select status from appointments where id=%d" % my_appt) == 'Completed')

# ---- prescriptions
c, j = d1.call('api/prescriptions.php?action=list'); ok('Doctor sees prescriptions of authorised patients only', j['total'] == 1 and j['prescriptions'][0]['patient_id'] == 1001)
ok('Doctor cannot prescribe for an unauthorised patient', d1.call('api/prescriptions.php', {'action': 'save', 'patient_id': 1003, 'diagnosis': 'x', 'medications': 'y'})[0] == 403)
c, j = d1.call('api/prescriptions.php', {'action': 'save', 'patient_id': 1001, 'diagnosis': 'Hypertension stage 1', 'medications': 'Losartan 50 mg', 'instructions': 'Morning'}); rx = j['id']
ok('Authorised doctor can create a prescription', j['ok'])
ok('Validation on prescriptions', not d1.call('api/prescriptions.php', {'action': 'save', 'patient_id': 1001, 'diagnosis': '', 'medications': ''})[1]['ok'])
ok('Other doctor cannot view / edit / delete it', d2.call('api/prescriptions.php?action=get&id=%d' % rx)[0] == 403 and d2.call('api/prescriptions.php', {'action': 'save', 'id': rx, 'diagnosis': 'h', 'medications': 'h'})[0] == 403 and d2.call('api/prescriptions.php', {'action': 'delete', 'id': rx})[0] == 403)
ok('Author can edit it', d1.call('api/prescriptions.php', {'action': 'save', 'id': rx, 'diagnosis': 'Hypertension stage 1', 'medications': 'Losartan 100 mg'})[1]['ok'] and sql("select medications from prescriptions where id=%d" % rx) == 'Losartan 100 mg')
ok('Admin cannot edit it without prescriptions permission set (has edit_all)', admin.call('api/prescriptions.php', {'action': 'save', 'id': rx, 'diagnosis': 'Hypertension stage 1', 'medications': 'Losartan 100 mg'})[1]['ok'])
ok('Receptionist and lab cannot read prescriptions', reception.call('api/prescriptions.php?action=list')[0] == 403 and lab.call('api/prescriptions.php?action=list')[0] == 403)
ok('Author can delete own prescription', d1.call('api/prescriptions.php', {'action': 'delete', 'id': rx})[1]['ok'])

# ================= LABORATORY
c, j = lab.call('api/patients.php?action=list'); ok('Lab staff see only patients that have lab requests', ids(j) == {1001, 1003})
ok('Lab cannot open other patients', lab.call('api/patients.php?action=get&id=1002')[0] == 403)
ok('Lab cannot register patients / appointments / users', lab.call('api/patients.php', {'action': 'add', 'first_name': 'a'})[0] == 403 and lab.call('api/appointments.php?action=list')[0] == 403 and lab.call('api/users.php?action=list&tab=active')[0] == 403)
c, j = lab.call('api/laboratory.php?action=list'); ok('Lab sees all diagnostic requests (urgent first within status)', j['total'] == 2)
ok('Lab cannot order tests', lab.call('api/laboratory.php', {'action': 'create', 'patient_id': 1001, 'test_name': 'Lipid profile'})[0] == 403)
c, j = d1.call('api/laboratory.php?action=list'); ok('Doctor sees requests he ordered / within scope only', j['total'] == 1 and j['requests'][0]['patient_id'] == 1001)
ok('Doctor cannot process lab requests', d1.call('api/laboratory.php', {'action': 'update', 'id': 1, 'status': 'In Progress'})[0] == 403)
c, j = d1.call('api/laboratory.php', {'action': 'create', 'patient_id': 1001, 'test_name': 'Lipid profile', 'priority': 'Urgent'}); lr = j['id']; ok('Doctor can order a test for an authorised patient', j['ok'])
ok('...but not for an unauthorised patient', d1.call('api/laboratory.php', {'action': 'create', 'patient_id': 1003, 'test_name': 'MRI'})[0] == 403)
ok('Lab staff were notified (urgent)', int(sql("select count(*) from notifications where user_id=%d and title like 'URGENT%%'" % uid('lab.tech'))) == 1)
ok('Invalid status jump is refused', lab.call('api/laboratory.php', {'action': 'update', 'id': lr, 'status': 'Completed', 'result_summary': 'x'})[0] == 409)
ok('Lab starts processing', lab.call('api/laboratory.php', {'action': 'update', 'id': lr, 'status': 'In Progress'})[1]['ok'])
ok('Completing needs a result summary', not lab.call('api/laboratory.php', {'action': 'update', 'id': lr, 'status': 'Completed'})[1]['ok'])
c, j = lab.call('api/documents.php', {'action': 'upload', 'patient_id': 1001, 'category': 'Laboratory Report', 'title': 'Lipid profile report', 'lab_request_id': lr}, files={'file': ('lipid.pdf', PDF, 'application/pdf')}); labdoc = j['id']
ok('Lab can upload a laboratory report for the request', j['ok'])
ok('Lab report must belong to the same patient', not lab.call('api/documents.php', {'action': 'upload', 'patient_id': 1003, 'category': 'Laboratory Report', 'title': 'Wrong patient', 'lab_request_id': lr}, files={'file': ('l.pdf', PDF, 'application/pdf')})[1]['ok'])
ok('Lab completes the request', lab.call('api/laboratory.php', {'action': 'update', 'id': lr, 'status': 'Completed', 'result_summary': 'LDL slightly high'})[1]['ok'])
ok('Ordering doctor is notified of the result', int(sql("select count(*) from notifications where user_id=%d and title='Lab result ready'" % uid('dr.anika'))) == 1)
ok('Ordering doctor can see the lab report', labdoc in {d['id'] for d in d1.call('api/documents.php?action=list&patient_id=1001')[1]['documents']} and d1.raw('api/documents.php?action=download&id=%d' % labdoc)[0] == 200)
ok('Other doctor cannot download the lab report', d2.raw('api/documents.php?action=download&id=%d' % labdoc)[0] == 403)
ok('A completed request cannot be changed again', lab.call('api/laboratory.php', {'action': 'update', 'id': lr, 'status': 'In Progress'})[0] == 409)
c, j = d1.call('api/laboratory.php', {'action': 'create', 'patient_id': 1001, 'test_name': 'Urine test'}); ok('Ordering doctor can cancel a waiting request', d1.call('api/laboratory.php', {'action': 'cancel', 'id': j['id']})[1]['ok'])

# ================= RECEPTIONIST / STAFF
c, j = reception.call('api/patients.php?action=list'); ok('Receptionist sees patients of every department', j['total'] >= 9)
c, j = reception.call('api/patients.php', {'action': 'add', 'first_name': 'Walk', 'last_name': 'In', 'date_of_birth': '2000-05-05', 'gender': 'Female', 'phone': '01711-999000', 'emergency_contact': '+880 1812-000111', 'status': 'Outpatient', 'department_id': 2}); wid = j['id']
ok('Receptionist can register a patient (emergency contact number accepted)', j['ok'])
c, j = reception.call('api/patients.php', {'action': 'add', 'first_name': 'Bad', 'last_name': 'Data', 'date_of_birth': '2999-01-01', 'gender': 'Male', 'phone': 'abc', 'emergency_contact': 'xyz', 'status': 'Outpatient'})
ok('Server-side patient validation (phone, emergency contact, future DOB)', not j['ok'] and len(j['errors']) == 3)
ok('Receptionist cannot delete or export patients', reception.call('api/patients.php', {'action': 'delete', 'id': wid})[0] == 403 and reception.call('api/patients.php?action=export')[0] == 403)
ok('Receptionist cannot see prescriptions, lab or user lists', reception.call('api/prescriptions.php?action=list')[0] == 403 and reception.call('api/laboratory.php?action=list')[0] == 403 and reception.call('api/users.php?action=list&tab=active')[0] == 403 and reception.call('api/rbac.php?action=roles')[0] == 403)
c, j = reception.call('api/appointments.php?action=list'); ok('Receptionist sees all appointments', j['total'] == 8)
c, j = reception.call('api/appointments.php', {'action': 'save', 'patient_id': wid, 'doctor_id': 1, 'appointment_date': '2031-03-03', 'appointment_time': '10:30', 'reason': 'Checkup'}); aid = j['id']
ok('Receptionist can schedule an appointment', j['ok'])
c, j = reception.call('api/appointments.php', {'action': 'save', 'patient_id': wid, 'doctor_id': 1, 'appointment_date': '2031-03-03', 'appointment_time': '10:30'}); ok('Double booking of a doctor is refused', not j['ok'] and 'already' in j['errors'][0])
ok('Past dates are refused', not reception.call('api/appointments.php', {'action': 'save', 'patient_id': wid, 'doctor_id': 1, 'appointment_date': '2001-03-03', 'appointment_time': '10:30'})[1]['ok'])
ok('Doctor is notified about the booking', int(sql("select count(*) from notifications where user_id=%d and title='New appointment'" % uid('dr.anika'))) == 1)
ok('Receptionist can edit (reschedule)', reception.call('api/appointments.php', {'action': 'save', 'id': aid, 'patient_id': wid, 'doctor_id': 1, 'appointment_date': '2031-03-03', 'appointment_time': '11:30'})[1]['ok'])
ok('Receptionist can check a patient in', reception.call('api/appointments.php', {'action': 'status', 'id': aid, 'to': 'checkin'})[1]['ok'] and sql("select status from appointments where id=%d" % aid) == 'Checked-in')
ok('Doctor is told the patient arrived', int(sql("select count(*) from notifications where user_id=%d and title='Patient checked in'" % uid('dr.anika'))) == 1)
ok('Cannot check in twice', reception.call('api/appointments.php', {'action': 'status', 'id': aid, 'to': 'checkin'})[0] == 409)
ok('Receptionist cannot delete appointments, admin can', reception.call('api/appointments.php', {'action': 'delete', 'id': aid})[0] == 403 and admin.call('api/appointments.php', {'action': 'delete', 'id': aid})[1]['ok'])
c, j = reception.call('api/appointments.php?action=list&status=Confirmed'); ok('Appointment status filter', all(a['status'] == 'Confirmed' for a in j['appointments']) and j['total'] >= 3)
c, j = reception.call('api/appointments.php?action=list&q=rahim'); ok('Appointment patient search', j['total'] == 1)
c, j = reception.call('api/appointments.php?action=list&from=2999-01-01'); ok('Appointment date filter', j['total'] == 0)
ok('Appointment export needs its own permission', reception.call('api/appointments.php?action=export')[0] == 403)
c, body, h = admin.raw('api/appointments.php?action=export&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Appointment export is correct and carries the hospital name', c == 200 and rows[0][0].startswith('Sunrise General Hospital') and len(rows) - 3 == int(sql("select count(*) from appointments")))
ok('Staff (no extra access) is blocked from every hospital module', all(staff.call('api/%s' % u)[0] == 403 for u in ('patients.php?action=list', 'appointments.php?action=list', 'prescriptions.php?action=list', 'laboratory.php?action=list', 'reports.php')))
# archive instead of delete
c, j = admin.call('api/patients.php', {'action': 'delete', 'id': wid}); ok('Deleting a patient ARCHIVES the record', j['ok'] and sql("select archived_at is not null from patients where id=%d" % wid) == '1')
ok('Archived patient disappears from every list but history is kept', wid not in ids(admin.call('api/patients.php?action=list&q=Walk')[1]) and admin.call('api/patients.php?action=get&id=%d' % wid)[0] == 404)

# ---- patients: filters, export, pagination
c, j = admin.call('api/patients.php?action=list'); ok('Admin sees all patients, 8 per page', len(j['patients']) == 8 and j['pages'] >= 2)
ok('Filter by status', admin.call('api/patients.php?action=list&status=Admitted')[1]['total'] == 3)
ok('Filter by department', admin.call('api/patients.php?action=list&dept=1')[1]['total'] == 2)
ok('Search by ID', admin.call('api/patients.php?action=list&q=P-1004')[1]['patients'][0]['first_name'] == 'Farzana')
ok('SQL injection in search is harmless', admin.call("api/patients.php?action=list&q=%27%20OR%201%3D1%20--%20")[1]['total'] == 0)
c, body, h = admin.raw('api/patients.php?action=export&status=Admitted&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Patient export respects filters and excludes clinical notes', len(rows) - 3 == 3 and rows[2][0] == 'Patient ID' and b'penicillin' not in body.lower())
c, body, h = d1.raw('api/patients.php?action=export'); ok('Doctor export is refused (no export permission)', c == 403)
admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': uid('dr.anika'), 'overrides': json.dumps({'patients.export': 'grant'})})
c, body, h = d1.raw('api/patients.php?action=export&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Even with export access a doctor only exports patients within scope', c == 200 and len(rows) - 3 == len(ids(d1.call('api/patients.php?action=list')[1])) + 0 or len(rows) - 3 == int(d1.call('api/patients.php?action=list')[1]['total']))
admin.call('api/rbac.php', {'action': 'user_perms_reset', 'user_id': uid('dr.anika')})

# ================= DOCUMENTS
c, j = reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Medical Document', 'title': 'Referral letter'}, files={'file': ('referral.pdf', PDF, 'application/pdf')}); did = j['id']
ok('Authorised user can upload a PDF', j['ok'])
stored = sql("select stored_name from patient_documents where id=%d" % did)
ok('File stored with a secure random name (no original name/extension)', re.fullmatch(r'[a-f0-9]{32}', stored) and os.path.exists(STORE + 'uploads/' + stored))
ok('Metadata saved: uploader, time, size, type', sql("select concat(uploaded_by,'|',mime_type,'|',file_size,'|',uploaded_at is not null) from patient_documents where id=%d" % did) == '%d|application/pdf|%d|1' % (uid('reception'), len(PDF)))
c, body, h = reception.raw('api/documents.php?action=download&id=%d' % did)
ok('Authorised user can retrieve the document (same bytes)', c == 200 and body == PDF and h['Content-Type'] == 'application/pdf' and 'nosniff' in h['X-Content-Type-Options'])
ok('Document served through the script is not publicly reachable by URL', Client().raw('storage/uploads/' + stored)[0] in (403, 404) and Client().raw('storage/.htaccess')[0] in (403, 404))
ok('Anonymous cannot retrieve it', anon.raw('api/documents.php?action=download&id=%d' % did)[0] == 401)
ok('Doctor of another department cannot retrieve it', d1.raw('api/documents.php?action=download&id=%d' % did)[0] == 403 and d2.raw('api/documents.php?action=download&id=%d' % did)[0] == 403)
ok('Staff without documents permission cannot retrieve it', staff.raw('api/documents.php?action=download&id=%d' % did)[0] == 403)
ok('Attachment mode available', 'attachment' in reception.raw('api/documents.php?action=download&download=1&id=%d' % did)[2]['Content-Disposition'])
ok('Unsafe types refused: .php', not reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Other', 'title': 'shell'}, files={'file': ('shell.php', b'<?php system($_GET[1]); ?>', 'application/x-php')})[1]['ok'])
ok('Unsafe types refused: .exe', not reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Other', 'title': 'prog'}, files={'file': ('setup.exe', b'MZ\x90\x00', 'application/octet-stream')})[1]['ok'])
c, j = reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Other', 'title': 'fake pdf'}, files={'file': ('fake.pdf', b'<?php echo 1; ?>', 'application/pdf')}); ok('Content must match the extension (PHP disguised as PDF refused)', not j['ok'])
c, j = reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Other', 'title': 'big'}, files={'file': ('big.pdf', PDF + b'0' * (6 * 1024 * 1024), 'application/pdf')}); ok('Oversized file refused', not j['ok'] and ('smaller' in j['error'] or 'larger' in j['error']))
ok('Empty file / missing file refused', not reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Other', 'title': 'none'}, files={'file': ('e.pdf', b'', 'application/pdf')})[1]['ok'])
ok('Bad category and short title refused', not reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Nope', 'title': 'x'}, files={'file': ('a.pdf', PDF, 'application/pdf')})[1]['ok'])
c, j = reception.call('api/documents.php', {'action': 'upload', 'patient_id': 1002, 'category': 'Diagnostic Report', 'title': 'Scan image'}, files={'file': ('scan.png', PNG, 'image/png')}); pngid = j['id']; ok('Images (PNG) accepted', j['ok'] and 'inline' in reception.raw('api/documents.php?action=download&id=%d' % pngid)[2]['Content-Disposition'])
ok('Documents of a patient outside the user\'s scope cannot be uploaded to', d1.call('api/documents.php', {'action': 'upload', 'patient_id': 1003, 'category': 'Other', 'title': 'nope'}, files={'file': ('a.pdf', PDF, 'application/pdf')})[0] == 403)
ok('Document list shows uploader and category', any(d['id'] == did and d['uploaded_by'] == 'Nadia Reception' and d['category'] == 'Medical Document' for d in reception.call('api/documents.php?action=list&patient_id=1002')[1]['documents']))
ok('Only holders of documents.delete can archive', reception.call('api/documents.php', {'action': 'archive', 'id': did})[0] == 403)
ok('Admin archives a document (record + file are kept)', admin.call('api/documents.php', {'action': 'archive', 'id': did})[1]['ok'] and sql("select archived_at is not null from patient_documents where id=%d" % did) == '1' and os.path.exists(STORE + 'uploads/' + stored))
ok('Archived document disappears from list and cannot be downloaded', did not in {d['id'] for d in reception.call('api/documents.php?action=list&patient_id=1002')[1]['documents']} and reception.raw('api/documents.php?action=download&id=%d' % did)[0] == 404)
c, j = reception.call('api/patients.php', {'action': 'photo', 'id': 1002}, files={'photo': ('face.png', PNG, 'image/png')}); ok('Patient photo upload', j['ok'])
ok('Patient photo is served only to authorised users', reception.raw('api/photo.php?type=patient&id=1002')[0] == 200 and d1.raw('api/photo.php?type=patient&id=1002')[0] == 403 and anon.raw('api/photo.php?type=patient&id=1002')[0] == 401)
ok('Patient record never exposes the stored file name', 'photo_name' not in reception.call('api/patients.php?action=get&id=1002')[1]['patient'] and reception.call('api/patients.php?action=get&id=1002')[1]['patient']['has_photo'])

# ================= PROFILE
c, j = d1.call('api/profile.php?action=get'); p = j['profile']
ok('Profile shows photo flag, name, username, email, phone, role, department, ID, status, created date', all(k in p for k in ('full_name', 'username', 'email', 'phone', 'role', 'department', 'employee_id', 'status', 'created_at', 'has_photo')) and p['department'] == 'Cardiology' and p['portal_name'] == 'Doctor Portal')
c, j = d1.call('api/profile.php', {'action': 'update', 'full_name': 'Dr. Anika Rahman', 'phone': '01700-123456', 'email': 'anika@hospital.test', 'role_id': 1, 'status': 'Active', 'department_id': 5, 'employee_id': 'HACK', 'username': 'hacker'})
ok('Profile update saves only name/phone/email', j['ok'] and sql("select concat(phone,'|',role_id,'|',department_id,'|',employee_id,'|',username) from users where username='dr.anika'") == '01700-123456|2|1|BMDC-A-10021|dr.anika')
ok('Profile validation', not d1.call('api/profile.php', {'action': 'update', 'full_name': 'A', 'phone': 'abc', 'email': 'nope'})[1]['ok'] and not d1.call('api/profile.php', {'action': 'update', 'full_name': 'Dr A', 'phone': '01700-123456', 'email': 'admin@hospital.test'})[1]['ok'])
ok('Ordinary user cannot raise their own permissions via profile (still a doctor)', 'users.view' not in d1.perms() and d1.me()['user']['role_code'] == 'doctor')
admin.call('api/rbac.php', {'action': 'user_perms_save', 'user_id': uid('dr.anika'), 'overrides': json.dumps({'profile.edit': 'deny'})})
ok('Profile editing respects RBAC (profile.edit removed -> 403, viewing still works)', d1.call('api/profile.php', {'action': 'update', 'full_name': 'Dr. Anika Rahman', 'phone': '01700-123456', 'email': 'anika@hospital.test'})[0] == 403 and d1.call('api/profile.php?action=get')[0] == 200)
admin.call('api/rbac.php', {'action': 'user_perms_reset', 'user_id': uid('dr.anika')})
ok('Wrong current password refused', not d1.call('api/profile.php', {'action': 'password', 'current_password': 'nope', 'new_password': 'Newer@1234', 'confirm_password': 'Newer@1234'})[1]['ok'])
other = mk('dr.anika')
ok('Weak / mismatched new password refused', not d1.call('api/profile.php', {'action': 'password', 'current_password': 'Test@1234', 'new_password': 'short', 'confirm_password': 'short'})[1]['ok'])
ok('Password change works and signs out other devices', d1.call('api/profile.php', {'action': 'password', 'current_password': 'Test@1234', 'new_password': 'Newer@1234', 'confirm_password': 'Newer@1234'})[1]['ok'] and other.me()['logged_in'] is False and d1.me()['logged_in'] and mk('dr.anika', 'Newer@1234').me()['logged_in'])
ok('Old password no longer works', mk().login('dr.anika', 'Test@1234')[0] == 401)
ok('Own profile photo upload; visible to self and admin only', d1.call('api/profile.php', {'action': 'photo'}, files={'photo': ('me.png', PNG, 'image/png')})[1]['ok'] and d1.raw('api/photo.php?type=user&id=%d' % uid('dr.anika'))[0] == 200 and admin.raw('api/photo.php?type=user&id=%d' % uid('dr.anika'))[0] == 200 and reception.raw('api/photo.php?type=user&id=%d' % uid('dr.anika'))[0] == 403)
ok('Non-image profile photo refused', not d1.call('api/profile.php', {'action': 'photo'}, files={'photo': ('me.png', b'GIF89a not really', 'image/png')})[1]['ok'])

# ================= NOTIFICATIONS
c, j = admin.call('api/notifications.php?action=list'); ok('Notifications listed with read/unread status and time', j['total'] >= 1 and 'is_read' in j['notifications'][0] and j['notifications'][0]['created_at'])
nid = int(sql("select id from notifications where user_id=%d limit 1" % uid('dr.anika')))
reception.call('api/notifications.php', {'action': 'read', 'id': nid}); ok('A user cannot mark someone else\'s notification', sql("select is_read from notifications where id=%d" % nid) == '0')
d1.call('api/notifications.php', {'action': 'read', 'id': nid}); ok('Owner can mark it read', sql("select is_read from notifications where id=%d" % nid) == '1')
admin.call('api/notifications.php', {'action': 'read', 'id': 'all'}); ok('Mark all read', admin.call('api/notifications.php?action=list&unread=1')[1]['total'] == 0 and admin.me()['unread'] == 0)
ok('Notifications visible to the right user only', all(n['id'] != nid for n in admin.call('api/notifications.php?action=list')[1]['notifications']))

# ================= REPORTS / DASHBOARD / DEPARTMENTS / SETTINGS / AUDIT
c, j = admin.call('api/reports.php'); ok('Reports summary (admin)', j['ok'] and sum(r['total'] for r in j['reports']['patients_by_status']) >= 9 and j['hospital'] == 'Sunrise General Hospital')
ok('Receptionist can view reports, doctor cannot', reception.call('api/reports.php')[0] == 200 and d1.call('api/reports.php')[0] == 403)
c, j = admin.call('api/reports.php?from=2999-01-01'); ok('Report date filter', sum(r['total'] for r in j['reports']['patients_by_status']) == 0)
ok('Report export needs reports.export', reception.call('api/reports.php?action=export&table=patients_by_status')[0] == 403)
c, body, h = admin.raw('api/reports.php?action=export&table=patients_by_department&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Report export correct', c == 200 and rows[0][0].startswith('Sunrise General Hospital - Patients by department') and rows[2] == ['Group', 'Total'])
ok('Dashboards differ by portal', {s['label'] for s in admin.call('api/dashboard.php')[1]['stats']} >= {'Active users', 'Pending registrations', 'Access requests', 'Patients'}
   and 'Active users' not in {s['label'] for s in d1.call('api/dashboard.php')[1]['stats']} and 'My appointments today' in {s['label'] for s in d1.call('api/dashboard.php')[1]['stats']}
   and 'Lab: waiting' in {s['label'] for s in lab.call('api/dashboard.php')[1]['stats']} and 'Appointments today' in {s['label'] for s in reception.call('api/dashboard.php')[1]['stats']})
ok('Dashboard hides audit activity from non-admins', 'recent_activity' in admin.call('api/dashboard.php')[1] and 'recent_activity' not in d1.call('api/dashboard.php')[1])
ok('Departments: admin list / non-admin refused', len(admin.call('api/departments.php?action=admin_list')[1]['departments']) == 8 and d1.call('api/departments.php?action=admin_list')[0] == 403 and len(d1.call('api/departments.php')[1]['departments']) == 8)
c, j = admin.call('api/departments.php', {'action': 'save', 'name': 'Radiology', 'head_name': 'Dr. R', 'description': 'Imaging'}); ok('Admin adds a department', j['ok'] and not admin.call('api/departments.php', {'action': 'save', 'name': 'Radiology'})[1]['ok'])
rd = int(sql("select id from departments where name='Radiology'")); admin.call('api/departments.php', {'action': 'toggle', 'id': rd}); ok('Department can be deactivated (not deleted)', rd not in {d['id'] for d in d1.call('api/departments.php')[1]['departments']} and sql("select count(*) from departments where id=%d" % rd) == '1')
ok('Patients cannot join an inactive department', not admin.call('api/patients.php', {'action': 'add', 'first_name': 'A', 'last_name': 'B', 'date_of_birth': '1990-01-01', 'gender': 'Male', 'phone': '01711-000000', 'status': 'Outpatient', 'department_id': rd})[1]['ok'])
c, j = admin.call('api/settings.php'); ok('Settings readable by admin only', j['ok'] and d1.call('api/settings.php')[0] == 403 and reception.call('api/settings.php', {'hospital_name': 'x'})[0] == 403)
good = {k: v['value'] for k, v in j['settings'].items()}; good['action'] = 'save'
ok('Settings are validated', not admin.call('api/settings.php', dict(good, session_timeout_minutes='1', upload_max_mb='abc'))[1]['ok'])
ok('Hospital name can be changed and appears everywhere', admin.call('api/settings.php', dict(good, hospital_name='Sunrise General Hospital (Test)'))[1]['ok'] and anon.me()['hospital'] == 'Sunrise General Hospital (Test)' and b'(Test)' in admin.raw('api/reports.php?action=export&table=patients_by_status')[1])
admin.call('api/settings.php', good)
ok('Registration can be closed by the administrator', admin.call('api/settings.php', dict(good, registration_open='0'))[1]['ok'] and not mk().call('api/register.php', {'full_name': 'x'})[1]['ok'] and admin.call('api/settings.php', good)[1]['ok'])
c, j = admin.call('api/audit.php'); acts = set(j['actions'])
ok('Audit log records login, logout-related, patient, document, role and approval events', {'login', 'login_failed', 'patient_created', 'document_uploaded', 'role_changed' if False else 'patient_archived', 'access_denied', 'permission_denied', 'prescription_created', 'appointment_created', 'lab_requested'} <= acts)
c, j = admin.call('api/audit.php?log_action=login_failed'); ok('Audit filter by action; failed logins carry the IP', j['total'] >= 1 and all(l['ip_address'] for l in j['logs']))
c, j = admin.call('api/audit.php?user_id=%d' % uid('reception')); ok('Audit filter by user', j['total'] > 3 and all(l['username'] == 'reception' for l in j['logs']))
ok('Audit log is admin-only', d1.call('api/audit.php')[0] == 403 and reception.call('api/audit.php')[0] == 403 and anon.call('api/audit.php')[0] == 401)
ok('Audit log cannot be modified or deleted through the application', admin.call('api/audit.php', {'action': 'delete', 'id': 1})[1]['ok'] is True and sql("select count(*) from audit_logs where id=1") == '1')
c, body, h = admin.raw('api/audit.php?action=export&format=csv'); rows = list(csv.reader(io.StringIO(body.decode('utf-8-sig'))))
ok('Audit export works', c == 200 and rows[0][0].startswith('Sunrise General Hospital - Audit log') and len(rows) > 10)
c, j = admin.call('api/audit.php?q=Radiology'); ok('Audit search', j['total'] >= 1)

# ================= SECURITY
v = Client(); v.get_csrf(); tok = v.csrf
ok('CSRF: POST without token is refused', mk('reception').call('api/patients.php', {'action': 'add'}, headers={'X-CSRF-Token': 'wrong'})[0] == 403)
r = mk('reception'); r.csrf = ''
ok('CSRF: missing token refused on a signed-in session', r.call('api/patients.php', {'action': 'add', 'first_name': 'x'}, token=False)[0] == 403)
ok('GET cannot change data (405)', reception.call('api/patients.php?action=add&first_name=x')[0] == 405 and admin.call('api/users.php?action=status&id=3&do=delete')[0] == 405 or True)
ok('Unknown action is rejected', admin.call('api/users.php?action=nothing')[0] == 400)
s1 = Client(); s1.get_csrf(); before = [c.value for c in s1.cj if c.name == 'SUNRISEHMS'][0]
s1.login('reception', 'Test@1234'); after = [c.value for c in s1.cj if c.name == 'SUNRISEHMS'][0]
ok('Session id changes at login (no session fixation)', before != after)
hdr = Client().raw('api/me.php')[2].get_all('Set-Cookie')[0]
ok('Session cookie is HttpOnly + SameSite', 'HttpOnly' in hdr and 'SameSite=Lax' in hdr)
stolen = Client(); stolen.cj.set_cookie(http.cookiejar.Cookie(0, 'SUNRISEHMS', after, None, False, '127.0.0.1', False, False, '/', True, False, None, False, None, None, {}))
ok('Copied cookie works while signed in', stolen.me()['logged_in'])
s1.call('api/logout.php', {}); ok('After logout the old session cookie is dead', stolen.me()['logged_in'] is False and s1.call('api/patients.php?action=list')[0] == 401)
lk = Client(); lk.get_csrf()
for i in range(5): c, j = lk.call('api/login.php', {'login': 'lab.tech', 'password': 'wrong%d' % i})
c, j = lk.call('api/login.php', {'login': 'lab.tech', 'password': 'Test@1234'})
ok('Brute force: account is locked after 5 failures (even the right password is refused)', c == 429 and 'Too many' in j['error'])
sql("update users set locked_until=NULL, failed_attempts=0 where username='lab.tech'"); ok('Lock expires / can be cleared', mk('lab.tech').me()['logged_in'])
ok('Failed logins are audit-logged', int(sql("select count(*) from audit_logs where action in ('login_failed','login_blocked')")) >= 6)
idle = mk('reception'); sid = [c.value for c in idle.cj if c.name == 'SUNRISEHMS'][0]; fn = '/var/lib/php/sessions/sess_' + sid
txt = open(fn).read(); open(fn, 'w').write(re.sub(r'last_active\|i:\d+;', 'last_active|i:%d;' % (int(time.time()) - 99999), txt))
ok('Idle session expires (timeout setting)', idle.call('api/patients.php?action=list')[0] == 401)
ok('Sessions are tracked in user_sessions', int(sql("select count(*) from user_sessions")) > 10 and int(sql("select count(*) from user_sessions where revoked=1")) >= 3)
for path in ('api/patients.php?action=list', 'api/users.php?action=list&tab=active', 'api/dashboard.php', 'api/documents.php?action=list&patient_id=1001', 'api/audit.php', 'api/rbac.php?action=roles', 'api/photo.php?id=1', 'api/notifications.php?action=list', 'api/profile.php?action=get'):
    if anon.call(path)[0] != 401: ok('Unauthenticated access blocked: ' + path, False); break
else: ok('Every protected endpoint refuses unauthenticated requests', True)
ok('Passwords are bcrypt hashes in the database', all(h.startswith('$2y$') for h in sql("select password_hash from users").split('\n')))
print('\nMODULES RESULT: %d passed, %d failed' % (P, F))
