-- ====================================================================
-- Sunrise General Hospital - Hospital Management System (HMS)
-- FULL INSTALL SCRIPT (MySQL / MariaDB), version 3. Re-running it resets the database.
-- phpMyAdmin > Import > choose this file > Go.
-- Upgrading an older database that has data you want to keep?
--   use database/migrate_v1_to_v2.sql (from version 1) and/or database/migrate_v2_to_v3.sql (from version 2), see SETUP-GUIDE.md.
-- ====================================================================
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS hospital_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hospital_db;
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS payments, invoice_items, invoices, service_catalog, payment_methods, password_resets, user_sessions, system_settings, audit_logs, notifications, patient_documents, lab_requests,
  prescriptions, appointments, patients, doctors, access_request_permissions, access_requests, approval_history,
  user_permissions, users, role_default_permissions, role_permissions, permissions, roles, departments;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------- Departments ----------
CREATE TABLE departments (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80) NOT NULL UNIQUE,
  head_name   VARCHAR(100),
  description VARCHAR(255),
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------- Roles and permissions (RBAC) ----------
CREATE TABLE roles (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(30) NOT NULL UNIQUE,
  name          VARCHAR(60) NOT NULL,
  portal        ENUM('admin','doctor','reception','lab','staff','billing') NOT NULL DEFAULT 'staff',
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

-- ---------- Users ----------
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

-- ---------- Hospital data ----------
CREATE TABLE doctors (                              -- doctor profile; user_id links it to a login
  id               INT AUTO_INCREMENT PRIMARY KEY,
  user_id          INT NULL UNIQUE,
  name             VARCHAR(100) NOT NULL,
  specialization   VARCHAR(100) NOT NULL,
  department_id    INT NULL,
  experience_years INT DEFAULT 0,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE patients (                             -- patient code on screen = 'P-' + id
  id                INT AUTO_INCREMENT PRIMARY KEY,
  first_name        VARCHAR(60) NOT NULL,
  last_name         VARCHAR(60) NOT NULL,
  date_of_birth     DATE NOT NULL,
  gender            ENUM('Male','Female','Other') NOT NULL,
  phone             VARCHAR(20) NOT NULL,
  blood_group       VARCHAR(3),
  email             VARCHAR(120),
  address           VARCHAR(200),
  department_id     INT NULL,
  assigned_doctor_id INT NULL,                       -- users.id of the responsible doctor
  emergency_contact VARCHAR(20),
  status            ENUM('Outpatient','Admitted','Follow-up','Discharged') NOT NULL DEFAULT 'Outpatient',
  ward              VARCHAR(60),
  notes             TEXT,
  photo_name        VARCHAR(64) NULL,
  last_visit        DATE,
  created_by        INT NULL,
  archived_at       DATETIME NULL,                   -- deleting a patient archives the record
  archived_by       INT NULL,
  created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
  FOREIGN KEY (assigned_doctor_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_pat_dept (department_id), INDEX idx_pat_doctor (assigned_doctor_id), INDEX idx_pat_status (status)
) ENGINE=InnoDB AUTO_INCREMENT=1001;

CREATE TABLE appointments (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  patient_id       INT NOT NULL,
  doctor_id        INT NOT NULL,
  appointment_date DATE NOT NULL,
  appointment_time TIME NOT NULL,
  reason           VARCHAR(255),
  status           ENUM('Confirmed','Waiting','Checked-in','Completed','Cancelled') NOT NULL DEFAULT 'Confirmed',
  checked_in_at    DATETIME NULL,
  created_by       INT NULL,
  created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
  FOREIGN KEY (doctor_id)  REFERENCES doctors(id)  ON DELETE CASCADE,
  INDEX idx_appt_date (appointment_date), INDEX idx_appt_doctor (doctor_id)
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

-- ---------- Password reset requests (approved by an administrator) ----------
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

-- ---------- Billing ----------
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

-- ---------- System ----------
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
  actor_name  VARCHAR(100) NULL,                    -- name of the person at that time (stays readable if the account is deleted later)
  user_agent  VARCHAR(200) NULL,                    -- browser information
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

-- ====================== SAMPLE DATA ======================
INSERT INTO system_settings (setting_key, setting_value) VALUES
('hospital_name','Sunrise General Hospital'),('session_timeout_minutes','30'),('max_failed_logins','5'),
('lockout_minutes','15'),('registration_open','1'),('upload_max_mb','5'),
('currency_symbol','৳'),('invoice_due_days','7'),('reset_validity_hours','24');

INSERT INTO departments (name, head_name, description) VALUES
('Cardiology','Dr. Anika Rahman','Heart care, ECG and echocardiography'),
('Orthopedics','Dr. Imran Chowdhury','Fracture care and joint treatment'),
('Neurology','Dr. Sabrina Khan','Stroke, epilepsy and nerve disorders'),
('Pediatrics','Dr. Rafiq Mahmud','Child health and vaccination'),
('Gynecology','Dr. Tahmina Sultana','Maternity and women''s health'),
('Ophthalmology','Dr. Shafiq Karim','Eye examination and surgery'),
('Emergency','Dr. Nabila Haque','24/7 trauma and critical care'),
('Laboratory','Mr. Jahid Hasan','Pathology and diagnostic tests');

INSERT INTO roles (code, name, portal, description, is_system, self_register) VALUES
('admin','Administrator','admin','Full control of the hospital portal',1,0),
('doctor','Doctor','doctor','Doctors: own department and assigned patients',1,1),
('receptionist','Receptionist','reception','Front desk: registration and appointments',1,1),
('laboratory','Laboratory Technician','lab','Diagnostic requests and laboratory reports',1,1),
('staff','Staff','staff','General staff with minimal access; more is granted by an administrator',1,1),
('accountant','Billing Officer','billing','Invoices, cash desk and payment records',1,1);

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
('notifications.view','notifications','See notifications',1),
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
   'billing.view','billing.view_all','billing.create','payments.create',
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
INSERT INTO role_permissions (role_id, permission_id)
  SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
  ('dashboard.view','billing.view','billing.view_all','billing.create','billing.edit','billing.discount','billing.cancel','payments.create','payments.void',
   'billing.export','reports.view','reports.export','access.request','profile.view','profile.edit','notifications.view')
  WHERE r.code = 'accountant';
INSERT INTO role_default_permissions (role_id, permission_id) SELECT role_id, permission_id FROM role_permissions;

-- Test accounts (NON-PRODUCTION). Admin password: Admin@123   All others: Test@1234
INSERT INTO users (username, email, password_hash, full_name, phone, role_id, requested_role_id, department_id, employee_id, specialization, job_title, status, decided_at) VALUES
('admin','admin@hospital.test','$2y$10$GWVqKNqzgg1dys5zUCesA.DnAJSqHTV.sXeY0YzkvlN6AgGKBoyKi','Farhan Karim','01700-000001',1,1,NULL,'EMP-0001',NULL,'System Administrator','Active',NOW()),
('dr.anika','anika@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Dr. Anika Rahman','01700-000002',2,2,1,'BMDC-A-10021','Cardiologist',NULL,'Active',NOW()),
('dr.imran','imran@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Dr. Imran Chowdhury','01700-000003',2,2,2,'BMDC-A-10022','Orthopedic Surgeon',NULL,'Active',NOW()),
('reception','reception@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Nadia Reception','01700-000004',3,3,NULL,'EMP-0101',NULL,'Front Desk Officer','Active',NOW()),
('lab.tech','lab@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Jahid Lab','01700-000005',4,4,8,'EMP-0201',NULL,'Senior Lab Technician','Active',NOW()),
('staff','staff@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Sara Staff','01700-000006',5,5,NULL,'EMP-0301',NULL,'Ward Assistant','Active',NOW()),
('accounts','accounts@hospital.test','$2y$10$cF28JdHmSrOhhA9O5DbhvOG.Ryu/YGo1Hz8d65ecJXv4qN84iUiiO','Rubina Accounts','01700-000007',6,6,NULL,'EMP-0401',NULL,'Billing Officer','Active',NOW());
INSERT INTO approval_history (user_id, action, performed_by, reason) SELECT id, 'Created', 1, 'Installed sample account' FROM users;

INSERT INTO doctors (user_id, name, specialization, department_id, experience_years) VALUES
(2,'Dr. Anika Rahman','Cardiologist',1,14),(3,'Dr. Imran Chowdhury','Orthopedic Surgeon',2,11),
(NULL,'Dr. Sabrina Khan','Neurologist',3,9),(NULL,'Dr. Rafiq Mahmud','Pediatrician',4,16),
(NULL,'Dr. Tahmina Sultana','Gynecologist',5,12),(NULL,'Dr. Shafiq Karim','Ophthalmologist',6,8);

INSERT INTO patients (first_name,last_name,date_of_birth,gender,phone,blood_group,email,address,department_id,assigned_doctor_id,emergency_contact,status,ward,notes,last_visit,created_by) VALUES
('Rahim','Uddin','1981-03-14','Male','01711-234501','B+','rahim.uddin@example.com','Road 5, Gazipur',1,2,'01811-100200','Admitted','Ward 3, Bed 12','Hypertension. Allergic to penicillin.',CURDATE() - INTERVAL 24 DAY,4),
('Nusrat','Jahan','1994-07-02','Female','01812-908712','O+','nusrat.jahan@example.com','House 12, Tongi',5,NULL,'01912-300400','Outpatient',NULL,'Routine prenatal checkup.',CURDATE() - INTERVAL 18 DAY,4),
('Tanvir','Ahmed','1998-11-21','Male','01913-445566','A+',NULL,'Sector 7, Uttara',2,3,'01713-500600','Outpatient',NULL,'Left wrist fracture, cast applied.',CURDATE() - INTERVAL 16 DAY,4),
('Farzana','Akter','1965-01-30','Female','01615-778890','AB+','farzana.akter@example.com','Mirpur 10, Dhaka',3,NULL,'01715-700800','Admitted','Ward 5, Bed 2','Chronic migraine under observation.',CURDATE() - INTERVAL 27 DAY,4),
('Mahbub','Alam','1972-09-09','Male','01717-120045','O-',NULL,'Board Bazar, Gazipur',1,NULL,'01817-900100','Follow-up',NULL,'Blood pressure follow-up visit.',CURDATE() - INTERVAL 15 DAY,4),
('Sadia','Islam','2019-05-17','Female','01511-663322','B-',NULL,'Konabari, Gazipur',4,NULL,'01511-663300','Outpatient',NULL,'Seasonal flu.',CURDATE() - INTERVAL 17 DAY,4),
('Kamal','Hossain','1956-12-25','Male','01819-554433','A-',NULL,'Joydebpur, Gazipur',6,NULL,'01919-200300','Discharged',NULL,'Cataract surgery completed.',CURDATE() - INTERVAL 31 DAY,4),
('Ayesha','Siddika','1987-04-04','Female','01922-871265','B+','ayesha.s@example.com','Dhaka Cantonment',7,NULL,'01722-400500','Admitted','Emergency, Bed 4','Admitted through emergency.',CURDATE() - INTERVAL 14 DAY,4);

INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, status, created_by) VALUES
(1001,1,CURDATE(),'09:00:00','Blood pressure review','Confirmed',4),
(1002,5,CURDATE(),'09:30:00','Antenatal checkup','Completed',4),
(1003,2,CURDATE(),'10:15:00','Cast check','Confirmed',4),
(1006,4,CURDATE(),'11:00:00','Fever follow-up','Waiting',4),
(1005,1,CURDATE() + INTERVAL 1 DAY,'10:00:00','ECG','Confirmed',4),
(1004,3,CURDATE() + INTERVAL 1 DAY,'12:30:00','Migraine review','Waiting',4),
(1007,6,CURDATE() + INTERVAL 2 DAY,'09:45:00','Eye examination','Cancelled',4),
(1008,5,CURDATE() + INTERVAL 2 DAY,'14:00:00','Follow-up','Confirmed',4);

INSERT INTO prescriptions (patient_id, doctor_user_id, diagnosis, medications, instructions) VALUES
(1001,2,'Hypertension','Amlodipine 5 mg - once daily after breakfast','Low-salt diet. Review in 2 weeks.');
INSERT INTO lab_requests (patient_id, requested_by, test_name, priority, status, notes) VALUES
(1001,2,'Complete Blood Count','Routine','Requested','Fasting sample'),
(1003,3,'X-Ray Wrist (left)','Urgent','In Progress','Check alignment after cast');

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

INSERT INTO invoices (invoice_no, patient_id, status, subtotal, discount_amount, total_amount, paid_amount, due_date, notes, created_by) VALUES
(CONCAT('INV-', YEAR(CURDATE()), '-000001'),1001,'Partially Paid',1500.00,0,1500.00,500.00,CURDATE() + INTERVAL 7 DAY,'Cardiology visit and ECG',4),
(CONCAT('INV-', YEAR(CURDATE()), '-000002'),1002,'Paid',1000.00,0,1000.00,1000.00,CURDATE() + INTERVAL 7 DAY,'Specialist consultation',4),
(CONCAT('INV-', YEAR(CURDATE()), '-000003'),1003,'Unpaid',1300.00,0,1300.00,0,CURDATE() + INTERVAL 7 DAY,'X-ray and consultation',4);
INSERT INTO invoice_items (invoice_id, service_id, description, quantity, unit_price, line_total) VALUES
(1,2,'Consultation - specialist',1,1000.00,1000.00),(1,7,'ECG',1,500.00,500.00),
(2,2,'Consultation - specialist',1,1000.00,1000.00),
(3,6,'X-ray (single view)',1,800.00,800.00),(3,1,'Consultation - general physician',1,500.00,500.00);
INSERT INTO payments (receipt_no, invoice_id, amount, method_id, received_by) VALUES
(CONCAT('RCT-', YEAR(CURDATE()), '-000001'),1,500.00,1,4),(CONCAT('RCT-', YEAR(CURDATE()), '-000002'),2,1000.00,1,4);
