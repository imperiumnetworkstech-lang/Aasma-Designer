-- Run ONCE in phpMyAdmin (SQL tab). AASMA wallet (store credit) + return refund choice.
ALTER TABLE users ADD COLUMN wallet_balance INT UNSIGNED NOT NULL DEFAULT 0 AFTER loyalty_points;
ALTER TABLE orders ADD COLUMN wallet_used INT UNSIGNED NOT NULL DEFAULT 0 AFTER total;
ALTER TABLE returns
  ADD COLUMN resolution ENUM('wallet','upi') NOT NULL DEFAULT 'wallet' AFTER comment,
  ADD COLUMN upi_id VARCHAR(80) NULL AFTER resolution;

CREATE TABLE wallet_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  amount INT NOT NULL,                       -- paise: positive = credit, negative = spent
  balance_after INT UNSIGNED NOT NULL,
  kind ENUM('return_credit','order_payment','order_refund','admin_adjust') NOT NULL,
  reason VARCHAR(160) NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  return_id BIGINT UNSIGNED NULL,
  ref VARCHAR(40) NULL UNIQUE,               -- idempotency key: the same event can never be applied twice
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id, id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
