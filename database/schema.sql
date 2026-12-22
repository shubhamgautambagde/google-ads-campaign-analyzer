-- Ads Campaign Analyzer — MySQL 8 / InnoDB / utf8mb4 production schema.
-- Money is stored as INTEGER minor units (paise/cents) in *_minor columns;
-- conversions as integer milli-units (1000 = 1.000); ratios as hundredths.
-- No floating point ever stores money. stat_date is the account-local
-- reporting date from the export. Timestamps are UTC.
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','analyst') NOT NULL DEFAULT 'analyst',
  is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ad_accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL, customer_id VARCHAR(32) DEFAULT '',
  currency VARCHAR(8) NOT NULL DEFAULT 'INR', timezone VARCHAR(64) NOT NULL DEFAULT 'Asia/Kolkata',
  monthly_budget_minor BIGINT NOT NULL DEFAULT 0, notes TEXT,
  is_sample TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  INDEX idx_accounts_owner (owner_id),
  FOREIGN KEY (owner_id) REFERENCES users(id)) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS campaigns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(255) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'enabled',
  campaign_type VARCHAR(60) DEFAULT '', daily_budget_minor BIGINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL, UNIQUE KEY uq_campaign (account_id, name),
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ad_groups (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, campaign_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(255) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'enabled',
  created_at DATETIME NOT NULL, UNIQUE KEY uq_adgroup (campaign_id, name),
  FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS goals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL UNIQUE,
  target_cpa_minor BIGINT NOT NULL DEFAULT 0, target_roas_hundredths INT NOT NULL DEFAULT 0,
  min_ctr_hundredths INT NOT NULL DEFAULT 100, min_spend_alert_minor BIGINT NOT NULL DEFAULT 0,
  min_impressions INT NOT NULL DEFAULT 1000, qs_threshold TINYINT NOT NULL DEFAULT 4,
  cpa_tolerance_pct INT NOT NULL DEFAULT 25, updated_at DATETIME NOT NULL,
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS imports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  filename VARCHAR(255) DEFAULT '', source VARCHAR(20) NOT NULL DEFAULT 'csv',
  rows_ok INT NOT NULL DEFAULT 0, rows_skipped INT NOT NULL DEFAULT 0, notes TEXT,
  created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL,
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS metric_rows (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  campaign_id BIGINT UNSIGNED NULL, ad_group_id BIGINT UNSIGNED NULL,
  level ENUM('campaign','ad_group','keyword','search_term') NOT NULL DEFAULT 'keyword',
  keyword_text VARCHAR(255) DEFAULT '', search_term VARCHAR(255) DEFAULT '',
  match_type VARCHAR(20) DEFAULT '', quality_score TINYINT NULL,
  stat_date DATE NOT NULL, impressions BIGINT NOT NULL DEFAULT 0, clicks BIGINT NOT NULL DEFAULT 0,
  cost_minor BIGINT NOT NULL DEFAULT 0, conversions_milli BIGINT NOT NULL DEFAULT 0,
  conv_value_minor BIGINT NOT NULL DEFAULT 0, source VARCHAR(20) NOT NULL DEFAULT 'csv',
  import_id BIGINT UNSIGNED NULL, row_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
  UNIQUE KEY uq_row (account_id, row_hash),
  INDEX idx_metrics_account_date (account_id, stat_date, level),
  INDEX idx_metrics_campaign (campaign_id, stat_date),
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE,
  FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
  FOREIGN KEY (ad_group_id) REFERENCES ad_groups(id) ON DELETE SET NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS saved_reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL, title VARCHAR(200) NOT NULL,
  period_from DATE NOT NULL, period_to DATE NOT NULL, summary TEXT,
  findings_json LONGTEXT, notes TEXT, created_at DATETIME NOT NULL,
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS alert_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
  rule VARCHAR(60) NOT NULL, detail VARCHAR(500) DEFAULT '',
  status VARCHAR(30) NOT NULL DEFAULT 'queued_not_sent', created_at DATETIME NOT NULL,
  FOREIGN KEY (account_id) REFERENCES ad_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor VARCHAR(190) DEFAULT '',
  action VARCHAR(80) NOT NULL, detail VARCHAR(500) DEFAULT '', created_at DATETIME NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS rate_limits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, bucket VARCHAR(40) NOT NULL,
  ip_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
  INDEX idx_rate (bucket, ip_hash, created_at)) ENGINE=InnoDB;
