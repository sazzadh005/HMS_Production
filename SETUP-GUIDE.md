# Setup guide - Sunrise General Hospital HMS

## 0. What you need
* **XAMPP** (Apache + MySQL/MariaDB + PHP 8.x) **or WampServer**. PHP extensions needed (on by default in both): `mysqli`, `mbstring`, `fileinfo`.
* A modern browser.

## 1. Install on XAMPP
1. Open the XAMPP Control Panel and **Start** Apache and MySQL.
2. Copy the folder `hospital-management-system` to `C:\xampp\htdocs\`.
3. Open **http://localhost/phpmyadmin** > **Import** > choose `database/hospital_db.sql` > **Go**.
   This creates the database `hospital_db` (21 tables, roles, permissions, sample data and test accounts).
4. `api/config.php` already matches XAMPP (`localhost`, user `root`, empty password, database `hospital_db`). Change it only if you set a MySQL password.
5. Open **http://localhost/hospital-management-system/login.html**.

## 2. Install on WampServer
1. Start WampServer (icon must be **green**; orange/red = a service is not running, install the Visual C++ packages if Apache will not start).
2. Copy the folder to `C:\wamp64\www\`.
3. Left-click the W icon > phpMyAdmin (user `root`, empty password) > **Import** `database/hospital_db.sql`.
4. Open **http://localhost/hospital-management-system/login.html**.

VS Code "Live Server" cannot run PHP/MySQL. Always open the site through `http://localhost/...`.

## 3. Default administrator and test accounts (NON-PRODUCTION)
| Portal | Username (or email) | Password |
|---|---|---|
| Admin | `admin` / admin@hospital.test | `Admin@123` |
| Doctor (Cardiology) | `dr.anika` / anika@hospital.test | `Test@1234` |
| Doctor (Orthopedics) | `dr.imran` / imran@hospital.test | `Test@1234` |
| Receptionist | `reception` | `Test@1234` |
| Laboratory | `lab.tech` | `Test@1234` |
| Billing Officer | `accounts` | `Test@1234` |
| Staff (minimal access) | `staff` | `Test@1234` |

**First steps for a real installation**
1. Sign in as `admin`, open **My profile > Change password** and set a strong password.
2. Open **Users**: create your real administrators (role Administrator) and **delete** or deactivate the test accounts.
3. Open **Settings** and check the hospital name, session timeout and lock rules.
4. Ask your staff to use **Request an account** on the login page; approve them in **Users > Pending**.

## 3b. Forgot password (how it works)
1. On the sign-in page the person clicks **Forgot your password?** and enters username/email, the **registered phone number** and the **employee / professional ID**.
2. They receive a **request code** (shown once - they must write it down). If the details do not match, the page behaves the same but nothing is stored (so nobody can discover which accounts exist).
3. An administrator opens **Password resets**, checks the person's identity (for example by calling the registered phone) and **approves or rejects** (reason required when rejecting). Nobody can approve their own request; a second administrator is needed for administrators.
4. After approval the person enters the code on the same page and chooses a new password. The code works **once** and only for the time set in **Settings** (default 24 hours). All their devices are signed out.
5. **If the only administrator is locked out:** open a command prompt in the project folder and run
   `C:\xampp\php\php.exe tools\reset-admin-password.php admin "NewStrong@123"` (WampServer: use the php.exe of your WampServer PHP version). The tool refuses to run from a browser and the change is audit-logged.

## 3c. Billing quick start
* Sign in as the **Billing Officer** (`accounts`) or the **receptionist** (cash desk): **Billing > New invoice** > choose the patient > pick services from the price list (or add a custom item) > save.
* **Receive payment** (cash) on any unpaid or partly paid invoice; print the receipt. Mistakes are fixed with **Void** (payments) or **Cancel** (unpaid invoices) - both need a reason and nothing is deleted.
* Administrators maintain prices and see the payment methods in **Billing setup**. Bank transfer, card, mobile banking and online payment are listed as *planned*; they cannot be switched on until they are built.
* Permissions (Roles & permissions): `billing.view`, `billing.view_all`, `billing.create`, `billing.edit`, `billing.discount`, `billing.cancel`, `payments.create`, `payments.void`, `billing.export`, `billing.manage`.

## 3d. Audit log
Everything important is saved in the database table `audit_logs`. Administrators open **Audit log** to see counters, search, filter by category (security / billing), action, user and date, view the details of an entry (including IP and browser) and export the result.

## 4. Files are private
Uploads go to the `storage` folder. It contains a `.htaccess` that blocks direct URLs (XAMPP/WampServer allow this by default), and every file is served only after a permission check.
For a real server, move the folder **outside** the web folder, create it, and set `$storage_path` in `api/config.php` (for example `C:/hospital-storage`).
PHP limits: `upload_max_filesize` and `post_max_size` in `php.ini` must be at least as large as the upload limit in Settings (default 5 MB). XAMPP allows 40 MB; if uploads fail with a "server allows" message, raise them and restart Apache.

## 5. Upgrading an older database without losing data
Always export a backup of `hospital_db` first (phpMyAdmin > Export), then import **one** of these files into the existing `hospital_db` (run it once):
| You have | Import this file |
|---|---|
| Version 2 (login, patients, roles, documents ...) | `database/migrate_v2_to_v3.sql` |
| Version 1 (only patients and simple users) | `database/migrate_v1_to_v3.sql` (does both steps) |
Your patients, appointments, departments, doctors and accounts stay. Old version-1 accounts become Active staff accounts; they sign in with the old **email** and password (the new username is the part before "@").

## 6. Putting it on a live web host
1. Create a MySQL database in the host's panel; note host, database, user, password.
2. In its phpMyAdmin select that database > **Import**. Because hosts create the database for you, import `database/hospital_db_hosting.sql` instead (the same file without the `CREATE DATABASE` / `USE` lines).
3. Edit `api/config.php` with the host's values.
4. Upload everything into `htdocs`/`public_html` so that `login.html` sits in that folder. Use HTTPS (the session cookie becomes `Secure` automatically).
5. Delete the test accounts (section 3) before opening the site to anyone.

## 7. Troubleshooting
| Problem | Fix |
|---|---|
| "Cannot reach the server" banner | You opened the file directly or with Live Server. Start Apache + MySQL and use `http://localhost/hospital-management-system/login.html`. |
| "Cannot connect to the database" | MySQL not started, wrong values in `api/config.php`, or the SQL file was not imported. |
| Apache will not start (port 80 busy) | Close Skype/IIS or change `Listen 80` to `Listen 8080` and use `http://localhost:8080/...`. |
| Upload says the server does not allow the size | Raise `upload_max_filesize` / `post_max_size` in php.ini, restart Apache. |
| "Too many failed attempts" | Wait for the lock time (Settings) or ask an administrator; the lock expires by itself. |
| Signed out suddenly | Idle timeout (Settings, default 30 minutes) or an administrator suspended the account. |
| "Security check failed" | The page was open for a long time; reload it. |
