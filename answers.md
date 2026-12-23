# Answers: Part B

How to run everything: see [README.md](README.md) (`docker compose up -d --build`, then http://localhost:8080).

---

## B1. Demo Pay payment webhook (Yii2)

Done on **Yii2** (PHP 8.3, MySQL 8.4).

| File | What |
|---|---|
| [b1/migrations/m261223_100000_create_payment_transaction_table.php](b1/migrations/m261223_100000_create_payment_transaction_table.php) | migration for `payment_transaction` (reversible) |
| [b1/controllers/PaymentController.php](b1/controllers/PaymentController.php) | `actionWebhook`, `POST /payment/webhook` |
| [b1/tests/webhook_check.php](b1/tests/webhook_check.php) | automated checks (21 cases, including parallel duplicates) |

The app picks these files up through the `@b1` alias, `controllerMap` and `migrationPath` in `backend/config`.

### Table `payment_transaction`

| Column | Type | Why |
|---|---|---|
| `id` | BIGINT UNSIGNED PK | |
| `order_id` | BIGINT UNSIGNED, FK → `orders.id` (RESTRICT) | same type as `orders.id`; an order with payments can't be deleted silently |
| `provider` | VARCHAR(32) | `demo_pay`; the table works for any payment system |
| `external_id` | VARCHAR(64) ASCII, binary collation | operation number in the payment system (`transaction_id`), compared exactly |
| `amount_tiyin` | BIGINT | money as an integer in tiyin, same as `orders.total_tiyin` |
| `status` | VARCHAR(16) | status reported by the payment system |
| `created_at` | DATETIME, default `CURRENT_TIMESTAMP` | when we recorded it |

Indexes:
- `UNIQUE (provider, external_id)` makes it physically impossible to store one operation twice.
- `KEY (order_id)` serves the FK and the "payments of an order" lookup.

### How the handler works

Steps, in order:

1. **Body.** It must be a JSON object. `transaction_id`, `order_number` and `status` must be non-empty visible-ASCII strings no longer than their columns. `amount` must be a positive **int**: `14999000.0` or `"14999000"` are rejected, with no float anywhere. `sign` must be 64 hex characters. Anything else gets **400**.
2. **Signature.** It is HMAC-SHA256 of `transaction_id|order_number|amount|status`, compared with `hash_equals` (constant time). A mismatch gets **403**.
   - The secret comes from `Yii::$app->params['demoPay']['secret']`, which is the `DEMO_PAY_SECRET` env variable, never code. If it isn't set, the handler answers 500 and accepts nothing.
   - `|` is not allowed inside fields, so two different messages can't produce the same signed string.
3. **`status != paid`** gets **200** and nothing changes. It is still answered only after the signature check.
4. **One DB transaction** (READ COMMITTED):
   - `SELECT … FROM orders WHERE number = ? FOR UPDATE` locks the order. Concurrent webhooks for the same order wait here. No order: **404**.
   - Look up the operation by `(provider, transaction_id)`. Because we already hold the lock, we see what a parallel request has just committed. If it exists with the same order and amount: **200 `{"ok":true,"duplicate":true}`**. The same `transaction_id` with different data: **409**.
     This check comes before 422/409 on purpose: after the first successful call the order is already `paid`, and a repeat must still get 200 duplicate, not 409.
   - The amount must equal `orders.total_tiyin`, compared as integers. Otherwise: **422**.
   - The order must still be `new`. Already `paid` by another operation, or `canceled`: **409**.
   - Insert into `payment_transaction` and run `UPDATE orders SET status='paid', paid_at=NOW() WHERE id=? AND status='new'`, then commit: **200 `{"ok":true}`**. Every error case rolls back, so nothing changes.
5. **Safety net.** If a duplicate-key error (1062) still happens on the insert, everything is rolled back and the answer is the same as for a repeat.

Why this is enough for simultaneous identical webhooks:
- The row lock puts them in a queue: the first one pays, the rest see its operation and answer `duplicate`.
- The unique index guarantees there is never a second row, even if the lock logic were ever broken.
- READ COMMITTED makes the read after the lock see fresh data. It also avoids the gap locks that cause deadlocks under REPEATABLE READ when parallel inserts hit the unique index.

**Logs.** The log records only `transaction_id`, `order_number` and the result. It never contains the body, the signature, the secret or personal data. Log targets use `logVars => []`, so `$_POST` and `$_SERVER` are not dumped either. Fields are restricted to visible ASCII, so a newline can't forge log lines.

### Checks

**Automated (all 21 pass):**

```bash
docker compose exec app php /app/b1/tests/webhook_check.php
```

It resets the demo orders before each case, compares the DB state before and after every call, and sends parallel requests with `curl_multi`. Output:

```
PASS  not JSON -> 400, DB unchanged
PASS  JSON array instead of object -> 400, DB unchanged
PASS  missing field "sign" -> 400, DB unchanged
PASS  amount is float -> 400, DB unchanged
PASS  amount is string -> 400, DB unchanged
PASS  newline in transaction_id (log injection) -> 400, DB unchanged
PASS  wrong signature -> 403, DB unchanged
PASS  signed with another secret -> 403, DB unchanged
PASS  amount changed after signing -> 403, DB unchanged
PASS  GET instead of POST -> 405, DB unchanged
PASS  unknown order -> 404, DB unchanged
PASS  amount != order total -> 422, DB unchanged
PASS  order already paid (B-000124) -> 409, DB unchanged
PASS  order canceled (B-000125) -> 409, DB unchanged
PASS  status "failed" is ignored -> 200, DB unchanged
PASS  example webhook -> 200 {"ok":true}, order paid, paid_at set, 1 operation
PASS  same webhook again -> 200 {"ok":true,"duplicate":true}, DB unchanged
PASS  another operation for the already paid order -> 409, DB unchanged
PASS  same transaction_id reused for another order -> 409, DB unchanged
PASS  10 identical webhooks at the same time -> 1 ok + 9 duplicate, 1 operation, order paid
PASS  2 different operations for one order at the same time -> one 200, one 409, 1 operation

21 passed, 0 failed
```

**Main cases by hand with curl.** Demo orders come from `php yii seed`. Reset them with `docker compose exec app php yii seed/reset`.

```bash
URL=http://localhost:8080/payment/webhook

# 1. Example from the task -> 200 {"ok":true}; B-000123 becomes paid, paid_at is set
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001","order_number":"B-000123","amount":14999000,"status":"paid","sign":"4019cedb72b45f746aa0d208c1bafd6ebc381e6ae54514a8bc455eaf924860f5"}'

# 2. Same request again -> 200 {"ok":true,"duplicate":true}; no new row, nothing changes
#    (same command as 1)

# 3. Simultaneous duplicates -> exactly one {"ok":true}, the rest duplicate; one row in payment_transaction
#    (after seed/reset)
for i in 1 2 3 4 5; do curl -s -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001","order_number":"B-000123","amount":14999000,"status":"paid","sign":"4019cedb72b45f746aa0d208c1bafd6ebc381e6ae54514a8bc455eaf924860f5"}' & done; wait; echo

# 4. Wrong signature (amount changed, old sign) -> 403
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001","order_number":"B-000123","amount":100,"status":"paid","sign":"4019cedb72b45f746aa0d208c1bafd6ebc381e6ae54514a8bc455eaf924860f5"}'

# 5. Broken body -> 400
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001"'

# 6. Unknown order -> 404
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001","order_number":"B-999999","amount":14999000,"status":"paid","sign":"a2da666c4f153397b45eee2a60fda9df10dc2e22faee0dfa5507fb85994b9411"}'

# 7. Amount does not match the order (correctly signed) -> 422
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10001","order_number":"B-000123","amount":100,"status":"paid","sign":"4c96c8c2b3b7ed4cdaa737c5783a68086f2a4d41b831a51cfbc98a4a75ec3fef"}'

# 8. Order already paid by another operation -> 409
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10002","order_number":"B-000124","amount":5000000,"status":"paid","sign":"03125c9978d484701ef30f07609d3781eeb6a82e3274a1251afc9132632d1bb4"}'

# 9. Status other than paid -> 200, nothing changes
curl -i -X POST $URL -H 'Content-Type: application/json' -d '{"transaction_id":"T-10003","order_number":"B-000123","amount":14999000,"status":"failed","sign":"4e967c0571830e60139da17c4e0661ed82c7c5067d39385092b322b1bb8597a8"}'

# DB state after the calls
docker compose exec db mysql -ubloom -pbloom bloom -e "SELECT number,status,paid_at FROM orders; SELECT * FROM payment_transaction;"
```

To compute a signature for your own body: `printf '%s' 'T-10001|B-000123|14999000|paid' | openssl dgst -sha256 -hmac test-secret-123`

---

## B2. SQL: sales report and indexes

| File | What |
|---|---|
| [b2/query.sql](b2/query.sql) | the report query |
| [b2/explain_bench.sql](b2/explain_bench.sql) | EXPLAIN before/after indexes on 1M orders / 4M items (reproducible) |

The task's schema and data are loaded automatically into the `b2_sales` database (see [docker/mysql/init/01-b2-sales.sql](docker/mysql/init/01-b2-sales.sql)).

### 1. Query

```sql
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
```

Key points:
- **Half-open range `[2026-11-01, 2026-12-01)`.** It includes order 104 (`2026-11-30 23:59:59`) and excludes order 105 (`2026-12-01 00:00:00`). `BETWEEN '2026-11-01' AND '2026-11-30'` would lose order 104: it means `<= 2026-11-30 00:00:00`.
- **All products, including those with no sales.** Sales are aggregated in a derived table first, then `products LEFT JOIN` that table, and `COALESCE` turns the missing values into 0.
  The classic mistake is `products LEFT JOIN order_items LEFT JOIN orders ... WHERE o.status = 'paid'`. The `WHERE` turns the LEFT JOIN into an inner join, and the products with no sales disappear. If the filter moves into the `ON` clause instead, items from unpaid orders get counted.
- **`COUNT(DISTINCT oi.order_id)`.** One product can appear in one order in several rows, so a plain count could overcount orders.
- **No float anywhere.** `qty * price` is integer arithmetic (64-bit), and `SUM` returns `DECIMAL`.

### 2. Result on the task data

```
+------------+--------------------+----------+---------+--------------+
| product_id | product_name       | sold_qty | revenue | orders_count |
+------------+--------------------+----------+---------+--------------+
|          1 | Шампунь 250 мл     |        4 |  180000 |            3 |
|          3 | Тушь для ресниц    |        1 |  120000 |            1 |
|          2 | Крем для рук 50 мл |        4 |  114000 |            2 |
|          4 | Маска для лица     |        0 |       0 |            0 |
+------------+--------------------+----------+---------+--------------+
```

Checked by hand:
- **Counted:** paid November orders 101, 102 and 104.
- **Not counted:** 103 (canceled), 105 (paid but created 1 December), 106 (new) and 107 (October).
- **Shampoo:** 2×45 000 (101) + 1×45 000 (102) + 1×45 000 (104) = 180 000, 4 units, 3 orders.
- **Hand cream:** 1×30 000 (101) + 3×28 000 (104) = 114 000. The price differs between orders, which is why the price stored in `order_items` is used, not a current price.
- **Mascara:** 1×120 000 (102). Order 103 (5 units) is canceled, and 107 is October.
- **Face mask:** only in orders 105 (December) and 106 (new), so all zeros.

Run: `docker compose exec -T db mysql -ubloom -pbloom --default-character-set=utf8mb4 --table b2_sales < b2/query.sql`

### 3. Indexes for 5M orders / 20M order_items

```sql
CREATE INDEX idx_orders_status_created     ON orders      (status, created_at);
CREATE INDEX idx_order_items_order_product ON order_items (order_id, product_id, qty, price);
```

**`orders (status, created_at)`**
- The equality column (`status = 'paid'`) comes first and the range column (`created_at`) second. With that order MySQL reads one contiguous slice of the index: just the paid orders of November.
- The reverse order `(created_at, status)` would read every November order and filter `status` row by row.
- InnoDB appends the primary key `id` to every secondary index, so the index already contains `o.id` for the join. That makes it **covering**: the table itself is never read.

**`order_items (order_id, product_id, qty, price)`**
- The `order_id` prefix is what is missing now. Without it, MySQL can't find an order's items and has to scan the whole 20M-row table.
- `product_id, qty, price` are added so it is also **covering**. The items are read from the index only, with no jump into the clustered index for each of the ~millions of rows.
- If index size matters more than speed, `(order_id)` alone is the minimum.
- `products` needs nothing: its primary key is enough, and it is a small table read in full.

**EXPLAIN before → after.** I measured both instead of guessing. [b2/explain_bench.sql](b2/explain_bench.sql) builds 1M orders over 2 years (~80% paid) and 4M items, which is 1/5 of the given size.

Before (primary keys only):
```
| table      | type   | key         | rows    | Extra                           |
| p          | ALL    | NULL        |    1000 | Using temporary; Using filesort |
| <derived2> | ref    | <auto_key0> |     199 |                                 |
| oi         | ALL    | NULL        | 3990155 | Using filesort                  |
| o          | eq_ref | PRIMARY     |       1 | Using where   (filtered 5.00)   |
```
- **`order_items`:** full scan of **all** items (`type = ALL`, `key = NULL`, `rows ≈ 4M`).
- **`orders`:** found by `PRIMARY` **4 million times**, once per item. Only ~3% of those lookups survive the `status` and date filter.
- **Time (EXPLAIN ANALYZE):** **~77 s**. At 20M items it would be around 5× longer.

After:
```
| table      | type  | key                           | key_len | rows  | Extra                                   |
| p          | ALL   | NULL                          |         |  1000 | Using temporary; Using filesort         |
| <derived2> | ref   | <auto_key0>                   |         |   245 |                                         |
| o          | range | idx_orders_status_created     | 71      | 61502 | Using where; Using index; Using temp... |
| oi         | ref   | idx_order_items_order_product | 4       |     3 | Using index                             |
```
- **The join order flipped.** MySQL now starts from `orders` with `type = range` over the new index: only the paid November orders (estimated 61 502, actually 32 877).
- **`key_len = 71`.** That is `status` (16×4+2 = 66) + `created_at` (5): both columns are used.
- **`order_items`:** `type = ref`, ~4 rows per order, `Using index` (covering).
- **Time:** **~0.19 s**, about 400× faster. The work now grows with the number of orders in the month, not with the size of the whole table.
- **What doesn't change:** `products` stays `ALL` (1 000 rows), and `Using temporary; Using filesort` on the final sort remains. That one is unavoidable, since revenue is computed. It sorts only as many rows as there are products, so it costs nothing.

### 4. Why not `WHERE MONTH(o.created_at) = 11`

1. **It ignores the year.** It counts November of every year. On the benchmark data it returned **65 754** paid orders instead of **32 877**: November 2025 was added to the "November 2026" report. Adding `AND YEAR(created_at) = 2026` fixes the logic but not reason 2.
2. **It kills the index on `created_at`.** A function applied to a column hides the column's values from the index, so MySQL can't do a range scan. It has to compute `MONTH()` for every row.
   Measured with the same index: `type = ref`, `key_len = 66` (only `status` is used, `created_at` isn't), and `rows ≈ 392 000`, that is all paid orders of all time. The half-open range reads ~61 000 (estimate) / 32 877 (actual).

The rule: compare the bare column with a range, `created_at >= :from AND created_at < :to`. The same applies to `DATE(created_at) = ...` and `YEAR(created_at) = ...`.

---

## B3. ProductCard.vue (Vue 3 + Tailwind)

The deliverable is the single file [b3/ProductCard.vue](b3/ProductCard.vue): `<script setup>`, Tailwind classes only, no `<style>`.
Everything else in `b3/` only exists to check it:
- [b3/tests/ProductCard.test.js](b3/tests/ProductCard.test.js) holds the tests.
- `b3/demo/` is a demo page.
- `package.json` and `vite.config.js` run them.

How each requirement is met:

| # | Requirement | How |
|---|---|---|
| 1 | Image, brand, name | `<img :alt="product.name">`, brand above the name |
| 2 | Volume buttons, selected highlighted, `stock = 0` not selectable and visible | Real `<button>`s with `aria-pressed`. Out of stock: `disabled`, dashed grey border, crossed-out text, tooltip "Нет в наличии". `select()` also ignores unavailable variants |
| 3 | On open: first volume in stock; new product: choose again | `watch(() => product.id, …, { immediate: true })` picks the first variant with `stock > 0`. The `selected` computed also falls back to the first available variant if the chosen one sells out after a data refresh |
| 4 | `45 000 сум`, old price crossed out, discount rounded | The formatter adds non-breaking spaces by hand (not `Intl`), so SSR and the browser render the same string. `<s>` holds the old price, shown only if `oldPrice > price`. Discount = `Math.round((old − price) / old × 100)`: 100 мл → `−13%` |
| 5 | "В корзину" emits `add-to-cart` `{ productId, variantId, qty: 1 }`; nothing in stock means disabled, "Нет в наличии" | `emit('add-to-cart', …)` for the selected variant. With no variant in stock, `selected` is `null`: the button is `disabled` with that text, and the price of the first variant is still shown |
| 6 | Full width on phone, ≤ ~380 px on large screens | `w-full sm:max-w-[380px]` |
| – | `product` is never modified | The selection lives in a local `ref`. A test mounts the card with a deep-frozen product |

**Checks.** `docker compose run --rm b3 sh -c "npm ci && npm test"` runs **14 tests, all passing**. They cover every point above, using the example product from the task.
- To make sure the tests really catch mistakes, I broke the component on purpose three ways. Each broken version made tests fail:
  - selecting the first variant regardless of stock: 3 tests failed
  - `Math.floor` instead of `Math.round` for the discount: 1 test failed
  - not choosing again when the product changes: 1 test failed
- The demo page (`docker compose --profile b3 up -d b3`, http://localhost:5173) switches between 3 products and logs the `add-to-cart` events. One product has the first volume out of stock, one has everything out of stock. I checked the layout at 320 px, 390 px and 1280 px widths.
