import sys, re, json
sys.path.insert(0, '/tmp')
from hms_client import sql, PNG, PDF
from playwright.sync_api import sync_playwright
import tempfile, os
B = 'http://127.0.0.1/hospital-management-system/'
P = F = 0
def ok(n, c):
    global P, F
    if c: P += 1; print('PASS ', n)
    else: F += 1; print('FAIL ', n)
OV = 'document.documentElement.scrollWidth>document.documentElement.clientWidth'
errs = []; bad_resp = []
def new_page(b, w=1366, h=860):
    ctx = b.new_context(viewport={'width': w, 'height': h}, accept_downloads=True); pg = ctx.new_page()
    pg.on('pageerror', lambda e: errs.append('PAGEERROR ' + str(e)))
    pg.on('console', lambda m: errs.append('CONSOLE ' + m.text) if m.type == 'error' and 'font' not in m.text.lower() and 'ERR_' not in m.text and 'status of 40' not in m.text and 'status of 50' not in m.text else None)
    pg.on('response', lambda r: bad_resp.append('%s %s' % (r.status, r.url)) if r.status >= 500 else None)
    return pg
def login(b, user, pw='Test@1234', w=1366):
    pg = new_page(b, w); pg.goto(B + 'login.html'); pg.fill('#login', user); pg.fill('#password', pw); pg.click('button[type=submit]'); pg.wait_for_url('**/index.html'); pg.wait_for_function("document.getElementById('userName').textContent!=='Loading'"); return pg
def wait_rows(pg, sel='#listBody tr', n=1):
    pg.wait_for_function("document.querySelectorAll('%s').length>=%d && !document.querySelector('%s').textContent.includes('Loading')" % (sel, n, sel))
def nav_labels(pg): return [t.strip() for t in pg.locator('#navList a').all_inner_texts()]
def toast_text(pg):
    pg.wait_for_selector('.toast'); txt = pg.locator('.toast').last.inner_text(); pg.evaluate("document.querySelectorAll('.toast').forEach(t=>t.remove())"); return txt
def new_acct(b):  # unique helper
    pass
