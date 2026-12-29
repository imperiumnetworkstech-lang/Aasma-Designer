-- AASMA e-commerce schema (MySQL 5.7+/MariaDB 10.3+). All money values are INTEGER PAISE.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NULL,
  email VARCHAR(190) NULL UNIQUE,
  phone VARCHAR(15) NULL,                -- may be shared: several accounts (different emails) can use one number
  guest_email VARCHAR(190) NULL,          -- order updates for guest checkout (not a login)
  gender ENUM('female','male','other') NULL,
  email_verified_at DATETIME NULL,
  phone_verified_at DATETIME NULL,
  is_blocked TINYINT(1) NOT NULL DEFAULT 0,
  loyalty_points INT UNSIGNED NOT NULL DEFAULT 0,
  wallet_balance INT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  INDEX idx_users_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE loyalty_ledger (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  points INT NOT NULL,                 -- positive = credit, negative = debit
  reason VARCHAR(160) NOT NULL,
  admin_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id, id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  failed_attempts INT NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL UNIQUE,
  kind ENUM('user','admin') NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (kind, subject_id),
  INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE otps (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  identifier VARCHAR(190) NOT NULL,
  channel ENUM('email','phone') NOT NULL,
  code_hash CHAR(64) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  used TINYINT(1) NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (identifier, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE rate_limits (
  k VARCHAR(190) NOT NULL PRIMARY KEY,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  window_start DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE settings (
  k VARCHAR(80) NOT NULL PRIMARY KEY,
  v TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE categories (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id INT UNSIGNED NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(140) NOT NULL UNIQUE,
  image VARCHAR(255) NULL,
  size_chart VARCHAR(255) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE products (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id INT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL,
  slug VARCHAR(230) NOT NULL UNIQUE,
  video VARCHAR(255) NULL,
  style_code VARCHAR(40) NULL,   -- products sharing a code are colour options of one design
  brand VARCHAR(120) NOT NULL DEFAULT 'AASMA',
  description TEXT NULL,
  details TEXT NULL,            -- fabric / care / fit (newline separated "Key: value")
  color VARCHAR(60) NULL,
  gender ENUM('women','men','kids','unisex') NOT NULL DEFAULT 'women',
  mrp INT UNSIGNED NOT NULL,
  price INT UNSIGNED NOT NULL,  -- selling price
  gst_percent DECIMAL(4,1) NOT NULL DEFAULT 5.0,
  hsn_code VARCHAR(12) NOT NULL DEFAULT '6204',
  weight_grams INT UNSIGNED NOT NULL DEFAULT 500,
  size_chart VARCHAR(255) NULL,
  rating_avg DECIMAL(3,2) NOT NULL DEFAULT 0,
  rating_count INT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_featured TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (category_id) REFERENCES categories(id),
  INDEX (is_active, category_id),
  INDEX (style_code),
  FULLTEXT KEY ft_search (title, brand, color)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE product_images (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id BIGINT UNSIGNED NOT NULL,
  url VARCHAR(255) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE product_variants (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id BIGINT UNSIGNED NOT NULL,
  size VARCHAR(20) NOT NULL,
  sleeve VARCHAR(20) NOT NULL DEFAULT '',   -- '', Sleeveless, Short Sleeves, 3/4 Sleeves, Full Sleeves
  sku VARCHAR(60) NULL,
  stock INT NOT NULL DEFAULT 0,
  UNIQUE KEY uq_prod_size (product_id, size, sleeve),
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT chk_stock CHECK (stock >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE addresses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(15) NOT NULL,
  pincode CHAR(6) NOT NULL,
  line1 VARCHAR(255) NOT NULL,
  line2 VARCHAR(255) NULL,
  city VARCHAR(100) NOT NULL,
  state VARCHAR(100) NOT NULL,
  type ENUM('home','work','other') NOT NULL DEFAULT 'home',
  is_default TINYINT(1) NOT NULL DEFAULT 0,
  is_deleted TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wishlist (
  user_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, product_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE coupons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(40) NOT NULL UNIQUE,
  title VARCHAR(160) NOT NULL,
  type ENUM('percent','flat') NOT NULL,
  value INT UNSIGNED NOT NULL,           -- percent (1-100) or flat PAISE
  max_discount INT UNSIGNED NULL,        -- paise cap for percent coupons
  min_order INT UNSIGNED NOT NULL DEFAULT 0,
  usage_limit INT UNSIGNED NULL,         -- total redemptions
  per_user_limit INT UNSIGNED NOT NULL DEFAULT 1,
  first_order_only TINYINT(1) NOT NULL DEFAULT 0,
  used_count INT UNSIGNED NOT NULL DEFAULT 0,
  starts_at DATETIME NULL,
  ends_at DATETIME NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE banners (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(160) NOT NULL,
  image VARCHAR(255) NOT NULL,
  link VARCHAR(255) NULL,
  position ENUM('hero','strip','grid') NOT NULL DEFAULT 'hero',
  sort_order INT NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE orders (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_no VARCHAR(24) NOT NULL UNIQUE,
  user_id BIGINT UNSIGNED NOT NULL,
  idem_key CHAR(36) NOT NULL,
  status ENUM('pending_payment','confirmed','packed','shipped','out_for_delivery','delivered','cancelled','rto','returned') NOT NULL DEFAULT 'pending_payment',
  payment_status ENUM('pending','paid','failed','refund_pending','refunded','cod_pending','cod_collected','cod_cancelled') NOT NULL DEFAULT 'pending',
  payment_method ENUM('online','cod') NOT NULL DEFAULT 'online',
  subtotal INT UNSIGNED NOT NULL,
  discount INT UNSIGNED NOT NULL DEFAULT 0,
  shipping_fee INT UNSIGNED NOT NULL DEFAULT 0,
  cod_fee INT UNSIGNED NOT NULL DEFAULT 0,
  total INT UNSIGNED NOT NULL,
  wallet_used INT UNSIGNED NOT NULL DEFAULT 0,
  coupon_id INT UNSIGNED NULL,
  coupon_code VARCHAR(40) NULL,
  ship_name VARCHAR(120) NOT NULL,
  ship_phone VARCHAR(15) NOT NULL,
  ship_pincode CHAR(6) NOT NULL,
  ship_line1 VARCHAR(255) NOT NULL,
  ship_line2 VARCHAR(255) NULL,
  ship_city VARCHAR(100) NOT NULL,
  ship_state VARCHAR(100) NOT NULL,
  rzp_order_id VARCHAR(40) NULL UNIQUE,
  stock_released TINYINT(1) NOT NULL DEFAULT 0,
  expires_at DATETIME NULL,
  placed_at DATETIME NULL,
  delivered_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_idem (user_id, idem_key),
  INDEX (user_id, created_at),
  INDEX (status, expires_at),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE order_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  variant_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL,
  brand VARCHAR(120) NOT NULL,
  size VARCHAR(48) NOT NULL,   -- size, plus sleeve option when chosen (e.g. 'M · 3/4 Sleeves')
  color VARCHAR(60) NULL,
  image VARCHAR(255) NULL,
  mrp INT UNSIGNED NOT NULL,
  price INT UNSIGNED NOT NULL,
  qty INT UNSIGNED NOT NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE order_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(40) NOT NULL,
  message VARCHAR(255) NOT NULL,
  location VARCHAR(160) NULL,
  source ENUM('system','admin','delhivery','razorpay') NOT NULL DEFAULT 'system',
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (order_id, occurred_at),
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  rzp_order_id VARCHAR(40) NOT NULL,
  rzp_payment_id VARCHAR(40) NOT NULL UNIQUE,   -- unique => a payment can never be applied twice
  amount INT UNSIGNED NOT NULL,
  status ENUM('captured','refunded','failed','duplicate_refunded','late_refunded') NOT NULL,
  method VARCHAR(30) NULL,
  rzp_refund_id VARCHAR(40) NULL,
  note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE shipments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL UNIQUE,     -- one shipment per order, enforced by DB
  status ENUM('queued','created','failed') NOT NULL DEFAULT 'queued',
  waybill VARCHAR(40) NULL UNIQUE,
  courier_status VARCHAR(60) NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_error TEXT NULL,
  last_synced_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE webhook_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  source VARCHAR(20) NOT NULL,
  event_id VARCHAR(120) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_evt (source, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE coupon_usages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  coupon_id INT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (coupon_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE reviews (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  rating TINYINT UNSIGNED NOT NULL,
  title VARCHAR(120) NULL,
  body TEXT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_review (product_id, user_id),
  FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------- seed data ----------
INSERT INTO settings (k, v) VALUES
 ('store_name','AASMA'),
 ('free_shipping_min','79900'),
 ('shipping_fee','9900'),
 ('auto_approve_reviews','0'),
 ('support_email','support@aasma.in'),
 ('support_phone',''),
 ('cod_enabled','1'),
 ('cod_max_amount','500000'),
 ('cod_fee','0'),
 ('whatsapp_number',''),
 ('meta_pixel_id',''),
 ('ga4_id','');

INSERT INTO categories (id, parent_id, name, slug, sort_order) VALUES
 (1, NULL, 'Women', 'women', 1),
 (2, 1, 'Kurta Sets', 'kurta-sets', 1),
 (3, 1, 'Anarkali', 'anarkali', 2),
 (4, 1, 'Brocade Collection', 'brocade', 3),
 (5, 1, 'Dupattas', 'dupattas', 4),
 (6, NULL, 'New Arrivals', 'new-arrivals', 2);

INSERT INTO banners (title, image, link, position, sort_order) VALUES
 ('New Arrival: Brocade Elegance', '/img/banners/new-arrival.png', '/shop/brocade', 'hero', 1),
 ('Explore Our Anarkali Collection', '/img/banners/anarkali.png', '/shop/anarkali', 'hero', 2);

INSERT INTO coupons (code, title, type, value, max_discount, min_order, per_user_limit, first_order_only)
 VALUES ('WELCOME10', 'Flat 10% off on your first order', 'percent', 10, 30000, 99900, 1, 1);

CREATE TABLE returns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  status ENUM('requested','pickup_scheduled','picked_up','in_transit','received','refunded','failed','cancelled') NOT NULL DEFAULT 'requested',
  reason VARCHAR(80) NOT NULL,
  comment VARCHAR(500) NULL,
  resolution ENUM('wallet','upi') NOT NULL DEFAULT 'wallet',
  upi_id VARCHAR(255) NULL,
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
