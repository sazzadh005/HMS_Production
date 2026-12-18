import sys, re, json, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)) if '__file__' in globals() else '/tmp'); sys.path.insert(0, '/tmp')
from hms_client import sql
from playwright.sync_api import sync_playwright
B = 'http://127.0.0.1/hospital-management-system/'
P = F = 0
def ok(n, c):
    global P, F
    if c: P += 1; print('PASS ', n)
    else: F += 1; print('FAIL ', n)
OV = 'document.documentElement.scrollWidth>document.documentElement.clientWidth'
errs = []; bad = []
def new_page(b, w=1366, h=860):
    pg = b.new_context(viewport={'width': w, 'height': h}).new_page()
    pg.on('pageerror', lambda e: errs.append('PAGEERROR ' + str(e)))
    pg.on('console', lambda m: errs.append('CONSOLE ' + m.text) if m.type == 'error' and 'font' not in m.text.lower() and 'ERR_' not in m.text and 'status of 40' not in m.text and 'status of 50' not in m.text else None)
    pg.on('response', lambda r: bad.append('%s %s' % (r.status, r.url)) if r.status >= 500 else None)
    return pg
def login(b, user, pw='Test@1234', w=1366):
    pg = new_page(b, w); pg.goto(B + 'login.html'); pg.fill('#login', user); pg.fill('#password', pw); pg.click('button[type=submit]'); pg.wait_for_url('**/index.html')
    pg.wait_for_function("document.getElementById('userName').textContent!=='Loading'"); return pg
def toast(pg):
    pg.wait_for_selector('.toast'); t = pg.locator('.toast').last.inner_text(); pg.evaluate("document.querySelectorAll('.toast').forEach(t=>t.remove())"); return t
def rows(pg, sel='#listBody tr', n=1):
    pg.wait_for_function("document.querySelectorAll('%s').length>=%d && !document.querySelector('%s').textContent.includes('Loading')" % (sel, n, sel))
