# Sunrise General Hospital - Hospital Management System (HMS)

A secure, role-based hospital portal built with **HTML5, CSS3 and JavaScript** (screens) and **PHP + MySQL/MariaDB** (server, runs on XAMPP or WampServer).
All people and patient data in the sample database are fictional.

**Start here:** `SETUP-GUIDE.md` (install, test accounts, upgrade, live hosting) - `TESTING-REPORT.md` (what was tested and how).

## The portals
The portal a user sees is decided by the role the administrator assigns. The portal name is shown in the header and the browser title.

| Portal | Main modules |
|---|---|
| **Admin Portal** | system overview, registration approvals, user management, roles & permissions, additional-access approvals, departments, audit log, reports, settings |
| **Doctor Portal** | own appointments, patients of the doctor's department / assignment, prescriptions (print), diagnostic requests and reports, documents |
| **Receptionist Portal** | patient registration, appointment scheduling, check-in, documents, basic reports, cash desk (create invoices, receive cash) |
| **Laboratory Portal** | diagnostic requests, processing status, laboratory reports |
| **Billing Portal** | invoices, cash desk, payment records, billing reports (no access to clinical data) |
| **Staff Portal** | minimal access; more is granted by an administrator (or approved on request) |

Every user also has: profile (photo, details, password), notifications and "additional access requests".

## Implemented features
* **Account lifecycle** - anyone can request an account (name, email, phone, username, password, role, department, employee/professional ID, optional photo, role-specific data). New accounts are **Pending** and cannot sign in. Administrators approve or reject (reason required, recorded with time and administrator). Statuses: Pending, Active, Rejected, Suspended, Deactivated, Deleted (archived, restorable; history is kept).
* **User management (administrators only)** - separate lists for Active, Pending, Rejected, Suspended/Deactivated and Deleted users; search, filters (role, department, status, date), pagination, CSV and Excel-compatible export that respects the filters; create/edit users, reset passwords.
* **RBAC** - 47 permissions across every module; one central permission check on the server for every endpoint and data operation. Administrators edit permissions per role, add or deny permissions per user, compare roles, restore defaults, create custom roles. Changes apply immediately.
* **Privilege-escalation safeguards** - nobody can change their own permissions or role; an administrator can only grant permissions he or she holds; the last administrator cannot be removed, suspended or stripped of RBAC; self-approval of access requests is blocked; every blocked attempt is audit-logged.
* **Additional access requests** - choose permissions + reason, status Pending, admin approves/rejects with reason, access starts only after approval, full history kept.
* **Department-level restrictions** - doctors see only patients of their department, patients assigned to them, or patients with their appointments; only their own appointments; prescriptions/lab/documents follow the same rule. Enforced inside the SQL queries (and again on every single-record request), not only in the interface.
* **Patients, appointments, prescriptions, laboratory** - registration, edit, archive; scheduling with double-booking protection, check-in, complete, cancel; prescriptions with a printable sheet; diagnostic requests with status flow and result summary.
* **Documents and photos** - uploads (PDF, JPG, PNG, DOC, DOCX) linked to the patient with category, uploader, time and size; random file names; extension + real content (MIME) validation; size limit; stored in a private folder and served only after a permission check; archive instead of delete.
* **Reports** - patients by department/status, appointments by status, date range, export, printable header.
* **Notifications** - new registration, approval, rejection, access requests and decisions, suspension, new appointment, check-in, lab requests/results, permission changes. Read/unread with time; each user sees only their own.
* **Audit log** - login, failed login, logout-related events, registrations and decisions, user and role changes, permission grants/revocations, patient / appointment / prescription / document activity, settings, exports, denied access. Read-only; searchable, filterable, exportable.
* **Security** - bcrypt password hashing, prepared SQL statements everywhere, CSRF token on every change, output escaping, HttpOnly + SameSite session cookie, new session id at login, idle timeout, server-side session revocation (suspend = signed out at once), login lock after repeated failures, spreadsheet-formula protection in exports, security headers.
* **Forgot password with administrator approval** - the person proves username/email + registered phone + employee ID and receives a one-time request code. An administrator reviews the request (approve / reject with reason; nobody can approve their own). Only after approval can the code be used, once, within a time limit, to choose a new password; all old sessions are then signed out. Requests, decisions and results are audit-logged and notified. An emergency command-line tool (`tools/reset-admin-password.php`) exists for the case that the only administrator is locked out.
* **Billing** - service price list, invoices with line items, exact money arithmetic (whole cents), discounts (separate permission), **cash payments now**, partial payments, printable invoices and receipts, void payments and cancel invoices with a reason (nothing is deleted), numbering (`INV-2026-000001`, `RCT-2026-000001`), summary cards, filters, export, collection report. The payment-method table already contains bank transfer, card, mobile banking and online gateway (marked "planned", with reference and gateway columns ready) so they can be added later without changing the database design. Two cashiers cannot pay the same invoice twice (row locking).
* **Audit log (database + admin page)** - every important action is stored in the table `audit_logs` (who, what, which record, when, IP address, browser). The admin page shows counters, search, filters (security events, billing events, action, user, dates), a details view and CSV / Excel export. There is no way to edit or delete entries through the application.
* **Branding** - "Sunrise General Hospital" on login/registration, headers, menu, profile, printable sheets, reports, exports, notifications and browser titles (editable in Settings).

## Technology and folders
```
hospital-management-system/
├── login.html, register.html, index.html (dashboard), patients.html, patient-view.html, patient-edit.html,
│   appointments.html, prescriptions.html, laboratory.html, reports.html, profile.html, notifications.html,
│   billing.html, admin-users.html, admin-rbac.html, admin-access.html, admin-resets.html, admin-departments.html,
│   billing-setup.html, admin-audit.html, admin-settings.html, forgot-password.html
├── css/style.css            one shared stylesheet (compact, responsive)
├── js/                      common.js (shared) + one script per page
├── api/                     PHP files that talk to MySQL
│   ├── config.php           database login + storage folder  (edit if your MySQL differs)
│   ├── bootstrap.php        session, CSRF, permission checks, audit, notifications, uploads, exports
│   └── users.php rbac.php access.php password-reset.php billing.php patients.php appointments.php prescriptions.php laboratory.php documents.php
│       reports.php dashboard.php profile.php photo.php notifications.php departments.php audit.php settings.php
│       login.php logout.php register.php registration-options.php me.php
├── database/                hospital_db.sql (new install) - migrate_v1_to_v3.sql / migrate_v2_to_v3.sql (upgrades, keep data)
├── tools/                   reset-admin-password.php (command line only)
├── storage/                 private uploads (blocked from the web by .htaccess)
├── tests/                   optional automated tests
└── SETUP-GUIDE.md, TESTING-REPORT.md, README.md
```
Database tables (27): `users, roles, permissions (58), role_permissions, role_default_permissions, user_permissions, approval_history, access_requests, access_request_permissions, password_resets, departments, doctors, patients, appointments, prescriptions, lab_requests, patient_documents, service_catalog, payment_methods, invoices, invoice_items, payments, notifications, audit_logs, user_sessions, system_settings` (+ `users_v1` only after an upgrade from version 1).

## Known limitations
See the end of `TESTING-REPORT.md` for the complete and honest list (for example: no e-mail sending, no billing module, Excel export is Excel-compatible HTML rather than .xlsx, audit-log immutability is enforced by the application, not by the database).
