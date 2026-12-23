-- B2, part 3: EXPLAIN before/after indexes on a large synthetic dataset.
-- 1 000 000 orders (2 years, ~80% paid) and 4 000 000 order_items, 1 000 products:
-- a 1/5 scale model of "5M orders / 20M order_items". Separate database b2_bench.
--
-- Run (needs root because it creates a database; takes ~1-2 minutes):
--   docker compose exec -T db mysql -uroot -proot --table < b2/explain_bench.sql

DROP DATABASE IF EXISTS b2_bench;
CREATE DATABASE b2_bench CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE b2_bench;

-- Same tables as in the task (no extra indexes).
CREATE TABLE products LIKE b2_sales.products;
CREATE TABLE orders LIKE b2_sales.orders;
CREATE TABLE order_items LIKE b2_sales.order_items;

CREATE TABLE digits (n INT PRIMARY KEY);
INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9);

INSERT INTO products (id, name)
SELECT n + 1, CONCAT('Product ', n + 1)
FROM (SELECT a.n + b.n * 10 + c.n * 100 AS n FROM digits a, digits b, digits c) x;

-- Orders spread evenly from 2025-01-01 to 2026-12-31 (ids grow with time, as in real life).
INSERT INTO orders (id, store_id, status, created_at)
SELECT
    n + 1,
    1 + n % 20,
    CASE WHEN n % 10 < 8 THEN 'paid' WHEN n % 10 = 8 THEN 'new' ELSE 'canceled' END,
    '2025-01-01' + INTERVAL FLOOR(n * 63072000 / 1000000) SECOND
FROM (
    SELECT a.n + b.n * 10 + c.n * 100 + d.n * 1000 + e.n * 10000 + f.n * 100000 AS n
    FROM digits a, digits b, digits c, digits d, digits e, digits f
) x;

-- 4 items per order.
INSERT INTO order_items (id, order_id, product_id, qty, price)
SELECT
    (o.id - 1) * 4 + k.n + 1,
    o.id,
    1 + (o.id * 7 + k.n * 13) % 1000,
    1 + k.n % 3,
    10000 + ((o.id + k.n) % 50) * 1000
FROM orders o
JOIN (SELECT n FROM digits WHERE n < 4) k;

ANALYZE TABLE products, orders, order_items;

SELECT
    (SELECT COUNT(*) FROM orders) AS orders,
    (SELECT COUNT(*) FROM order_items) AS order_items,
    (SELECT COUNT(*) FROM orders WHERE status = 'paid'
       AND created_at >= '2026-11-01' AND created_at < '2026-12-01') AS paid_in_november;

-- ===================================================================== BEFORE

SELECT '----- BEFORE: no indexes except primary keys -----' AS step;

EXPLAIN
SELECT p.id, p.name, COALESCE(s.sold_qty, 0) AS sold_qty, COALESCE(s.revenue, 0) AS revenue,
       COALESCE(s.orders_count, 0) AS orders_count
FROM products AS p
LEFT JOIN (
    SELECT oi.product_id, SUM(oi.qty) AS sold_qty, SUM(oi.qty * oi.price) AS revenue,
           COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders AS o
    JOIN order_items AS oi ON oi.order_id = o.id
    WHERE o.status = 'paid' AND o.created_at >= '2026-11-01' AND o.created_at < '2026-12-01'
    GROUP BY oi.product_id
) AS s ON s.product_id = p.id
ORDER BY revenue DESC, p.name;

EXPLAIN ANALYZE
SELECT p.id, p.name, COALESCE(s.sold_qty, 0) AS sold_qty, COALESCE(s.revenue, 0) AS revenue,
       COALESCE(s.orders_count, 0) AS orders_count
FROM products AS p
LEFT JOIN (
    SELECT oi.product_id, SUM(oi.qty) AS sold_qty, SUM(oi.qty * oi.price) AS revenue,
           COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders AS o
    JOIN order_items AS oi ON oi.order_id = o.id
    WHERE o.status = 'paid' AND o.created_at >= '2026-11-01' AND o.created_at < '2026-12-01'
    GROUP BY oi.product_id
) AS s ON s.product_id = p.id
ORDER BY revenue DESC, p.name;

-- ===================================================================== INDEXES

-- orders: equality column first, range column second. InnoDB appends the PK (id) to every
-- secondary index, so (status, created_at) already gives the id needed for the join: covering.
CREATE INDEX idx_orders_status_created ON orders (status, created_at);

-- order_items: lookup by order_id; product_id, qty, price added so the 20M-row table is read
-- from the index only (no lookup into the clustered index for every item).
CREATE INDEX idx_order_items_order_product ON order_items (order_id, product_id, qty, price);

ANALYZE TABLE orders, order_items;

-- ===================================================================== AFTER

SELECT '----- AFTER: idx_orders_status_created + idx_order_items_order_product -----' AS step;

EXPLAIN
SELECT p.id, p.name, COALESCE(s.sold_qty, 0) AS sold_qty, COALESCE(s.revenue, 0) AS revenue,
       COALESCE(s.orders_count, 0) AS orders_count
FROM products AS p
LEFT JOIN (
    SELECT oi.product_id, SUM(oi.qty) AS sold_qty, SUM(oi.qty * oi.price) AS revenue,
           COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders AS o
    JOIN order_items AS oi ON oi.order_id = o.id
    WHERE o.status = 'paid' AND o.created_at >= '2026-11-01' AND o.created_at < '2026-12-01'
    GROUP BY oi.product_id
) AS s ON s.product_id = p.id
ORDER BY revenue DESC, p.name;

EXPLAIN ANALYZE
SELECT p.id, p.name, COALESCE(s.sold_qty, 0) AS sold_qty, COALESCE(s.revenue, 0) AS revenue,
       COALESCE(s.orders_count, 0) AS orders_count
FROM products AS p
LEFT JOIN (
    SELECT oi.product_id, SUM(oi.qty) AS sold_qty, SUM(oi.qty * oi.price) AS revenue,
           COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders AS o
    JOIN order_items AS oi ON oi.order_id = o.id
    WHERE o.status = 'paid' AND o.created_at >= '2026-11-01' AND o.created_at < '2026-12-01'
    GROUP BY oi.product_id
) AS s ON s.product_id = p.id
ORDER BY revenue DESC, p.name;

-- ===================================================================== MONTH() for comparison

SELECT '----- MONTH(created_at) = 11 with the same indexes -----' AS step;

EXPLAIN
SELECT COUNT(*) FROM orders AS o
WHERE o.status = 'paid' AND MONTH(o.created_at) = 11;

SELECT
    (SELECT COUNT(*) FROM orders WHERE status = 'paid' AND MONTH(created_at) = 11) AS month_11_any_year,
    (SELECT COUNT(*) FROM orders WHERE status = 'paid'
       AND created_at >= '2026-11-01' AND created_at < '2026-12-01') AS november_2026_only;

DROP TABLE digits;
