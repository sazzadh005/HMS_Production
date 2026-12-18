-- ====================================================================
-- Sunrise General Hospital HMS - UPGRADE from version 1 straight to version 3 (one file)
-- = migrate_v1_to_v2.sql followed by migrate_v2_to_v3.sql. KEEPS your departments, doctors, patients and appointments.
-- Run it ONCE on database "hospital_db".   1) BACK UP FIRST (phpMyAdmin > Export).   2) Import this file.
-- Old accounts become Active staff accounts; they sign in with their EMAIL (or username = text before "@") and old password.
-- ====================================================================

-- ############ PART 1: version 1 -> 2 ############
-- ====================================================================
-- Sunrise General Hospital HMS - UPGRADE from version 1 (patients + simple users) to version 2
-- KEEPS your departments, doctors, patients and appointments. Run it ONCE on database "hospital_db".
-- 1) BACK UP FIRST: phpMyAdmin > hospital_db > Export > Go.
-- 2) phpMyAdmin > hospital_db > Import > choose this file > Go.
-- Existing accounts become ACTIVE staff accounts. They sign in with their EMAIL (or the new username =
-- the part of the email before "@") and their old password. Role mapping: Admin -> Administrator,
-- Doctor -> Doctor, Receptionist -> Receptionist, Nurse -> Staff.
-- ====================================================================
USE hospital_db;
SET FOREIGN_KEY_CHECKS = 0;

-- 1) existing tables get their new columns
ALTER TABLE departments ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1, ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE patients
  ADD COLUMN assigned_doctor_id INT NULL, ADD COLUMN photo_name VARCHAR(64) NULL, ADD COLUMN created_by INT NULL,
  ADD COLUMN archived_at DATETIME NULL, ADD COLUMN archived_by INT NULL,
  ADD INDEX idx_pat_dept (department_id), ADD INDEX idx_pat_doctor (assigned_doctor_id), ADD INDEX idx_pat_status (status);
ALTER TABLE appointments
  MODIFY status ENUM('Confirmed','Waiting','Checked-in','Completed','Cancelled') NOT NULL DEFAULT 'Confirmed',
  ADD COLUMN reason VARCHAR(255) NULL, ADD COLUMN checked_in_at DATETIME NULL, ADD COLUMN created_by INT NULL,
  ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  ADD INDEX idx_appt_date (appointment_date), ADD INDEX idx_appt_doctor (doctor_id);
ALTER TABLE doctors ADD COLUMN user_id INT NULL, ADD UNIQUE KEY uq_doctor_user (user_id);

-- 2) the old simple "users" table is kept as users_v1 (history) and replaced
RENAME TABLE users TO users_v1;

-- 3) new tables
CREATE TABLE roles (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(30) NOT NULL UNIQUE,
  name          VARCHAR(60) NOT NULL,
  portal        ENUM('admin','doctor','reception','lab','staff') NOT NULL DEFAULT 'staff',
  description   VARCHAR(200),
  is_system     TINYINT(1) NOT NULL DEFAULT 0,      -- system roles cannot be deleted
  self_register TINYINT(1) NOT NULL DEFAULT 0       -- 1 = can be chosen on the registration form
) ENGINE=InnoDB;

CREATE TABLE permissions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(60) NOT NULL UNIQUE,          -- e.g. patients.view
  module      VARCHAR(30) NOT NULL,
  description VARCHAR(200) NOT NULL,
  requestable TINYINT(1) NOT NULL DEFAULT 1,        -- 0 = never offered in "additional access" requests
  INDEX idx_perm_module (module)
) ENGINE=InnoDB;