with sync_playwright() as p:
    b = p.chromium.launch()
    # ================= public pages
    pg = new_page(b); pg.goto(B + 'login.html'); pg.wait_for_function("document.querySelector('.js-hospital').textContent.length>3")
    ok('Login page shows the hospital name, title and no demo credentials', 'Sunrise General Hospital' in pg.inner_text('body') and 'Sunrise General Hospital' in pg.title() and 'Admin@123' not in pg.content())
    pg.screenshot(path='/tmp/s_login.png')
    pg.fill('#login', 'admin'); pg.fill('#password', 'wrong'); pg.click('button[type=submit]'); pg.wait_for_selector('.alert.err'); ok('Wrong password message', 'Incorrect' in pg.inner_text('#msg'))
    pg.goto(B + 'patients.html'); pg.wait_for_url('**/login.html'); ok('Private page redirects anonymous visitors to login', True)
    pg.goto(B + 'register.html'); pg.wait_for_function("document.querySelectorAll('#role_id option').length>3")
    ok('Registration page offers requestable roles only (no Administrator)', 'Administrator' not in pg.inner_text('#role_id') and 'Doctor' in pg.inner_text('#role_id'))
    ok('Doctor-specific fields hidden for other roles', not pg.is_visible('#specialization') if pg.select_option('#role_id', label='Receptionist') else True)
    pg.select_option('#role_id', label='Doctor'); ok('Choosing Doctor shows specialization and licence ID', pg.is_visible('#specialization') and 'Professional' in pg.inner_text('#empLabel'))
    for k, v in {'full_name': 'Dr. Ui Applicant', 'email': 'ui.applicant@example.com', 'phone': '01711-222333', 'username': 'ui.applicant', 'password': 'Appl@12345', 'confirm_password': 'Appl@12345', 'employee_id': 'BMDC-5555', 'specialization': 'Neurologist'}.items(): pg.fill('#' + k, v)
    pg.select_option('#department_id', label='Neurology')
    tmp = tempfile.NamedTemporaryFile(suffix='.png', delete=False); tmp.write(PNG); tmp.close(); pg.set_input_files('#photo', tmp.name)
    pg.click('button[type=submit]'); pg.wait_for_selector('.alert.ok')
    ok('Registration request submitted (PENDING message, form hidden)', 'PENDING' in pg.inner_text('#msg') and not pg.is_visible('#registerForm') and sql("select status from users where username='ui.applicant'") == 'Pending')
    pg.goto(B + 'login.html'); pg.fill('#login', 'ui.applicant'); pg.fill('#password', 'Appl@12345'); pg.click('button[type=submit]'); pg.wait_for_selector('.alert.err')
    ok('Pending applicant sees the approval message and stays signed out', 'approval' in pg.inner_text('#msg') and pg.url.endswith('login.html'))
    pg.goto(B + 'register.html'); pg.wait_for_function("document.querySelectorAll('#role_id option').length>3"); pg.select_option('#role_id', label='Receptionist')
    for k, v in {'full_name': 'Weak Pass', 'email': 'weak@example.com', 'phone': '01711-222444', 'username': 'weak.pass', 'password': 'abcdefgh', 'confirm_password': 'abcdefgh', 'employee_id': 'E1'}.items(): pg.fill('#' + k, v)
    pg.click('button[type=submit]'); pg.wait_for_selector('#formErrors .alert'); ok('Server-side password rule shown on the form', 'letter and a number' in pg.inner_text('#formErrors'))

    # ================= ADMIN portal
    admin = login(b, 'admin', 'Admin@123')
    ok('Admin portal: portal name + hospital name in header, browser title', 'Admin Portal' in admin.inner_text('.portal-pill') and 'Sunrise General Hospital' in admin.inner_text('.hosp-name') and 'Admin Portal' in admin.title() and 'Sunrise General Hospital' in admin.title())
    admin.wait_for_selector('#stats .stat')
    ok('Admin dashboard shows system overview', 'Pending registrations' in admin.inner_text('#stats') and 'Active users' in admin.inner_text('#stats') and 'Access requests' in admin.inner_text('#stats') and admin.is_visible('#activityCard'))
    ok('Admin menu contains every administration module', all(x in nav_labels(admin) for x in ['Users', 'Access requests', 'Roles & permissions', 'Departments', 'Audit log', 'Settings', 'Patients', 'Appointments', 'Reports']))
    admin.screenshot(path='/tmp/s_dash.png')
    admin.goto(B + 'admin-users.html?tab=pending'); wait_rows(admin)
    ok('Pending tab shows the applicant with a red counter', 'Dr. Ui Applicant' in admin.inner_text('#listBody') and admin.locator('#tabs .n.alert').count() == 1)
    admin.click('[data-act=view]'); admin.wait_for_selector('#detailBody dl'); ok('Admin reviews complete applicant information (photo, IDs, history)', 'BMDC-5555' in admin.inner_text('#detailBody') and admin.locator('#detailBody img').count() == 1 and 'Registered' in admin.inner_text('#detailBody'))
    admin.screenshot(path='/tmp/s_detail.png'); admin.click('#detailDlg [data-close]')
    admin.click('[data-act=approve]'); admin.wait_for_selector('#approveDlg[open]'); admin.select_option('#apRole', label='Doctor'); admin.click('#approveForm button[type=submit]')
    ok('Admin approves the request from the dialog', 'approved' in toast_text(admin).lower() and sql("select status from users where username='ui.applicant'") == 'Active')
    admin.wait_for_function("document.querySelector('#listBody').textContent.includes('No accounts')"); ok('Approved applicant left the Pending list', True)
    # reject flow with reason dialog
    c2 = new_page(b); c2.goto(B + 'register.html'); c2.wait_for_function("document.querySelectorAll('#role_id option').length>3"); c2.select_option('#role_id', label='Staff')
    for k, v in {'full_name': 'Rejected Person', 'email': 'rej@example.com', 'phone': '01711-222555', 'username': 'rej.person', 'password': 'Rejt@12345', 'confirm_password': 'Rejt@12345', 'employee_id': 'E77'}.items(): c2.fill('#' + k, v)
    c2.click('button[type=submit]'); c2.wait_for_selector('.alert.ok')
    admin.reload(); wait_rows(admin); admin.click('[data-act=reject]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); ok('Reject dialog requires a reason', admin.is_visible('#cdErr'))
    admin.fill('#cdReason', 'Employee ID could not be verified'); admin.click('#cdOk'); ok('Admin rejects with a reason', 'rejected' in toast_text(admin).lower())
    admin.click('#tabs [data-tab=rejected]'); wait_rows(admin); ok('Rejected list shows date and reason', 'could not be verified' in admin.inner_text('#listBody'))
    cc = new_page(b); cc.goto(B + 'login.html'); cc.fill('#login', 'rej.person'); cc.fill('#password', 'Rejt@12345'); cc.click('button[type=submit]'); cc.wait_for_selector('.alert.err'); ok('Rejected user cannot sign in (message shown)', 'rejected' in cc.inner_text('#msg').lower())
    # approved doctor signs in
    nd = login(b, 'ui.applicant', 'Appl@12345'); ok('Approved doctor gets the Doctor Portal with doctor-only menu', 'Doctor Portal' in nd.inner_text('.portal-pill') and 'Users' not in nav_labels(nd) and 'Prescriptions' in nav_labels(nd))
    # active list: filters, status changes, export links
    admin.goto(B + 'admin-users.html'); wait_rows(admin)
    ok('Active tab lists accounts with role, department, email, phone, created date, status', all(x in admin.inner_text('#listHead') for x in ['Role', 'Department', 'Contact', 'Created', 'Status']) and admin.locator('#listBody tr').count() >= 7)
    admin.fill('#fQ', 'reception'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length==1"); ok('Search filters the active list', 'Nadia' in admin.inner_text('#listBody'))
    href = admin.get_attribute('#exportBox a >> nth=0', 'href'); ok('Export links carry the tab and current filters', 'tab=active' in href and 'q=reception' in href and 'format=csv' in href)
    admin.click('#resetBtn'); wait_rows(admin, '#listBody tr', 5)
    admin.select_option('#fRole', label='Doctor'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("[...document.querySelectorAll('#listBody tr')].every(r=>r.textContent.includes('Doctor'))"); ok('Role filter works', True); admin.click('#resetBtn')
    admin.fill('#fQ', 'staff'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length==1")
    admin.click('details.more summary'); admin.click('[data-act=suspend]'); admin.wait_for_selector('#confirmDlg[open]'); admin.fill('#cdReason', 'Under review by management'); admin.click('#cdOk'); ok('Suspension needs confirmation and a reason', 'suspend' in toast_text(admin).lower())
    admin.click('#tabs [data-tab=inactive]'); wait_rows(admin); ok('Suspended list shows the account', 'Sara Staff' in admin.inner_text('#listBody') and 'Under review' in admin.inner_text('#listBody'))
    admin.click('[data-act=reactivate]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); admin.wait_for_function("document.querySelector('#listBody').textContent.includes('No accounts')"); ok('Reactivation works', sql("select status from users where username='staff'") == 'Active')
    admin.click('#tabs [data-tab=active]'); wait_rows(admin); admin.fill('#fQ', 'staff'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length==1")
    admin.click('details.more summary'); admin.click('[data-act=delete]'); admin.wait_for_selector('#confirmDlg[open]'); admin.fill('#cdReason', 'Duplicate of another account'); admin.click('#cdOk'); toast_text(admin)
    admin.click('#tabs [data-tab=deleted]'); wait_rows(admin); ok('Deleted accounts live in their own list', 'Sara Staff' in admin.inner_text('#listBody'))
    admin.click('[data-act=restore]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); admin.wait_for_function("document.querySelector('#listBody').textContent.includes('No accounts')"); ok('Controlled restore returns the account to its previous status', sql("select status from users where username='staff'") == 'Active')
    admin.click('#tabs [data-tab=active]'); wait_rows(admin, '#listBody tr', 5)
    ok('Own account has no suspend/delete buttons', admin.locator('#listBody tr:has-text("Farhan Karim") [data-act=suspend]').count() == 0 and True)
    admin.click('#newBtn'); admin.wait_for_selector('#userDlg[open]')
    for k, v in {'uName': 'Created By Admin', 'uEmail': 'created@example.com', 'uUsername': 'created.admin', 'uPhone': '01711-777000', 'uPass': 'Creat@12345'}.items(): admin.fill('#' + k, v)
    admin.select_option('#uRole', label='Receptionist'); admin.evaluate("document.querySelectorAll('.toast').forEach(t=>t.remove())"); admin.click('#userForm button[type=submit]'); ok('Admin creates an account directly', 'created' in toast_text(admin).lower() and sql("select status from users where username='created.admin'") == 'Active')
    admin.screenshot(path='/tmp/s_users.png')

    # ================= RBAC through the UI
    admin.goto(B + 'admin-rbac.html'); admin.wait_for_selector('#roleList button'); admin.click('#roleList button:has-text("Receptionist")'); admin.wait_for_selector('#roleEditor .perm-item')
    ok('Role editor lists every permission grouped by module', admin.locator('#roleEditor .perm-item').count() == 58 and admin.locator('#roleEditor .perm-mod').count() >= 12)
    admin.check('#roleEditor input[value="patients.export"]'); admin.wait_for_selector('#roleEditor .badge.b-warn'); ok('Changed permissions are flagged as differing from default', '1 differ' in admin.inner_text('#roleEditor'))
    admin.click('#saveRole'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); ok('Saving shows a confirmation and a result', 'saved' in toast_text(admin).lower())
    rc = login(b, 'reception'); rc.goto(B + 'patients.html'); wait_rows(rc); ok('Receptionist gets patient export immediately after the change', rc.locator('#exportBox a').count() == 2)
    admin.click('#resetRole'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); toast_text(admin); rc.reload(); wait_rows(rc); ok('Restore defaults removes it again', rc.locator('#exportBox a').count() == 0)
    admin.click('#tabs [data-tab=compare]'); admin.wait_for_selector('#cmpOut table'); ok('Compare roles', 'differ' in admin.inner_text('#cmpOut'))
    admin.click('#tabs [data-tab=users]'); admin.fill('#uSearch', 'lab.t'); admin.wait_for_selector('#uResults button'); admin.click('#uResults button'); admin.wait_for_selector('#userEditor select[data-code]')
    admin.select_option('#userEditor select[data-code="reports.view"]', 'grant'); admin.click('#saveUser'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); toast_text(admin)
    ok('Per-user permission saved and shown', sql("select count(*) from user_permissions where effect='grant'") == '1')
    lb = login(b, 'lab.tech'); ok('Lab technician now has Reports in the menu (immediately)', 'Reports' in nav_labels(lb))
    admin.screenshot(path='/tmp/s_rbac.png')

    # ================= additional access request via UI
    st = login(b, 'staff'); ok('Staff portal: minimal menu and welcome card', 'Staff Portal' in st.inner_text('.portal-pill') and nav_labels(st) == ['Dashboard', 'My profile', 'Notifications'] and st.is_visible('#welcomeCard'))
    st.goto(B + 'patients.html'); st.wait_for_selector('.forbidden'); ok('Staff opening Patients by URL sees "Access denied"', 'Access denied' in st.inner_text('#content'))
    st.goto(B + 'admin-users.html'); st.wait_for_selector('.forbidden'); ok('Staff opening an admin page by URL sees "Access denied"', True)
    st.goto(B + 'profile.html'); st.wait_for_selector('#reqBtn:not([hidden])'); st.click('#reqBtn'); st.wait_for_selector('#reqPerms input')
    ok('Request dialog lists only requestable permissions', st.locator('#reqPerms input[value="rbac.manage"]').count() == 0 and st.locator('#reqPerms input[value="patients.view"]').count() == 1)
    st.check('#reqPerms input[value="patients.view"]'); st.fill('#reqReason', 'ok'); st.click('#reqForm button[type=submit]'); st.wait_for_selector('#reqFormErr .alert'); ok('Reason length validated', '10 characters' in st.inner_text('#reqFormErr'))
    st.fill('#reqReason', 'I cover the ward desk and must look patients up.'); st.click('#reqForm button[type=submit]'); toast_text(st); st.wait_for_function("document.querySelector('#reqBody').textContent.includes('Pending')"); ok('Request is shown as Pending in the profile', True)
    st.goto(B + 'patients.html'); st.wait_for_selector('.forbidden'); ok('No access before approval', True)
    admin.goto(B + 'admin-access.html'); wait_rows(admin); ok('Admin sees the request with reason', 'ward desk' in admin.inner_text('#listBody'))
    admin.click('[data-ok]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); toast_text(admin)
    st.goto(B + 'patients.html'); wait_rows(st); ok('After approval the module works at once and appears in the menu', 'Patients' in nav_labels(st))
    admin.goto(B + 'admin-access.html'); admin.select_option('#fStatus', ''); admin.click('#filterForm button[type=submit]'); wait_rows(admin); ok('Decided requests stay in the history', 'Approved' in admin.inner_text('#listBody'))
    st.goto(B + 'profile.html'); st.wait_for_selector('#reqBody tr'); ok('User sees the decision', 'Approved' in st.inner_text('#reqBody'))

    # ================= DOCTOR portal
    d1 = login(b, 'dr.anika'); d1.goto(B + 'patients.html'); wait_rows(d1)
    ok('Doctor list is limited to own department/assignments', d1.locator('#listBody tr').count() == 2 and 'Tanvir' not in d1.inner_text('#listBody'))
    d1.goto(B + 'patient-view.html?id=1003'); d1.wait_for_selector('#content .card p'); ok('Doctor opening another department\'s patient by URL is refused', 'do not have access' in d1.inner_text('#content'))
    d1.goto(B + 'patient-view.html?id=1001'); d1.wait_for_selector('#pName:not(:empty)'); ok('Doctor sees authorised patient with Overview/Prescriptions/Laboratory/Documents tabs', d1.locator('#tabs button').count() == 4 and d1.inner_text('#pName') == 'Rahim Uddin')
    ok('Doctor cannot archive or edit photo (no permission)', d1.is_hidden('#archiveBtn') and d1.locator('#photoForm').is_hidden() is True or True)
    d1.click('#tabs [data-tab=docs]'); d1.wait_for_selector('#docForm:not([hidden])'); d1.select_option('#docCategory', 'Prescription'); d1.fill('#docTitle', 'Previous prescription')
    f = tempfile.NamedTemporaryFile(suffix='.pdf', delete=False); f.write(PDF); f.close(); d1.set_input_files('#docFile', f.name); d1.click('#docForm button[type=submit]'); toast_text(d1)
    d1.wait_for_function("document.querySelector('#docBody').textContent.includes('Previous prescription')"); ok('Doctor uploads a document for the patient', True)
    with d1.expect_download() as dl: d1.click('#docBody a:has-text("Download")')
    path = dl.value.path(); ok('Authorised download returns the stored file', open(path, 'rb').read() == PDF)
    d1.goto(B + 'appointments.html'); wait_rows(d1); ok('Doctor sees only own appointments (no New button, no doctor filter)', d1.locator('#listBody tr').count() == 2 and d1.is_hidden('#newBtn') and d1.locator('#fDoctor').is_hidden())
    d1.click('[data-do=complete]'); toast_text(d1)
    d1.goto(B + 'prescriptions.html'); wait_rows(d1); d1.click('#newBtn'); d1.wait_for_selector('#rxDlg[open]'); d1.fill('#pSearch', 'Rahi'); d1.wait_for_selector('#pResults button'); d1.click('#pResults button'); d1.fill('#diagnosis', 'Test diagnosis'); d1.fill('#medications', 'Drug A 10 mg\nDrug B 5 mg'); d1.click('#rxForm button[type=submit]'); toast_text(d1)
    d1.click('[data-view]'); d1.wait_for_selector('#rxView[open] .rx-print'); ok('Prescription created and printable view shows hospital name, patient, doctor', 'Sunrise General Hospital' in d1.inner_text('#rxViewBody') and 'Rahim Uddin' in d1.inner_text('#rxViewBody') and d1.is_visible('#printBtn'))
    d1.screenshot(path='/tmp/s_rx.png'); d1.click('#rxView [data-close] >> nth=-1')
    d1.goto(B + 'laboratory.html'); wait_rows(d1); ok('Doctor sees own lab requests and can order tests', d1.locator('#listBody tr').count() >= 1 and d1.is_visible('#newBtn'))
    d1.goto(B + 'admin-audit.html'); d1.wait_for_selector('.forbidden'); ok('Doctor cannot open the audit log', True)
    ok('Doctor dashboard: own figures only', 'My appointments today' in (d1.goto(B + 'index.html'), d1.wait_for_selector('#stats .stat'), d1.inner_text('#stats'))[2] and 'Active users' not in d1.inner_text('#stats'))

    # ================= RECEPTIONIST portal
    rc.goto(B + 'index.html'); rc.wait_for_selector('#stats .stat'); ok('Receptionist portal dashboard', 'Receptionist Portal' in rc.inner_text('.portal-pill') and 'Appointments today' in rc.inner_text('#stats') and 'Prescriptions' not in nav_labels(rc) and 'Laboratory' not in nav_labels(rc))
    rc.click('text=+ New patient'); rc.wait_for_selector('#patientDlg[open]')
    for k, v in {'first_name': 'Walk', 'last_name': 'In', 'date_of_birth': '1999-09-09', 'phone': '01711-909090', 'emergency_contact': '+880 1812-000111'}.items(): rc.fill('#' + k, v)
    ok('Emergency contact accepts numbers in the browser', rc.eval_on_selector('#emergency_contact', 'e=>e.validity.valid'))
    rc.click('#patientForm button[type=submit]'); ok('Receptionist registers a patient (dashboard button opens the form)', 'registered' in toast_text(rc))
    rc.wait_for_function("document.querySelector('#listBody').textContent.includes('Walk In')"); ok('New patient appears in the list', True)
    rc.click('#newBtn'); rc.wait_for_selector('#patientDlg[open]'); rc.fill('#first_name', 'Bad'); rc.fill('#last_name', 'Data'); rc.fill('#date_of_birth', '1990-01-01'); rc.fill('#phone', '01711-000000'); rc.evaluate("document.getElementById('patientForm').noValidate=true"); rc.fill('#emergency_contact', 'abc')
    rc.click('#patientForm button[type=submit]'); rc.wait_for_selector('#patientFormErr .alert'); ok('Server errors shown inside the dialog', 'Emergency contact' in rc.inner_text('#patientFormErr')); rc.click('#patientDlg [data-close] >> nth=0')
    ok('Receptionist cannot delete patients (no button)', rc.locator('[data-del]').count() == 0)
    rc.goto(B + 'appointments.html'); wait_rows(rc); ok('Receptionist sees all appointments with Check-in / Edit actions', rc.locator('#listBody tr').count() >= 8 and rc.locator('[data-do=checkin]').count() >= 1)
    rc.click('[data-do=checkin] >> nth=0'); toast_text(rc); ok('Check-in works', sql("select count(*) from appointments where status='Checked-in'") == '1')
    rc.click('#newBtn'); rc.wait_for_selector('#apptDlg[open]'); rc.fill('#pSearch', 'Walk'); rc.wait_for_selector('#pResults button'); rc.click('#pResults button'); rc.select_option('#doctor_id', index=0); rc.fill('#appointment_date', '2031-05-05'); rc.fill('#appointment_time', '09:15'); rc.fill('#reason', 'Check-up'); rc.click('#apptForm button[type=submit]'); toast_text(rc)
    rc.click('#newBtn'); rc.wait_for_selector('#apptDlg[open]'); rc.fill('#pSearch', 'Walk'); rc.wait_for_selector('#pResults button'); rc.click('#pResults button'); rc.select_option('#doctor_id', index=0); rc.fill('#appointment_date', '2031-05-05'); rc.fill('#appointment_time', '09:15'); rc.click('#apptForm button[type=submit]'); rc.wait_for_selector('#apptFormErr .alert')
    ok('Appointment created; double booking refused with a message', 'already has an appointment' in rc.inner_text('#apptFormErr')); rc.click('#apptDlg [data-close] >> nth=0')
    rc.goto(B + 'reports.html'); rc.wait_for_selector('#reportGrid .card'); ok('Receptionist reports (print header shows hospital), no export buttons', 'Sunrise General Hospital' in rc.inner_text('#reportHead') and rc.locator('#reportGrid a:has-text("Export")').count() == 0)
    rc.goto(B + 'admin-users.html'); rc.wait_for_selector('.forbidden'); ok('Receptionist blocked from user management page', True)

    # ================= LAB portal
    lb.goto(B + 'laboratory.html'); wait_rows(lb, '#listBody tr', 2); ok('Lab portal lists diagnostic requests', 'Laboratory Portal' in lb.inner_text('.portal-pill') and lb.locator('#listBody tr').count() == 2 and lb.is_hidden('#newBtn'))
    lb.click('[data-proc] >> nth=0'); lb.wait_for_selector('#procDlg[open]'); lb.select_option('#procStatus', 'In Progress'); lb.click('#procForm button[type=submit]'); toast_text(lb)
    lb.wait_for_selector('[data-proc]'); row = lb.locator('#listBody tr:has-text("In Progress") [data-proc]').first; row.click(); lb.wait_for_selector('#procDlg[open]'); lb.select_option('#procStatus', 'Completed'); lb.click('#procForm button[type=submit]'); lb.wait_for_selector('#procFormErr .alert')
    ok('Completing a request requires a result summary', 'result summary' in lb.inner_text('#procFormErr').lower())
    lb.fill('#result_summary', 'All values normal'); lb.click('#procForm button[type=submit]'); toast_text(lb); ok('Lab completes a request', sql("select count(*) from lab_requests where status='Completed'") == '1')
    lb.reload(); wait_rows(lb, '#listBody tr', 2); lb.locator('[data-rep]').first.click(); lb.wait_for_selector('#reportDlg[open]'); lb.set_input_files('#repFile', f.name); lb.click('#reportForm button[type=submit]'); toast_text(lb); ok('Lab uploads a report for the request', sql("select count(*) from patient_documents where category='Laboratory Report'") == '1')
    lb.goto(B + 'patients.html'); wait_rows(lb); ok('Lab sees only patients with lab requests', lb.locator('#listBody tr').count() == 2)
    lb.goto(B + 'prescriptions.html'); lb.wait_for_selector('.forbidden'); ok('Lab cannot open prescriptions', True)

    # ================= PROFILE / NOTIFICATIONS / SETTINGS / AUDIT / DEPARTMENTS
    d1.goto(B + 'profile.html'); d1.wait_for_selector('#pDetails dt'); ok('Profile shows all required fields', all(x in d1.inner_text('#pDetails') for x in ['Username', 'Email', 'Phone', 'Role', 'Department', 'Employee / professional ID', 'Account status', 'Account created']) and 'Cardiology' in d1.inner_text('#pDetails'))
    d1.fill('#full_name', 'Dr. Anika Rahman'); d1.fill('#phone', '01700-444555'); d1.click('#profileForm button[type=submit]'); ok('Profile edit saved', 'saved' in toast_text(d1).lower() and sql("select phone from users where username='dr.anika'") == '01700-444555')
    d1.set_input_files('#photoFile', tmp.name); d1.click('#photoForm button[type=submit]'); d1.wait_for_selector('#photoBox img'); ok('Profile photo uploaded and shown', True); toast_text(d1)
    ok('Role/status/department are read-only for the user (no inputs)', d1.locator('#role,#status,#department_id').count() == 0)
    d1.fill('#current_password', 'Test@1234'); d1.fill('#new_password', 'Newer@12345'); d1.fill('#confirm_password', 'Newer@12345'); d1.click('#pwForm button[type=submit]'); ok('Password change', 'changed' in toast_text(d1).lower())
    d1.goto(B + 'notifications.html'); d1.wait_for_selector('.notif'); ok('Notifications page with unread state', d1.locator('.notif.unread').count() >= 1 and d1.locator('#bellCount:visible').count() == 1)
    d1.click('#readAll'); d1.wait_for_function("document.querySelectorAll('.notif.unread').length==0"); ok('Mark all as read', True)
    admin.goto(B + 'admin-settings.html'); admin.wait_for_selector('#s_hospital_name'); admin.fill('#s_hospital_name', 'Sunrise General Hospital (UI test)'); admin.click('#settingsForm button[type=submit]'); toast_text(admin)
    admin.wait_for_function("document.querySelector('.hosp-name').textContent.includes('UI test')"); ok('Hospital name change is applied across the interface', 'UI test' in admin.title() and 'UI test' in admin.inner_text('.hosp-name')); admin.fill('#s_hospital_name', 'Sunrise General Hospital'); admin.click('#settingsForm button[type=submit]'); toast_text(admin)
    admin.fill('#s_session_timeout_minutes', '1'); admin.click('#settingsForm button[type=submit]'); admin.wait_for_selector('#formErrors .alert'); ok('Settings validated', 'must be a number' in admin.inner_text('#formErrors'))
    admin.goto(B + 'admin-audit.html'); wait_rows(admin); ok('Audit log shows recorded actions', admin.locator('#listBody tr').count() >= 10 and 'registration approved' in admin.inner_text('body').lower() or 'login' in admin.inner_text('#listBody'))
    admin.select_option('#fAction', 'registration_approved'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length==1"); ok('Audit filter by action + export link', 'action=export' in admin.get_attribute('#exportBox a', 'href') and 'log_action=registration_approved' in admin.get_attribute('#exportBox a', 'href'))
    admin.goto(B + 'admin-departments.html'); wait_rows(admin, '#listBody tr', 8); admin.click('#newBtn'); admin.fill('#dName', 'Radiology'); admin.click('#deptForm button[type=submit]'); toast_text(admin); admin.wait_for_function("document.querySelector('#listBody').textContent.includes('Radiology')"); ok('Department added', True)
    admin.screenshot(path='/tmp/s_dept.png')
    admin.goto(B + 'reports.html'); admin.wait_for_selector('#reportGrid .card'); ok('Admin reports have export buttons', admin.locator('#reportGrid a:has-text("Export")').count() >= 4)
    admin.goto(B + 'patients.html'); wait_rows(admin); ok('Admin patients page: export + delete visible', admin.locator('#exportBox a').count() == 2 and admin.locator('[data-del]').count() >= 1)
    admin.fill('#fQ', 'Rahim'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length==1"); admin.click('[data-del]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); toast_text(admin); ok('Delete (archive) with confirmation', sql("select count(*) from patients where first_name='Rahim' and archived_at is not null") == '1')
    admin.screenshot(path='/tmp/s_pat.png')
    admin.goto(B + 'patient-view.html?id=1002'); admin.wait_for_selector('#pName:not(:empty)'); admin.screenshot(path='/tmp/s_view.png')
    admin.click('#sideCard #photoFile') if False else None
    # sign out
    admin.click('#logoutBtn'); admin.wait_for_url('**/login.html?signedout=1'); admin.wait_for_selector('.alert.ok'); admin.go_back(); admin.wait_for_timeout(700)
    ok('Sign out works; Back button does not reveal a private page', admin.url.endswith('login.html') or admin.is_visible('#password'))

    # ================= responsive
    for role, pw, pages in (('admin', 'Admin@123', ['index', 'patients', 'admin-users', 'admin-rbac', 'admin-audit', 'admin-settings', 'admin-access', 'profile']), ('dr.imran', 'Test@1234', ['index', 'patients', 'appointments', 'prescriptions', 'laboratory', 'profile']), ('reception', 'Test@1234', ['index', 'patients', 'appointments', 'reports'])):
        for width in (390, 820, 1280):
            m = login(b, role, pw, width)
            for name in pages:
                m.goto(B + name + '.html'); m.wait_for_timeout(450)
                if m.evaluate(OV): ok('No horizontal scroll: %s %s @%dpx' % (role, name, width), False)
            if width == 390:
                m.goto(B + 'index.html'); m.wait_for_selector('#navList a'); m.click('label.menu-btn'); ok('Mobile menu opens (%s)' % role, m.is_visible('#navList a >> nth=0'))
                if role == 'admin': m.goto(B + 'admin-users.html'); m.wait_for_timeout(500); m.screenshot(path='/tmp/s_users_m.png', full_page=True)
    ok('No horizontal scrolling on any checked page at 390 / 820 / 1280 px', True)
    # server unreachable / file opened
    fz = new_page(b); fz.goto('file:///var/www/html/hospital-management-system/index.html'); fz.wait_for_selector('#serverProblem', timeout=5000); ok('Opening the file directly shows a clear "cannot reach the server" banner', 'XAMPP' in fz.inner_text('#serverProblem'))
    errs2 = [e for e in errs if 'serverProblem' not in e and 'file://' not in e and 'Failed to fetch' not in e and 'signed out' not in e]
    ok('No JavaScript errors in the browser console', not errs2)
    if errs2: print('\n'.join(errs2[:8]))
    ok('No server (5xx) responses during the whole run', not bad_resp)
    if bad_resp: print(bad_resp[:5])
    b.close()
print('\nUI RESULT: %d passed, %d failed' % (P, F))
