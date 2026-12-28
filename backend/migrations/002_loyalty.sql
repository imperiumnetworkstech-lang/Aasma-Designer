-- Run ONCE in phpMyAdmin (SQL tab) on an already-imported database:
ALTER TABLE users ADD COLUMN loyalty_points INT UNSIGNED NOT NULL DEFAULT 0 AFTER is_blocked;
CREATE TABLE IF NOT EXISTS loyalty_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  points INT NOT NULL,
  reason VARCHAR(160) NOT NULL,
  admin_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id, id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
