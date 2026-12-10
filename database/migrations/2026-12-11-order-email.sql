-- Order confirmation email: remembers when the buyer was emailed their download link,
-- so each order is emailed once (Admin → Orders can resend it).
-- In phpMyAdmin: select your database → Import → this file. Run it ONCE (running it again fails with "Duplicate column").
ALTER TABLE `orders`
  ADD COLUMN `receipt_sent_at` DATETIME DEFAULT NULL AFTER `paid_at`;
