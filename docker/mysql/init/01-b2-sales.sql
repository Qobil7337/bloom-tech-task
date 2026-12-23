-- Separate database for task B2 (SQL report). Its `orders` table differs from the
-- one used by B1, so it lives in its own schema: b2_sales.
-- Schema and data are copied verbatim from the task.
-- Runs only on the first start of an empty MySQL volume.

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS b2_sales CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON b2_sales.* TO 'bloom'@'%';
FLUSH PRIVILEGES;

USE b2_sales;

CREATE TABLE products (
  id   INT UNSIGNED NOT NULL PRIMARY KEY,
  name VARCHAR(100) NOT NULL
);

CREATE TABLE orders (
  id         INT UNSIGNED NOT NULL PRIMARY KEY,
  store_id   INT UNSIGNED NOT NULL,
  status     VARCHAR(16)  NOT NULL,   -- new | paid | canceled
  created_at DATETIME     NOT NULL
);

CREATE TABLE order_items (
  id         INT UNSIGNED NOT NULL PRIMARY KEY,
  order_id   INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  qty        INT UNSIGNED NOT NULL,
  price      INT UNSIGNED NOT NULL    -- цена за штуку на момент продажи, в сумах
);

INSERT INTO products (id, name) VALUES
  (1, 'Шампунь 250 мл'),
  (2, 'Крем для рук 50 мл'),
  (3, 'Тушь для ресниц'),
  (4, 'Маска для лица');

INSERT INTO orders (id, store_id, status, created_at) VALUES
  (101, 1, 'paid',     '2026-11-03 10:15:00'),
  (102, 1, 'paid',     '2026-11-15 18:40:00'),
  (103, 2, 'canceled', '2026-11-20 12:00:00'),
  (104, 2, 'paid',     '2026-11-30 23:59:59'),
  (105, 1, 'paid',     '2026-12-01 00:00:00'),
  (106, 2, 'new',      '2026-11-25 09:30:00'),
  (107, 2, 'paid',     '2026-10-31 21:10:00');

INSERT INTO order_items (id, order_id, product_id, qty, price) VALUES
  (1,  101, 1, 2,  45000),
  (2,  101, 2, 1,  30000),
  (3,  102, 1, 1,  45000),
  (4,  102, 3, 1, 120000),
  (5,  103, 3, 5, 120000),
  (6,  104, 2, 3,  28000),
  (7,  104, 1, 1,  45000),
  (8,  105, 4, 2,  60000),
  (9,  106, 4, 1,  60000),
  (10, 107, 3, 1, 120000);
