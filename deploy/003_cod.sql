-- Run ONCE in phpMyAdmin (SQL tab) on an already-imported database:
ALTER TABLE orders
  MODIFY payment_status ENUM('pending','paid','failed','refund_pending','refunded','cod_pending','cod_collected','cod_cancelled') NOT NULL DEFAULT 'pending',
  ADD COLUMN payment_method ENUM('online','cod') NOT NULL DEFAULT 'online' AFTER payment_status,
  ADD COLUMN cod_fee INT UNSIGNED NOT NULL DEFAULT 0 AFTER shipping_fee;
INSERT IGNORE INTO settings (k, v) VALUES ('cod_enabled', '1'), ('cod_max_amount', '500000'), ('cod_fee', '0');
