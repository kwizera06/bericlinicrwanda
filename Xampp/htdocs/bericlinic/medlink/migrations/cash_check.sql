-- Daily cash check (reception dashboard): what the cashier types by hand, one row per day and cashier (cashier_id 0 = all cashiers).
CREATE TABLE IF NOT EXISTS cash_checks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  check_date DATE NOT NULL,
  cashier_id INT NOT NULL DEFAULT 0,
  initial_cash DECIMAL(14,2) NOT NULL DEFAULT 0,
  cash_deposit DECIMAL(14,2) NOT NULL DEFAULT 0,
  withdrawal DECIMAL(14,2) NOT NULL DEFAULT 0,
  momo_open DECIMAL(14,2) NOT NULL DEFAULT 0,
  momo_close DECIMAL(14,2) NOT NULL DEFAULT 0,
  momo_fees DECIMAL(14,2) NOT NULL DEFAULT 0,
  cash_counted DECIMAL(14,2) DEFAULT NULL,
  note VARCHAR(255) DEFAULT NULL,
  signed_by INT DEFAULT NULL,
  signed_at DATETIME DEFAULT NULL,
  updated_by INT DEFAULT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_day_cashier (check_date, cashier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
