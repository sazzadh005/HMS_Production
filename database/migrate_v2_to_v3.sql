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
