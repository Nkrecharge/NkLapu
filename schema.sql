CREATE DATABASE IF NOT EXISTS lapu CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE lapu;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(120) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(30) NOT NULL DEFAULT 'user',
  wallet DECIMAL(12,2) NOT NULL DEFAULT 0,
  token VARCHAR(96) UNIQUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dealers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  name VARCHAR(255) NOT NULL,
  INDEX idx_dealers_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS devices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(80) NOT NULL UNIQUE,
  operator VARCHAR(60),
  user_id INT NOT NULL,
  agent_key VARCHAR(128) NOT NULL,
  last_seen TIMESTAMP NULL DEFAULT NULL,
  INDEX idx_devices_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS lapus (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  device_id INT NOT NULL,
  dealer_id INT NULL,
  operator VARCHAR(60) NOT NULL,
  circle VARCHAR(100) NOT NULL,
  number VARCHAR(80) NOT NULL,
  app_password_enc TEXT NOT NULL,
  pin_enc TEXT NOT NULL,
  daily_home INT NOT NULL DEFAULT 0,
  daily_roam INT NOT NULL DEFAULT 0,
  reset_home BOOLEAN NOT NULL DEFAULT TRUE,
  reset_roam BOOLEAN NOT NULL DEFAULT TRUE,
  used_home DECIMAL(12,2) NOT NULL DEFAULT 0,
  used_roam DECIMAL(12,2) NOT NULL DEFAULT 0,
  block_limit INT NOT NULL DEFAULT 0,
  margin DECIMAL(6,2) NOT NULL DEFAULT 0,
  remark TEXT,
  balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  rom_allow BOOLEAN NOT NULL DEFAULT TRUE,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  login_status VARCHAR(30) NOT NULL DEFAULT 'logged_out',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_lapus_user_operator (user_id, operator),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE,
  FOREIGN KEY (dealer_id) REFERENCES dealers(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recharges (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  lapu_id INT NULL,
  kind VARCHAR(30) NOT NULL DEFAULT 'recharge',
  mobile VARCHAR(80),
  operator VARCHAR(60),
  circle VARCHAR(100),
  amount DECIMAL(10,2) NOT NULL DEFAULT 0,
  is_roaming BOOLEAN NOT NULL DEFAULT FALSE,
  status VARCHAR(30) NOT NULL DEFAULT 'pending',
  operator_ref VARCHAR(255),
  client_ref VARCHAR(255) UNIQUE,
  otp VARCHAR(30),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_recharges_status_kind (status, kind),
  INDEX idx_recharges_user_kind (user_id, kind, id),
  INDEX idx_recharges_lapu_status (lapu_id, status),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (lapu_id) REFERENCES lapus(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ledger (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  kind VARCHAR(30) NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  balance_after DECIMAL(12,2) NOT NULL,
  recharge_id INT NULL,
  note TEXT,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ledger_user_id (user_id, id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (recharge_id) REFERENCES recharges(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS plans (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  operator VARCHAR(60) NOT NULL,
  circle VARCHAR(100) NOT NULL DEFAULT '',
  plan_type VARCHAR(60) NOT NULL DEFAULT 'Popular',
  amount DECIMAL(10,2) NOT NULL,
  validity VARCHAR(60) NOT NULL DEFAULT '',
  description VARCHAR(255) NOT NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_plans_op_circle (operator, circle, active),
  INDEX idx_plans_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_logs (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  operator VARCHAR(60) NULL,
  task_id INT NULL,
  method VARCHAR(10) NOT NULL,
  path VARCHAR(255) NOT NULL,
  status_code INT NOT NULL,
  request_body TEXT NULL,
  response_body TEXT NULL,
  duration_ms INT NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_api_logs_operator_time (operator, id),
  INDEX idx_api_logs_task (task_id),
  INDEX idx_api_logs_status (status_code, id)
) ENGINE=InnoDB;

INSERT INTO plans (user_id, operator, circle, plan_type, amount, validity, description)
SELECT NULL, seed.operator, seed.circle, seed.plan_type, seed.amount, seed.validity, seed.description
FROM (
  SELECT 'SUN DIRECT' AS operator, '' AS circle, 'DTH Pack' AS plan_type, 249.00 AS amount, '30 Days' AS validity, 'Starter DTH Monthly Pack (verify tariff)' AS description
  UNION ALL SELECT 'SUN DIRECT', '', 'DTH Pack', 399.00, '30 Days', 'Value Sports & Entertainment Pack (verify tariff)'
  UNION ALL SELECT 'AIRTEL', '', 'Unlimited', 299.00, '28 Days', 'Unlimited Calls + 1.5GB/Day (verify tariff)'
  UNION ALL SELECT 'AIRTEL', '', 'Data', 19.00, '1 Day', '1GB Data Add-on (verify tariff)'
  UNION ALL SELECT 'AIRTEL DTH', '', 'DTH Pack', 300.00, '30 Days', 'Airtel DTH Monthly Pack (verify tariff)'
  UNION ALL SELECT 'JIO', '', 'Unlimited', 299.00, '28 Days', 'Unlimited Voice + 1.5GB/Day (verify tariff)'
  UNION ALL SELECT 'JIO LITE', '', 'Unlimited', 249.00, '28 Days', 'Unlimited Voice + 1GB/Day (verify tariff)'
  UNION ALL SELECT 'VODAFONEIDEA', '', 'Unlimited', 299.00, '28 Days', 'Unlimited Calls + 1.5GB/Day (verify tariff)'
  UNION ALL SELECT 'BSNL', '', 'Unlimited', 199.00, '30 Days', 'BSNL STV Unlimited + 2GB/Day (verify tariff)'
  UNION ALL SELECT 'DISH TV', '', 'DTH Pack', 275.00, '30 Days', 'Dish TV Monthly Pack (verify tariff)'
  UNION ALL SELECT 'TATASKY', '', 'DTH Pack', 320.00, '30 Days', 'Tata Play Monthly Pack (verify tariff)'
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM plans LIMIT 1);