CREATE TABLE role_permissions (
  role_id       INT NOT NULL,
  permission_id INT NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE role_default_permissions (             -- factory settings, used by "Restore defaults"
  role_id       INT NOT NULL,
  permission_id INT NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE users (
  id                 INT AUTO_INCREMENT PRIMARY KEY,
  username           VARCHAR(30)  NOT NULL UNIQUE,
  email              VARCHAR(120) NOT NULL UNIQUE,
  password_hash      VARCHAR(255) NOT NULL,
  full_name          VARCHAR(100) NOT NULL,
  phone              VARCHAR(20),
  role_id            INT NOT NULL,                   -- role the user holds (or requested, while Pending)
  requested_role_id  INT NOT NULL,                   -- role asked for at registration (never changes)
  department_id      INT NULL,
  employee_id        VARCHAR(40),                    -- employee / professional (licence) ID
  specialization     VARCHAR(100),                   -- doctors
  job_title          VARCHAR(100),                   -- staff
  photo_name         VARCHAR(64) NULL,               -- private file in storage/photos
  status             ENUM('Pending','Active','Rejected','Suspended','Deactivated','Deleted') NOT NULL DEFAULT 'Pending',
  status_reason      VARCHAR(255),
  status_before_delete VARCHAR(20) NULL,             -- lets an administrator restore a deleted account
  decided_by         INT NULL,
  decided_at         DATETIME NULL,
  deleted_at         DATETIME NULL,
  deleted_by         INT NULL,
  failed_attempts    INT NOT NULL DEFAULT 0,
  locked_until       DATETIME NULL,
  last_login         DATETIME NULL,
  created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (role_id) REFERENCES roles(id),
  FOREIGN KEY (requested_role_id) REFERENCES roles(id),
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  INDEX idx_users_status (status), INDEX idx_users_role (role_id), INDEX idx_users_dept (department_id)
) ENGINE=InnoDB;

CREATE TABLE user_permissions (                     -- per-user overrides on top of the role
  user_id       INT NOT NULL,
  permission_id INT NOT NULL,
  effect        ENUM('grant','deny') NOT NULL,
  granted_by    INT NULL,
  reason        VARCHAR(255),
  created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, permission_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE approval_history (                     -- every account decision, kept forever
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  action       VARCHAR(30) NOT NULL,                -- Registered, Approved, Rejected, Suspended, ...
  performed_by INT NULL,
  reason       VARCHAR(255),
  created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_hist_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE access_requests (                      -- "additional access" requests
  id              INT AUTO_INCREMENT PRIMARY KEY,
  user_id         INT NOT NULL,
  reason          VARCHAR(500) NOT NULL,
  status          ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  reviewed_by     INT NULL,
  reviewed_at     DATETIME NULL,
  decision_reason VARCHAR(255),
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_access_status (status)
) ENGINE=InnoDB;

CREATE TABLE access_request_permissions (
  request_id    INT NOT NULL,
  permission_id INT NOT NULL,
  PRIMARY KEY (request_id, permission_id),
  FOREIGN KEY (request_id) REFERENCES access_requests(id) ON DELETE CASCADE,
  FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE prescriptions (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  patient_id     INT NOT NULL,
  doctor_user_id INT NOT NULL,                       -- the prescribing user
  diagnosis      VARCHAR(255) NOT NULL,
  medications    TEXT NOT NULL,
  instructions   TEXT,
  created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
  FOREIGN KEY (doctor_user_id) REFERENCES users(id),
  INDEX idx_rx_patient (patient_id)
) ENGINE=InnoDB;

CREATE TABLE lab_requests (                         -- diagnostic / laboratory requests
  id           INT AUTO_INCREMENT PRIMARY KEY,
  patient_id   INT NOT NULL,
  requested_by INT NOT NULL,
  test_name    VARCHAR(120) NOT NULL,
  priority     ENUM('Routine','Urgent') NOT NULL DEFAULT 'Routine',
  status       ENUM('Requested','In Progress','Completed','Cancelled') NOT NULL DEFAULT 'Requested',
  assigned_to  INT NULL,
  notes        VARCHAR(255),
  result_summary TEXT,
  created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
  FOREIGN KEY (requested_by) REFERENCES users(id),
  FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_lab_status (status), INDEX idx_lab_patient (patient_id)
) ENGINE=InnoDB;

CREATE TABLE patient_documents (                    -- files live in storage/uploads (private, random names)
  id            INT AUTO_INCREMENT PRIMARY KEY,
  patient_id    INT NOT NULL,
  category      ENUM('Prescription','Diagnostic Report','Laboratory Report','Medical Document','Doctor Attachment','Other') NOT NULL,
  title         VARCHAR(150) NOT NULL,
  original_name VARCHAR(200) NOT NULL,
  stored_name   VARCHAR(64) NOT NULL UNIQUE,
  mime_type     VARCHAR(100) NOT NULL,
  file_size     INT NOT NULL,
  uploaded_by   INT NOT NULL,
  uploaded_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  lab_request_id INT NULL,
  archived_at   DATETIME NULL,
  archived_by   INT NULL,
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
  FOREIGN KEY (uploaded_by) REFERENCES users(id),
  FOREIGN KEY (lab_request_id) REFERENCES lab_requests(id) ON DELETE SET NULL,
  INDEX idx_doc_patient (patient_id)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  user_id    INT NOT NULL,
  type       VARCHAR(40) NOT NULL,
  title      VARCHAR(120) NOT NULL,
  message    VARCHAR(255) NOT NULL,
  link       VARCHAR(120),
  is_read    TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notif_user (user_id, is_read)
) ENGINE=InnoDB;

CREATE TABLE audit_logs (                           -- append-only: the application has no edit/delete for it
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT NULL,
  action      VARCHAR(50) NOT NULL,
  entity_type VARCHAR(40),
  entity_id   VARCHAR(40),
  details     VARCHAR(500),
  ip_address  VARCHAR(45),
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_user (user_id), INDEX idx_audit_action (action), INDEX idx_audit_time (created_at)
) ENGINE=InnoDB;

CREATE TABLE user_sessions (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  session_hash CHAR(64) NOT NULL UNIQUE,            -- SHA-256 of the PHP session id
  ip_address   VARCHAR(45),
  user_agent   VARCHAR(200),
  created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  last_seen    DATETIME,
  revoked      TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_sess_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE system_settings (
  setting_key   VARCHAR(50) PRIMARY KEY,
  setting_value VARCHAR(200) NOT NULL,
  updated_by    INT NULL,
  updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 4) roles, permissions and settings
INSERT INTO system_settings (setting_key, setting_value) VALUES
('hospital_name','Sunrise General Hospital'),('session_timeout_minutes','30'),('max_failed_logins','5'),
('lockout_minutes','15'),('registration_open','1'),('upload_max_mb','5');

INSERT INTO roles (code, name, portal, description, is_system, self_register) VALUES
('admin','Administrator','admin','Full control of the hospital portal',1,0),
('doctor','Doctor','doctor','Doctors: own department and assigned patients',1,1),
('receptionist','Receptionist','reception','Front desk: registration and appointments',1,1),
('laboratory','Laboratory Technician','lab','Diagnostic requests and laboratory reports',1,1),
('staff','Staff','staff','General staff with minimal access; more is granted by an administrator',1,1);

INSERT INTO permissions (code, module, description, requestable) VALUES
('dashboard.view','dashboard','Open the dashboard',1),
('patients.view','patients','View patients (limited to the user''s scope)',1),
('patients.view_all','patients','View patients of every department',1),
('patients.create','patients','Register patients',1),
('patients.edit','patients','Edit patients',1),
('patients.delete','patients','Archive (delete) patients',1),
('patients.export','patients','Export patient lists',1),
('appointments.view','appointments','View appointments (own only unless view_all)',1),
('appointments.view_all','appointments','View every doctor''s appointments',1),
('appointments.create','appointments','Schedule appointments',1),
('appointments.edit','appointments','Edit / complete / cancel appointments',1),
('appointments.checkin','appointments','Check patients in',1),
('appointments.delete','appointments','Delete appointments',1),
('appointments.export','appointments','Export appointments',1),
('prescriptions.view','prescriptions','View prescriptions in scope',1),
('prescriptions.view_all','prescriptions','View all prescriptions',1),
('prescriptions.create','prescriptions','Write prescriptions',1),
('prescriptions.edit','prescriptions','Edit own prescriptions',1),
('prescriptions.edit_all','prescriptions','Edit anyone''s prescriptions',1),
('prescriptions.delete','prescriptions','Delete own prescriptions',1),
('laboratory.view','laboratory','View diagnostic requests',1),
('laboratory.view_all','laboratory','View all laboratory requests',1),
('laboratory.create','laboratory','Order diagnostic tests',1),
('laboratory.edit','laboratory','Process requests and record results',1),
('documents.view','documents','View and download patient documents',1),
('documents.upload','documents','Upload patient documents',1),
('documents.delete','documents','Archive patient documents',1),
('reports.view','reports','View reports',1),
('reports.export','reports','Export reports',1),
('users.view','users','View user lists',0),
('users.create','users','Create user accounts',0),
('users.edit','users','Edit user accounts',0),
('users.approve','users','Approve registration requests',0),
('users.reject','users','Reject registration requests',0),
('users.suspend','users','Suspend, deactivate or reactivate accounts',0),
('users.delete','users','Delete accounts',0),
('users.restore','users','Restore deleted accounts',0),
('users.export','users','Export user lists',0),
('rbac.manage','rbac','Manage roles and permissions',0),
('access.review','access','Review additional access requests',0),
('access.request','access','Request additional access',1),
('departments.manage','departments','Manage departments',0),
('audit.view','audit','View and export the audit log',0),
('settings.manage','settings','Change system settings',0),
('profile.view','profile','View own profile',1),
('profile.edit','profile','Edit own profile',1),
('notifications.view','notifications','See notifications',1);

-- role -> permission links
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.code = 'admin';
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','patients.view','patients.create','patients.edit','appointments.view','appointments.edit',
   'prescriptions.view','prescriptions.create','prescriptions.edit','prescriptions.delete','laboratory.view','laboratory.create',
   'documents.view','documents.upload','access.request','profile.view','profile.edit','notifications.view')
  WHERE r.code = 'doctor';
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','patients.view','patients.view_all','patients.create','patients.edit','appointments.view','appointments.view_all',
   'appointments.create','appointments.edit','appointments.checkin','documents.view','documents.upload','reports.view',
   'access.request','profile.view','profile.edit','notifications.view')
  WHERE r.code = 'receptionist';
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','patients.view','laboratory.view','laboratory.view_all','laboratory.edit','documents.view','documents.upload',
   'access.request','profile.view','profile.edit','notifications.view')
  WHERE r.code = 'laboratory';
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','access.request','profile.view','profile.edit','notifications.view')
  WHERE r.code = 'staff';
INSERT INTO role_default_permissions (role_id, permission_id) SELECT role_id, permission_id FROM role_permissions;

-- 5) carry the old accounts over (they become Active)
INSERT INTO users (username, email, password_hash, full_name, phone, role_id, requested_role_id, status, decided_at, last_login, created_at)
SELECT LOWER(CASE WHEN (SELECT COUNT(*) FROM users_v1 b WHERE SUBSTRING_INDEX(b.email,'@',1) = SUBSTRING_INDEX(a.email,'@',1)) > 1
                  THEN CONCAT(SUBSTRING_INDEX(a.email,'@',1), a.id) ELSE SUBSTRING_INDEX(a.email,'@',1) END),
       LOWER(a.email), a.password_hash, a.full_name, '00000-000000',
       (SELECT id FROM roles WHERE code = CASE a.role WHEN 'Admin' THEN 'admin' WHEN 'Doctor' THEN 'doctor' WHEN 'Receptionist' THEN 'receptionist' ELSE 'staff' END),
       (SELECT id FROM roles WHERE code = CASE a.role WHEN 'Admin' THEN 'admin' WHEN 'Doctor' THEN 'doctor' WHEN 'Receptionist' THEN 'receptionist' ELSE 'staff' END),
       'Active', NOW(), a.last_login, a.created_at
FROM users_v1 a;
INSERT INTO approval_history (user_id, action, reason) SELECT id, 'Created', 'Migrated from version 1' FROM users;
-- doctors that have a matching login get linked to it
UPDATE doctors d JOIN users u ON u.full_name = d.name AND u.role_id = (SELECT id FROM roles WHERE code = 'doctor') SET d.user_id = u.id;
-- patients with a department are visible to doctors of that department; nothing else changes

-- 6) foreign keys for the new columns
ALTER TABLE patients ADD FOREIGN KEY (assigned_doctor_id) REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE doctors  ADD FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;
SET FOREIGN_KEY_CHECKS = 1;
INSERT INTO audit_logs (action, entity_type, details) VALUES ('database_migrated', 'system', 'Upgraded from version 1 to version 2');
-- IMPORTANT: sign in as the migrated administrator and change the passwords you do not trust.

-- ############ PART 2: version 2 -> 3 ############
-- ====================================================================
-- Sunrise General Hospital HMS - UPGRADE from version 2 to version 3
-- Adds: password reset requests (admin approval), billing (invoices, cash payments, payment methods, service prices),
--       a Billing Officer role, and a fuller audit log (actor name + browser).
-- KEEPS all your existing data. Run it ONCE on database "hospital_db".
-- (Coming from version 1? Run migrate_v1_to_v2.sql first, then this file.)
-- 1) BACK UP FIRST: phpMyAdmin > hospital_db > Export > Go.   2) Import this file.
-- ====================================================================
SET NAMES utf8mb4;
USE hospital_db;

