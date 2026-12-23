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

---

## B4. Review of the AI-generated `OrderController::actionCreate`

Line numbers follow the task's images (lines 1–65). 12 serious problems, most dangerous first:

| # | Lines | Area | Problem |
|---|---|---|---|
| 1 | 22–24 | security | SQL injection through `promo` |
| 2 | 39–40, 43 | money / security | price and quantity are taken from the request |
| 3 | 15 | security | live SMS API key hard-coded in the source |
| 4 | 59–61 | security / money | the phone is glued into the SMS URL unencoded: anyone can send any SMS at our expense |
| 5 | 20 | security | the whole request, with phone and address, is written to the log |
| 6 | 26–57 | integrity | no transaction, and every `save()` result is ignored |
| 7 | 45–46 | integrity | stock is decremented by read-modify-write: overselling and lost updates |
| 8 | 32, 43, 50, 56 | money | money is calculated in `float` |
| 9 | 34, 38 | speed / integrity | one query per item (N+1); an unknown `product_id` crashes halfway through |
| 10 | 59–61 | speed / reliability | the SMS is sent synchronously inside the request, with no timeout |
| 11 | 17–63 | repeats | no protection against a repeated submit: double order, double stock decrement, double SMS |
| 12 | 22–24, 49–51 | money | the promo code is not checked (active, expiry, limit, percent) and is never marked as used |

The snippets below fit together. I assembled them into one action and checked it with `php -l` on PHP 8.3.

### 1. Lines 22–24: SQL injection

**Danger:** `promo` goes straight into the SQL text. With `' OR '1'='1`, the code returns any promo code. With `UNION SELECT …`, an attacker can read other tables, for example users and password hashes.

**Fix:** bind the value as a parameter (the query builder does this). The validity checks belong here too, see #12.

```php
$promo = (new \yii\db\Query())
    ->from('promo_code')
    ->where(['code' => $code])          // bound as a parameter, never concatenated
    ->one();
```

### 2. Lines 39–40, 43: price and quantity from the request

**Danger:**
- The client sends `"price": 1` and buys anything for 1 sum. The price is also saved into `order_item` as if it were real.
- `"qty": -5` gives a negative total and *increases* the stock.
- A missing or non-numeric field means a warning and garbage in the DB.

**Fix:** take the price only from the database, and validate all input, either with a form model or like this:

```php
$items = [];
foreach ((array) $request->post('items', []) as $item) {
    $productId = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $qty = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($productId === false || $qty === false) {
        throw new BadRequestHttpException('Invalid items');
    }
    $items[] = ['product_id' => $productId, 'qty' => $qty];
}
// ...
$price = (int) $product->price;   // from the DB, the client's "price" is ignored
```

Also validate `phone` (`/^\+998\d{9}$/`) and `address`.

### 3. Line 15: live API key in the code

**Danger:** the `sk_live_…` key is now in git and in every copy of the repository, including old commits. Anyone with read access can send SMS at our expense, and the key can't be rotated without a deploy.

**Fix:** revoke the key right away and issue a new one, because it should be treated as leaked. Then read it from the environment:

```php
// config/params.php
'sms' => ['apiKey' => getenv('SMS_API_KEY')],

// usage
$apiKey = Yii::$app->params['sms']['apiKey'];
```

### 4. Lines 59–61: unencoded phone in the SMS URL

**Danger:**
- `phone` comes from the user and is not encoded. A value like `+998901234567&text=Your card is blocked, call …` replaces the message text, so anyone can send **any text to any number** from the shop's name (phishing), at our expense.
- Even without that trick, an endpoint that sends an SMS to any number, with no rate limit, can be used for SMS bombing.
- The key in the query string also ends up in proxy and SMS-provider logs.

