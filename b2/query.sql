-- B2. Product sales report for November 2026 (MySQL 8 / MariaDB).
--
-- Rules:
--   * only orders with status 'paid', created from 1 to 30 November inclusive;
--   * all products, including those without sales (zeros);
--   * revenue = SUM(qty * price), number of orders that contain the product;
--   * sort by revenue DESC, then by name.
--
-- Notes:
--   * Half-open date range [2026-11-01, 2026-12-01): includes 2026-11-30 23:59:59, excludes
--     2026-12-01 00:00:00. BETWEEN '2026-11-01' AND '2026-11-30' would lose the last day after 00:00.
--   * The range is on the bare column (no DATE()/MONTH()), so an index on created_at can be used.
--   * Sales are aggregated first, in a derived table, then LEFT JOINed to products. Putting the order
--     filter into WHERE after a LEFT JOIN would silently drop the products without sales.
--   * qty * price is computed in 64-bit integers and SUM returns DECIMAL: no overflow, no float.
--
-- Run: docker compose exec -T db mysql -ubloom -pbloom --default-character-set=utf8mb4 --table b2_sales < b2/query.sql

SELECT
    p.id                         AS product_id,
    p.name                       AS product_name,
    COALESCE(s.sold_qty, 0)      AS sold_qty,
    COALESCE(s.revenue, 0)       AS revenue,
    COALESCE(s.orders_count, 0)  AS orders_count
FROM products AS p
LEFT JOIN (
    SELECT
        oi.product_id,
        SUM(oi.qty)                 AS sold_qty,
        SUM(oi.qty * oi.price)      AS revenue,
        COUNT(DISTINCT oi.order_id) AS orders_count
    FROM orders AS o
    JOIN order_items AS oi ON oi.order_id = o.id
    WHERE o.status = 'paid'
      AND o.created_at >= '2026-11-01 00:00:00'
      AND o.created_at <  '2026-12-01 00:00:00'
    GROUP BY oi.product_id
) AS s ON s.product_id = p.id
ORDER BY revenue DESC, product_name ASC;
