-- Run ONCE in phpMyAdmin (SQL tab) on an already-imported database:
ALTER TABLE products ADD COLUMN style_code VARCHAR(40) NULL AFTER slug, ADD INDEX (style_code);
UPDATE products SET style_code = CONCAT('ST', LPAD(id, 6, '0')) WHERE style_code IS NULL;
