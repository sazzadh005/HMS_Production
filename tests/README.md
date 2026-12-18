# Automated tests (optional, for developers)

These scripts are the evidence behind `TESTING-REPORT.md`. They are not needed to run the portal.

Needs: Python 3, `pip install playwright` + `playwright install chromium`, the `mysql` command line client, a running Apache + MySQL with the project
installed at `http://127.0.0.1/hospital-management-system/` and a **fresh** `database/hospital_db.sql` import before EACH script
(each script changes data). Settings used: MySQL user `root` without password, PHP `upload_max_filesize` of at least 8M, `AllowOverride All` for the htdocs folder.

| Script | What it checks |
|---|---|
| `t_core.py` | registration, pending/approve/reject, suspend/deactivate/delete/restore, user lists, filters, pagination, exports |
| `t_rbac.py` | roles and permissions, per-user overrides, compare, restore defaults, escalation safeguards, additional access requests |
| `t_mod.py` | doctor/department scope, receptionist and lab permissions, documents and uploads, profile, notifications, audit, settings, sessions, CSRF |
| `t_ui.py` | real browser: every portal, dialogs, forms, menus per role, responsive layout, error banner |
| `t_ui3.py` | real browser: forgot password, password-reset approvals, billing, billing setup, audit log page |
| `t_v3.py` | password reset matrix, billing (invoices, cash payments, voids, concurrency), audit log |
| `t_mig3.py` | upgrades v2 -> v3, v1 -> v2 -> v3 and v1 -> v3 (single file); keeps data and every new feature works (creates and drops the database itself) |

Run, for example: `mysql -uroot < ../database/hospital_db.sql && python3 t_core.py`