ALTER TABLE roles MODIFY portal ENUM('admin','doctor','reception','lab','staff','billing') NOT NULL DEFAULT 'staff';
ALTER TABLE audit_logs ADD COLUMN actor_name VARCHAR(100) NULL AFTER details, ADD COLUMN user_agent VARCHAR(200) NULL AFTER actor_name;
UPDATE audit_logs a JOIN users u ON u.id = a.user_id SET a.actor_name = u.full_name;

CREATE TABLE password_resets (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  user_id         INT NOT NULL,
  code_hash       CHAR(64) NOT NULL UNIQUE,          -- SHA-256 of the one-time request code (the code itself is never stored)
  status          ENUM('Pending','Approved','Rejected','Used','Expired') NOT NULL DEFAULT 'Pending',
  requested_ip    VARCHAR(45),
  requested_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  reviewed_by     INT NULL,
  reviewed_at     DATETIME NULL,
  decision_reason VARCHAR(255),
  expires_at      DATETIME NULL,
  used_at         DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_reset_status (status), INDEX idx_reset_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE payment_methods (                      -- cash works now; the other rows are prepared for the future
  id              INT AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(30) NOT NULL UNIQUE,
  name            VARCHAR(60) NOT NULL,
  is_implemented  TINYINT(1) NOT NULL DEFAULT 0,     -- 1 = the program can handle this method
  is_active       TINYINT(1) NOT NULL DEFAULT 0,     -- 1 = offered to cashiers
  requires_reference TINYINT(1) NOT NULL DEFAULT 0,  -- bank / online payments need a reference number
  sort_order      INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE service_catalog (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL UNIQUE,
  category    ENUM('Consultation','Laboratory','Radiology','Procedure','Room','Pharmacy','Other') NOT NULL DEFAULT 'Other',
  unit_price  DECIMAL(12,2) NOT NULL,
  is_active   TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE invoices (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  invoice_no      VARCHAR(24) NULL UNIQUE,           -- INV-2026-000001 (set right after the insert)
  patient_id      INT NOT NULL,
  status          ENUM('Unpaid','Partially Paid','Paid','Cancelled') NOT NULL DEFAULT 'Unpaid',
  subtotal        DECIMAL(12,2) NOT NULL,
  discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_amount    DECIMAL(12,2) NOT NULL,
  paid_amount     DECIMAL(12,2) NOT NULL DEFAULT 0,
  due_date        DATE NULL,
  notes           VARCHAR(255),
  created_by      INT NOT NULL,
  created_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  cancelled_by    INT NULL,
  cancelled_at    DATETIME NULL,
  cancel_reason   VARCHAR(255),
  FOREIGN KEY (patient_id) REFERENCES patients(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  INDEX idx_inv_patient (patient_id), INDEX idx_inv_status (status), INDEX idx_inv_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE invoice_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  invoice_id  INT NOT NULL,
  service_id  INT NULL,
  description VARCHAR(200) NOT NULL,
  quantity    INT NOT NULL,
  unit_price  DECIMAL(12,2) NOT NULL,
  line_total  DECIMAL(12,2) NOT NULL,
  FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
  FOREIGN KEY (service_id) REFERENCES service_catalog(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE payments (                             -- a payment is never deleted, only voided
  id            INT AUTO_INCREMENT PRIMARY KEY,
  receipt_no    VARCHAR(24) NULL UNIQUE,             -- RCT-2026-000001
  invoice_id    INT NOT NULL,
  amount        DECIMAL(12,2) NOT NULL,
  method_id     INT NOT NULL,
  reference     VARCHAR(80) NULL,                    -- bank / transaction reference (future methods)
  note          VARCHAR(255),
  received_by   INT NOT NULL,
  received_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  status        ENUM('Completed','Voided') NOT NULL DEFAULT 'Completed',
  voided_by     INT NULL,
  voided_at     DATETIME NULL,
  void_reason   VARCHAR(255),
  gateway       VARCHAR(30) NULL,                    -- reserved for online payment providers
  gateway_transaction_id VARCHAR(80) NULL,           -- reserved for online payment providers
  FOREIGN KEY (invoice_id) REFERENCES invoices(id),
  FOREIGN KEY (method_id) REFERENCES payment_methods(id),
  FOREIGN KEY (received_by) REFERENCES users(id),
  INDEX idx_pay_invoice (invoice_id), INDEX idx_pay_received (received_at)
) ENGINE=InnoDB;

INSERT INTO system_settings (setting_key, setting_value) VALUES ('currency_symbol','৳'),('invoice_due_days','7'),('reset_validity_hours','24');

INSERT INTO permissions (code, module, description, requestable) VALUES
('billing.view','billing','View invoices and payments (own scope)',1),
('billing.view_all','billing','View invoices of every patient',1),
('billing.create','billing','Create invoices',1),
('billing.edit','billing','Edit unpaid invoices',1),
('billing.discount','billing','Give discounts on invoices',1),
('billing.cancel','billing','Cancel unpaid invoices',1),
('payments.create','billing','Receive payments (cash)',1),
('payments.void','billing','Void received payments',1),
('billing.export','billing','Export invoices',1),
('billing.manage','billing','Manage service prices and payment methods',0),
('password_resets.review','password','Approve or reject password reset requests',0);

INSERT INTO roles (code, name, portal, description, is_system, self_register) VALUES ('accountant','Billing Officer','billing','Invoices, cash desk and payment records',1,1);

-- the Administrator gets every new permission; receptionists get the cash-desk basics; billing officers get billing
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN ('billing.view', 'billing.view_all', 'billing.create', 'billing.edit', 'billing.discount', 'billing.cancel', 'payments.create', 'payments.void', 'billing.export', 'billing.manage', 'password_resets.review') WHERE r.code = 'admin';
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN ('billing.view','billing.view_all','billing.create','payments.create') WHERE r.code = 'receptionist';
INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','billing.view','billing.view_all','billing.create','billing.edit','billing.discount','billing.cancel','payments.create','payments.void',
   'billing.export','reports.view','reports.export','access.request','profile.view','profile.edit','notifications.view') WHERE r.code = 'accountant';
INSERT IGNORE INTO role_default_permissions (role_id, permission_id)
  SELECT rp.role_id, rp.permission_id FROM role_permissions rp WHERE rp.permission_id IN (SELECT id FROM permissions WHERE code IN ('billing.view', 'billing.view_all', 'billing.create', 'billing.edit', 'billing.discount', 'billing.cancel', 'payments.create', 'payments.void', 'billing.export', 'billing.manage', 'password_resets.review')) OR rp.role_id = (SELECT id FROM roles WHERE code = 'accountant');

INSERT INTO payment_methods (code, name, is_implemented, is_active, requires_reference, sort_order) VALUES
('cash','Cash',1,1,0,1),
('bank_transfer','Bank transfer (planned)',0,0,1,2),
('card','Card (planned)',0,0,1,3),
('mobile_banking','Mobile banking (planned)',0,0,1,4),
('online_gateway','Online payment (planned)',0,0,1,5);

INSERT INTO service_catalog (name, category, unit_price) VALUES
('Consultation - general physician','Consultation',500.00),('Consultation - specialist','Consultation',1000.00),('Follow-up visit','Consultation',300.00),
('Complete blood count (CBC)','Laboratory',600.00),('Lipid profile','Laboratory',900.00),('X-ray (single view)','Radiology',800.00),
('ECG','Procedure',500.00),('Ultrasound abdomen','Radiology',1500.00),('General ward bed (per day)','Room',1200.00),('Dressing','Procedure',200.00);

INSERT INTO audit_logs (action, entity_type, details) VALUES ('database_migrated', 'system', 'Upgraded from version 2 to version 3');
