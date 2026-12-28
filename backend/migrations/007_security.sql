-- Run once in phpMyAdmin. Makes room for the encrypted UPI ID (AES-256-GCM text is longer than the plain ID).
ALTER TABLE returns MODIFY upi_id VARCHAR(255) NULL;
