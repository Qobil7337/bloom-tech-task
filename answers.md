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
