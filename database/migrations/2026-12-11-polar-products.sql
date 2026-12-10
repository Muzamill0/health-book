-- Polar products named after what is bought, so Polar's payment page and receipt show the book title
-- (or the bundle name / list of books) instead of one fixed product name.
-- The site creates a private Polar product the first time a name is used and remembers it here.
-- In phpMyAdmin: select your database → Import → this file (after 2026-12-11-polar.sql). Safe to run more than once.
CREATE TABLE IF NOT EXISTS `polar_products` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name_key` CHAR(64) NOT NULL,
  `environment` VARCHAR(20) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `polar_product_id` VARCHAR(100) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `polar_products_key` (`name_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The single store-wide product ID from Admin → Payments is no longer used.
DELETE FROM `settings` WHERE `setting_key` = 'polar_product_id';
