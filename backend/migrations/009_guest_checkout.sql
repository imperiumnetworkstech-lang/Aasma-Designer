-- Run ONCE in phpMyAdmin (SQL tab). Guest checkout email + WhatsApp / tracking settings.
ALTER TABLE users ADD COLUMN guest_email VARCHAR(190) NULL AFTER phone;
INSERT IGNORE INTO settings (k, v) VALUES ('whatsapp_number', '7387097113'), ('meta_pixel_id', ''), ('ga4_id', '');
