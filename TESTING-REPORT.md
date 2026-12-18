# Testing report - Sunrise General Hospital HMS, version 3

## How it was tested
Installed the way XAMPP / WampServer run it: **Apache 2.4 + PHP 8.3 + MariaDB 10.11**, project in a sub-folder, `AllowOverride All`, upload limit 10 MB.
Seven automated suites were run against the **packaged zip** (extracted fresh), each after a fresh import of `database/hospital_db.sql`. Browser tests used Chromium (Playwright) at 390, 820 and 1280 px.
Accounts for every role were used at the same time (administrator, two doctors in different departments, receptionist, laboratory, staff, billing officer, plus freshly registered users).

| Suite | Covers | Checks | Result |
|---|---|---|---|
| `t_core.py` | registration, approval, account lifecycle, user lists, filters, exports | 82 | **all passed** |
| `t_rbac.py` | roles/permissions (58), overrides, escalation safeguards, additional access | 69 | **all passed** |
| `t_mod.py` | doctor/department scope, receptionist/lab, documents, profile, notifications, settings, sessions, CSRF | 155 | **all passed** |
| `t_v3.py` | **password reset approval, billing, audit log** (API level) | 138 | **all passed** |
| `t_ui.py` | real browser: every portal, dialogs, menus, responsive layout | 102 | **all passed** |
| `t_ui3.py` | real browser: **forgot password, reset approvals, billing, billing setup, audit page** | 56 | **all passed** |
| `t_mig3.py` | upgrades v2->v3, v1->v2->v3, v1->v3 (single file), existing data kept, new features work afterwards | 40 | **all passed** |
| **Total** | | **642** | **642 passed, 0 failed** |

Apache/PHP error log: no warnings or errors (the only entry is the expected "access denied" when the test requests the command-line tool through the browser). No HTTP 5xx response and no JavaScript error in the browser console. A static check confirmed that every element id used by a script exists in its page, and all PHP and JavaScript files pass syntax checks.

## New requirements - evidence
### Forgot password with the administrator approval matrix
| Requirement | Test |
|---|---|
| Request needs identity proof (login + registered phone + employee ID) | wrong phone / wrong ID / unknown user: same-looking answer, **nothing stored**, attempt audit-logged (no account enumeration) |
| Request becomes **Pending**, administrators are notified | api + browser |
| User cannot set a password before approval | api: refused |
| Only reviewers can list or decide | doctor, receptionist, anonymous refused |
| **Approve** (with expiry) / **Reject** (reason required) | api + browser; user sees status and reason on the page |
| Nobody approves their own request | administrator refused; a second administrator can approve |
| Code works **once**, within the time limit | reuse refused; expired approval refused and marked Expired |
| Weak / mismatching passwords refused | api + browser |
| Old password stops working, old sessions signed out, lock cleared | api + browser |
| Code is never stored (only its hash); abuse limits | 3 requests per 24 hours; one open request at a time |
| Suspended or inactive accounts cannot start a reset | api |
| Emergency recovery when the only administrator is locked out | command-line tool tested (works, refuses weak passwords, refuses browser access, audit-logged) |

### Billing (cash now; bank / online prepared)
| Requirement | Test |
|---|---|
| Invoices with line items, catalog prices decided by the server | tampered browser price ignored; custom items allowed |
| Exact money arithmetic | 3 x 33.33 = 99.99, discount and totals exact; many invalid amounts refused (0, negative, text, 3 decimals, 12,5, huge) |
| Discount needs its own permission, cannot exceed the subtotal | receptionist refused, officer allowed |
| **Cash payments**: partial, full, over-payment refused, no payment on paid / cancelled invoices | api + browser |
| Bank / card / mobile / online are **not available yet** but exist in the database design | attempts refused; cannot be switched on; at least one method must stay active |
| Void payment / cancel invoice need a reason; nothing is deleted | api + browser; balances and statuses recomputed |
| Two cashiers cannot pay the same balance twice | 3 simultaneous requests: exactly one succeeds |
| Permissions and scope | doctor, lab, staff, anonymous refused; receptionist cash desk only; billing officer has no clinical access; a doctor granted `billing.view` sees only own patients' invoices |
| Printable invoice and receipt with the hospital name | browser |
| Filters, search, pagination, export (CSV / Excel) respecting filters | api + browser |
| Price changes do not alter existing invoices; deactivated service cannot be invoiced | api |
| Reports and dashboards | collections by payment method; money-formatted dashboard cards |

### Audit log stored in the database with an admin page
| Requirement | Test |
|---|---|
| Stored in the database | table `audit_logs` verified; entries survive account deletion (actor name kept) |
| Billing, password-reset and all earlier events are logged with actor, IP and browser | api |
| Admin page: counters, search, category filters (security / billing), action / user / date filters, details view, export | browser + api |
| Administrators only; no edit/delete possible through the application | api |

All earlier mandatory test cases (registration and approval, RBAC, doctor restrictions, documents, sessions, existing features) still pass; see the suites `t_core`, `t_rbac`, `t_mod`, `t_ui`.

## Bugs found by the tests and fixed
Earlier rounds: sign-out refused by an upload-size check, HTTP 419 turned into 500, inconsistent login message for deleted accounts, storage folder reachable when `.htaccess` is ignored (path is now configurable), dashboard greeting used "Dr." as a name.
This round: the Bangladeshi taka sign was stored corrupted when the SQL file was read with the wrong character set (the install script now sets UTF-8 itself); billing status badges had no colours; the invoice form kept an old error message after choosing a patient; the old version-1 upgrade test was obsolete (the code now needs version 3), so the upgrade paths were rebuilt and tested as v2->v3, v1->v2->v3 and v1->v3.

## Limitations and what was NOT done (honest list)
1. **Environment.** Tested on Linux with Apache/PHP/MariaDB configured like XAMPP; not run on the Windows XAMPP or WampServer binaries themselves.
2. **Your existing project.** Your earlier project files were not available in the working environment; version 3 builds on the previously delivered code. The upgrade scripts were tested on rebuilt sample databases, not on your own database - **export a backup before upgrading**.
3. **Password reset delivery.** The request code is shown on screen (no e-mail / SMS). The user must keep the code. Identity checking by the administrator (for example a phone call) is a human step.
4. **Billing scope.** Cash only. Bank, card, mobile banking and online gateways have database fields (method, reference, gateway, transaction id) but no payment integration. No tax, insurance claims, refunds (use void), credit notes or accounting export formats. Invoices are in one currency (set in Settings). Receipts and invoices are printed through the browser.
5. **E-mail:** none. **Billing for archived patients:** their invoices stay in the database and in billing lists.
6. **Audit-log immutability** is enforced by the application (no endpoint edits or deletes entries). A person with direct database access could still change it; add database permissions/triggers in production.
7. **Excel export** is an Excel-compatible HTML table (`.xls`); Excel may show a format warning. CSV is UTF-8 with BOM.
8. **Brute-force protection** locks an existing account after repeated failures; it does not throttle by IP and does not protect unknown usernames. The reset-request code has 80 bits of randomness and is checked in a locked transaction, but there is no per-IP request limit.
9. **File security.** Extension + content validation, random names, private folder, authorised download; no virus scanning. Move `storage` outside the web folder in production.
10. **Idle timeout** was verified by ageing the PHP session file; HTTPS was not available locally (the `Secure` cookie flag switches on automatically under HTTPS).
11. English only; time zone Asia/Dhaka (set in `bootstrap.php`).
12. Patients, invoices and payments are never erased through the portal (archive / cancel / void) by design.
