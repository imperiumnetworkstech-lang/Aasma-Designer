-- Run ONCE in phpMyAdmin (SQL tab) on an already-imported database.
-- 1) Delivery date: the return window is counted from this moment.
ALTER TABLE orders ADD COLUMN delivered_at DATETIME NULL AFTER placed_at;
UPDATE orders o SET delivered_at = COALESCE((SELECT MAX(e.occurred_at) FROM order_events e WHERE e.order_id = o.id AND e.status = 'delivered'), o.updated_at) WHERE o.status = 'delivered';

-- 2) Customer return requests (reverse pickup by Delhivery -> AASMA warehouse)
CREATE TABLE returns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  status ENUM('requested','pickup_scheduled','picked_up','in_transit','received','refunded','failed','cancelled') NOT NULL DEFAULT 'requested',
  reason VARCHAR(80) NOT NULL,
  comment VARCHAR(500) NULL,
  pk_name VARCHAR(120) NOT NULL,
  pk_phone VARCHAR(15) NOT NULL,
  pk_pincode CHAR(6) NOT NULL,
  pk_line1 VARCHAR(255) NOT NULL,
  pk_line2 VARCHAR(255) NULL,
  pk_city VARCHAR(100) NOT NULL,
  pk_state VARCHAR(100) NOT NULL,
  refund_amount INT UNSIGNED NOT NULL DEFAULT 0,
  waybill VARCHAR(40) NULL UNIQUE,
  courier_status VARCHAR(60) NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_error TEXT NULL,
  last_synced_at DATETIME NULL,
  received_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (order_id), INDEX (status, next_attempt_at),
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE return_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  return_id BIGINT UNSIGNED NOT NULL,
  order_item_id BIGINT UNSIGNED NOT NULL,
  qty INT UNSIGNED NOT NULL,
  FOREIGN KEY (return_id) REFERENCES returns(id) ON DELETE CASCADE,
  FOREIGN KEY (order_item_id) REFERENCES order_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO settings (k, v) VALUES ('return_window_days', '7');
