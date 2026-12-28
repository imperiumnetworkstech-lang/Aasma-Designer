-- Run once in phpMyAdmin: lets each product colour have a video next to its photos.
ALTER TABLE products ADD COLUMN video VARCHAR(255) NULL AFTER size_chart;
