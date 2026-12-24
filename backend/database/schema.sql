CREATE DATABASE IF NOT EXISTS smartmess_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE smartmess_ai;

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role ENUM('student','manager','guard','kitchen') NOT NULL,
  full_name VARCHAR(120) NOT NULL,
  login_id VARCHAR(80) NOT NULL UNIQUE,
  email VARCHAR(190) NULL UNIQUE,
  email_verified_at DATETIME NULL,
  phone VARCHAR(30) NULL UNIQUE,
  phone_verified_at DATETIME NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE messes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  manager_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  mess_code VARCHAR(30) NOT NULL UNIQUE,
  address VARCHAR(255) NULL,
  latitude DECIMAL(10,7) NULL,
  longitude DECIMAL(10,7) NULL,
  capacity INT UNSIGNED NOT NULL DEFAULT 50,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (manager_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE mess_floors (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_floor_name (mess_id,name),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE mess_blocks (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  floor_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_floor_block_name (floor_id,name),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE memberships (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  room_label VARCHAR(40) NULL,
  block_id BIGINT UNSIGNED NULL,
  floor_id BIGINT UNSIGNED NULL,
  monthly_rent DECIMAL(10,2) NOT NULL DEFAULT 0,
  status ENUM('pending','active','left','removed','rejected') NOT NULL DEFAULT 'pending',
  joined_at DATETIME NULL,
  left_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_user (mess_id,user_id),
  INDEX idx_membership_user_status(user_id,status),
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (block_id) REFERENCES mess_blocks(id) ON DELETE SET NULL,
  FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE mess_staff (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  staff_role ENUM('guard','kitchen') NOT NULL,
  staff_code VARCHAR(40) NOT NULL UNIQUE,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_staff_user(mess_id,user_id),
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE api_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE rent_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membership_id BIGINT UNSIGNED NOT NULL,
  bill_month CHAR(7) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  method VARCHAR(30) NOT NULL,
  transaction_id VARCHAR(100) NOT NULL,
  status ENUM('submitted','approved','rejected') NOT NULL DEFAULT 'submitted',
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (membership_id) REFERENCES memberships(id),
  FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE expenses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  expense_type VARCHAR(60) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  bill_month CHAR(7) NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  scope_type VARCHAR(12) NOT NULL DEFAULT 'mess',
  block_id BIGINT UNSIGNED NULL,
  floor_id BIGINT UNSIGNED NULL,
  scope_label_snapshot VARCHAR(180) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (block_id) REFERENCES mess_blocks(id) ON DELETE SET NULL,
  FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE expense_shares (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expense_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  share_amount DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE CASCADE,
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB;

CREATE TABLE expense_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membership_id BIGINT UNSIGNED NOT NULL,
  bill_month CHAR(7) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  method VARCHAR(30) NOT NULL,
  transaction_id VARCHAR(100) NOT NULL,
  status ENUM('submitted', 'approved', 'rejected') NOT NULL DEFAULT 'submitted',
  reviewed_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  reviewed_at TIMESTAMP NULL DEFAULT NULL,
  INDEX idx_expense_payments_membership_month_status (membership_id, bill_month, status),
  INDEX idx_expense_payments_created_at (created_at),
  FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
  FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Private manager-only personal spending and monthly budget records.
CREATE TABLE manager_personal_budgets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  manager_id BIGINT UNSIGNED NOT NULL,
  budget_month CHAR(7) NOT NULL,
  budget_limit DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_manager_personal_budget_month (manager_id, budget_month),
  FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE manager_personal_expenses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  manager_id BIGINT UNSIGNED NOT NULL,
  spent_on DATE NOT NULL,
  category VARCHAR(60) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  description VARCHAR(255) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_manager_personal_expenses_date (manager_id, spent_on, id),
  FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE meal_plans (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membership_id BIGINT UNSIGNED NOT NULL,
  plan_date DATE NOT NULL,
  breakfast TINYINT(1) NOT NULL DEFAULT 0,
  lunch TINYINT(1) NOT NULL DEFAULT 0,
  dinner TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_membership_plan_date(membership_id,plan_date),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB;

CREATE TABLE mess_meal_prices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  price DECIMAL(10,2) NOT NULL DEFAULT 0,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_meal_price (mess_id,meal_type),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE meal_wallets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membership_id BIGINT UNSIGNED NOT NULL,
  balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  reserved_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_meal_wallet_membership (membership_id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE meal_wallet_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  wallet_id BIGINT UNSIGNED NOT NULL,
  transaction_type ENUM('top_up','reservation','charge','release','refund','adjustment') NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  balance_after DECIMAL(12,2) NOT NULL,
  reserved_balance_after DECIMAL(12,2) NOT NULL DEFAULT 0,
  note VARCHAR(255) NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_meal_wallet_transactions_wallet_date (wallet_id,created_at),
  FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE meal_wallet_topup_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  payment_method ENUM('cash','bkash','nagad','other') NOT NULL,
  transaction_id VARCHAR(100) NULL,
  student_note VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  review_note VARCHAR(255) NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at TIMESTAMP NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_meal_wallet_topups_mess_status (mess_id,status,created_at),
  INDEX idx_meal_wallet_topups_membership (membership_id,created_at),
  UNIQUE KEY uniq_meal_wallet_topup_transaction (mess_id,transaction_id),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
  FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE,
  FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE meal_reservations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  meal_date DATE NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  price DECIMAL(12,2) NOT NULL,
  status ENUM('reserved','charged','released') NOT NULL DEFAULT 'reserved',
  served_at TIMESTAMP NULL,
  finalized_at TIMESTAMP NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_member_meal_reservation (membership_id,meal_date,meal_type),
  INDEX idx_mess_meal_reservations (mess_id,meal_date,meal_type,status),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
  FOREIGN KEY (wallet_id) REFERENCES meal_wallets(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE meal_serving_confirmations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  meal_date DATE NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  served_count INT UNSIGNED NOT NULL DEFAULT 0,
  confirmed_by BIGINT UNSIGNED NOT NULL,
  confirmed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_meal_serving_confirmation (mess_id,meal_date,meal_type),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (confirmed_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE menus (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  menu_date DATE NOT NULL,
  breakfast TEXT NULL,
  lunch TEXT NULL,
  dinner TEXT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_menu_date(mess_id,menu_date),
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE meal_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  meal_date DATE NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  planned_count INT UNSIGNED NOT NULL DEFAULT 0,
  actual_count INT UNSIGNED NULL,
  recorded_by BIGINT UNSIGNED NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_meal_date(mess_id,meal_date,meal_type),
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE ratings (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membership_id BIGINT UNSIGNED NOT NULL,
  meal_date DATE NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  rating TINYINT UNSIGNED NOT NULL,
  comment TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_member_rating(membership_id,meal_date,meal_type),
  CHECK (rating BETWEEN 1 AND 5),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB;

CREATE TABLE cleaning_duties (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  duty_date DATE NOT NULL,
  duty_name VARCHAR(100) NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  scope_type VARCHAR(12) NOT NULL DEFAULT 'mess',
  block_id BIGINT UNSIGNED NULL,
  floor_id BIGINT UNSIGNED NULL,
  scope_label_snapshot VARCHAR(180) NULL,
  completed_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (block_id) REFERENCES mess_blocks(id) ON DELETE SET NULL,
  FOREIGN KEY (floor_id) REFERENCES mess_floors(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE issues (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  topic ENUM('Food','Room','Bills','Other') NOT NULL,
  message TEXT NOT NULL,
  status ENUM('Open','Replied','Resolved') NOT NULL DEFAULT 'Open',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB;

CREATE TABLE issue_replies (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  issue_id BIGINT UNSIGNED NOT NULL,
  manager_id BIGINT UNSIGNED NOT NULL,
  reply TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (issue_id) REFERENCES issues(id) ON DELETE CASCADE,
  FOREIGN KEY (manager_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  mess_id BIGINT UNSIGNED NULL,
  title VARCHAR(160) NOT NULL,
  body TEXT NOT NULL,
  read_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notifications_user_mess_created (user_id, mess_id, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE predictions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  target_date DATE NOT NULL,
  meal_type ENUM('breakfast','lunch','dinner') NOT NULL,
  planned_count INT UNSIGNED NOT NULL,
  predicted_count DECIMAL(8,2) NOT NULL,
  range_low INT UNSIGNED NOT NULL,
  range_high INT UNSIGNED NOT NULL,
  model_label VARCHAR(80) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_prediction(mess_id,target_date,meal_type),
  FOREIGN KEY (mess_id) REFERENCES messes(id)
) ENGINE=InnoDB;

CREATE TABLE entry_exit_records (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NOT NULL,
  event_type ENUM('ENTRY','EXIT') NOT NULL,
  recorded_by BIGINT UNSIGNED NOT NULL,
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  corrected_at DATETIME NULL,
  FOREIGN KEY (mess_id) REFERENCES messes(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT UNSIGNED NOT NULL,
  entity_type VARCHAR(50) NOT NULL,
  entity_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(50) NOT NULL,
  old_value JSON NULL,
  new_value JSON NULL,
  reason TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE weekly_menu_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL COMMENT '0 = Sunday, 6 = Saturday',
  breakfast TEXT NULL,
  lunch TEXT NULL,
  dinner TEXT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mess_weekday_menu (mess_id,weekday),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB;


CREATE TABLE meal_food_expenses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mess_id BIGINT UNSIGNED NOT NULL,
  purchase_date DATE NOT NULL,
  merchant VARCHAR(180) NULL,
  amount DECIMAL(12,2) NOT NULL,
  items_text TEXT NULL,
  ocr_text MEDIUMTEXT NULL,
  receipt_filename VARCHAR(180) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_meal_food_expenses_mess_date (mess_id,purchase_date,id),
  FOREIGN KEY (mess_id) REFERENCES messes(id) ON DELETE CASCADE,
  FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;
