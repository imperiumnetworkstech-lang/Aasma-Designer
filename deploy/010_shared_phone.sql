-- Lets several accounts (each with its own email) use the same mobile number. Run once in phpMyAdmin.
ALTER TABLE users DROP INDEX phone, ADD INDEX idx_users_phone (phone);
