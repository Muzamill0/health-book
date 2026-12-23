-- Gumroad as a third payment gateway (next to Paddle and Polar).
-- In phpMyAdmin: select your database → Import → this file, after the 2026-12-11 files. Run it ONCE
-- (running the ALTER again fails with "Duplicate column"; the CREATE TABLE is safe to repeat).

-- 1. Orders paid through Gumroad: the Gumroad product the buyer was sent to, and the sale that paid it.
ALTER TABLE `orders`
  ADD COLUMN `gumroad_product_id` VARCHAR(100) DEFAULT NULL AFTER `polar_customer_id`,
  ADD COLUMN `gumroad_sale_id` VARCHAR(100) DEFAULT NULL AFTER `gumroad_product_id`,
  ADD INDEX `orders_gumroad_sale` (`gumroad_sale_id`);

-- 2. Gumroad products the site creates: one per name + price (Gumroad charges the product's own price),
--    so its checkout and receipt show the book title, the bundle name or the list of books.
CREATE TABLE IF NOT EXISTS `gumroad_products` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name_key` CHAR(64) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `price_minor` INT NOT NULL,
  `currency` VARCHAR(10) NOT NULL,
  `gumroad_product_id` VARCHAR(100) NOT NULL,
  `short_url` VARCHAR(255) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `gumroad_products_key` (`name_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
