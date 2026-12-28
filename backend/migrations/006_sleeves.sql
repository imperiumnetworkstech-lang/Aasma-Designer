-- Run ONCE in phpMyAdmin (SQL tab). Sleeve options (Sleeveless / Short / 3/4 / Full) as a second choice next to size.
ALTER TABLE product_variants
  ADD COLUMN sleeve VARCHAR(20) NOT NULL DEFAULT '' AFTER size,
  DROP INDEX uq_prod_size,
  ADD UNIQUE KEY uq_prod_size (product_id, size, sleeve);
ALTER TABLE order_items MODIFY size VARCHAR(48) NOT NULL;