def nav(pg): return [t.strip() for t in pg.locator('#navList a').all_inner_texts()]
with sync_playwright() as p:
    b = p.chromium.launch()
    # ============================================= forgot password
    pg = new_page(b); pg.goto(B + 'login.html'); ok('Login page links to "Forgot your password?"', pg.locator('a[href="forgot-password.html"]').count() == 1)
    pg.click('a[href="forgot-password.html"]'); pg.wait_for_selector('#requestForm'); pg.screenshot(path='./s_forgot.png')
    pg.fill('#login', 'reception'); pg.fill('#phone', '01700-000999'); pg.fill('#employee_id', 'EMP-0101'); pg.click('#requestForm button'); pg.wait_for_selector('#codeBox:visible')
    ok('Wrong details: the page still shows a code (no information leaks) but nothing is stored', re.fullmatch(r'[0-9A-F]{5}(-[0-9A-F]{5}){3}', pg.inner_text('#codeBox')) and sql("select count(*) from password_resets") == '0')
    pg.fill('#login', 'reception'); pg.fill('#phone', '01700-000004'); pg.fill('#employee_id', 'EMP-0101'); pg.click('#requestForm button'); pg.wait_for_function("document.getElementById('codeBox').textContent!=''")
    pg.wait_for_function("document.getElementById('codeMsg').textContent.length>5"); code = pg.inner_text('#codeBox')
    ok('Matching details: request code shown once and request stored as Pending', sql("select status from password_resets") == 'Pending' and pg.input_value('#code') == code)
    pg.click('#codeForm button'); pg.wait_for_selector('#statusBox .alert'); ok('Status check shows "waiting for an administrator"', 'waiting' in pg.inner_text('#statusBox').lower() and pg.is_hidden('#newPwForm'))
    pg.screenshot(path='./s_forgot2.png')
    admin = login(b, 'admin', 'Admin@123'); admin.wait_for_selector('#stats .stat'); ok('Admin dashboard counts the pending reset', 'Password resets' in admin.inner_text('#stats'))
    ok('Admin menu has "Password resets"', 'Password resets' in nav(admin))
    admin.goto(B + 'admin-resets.html'); rows(admin); ok('Admin sees the request with the user, role and the identity check', 'Nadia Reception' in admin.inner_text('#listBody') and 'phone + ID matched' in admin.inner_text('#listBody'))
    admin.screenshot(path='./s_resets.png')
    admin.click('[data-ok]'); admin.wait_for_selector('#confirmDlg[open]'); ok('Approval dialog reminds the admin to verify identity', 'Make sure it really is this person' in admin.inner_text('#confirmDlg')); admin.click('#cdOk'); ok('Admin approves', 'approved' in toast(admin).lower())
    pg.click('#codeForm button'); pg.wait_for_selector('#newPwForm:visible'); ok('After approval the user can choose a new password', 'approved' in pg.inner_text('#statusBox').lower() and 'valid until' in pg.inner_text('#statusBox').lower())
    pg.evaluate("document.getElementById('newPwForm').noValidate=true"); pg.fill('#new_password', 'weak'); pg.fill('#confirm_password', 'weak'); pg.click('#newPwForm button[type=submit]'); pg.wait_for_selector('#pwErrors .alert'); ok('Weak password refused on the page', 'letter and a number' in pg.inner_text('#pwErrors') or '8-72' in pg.inner_text('#pwErrors'))
    pg.fill('#new_password', 'Browser@12345'); pg.fill('#confirm_password', 'Browser@12345'); pg.click('#newPwForm button[type=submit]'); pg.wait_for_function("document.getElementById('statusBox').textContent.includes('changed')"); ok('Password changed message with sign-in link', 'changed' in pg.inner_text('#statusBox').lower())
    c2 = new_page(b); c2.goto(B + 'login.html'); c2.fill('#login', 'reception'); c2.fill('#password', 'Test@1234'); c2.click('button[type=submit]'); c2.wait_for_selector('.alert.err'); ok('Old password no longer works', 'Incorrect' in c2.inner_text('#msg'))
    c2.fill('#password', 'Browser@12345'); c2.click('button[type=submit]'); c2.wait_for_url('**/index.html'); ok('New password works', True)
    pg.click('#codeForm button'); pg.wait_for_selector('#statusBox .alert.err'); ok('The used code cannot be reused', 'already used' in pg.inner_text('#statusBox').lower() and pg.is_hidden('#newPwForm'))
    # reject flow
    r = new_page(b); r.goto(B + 'forgot-password.html'); r.fill('#login', 'dr.imran'); r.fill('#phone', '01700000003'); r.fill('#employee_id', 'bmdc-a-10022'); r.click('#requestForm button'); r.wait_for_function("document.getElementById('codeBox').textContent.length>10")
    admin.reload(); rows(admin); admin.click('[data-no]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); ok('Reject requires a reason', admin.is_visible('#cdErr')); admin.fill('#cdReason', 'Could not confirm identity by phone'); admin.click('#cdOk'); toast(admin)
    r.click('#codeForm button'); r.wait_for_selector('#statusBox .alert.err'); ok('Rejected: the user sees the reason and no password form', 'Could not confirm' in r.inner_text('#statusBox') and r.is_hidden('#newPwForm'))
    admin.select_option('#fStatus', ''); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("document.querySelectorAll('#listBody tr').length>=2"); ok('Decision history stays visible (Used / Rejected)', 'Used' in admin.inner_text('#listBody') and 'Rejected' in admin.inner_text('#listBody'))
    # ============================================= billing: billing officer
    ac = login(b, 'accounts'); ok('Billing Portal: menu has Billing and Reports, no clinical modules', 'Billing Portal' in ac.inner_text('.portal-pill') and 'Billing' in nav(ac) and 'Patients' not in nav(ac) and 'Prescriptions' not in nav(ac))
    ac.wait_for_selector('#stats .stat'); ok('Billing dashboard shows money with the currency symbol', 'Collected today' in ac.inner_text('#stats') and '৳' in ac.inner_text('#stats') and 'Outstanding balance' in ac.inner_text('#stats'))
    ac.goto(B + 'billing.html'); rows(ac, '#listBody tr', 3); ac.wait_for_selector('#sumCards .stat')
    ok('Billing page: summary cards and invoice list with totals, paid, balance and status', '৳' in ac.inner_text('#sumCards') and 'INV-' in ac.inner_text('#listBody') and 'Partially Paid' in ac.inner_text('#listBody') and 'Unpaid' in ac.inner_text('#listBody'))
    ac.screenshot(path='./s_billing.png')
    ac.click('#newBtn'); ac.wait_for_selector('#invDlg[open]'); ac.click('#invForm button[type=submit]'); ac.wait_for_selector('#invFormErr .alert'); ok('Invoice form: patient is required', 'Choose a patient' in ac.inner_text('#invFormErr'))
    ac.fill('#pSearch', 'Farz'); ac.wait_for_selector('#pResults button'); ac.click('#pResults button')
    ac.select_option('#itemsBody .svc >> nth=0', label=re.compile('ECG') if False else None) if False else None
    ac.locator('#itemsBody .svc >> nth=0').select_option(index=[i for i, t in enumerate(ac.locator('#itemsBody .svc >> nth=0 >> option').all_inner_texts()) if t.startswith('ECG')][0])
    ok('Choosing a catalog service fills the price and locks it', ac.input_value('#itemsBody .price >> nth=0') == '500.00' and ac.eval_on_selector('#itemsBody .price', 'e=>e.readOnly'))
    ac.click('#addItem'); ac.locator('#itemsBody .desc >> nth=1').fill('Dressing kit'); ac.locator('#itemsBody .qty >> nth=1').fill('2'); ac.locator('#itemsBody .price >> nth=1').fill('33.33')
    ok('Live totals: 500.00 + 2 x 33.33 = 566.66', '566.66' in ac.inner_text('#tTotal'))
    ac.fill('#invDiscount', '10'); ok('Discount reduces the total (556.66)', '556.66' in ac.inner_text('#tTotal'))
    ac.screenshot(path='./s_invoice.png'); ac.click('#invForm button[type=submit]'); ac.wait_for_selector('#viewDlg[open] #viewBody table')
    ok('Invoice saved and opened with items, totals and hospital name', 'Sunrise General Hospital' in ac.inner_text('#viewBody') and '556.66' in ac.inner_text('#viewBody') and 'Dressing kit' in ac.inner_text('#viewBody') and 'INV-' in ac.inner_text('#viewTitle'))
    inv_id = int(sql("select max(id) from invoices")); ok('Invoice stored with exact amounts', sql("select concat(subtotal,'|',discount_amount,'|',total_amount) from invoices where id=%d" % inv_id) == '566.66|10.00|556.66')
    ok('Only Cash is offered as a payment method', ac.locator('#payMethod option').all_inner_texts() == ['Cash'])
    ac.fill('#payAmount', '600'); ac.click('#payForm button[type=submit]'); ac.wait_for_selector('#payErr .alert'); ok('Over-payment refused with a clear message', 'more than the balance' in ac.inner_text('#payErr'))
    ac.fill('#payAmount', '200.50'); ac.click('#payForm button[type=submit]'); toast(ac); ac.wait_for_selector('#viewBody .badge.b-ok'); ok('Cash payment received: receipt number, Partially Paid', 'RCT-' in ac.inner_text('#viewBody') and 'Partially Paid' in ac.inner_text('#viewBody') and '356.16' in ac.inner_text('#viewBody'))
    ac.click('[data-receipt]'); ac.wait_for_selector('#rcptDlg[open]'); ok('Receipt shows hospital name, patient, method and amount', all(x in ac.inner_text('#rcptBody') for x in ['Sunrise General Hospital', 'Farzana Akter', 'Cash', '200.50'])); ac.screenshot(path='./s_receipt.png'); ac.click('#rcptDlg [data-close] >> nth=0')
    ac.click('[data-void]'); ac.wait_for_selector('#confirmDlg[open]'); ac.click('#cdOk'); ok('Voiding needs a reason', ac.is_visible('#cdErr')); ac.fill('#cdReason', 'Wrong invoice selected'); ac.click('#cdOk'); toast(ac); ac.wait_for_function("document.getElementById('viewBody').textContent.includes('Voided')")
    ok('Void: payment kept as Voided and the balance is back to 556.66', '556.66' in ac.inner_text('#viewBody') and sql("select status from payments order by id desc limit 1") == 'Voided')
    ac.click('#viewDlg [data-close] >> nth=-1'); rows(ac, '#listBody tr', 3)
    ac.fill('#fQ', 'INV-'); ac.select_option('#fStatus', 'Unpaid'); ac.click('#filterForm button[type=submit]'); ac.wait_for_function("[...document.querySelectorAll('#listBody tr')].every(r=>r.textContent.includes('Unpaid'))"); ok('Status filter', True)
    ac.fill('#fQ', 'Farzana'); ac.click('#filterForm button[type=submit]'); ac.wait_for_function("document.querySelectorAll('#listBody tr').length==1"); ac.select_option('#fStatus', ''); 
    ac.click('[data-cancel]'); ac.wait_for_selector('#confirmDlg[open]'); ac.fill('#cdReason', 'Duplicate invoice'); ac.click('#cdOk'); toast(ac); ac.wait_for_function("document.querySelector('#listBody').textContent.includes('Cancelled')"); ok('Invoice cancelled with a reason', sql("select status from invoices where id=%d" % inv_id) == 'Cancelled')
    ac.fill('#fQ', ''); ac.click('#filterForm button[type=submit]'); rows(ac, '#listBody tr', 3)
    ok('Export buttons follow the filters', ac.locator('#exportBox a').count() == 2 and 'billing.php?action=export' in ac.get_attribute('#exportBox a', 'href'))
    ac.click('[data-edit] >> nth=0'); ac.wait_for_selector('#invDlg[open]'); ok('Edit dialog loads the existing items', ac.locator('#itemsBody .item-row').count() >= 1 and ac.is_hidden('#invPatientField')); ac.click('#invDlg [data-close] >> nth=0')
    # ============================================= billing: receptionist (cash desk)
    rc = login(b, 'reception', 'Browser@12345'); rc.goto(B + 'billing.html'); rows(rc, '#listBody tr', 3)
    ok('Receptionist: can create invoices and receive cash, cannot cancel / edit / void / export', rc.is_visible('#newBtn') and rc.locator('[data-cancel]').count() == 0 and rc.locator('[data-edit]').count() == 0 and rc.locator('#exportBox a').count() == 0)
    rc.click('#newBtn'); rc.wait_for_selector('#invDlg[open]'); ok('Discount field is disabled without the discount permission', rc.eval_on_selector('#invDiscount', 'e=>e.disabled')); rc.click('#invDlg [data-close] >> nth=0')
    rc.locator('#listBody tr:has-text("INV-")').filter(has_text='Unpaid').locator('[data-pay]').first.click(); rc.wait_for_selector('#payForm'); amt = rc.input_value('#payAmount'); rc.click('#payForm button[type=submit]'); toast(rc); rc.wait_for_function("document.getElementById('viewBody').textContent.includes('Paid')")
    ok('Receptionist receives the full balance in cash: invoice becomes Paid', 'Paid' in rc.inner_text('#viewBody') and rc.locator('#viewBody [data-void]').count() == 0 and rc.locator('#payForm').count() == 0)
    rc.goto(B + 'billing-setup.html'); rc.wait_for_selector('.forbidden'); ok('Receptionist cannot open billing setup', True)
    # ============================================= billing setup (admin)
    admin.goto(B + 'billing-setup.html'); admin.wait_for_selector('#svcBody tr'); admin.wait_for_selector('#methodBody tr')
    ok('Billing setup: services with prices; Cash active; bank/card/mobile/online "Planned"', 'ECG' in admin.inner_text('#svcBody') and admin.locator('#methodBody .b-mute').count() == 4 and admin.locator('#methodBody [data-method]').count() == 1 and 'Active' in admin.inner_text('#methodBody tr >> nth=0'))
    admin.click('#newSvc'); admin.fill('#sName', 'Physiotherapy session'); admin.select_option('#sCat', 'Procedure'); admin.fill('#sPrice', '1200'); admin.click('#svcForm button[type=submit]'); toast(admin); admin.wait_for_function("document.getElementById('svcBody').textContent.includes('Physiotherapy')"); ok('Admin adds a billable service', True)
    admin.click('#methodBody [data-method]'); admin.wait_for_selector('#confirmDlg[open]'); admin.click('#cdOk'); ok('The last active method cannot be switched off', 'must stay active' in toast(admin))
    admin.screenshot(path='./s_setup.png')
    # ============================================= audit log page
    admin.goto(B + 'admin-audit.html'); rows(admin); admin.wait_for_selector('#auditStats .stat')
    ok('Audit page: statistics, entries, filters', admin.locator('#auditStats .stat').count() == 4 and admin.locator('#listBody tr').count() >= 10 and admin.locator('#fCategory option').count() == 3)
    admin.select_option('#fCategory', 'security'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("[...document.querySelectorAll('#listBody tr')].every(r=>/denied|failed|blocked|unmatched/i.test(r.textContent)) && document.querySelectorAll('#listBody tr').length>=1"); ok('Security events filter', True)
    ok('Export keeps the category filter', 'category=security' in admin.get_attribute('#exportBox a', 'href'))
    admin.select_option('#fCategory', 'billing'); admin.click('#filterForm button[type=submit]'); admin.wait_for_function("[...document.querySelectorAll('#listBody tr')].every(r=>/invoice|payment|service/i.test(r.textContent)) && document.querySelectorAll('#listBody tr').length>=3"); ok('Billing events filter (payments, invoices)', 'payment received' in admin.inner_text('#listBody'))
    admin.click('[data-log] >> nth=0'); admin.wait_for_selector('#logDlg[open] dl'); ok('Log entry details: user, IP and browser', all(x in admin.inner_text('#logBody') for x in ['IP address', 'Browser', 'Time', 'Details'])); admin.screenshot(path='./s_audit.png'); admin.click('#logDlg [data-close] >> nth=0')
    ok('Audit entries are in the database table', int(sql("select count(*) from audit_logs where action in ('password_reset_approved','payment_received','invoice_created')")) >= 4)
    # ============================================= settings + rbac
    admin.goto(B + 'admin-settings.html'); admin.wait_for_selector('#s_currency_symbol'); ok('Settings page: currency, invoice due days, reset validity', all(admin.is_visible('#s_' + k) for k in ('currency_symbol', 'invoice_due_days', 'reset_validity_hours')))
    admin.goto(B + 'admin-rbac.html'); admin.wait_for_selector('#roleList button'); admin.click('#newRoleBtn'); ok('New role dialog offers the Billing portal type', 'Billing' in admin.inner_text('#rPortal')); admin.click('#roleDlg [data-close] >> nth=0')
    admin.click('#roleList button:has-text("Billing Officer")'); admin.wait_for_selector('#roleEditor .perm-item'); ok('Billing Officer role editor lists the billing permissions', admin.locator('#roleEditor input[value="payments.void"]').is_checked() and not admin.locator('#roleEditor input[value="billing.manage"]').is_checked())
    # ============================================= responsive
    for role, pw, pages in (('accounts', 'Test@1234', ['index', 'billing', 'reports', 'profile']), ('admin', 'Admin@123', ['admin-resets', 'billing-setup', 'admin-audit', 'billing', 'admin-settings'])):
        for width in (390, 820, 1280):
            m = login(b, role, pw, width)
            for name in pages:
                m.goto(B + name + '.html'); m.wait_for_timeout(500)
                if m.evaluate(OV): ok('No horizontal scroll: %s %s @%dpx' % (role, name, width), False)
            if width == 390 and role == 'accounts': m.goto(B + 'billing.html'); m.wait_for_timeout(600); m.screenshot(path='./s_billing_m.png', full_page=True)
    for width in (390, 820, 1280):
        m = new_page(b, width); m.goto(B + 'forgot-password.html'); m.wait_for_timeout(400)
        if m.evaluate(OV): ok('No horizontal scroll: forgot-password @%dpx' % width, False)
    ok('No horizontal scrolling on the new pages at 390 / 820 / 1280 px', True)
    e2 = [e for e in errs if 'signed out' not in e]
    ok('No JavaScript errors', not e2)
    if e2: print('\n'.join(e2[:6]))
    ok('No server (5xx) responses', not bad)
    b.close()
print('\nUI3 RESULT: %d passed, %d failed' % (P, F))
