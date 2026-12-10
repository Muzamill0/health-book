-- Switch payments from Paddle to Polar.
-- In phpMyAdmin: select your database → Import → this file. Run it ONCE (running the ALTER again fails with "Duplicate column").
--
-- Old Paddle orders keep their data: the paddle_* columns stay, and their sales still count in the
-- dashboard, referral and partner stats. New orders use the polar_* columns below.
-- Then import 2026-12-11-polar-products.sql.

-- 1. Orders: Polar ids, and Polar as the default provider for new orders.
ALTER TABLE `orders`
  ADD COLUMN `polar_checkout_id` VARCHAR(100) DEFAULT NULL AFTER `payment_provider`,
  ADD COLUMN `polar_order_id` VARCHAR(100) DEFAULT NULL AFTER `polar_checkout_id`,
  ADD COLUMN `polar_customer_id` VARCHAR(100) DEFAULT NULL AFTER `polar_order_id`,
  ADD INDEX `orders_polar_checkout` (`polar_checkout_id`),
  ADD INDEX `orders_polar_order` (`polar_order_id`),
  ALTER `payment_provider` SET DEFAULT 'polar';

-- 2. Website text: name Polar instead of Paddle (FAQ, Privacy, Refund Policy, Terms).
--    Only rows that mention Paddle are changed. Review the Refund Policy and Terms pages afterwards:
--    they referred to Paddle's Buyer Terms and paddle.net, and now refer to Polar's instead.
UPDATE `items`
SET `title` = REPLACE(`title`, 'Paddle', 'Polar'),
    `body`  = REPLACE(REPLACE(`body`, 'paddle.net', 'polar.sh'), 'Paddle', 'Polar')
WHERE `title` LIKE '%Paddle%' OR `body` LIKE '%Paddle%' OR `body` LIKE '%paddle.net%';

-- Paddle's buyer-terms and refund-policy links both go to Polar's Checkout Buyer Terms (Polar has no separate refund policy page; refunds are covered there).
UPDATE `pages`
SET `content` = REPLACE(REPLACE(REPLACE(REPLACE(`content`,
      'https://www.paddle.com/legal/buyer-terms', 'https://polar.sh/legal/checkout-buyer-terms'),
      'https://www.paddle.com/legal/refund-policy', 'https://polar.sh/legal/checkout-buyer-terms'),
      'paddle.net', 'polar.sh'),
      'Paddle', 'Polar')
WHERE `content` LIKE '%Paddle%' OR `content` LIKE '%paddle.net%' OR `content` LIKE '%paddle.com/legal/%';

UPDATE `settings`
SET `setting_value` = REPLACE(`setting_value`, 'Paddle', 'Polar')
WHERE `setting_value` LIKE '%Paddle%';