**Fix:** build the query with `http_build_query` (or send the key in a header if the provider supports it), validate the phone (#2), and add a rate limit for the endpoint.

```php
$url = 'https://sms.example.com/send?' . http_build_query([
    'key'   => Yii::$app->params['sms']['apiKey'],
    'phone' => $order->phone,                       // already validated
    'text'  => "Заказ №{$order->id} принят",
]);
```

### 5. Line 20: personal data in the log

**Danger:** `json_encode($data)` writes every customer's phone and address to the log, and any future card or comment fields too. Logs are read by many people, copied to monitoring systems and kept for a long time: this is a personal-data leak.

**Fix:** log only the technical facts, after the order is created:

```php
Yii::info(sprintf('Order created: id=%d items=%d total=%d', $order->id, count($items), $total), 'order');
```

### 6. Lines 26–57: no transaction, `save()` results ignored

**Danger:**
- If anything fails halfway (unknown product, DB error, validation), some rows are already written: an order without items, or with half the items, a total of `NULL`, and stock already decremented.
- `save()` returns `false` on validation errors, and the code doesn't check it. If the order isn't saved, `$order->id` is `null` and items are written with `order_id = NULL`.

**Fix:** one transaction around all the writes, and stop on the first failed save:

```php
$transaction = Yii::$app->db->beginTransaction();
try {
    if (!$order->save()) {
        throw new BadRequestHttpException('Invalid order data');
    }
    // ... items, stock, promo, total: each save() checked the same way
    $transaction->commit();
} catch (\Throwable $e) {
    $transaction->rollBack();
    throw $e;
}
```

### 7. Lines 45–46: stock decrement

**Danger:**
- Stock isn't checked at all, so it goes negative and the shop sells goods it doesn't have.
- `stock = stock - qty` is computed in PHP from a value read earlier. Two simultaneous orders both read `stock = 1`, both write `0`, and one sale is lost: the shop sells 2 items while the stock drops by only 1.

**Fix:** one atomic `UPDATE` with the check in `WHERE`, inside the transaction from #6, and look at how many rows changed:

```php
$updated = Product::updateAllCounters(
    ['stock' => -$item['qty']],                                        // SET stock = stock - :qty
    ['and', ['id' => $product->id], ['>=', 'stock', $item['qty']]]     // WHERE id = :id AND stock >= :qty
);
if ($updated === 0) {
    throw new ConflictHttpException("Not enough stock for product {$product->id}");  // -> rollback, 409
}
```

### 8. Lines 32, 43, 50, 56: money in float

**Danger:**
- `0.0`, `$promo['percent'] / 100` and `round($total, 2)` give binary rounding errors, like `114.99999999999999` from question A2. The stored total then differs from the sum of the items by a tiyin, and those mismatches show up in reports and reconciliations.
- `round(…, 2)` on sums makes no sense: amounts are whole numbers in sum or tiyin.

**Fix:** integers in the smallest unit everywhere, with an explicit rounding rule for the percentage:

```php
$total = 0;                                              // int
$total += $price * $item['qty'];                         // int * int
if ($promo) {
    $total -= intdiv($total * (int) $promo['percent'], 100);   // discount rounded down: an explicit business rule
}
$order->total = $total;                                  // BIGINT column, no round()
```

### 9. Lines 34, 38: N+1 and unknown product

**Danger:**
- `Product::findOne()` inside the loop means one query per item, plus a `save()` per product. An order with 50 items makes over 100 queries.
- If a `product_id` doesn't exist, `findOne` returns `null`, and line 38 crashes with an error after the order is already saved (see #6).

**Fix:** load all products with one query and check each one exists:

```php
$products = Product::find()
    ->where(['id' => array_column($items, 'product_id')])
    ->indexBy('id')
    ->all();

foreach ($items as $item) {
    $product = $products[$item['product_id']] ?? throw new BadRequestHttpException('Unknown product');
    // ...
}
```

### 10. Lines 59–61: synchronous SMS without a timeout

**Danger:**
- `file_get_contents` blocks the request until the SMS provider answers. The default timeout is 60 s. When the provider is slow, every checkout hangs and PHP-FPM workers run out (compare the logs in question C3).
- If the provider is down, there is a warning or exception *after* the order is created: the client gets an error and orders again (see #11).

**Fix:** send the SMS after the commit, in a queue job (yii2-queue), with a timeout and retries. The order response doesn't wait for it.

```php
$transaction->commit();
Yii::$app->queue->push(new SendOrderSmsJob(['orderId' => $order->id]));

// SendOrderSmsJob::execute(): URL from #4, plus
$context = stream_context_create(['http' => ['timeout' => 5]]);
if (@file_get_contents($url, false, $context) === false) {
    throw new \RuntimeException("SMS for order {$order->id} not sent");   // the queue retries the job
}
```

### 11. Lines 17–63: no protection against repeats

**Danger:** a double click, a mobile network retry, or a retry after the slow SMS (#10) creates **a second order**. Stock is decremented twice and two SMS are sent. The client sees two orders and may pay twice.

**Fix:**
- The frontend generates an `Idempotency-Key` (UUID) once per checkout and sends it with every attempt.
- `orders.idempotency_key` gets a UNIQUE index.
- A repeat returns the already created order.

```php
$key = (string) Yii::$app->request->headers->get('Idempotency-Key');
if ($existing = Order::findOne(['idempotency_key' => $key])) {
    return $this->asJson(['id' => $existing->id, 'total' => $existing->total]);   // repeat: same answer
}
$order->idempotency_key = $key;
// a parallel duplicate fails on the UNIQUE index -> catch IntegrityException, roll back,
// and return the order found by the same key
```

### 12. Lines 22–24, 49–51: promo code not validated

**Danger:**
- Any code found in the table is applied, even when it's disabled, expired or over its usage limit. A one-time code can be used without limit, because it's never marked as used.
- `percent = 100` makes the order free, and `percent > 100` makes the total negative.

**Fix** (the `promo_code` schema isn't shown, so the column names are assumed):
- Check the code is active, not expired and has a valid percent.
- Take a usage atomically, inside the transaction from #6.

```php
$promo = (new \yii\db\Query())
    ->from('promo_code')
    ->where(['code' => $code, 'is_active' => 1])
    ->andWhere(['>', 'expires_at', new \yii\db\Expression('NOW()')])
    ->andWhere(['between', 'percent', 1, 100])
    ->one();
if ($promo === false) {
    throw new BadRequestHttpException('Promo code is not valid');
}
$used = Yii::$app->db->createCommand(
    'UPDATE promo_code SET used_count = used_count + 1 WHERE id = :id AND used_count < usage_limit',
    [':id' => $promo['id']]
)->execute();
if ($used === 0) {
    throw new BadRequestHttpException('Promo code is no longer valid');
}
```

### Smaller issues

- **Lines 52–53:** the magic numbers `500000` and `25000` should be named constants or settings. The business also has to decide whether the threshold applies before or after the promo discount; the code silently applies it after.
- **Line 19:** there's no input structure check at all. A missing `promo` or `items` gives "Undefined array key" warnings; this is covered by the validation in #2.
- **Line 63:** `total` is returned as a float from `round()`. After #8 it's an integer.
