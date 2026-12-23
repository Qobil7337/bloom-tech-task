<?php
/**
 * B1 checks: every rule from the response table, the DB state after each call,
 * and simultaneous duplicate webhooks.
 *
 * Run (from the repo root):
 *   docker compose exec app php /app/b1/tests/webhook_check.php
 *
 * Uses the demo orders from `php yii seed` and resets them before each case.
 */

declare(strict_types=1);

const URL = 'http://localhost/payment/webhook';
const ORDER_TOTAL = 14999000; // B-000123

define('SECRET', getenv('DEMO_PAY_SECRET') ?: 'test-secret-123');
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_NAME')),
    getenv('DB_USER'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

// ---------------------------------------------------------------- helpers

function payload(array $override = [], ?string $secret = null): array
{
    $p = array_merge([
        'transaction_id' => 'T-10001',
        'order_number' => 'B-000123',
        'amount' => ORDER_TOTAL,
        'status' => 'paid',
    ], $override);
    if (!array_key_exists('sign', $override)) {
        $p['sign'] = hash_hmac('sha256', "{$p['transaction_id']}|{$p['order_number']}|{$p['amount']}|{$p['status']}", $secret ?? SECRET);
    }
    return $p;
}

function request(string $body, string $method = 'POST'): array
{
    $ch = curl_init(URL);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_POSTFIELDS => $method === 'POST' ? $body : null,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $response = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, json_decode((string) $response, true)];
}

/** Sends all bodies at the same moment, returns [[code, json], ...]. */
function parallel(array $bodies): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($bodies as $body) {
        $ch = curl_init(URL);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh);
        }
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $ch) {
        $results[] = [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string) curl_multi_getcontent($ch), true)];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $results;
}

function reset_db(): void
{
    exec('php /app/backend/yii seed/reset --interactive=0 2>&1', $out, $code);
    if ($code !== 0) {
        fwrite(STDERR, "seed/reset failed:\n" . implode("\n", $out) . "\n");
        exit(2);
    }
}

/** Order statuses + all recorded operations: compared before/after to prove "nothing changed". */
function db_state(): array
{
    global $pdo;
    return [
        'orders' => $pdo->query("SELECT number, status, paid_at FROM orders WHERE number LIKE 'B-0001%' ORDER BY number")->fetchAll(),
        'transactions' => $pdo->query('SELECT order_id, provider, external_id, amount_tiyin, status FROM payment_transaction ORDER BY id')->fetchAll(),
    ];
}

function order(string $number): array
{
    global $pdo;
    $st = $pdo->prepare('SELECT status, paid_at FROM orders WHERE number = ?');
    $st->execute([$number]);
    return $st->fetch();
}

function tx_count(): int
{
    global $pdo;
    return (int) $pdo->query('SELECT COUNT(*) FROM payment_transaction')->fetchColumn();
}

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $ok || $details === '' ? '' : "\n      {$details}");
}

/** A request that must answer $expectedCode and leave the database untouched. */
function expect_no_change(string $name, string $body, int $expectedCode, string $method = 'POST'): void
{
    reset_db();
    $before = db_state();
    [$code, $json] = request($body, $method);
    $after = db_state();
    check(
        "{$name} -> {$expectedCode}, DB unchanged",
        $code === $expectedCode && $before === $after,
        "got {$code} " . json_encode($json) . ($before === $after ? '' : ', DB CHANGED')
    );
}

$json = fn(array $p): string => json_encode($p);

// ---------------------------------------------------------------- 400

expect_no_change('not JSON', 'not a json', 400);
expect_no_change('JSON array instead of object', '[1,2,3]', 400);
$noSign = payload();
unset($noSign['sign']);
expect_no_change('missing field "sign"', $json($noSign), 400);
expect_no_change('amount is float', str_replace('"amount":14999000', '"amount":14999000.0', $json(payload())), 400);
expect_no_change('amount is string', $json(array_merge(payload(), ['amount' => '14999000'])), 400);
expect_no_change('newline in transaction_id (log injection)', $json(payload(['transaction_id' => "T-1\nFAKE LOG LINE"])), 400);

// ---------------------------------------------------------------- 403 / 405

expect_no_change('wrong signature', $json(payload(['sign' => str_repeat('a', 64)])), 403);
expect_no_change('signed with another secret', $json(payload([], 'wrong-secret')), 403);
expect_no_change('amount changed after signing', $json(array_merge(payload(), ['amount' => 100])), 403);
expect_no_change('GET instead of POST', '', 405, 'GET');

// ---------------------------------------------------------------- 404 / 422 / 409 / ignored status

expect_no_change('unknown order', $json(payload(['order_number' => 'B-999999'])), 404);
expect_no_change('amount != order total', $json(payload(['amount' => ORDER_TOTAL - 1])), 422);
expect_no_change('order already paid (B-000124)', $json(payload(['order_number' => 'B-000124', 'amount' => 5000000])), 409);
expect_no_change('order canceled (B-000125)', $json(payload(['order_number' => 'B-000125', 'amount' => 2500000])), 409);
expect_no_change('status "failed" is ignored', $json(payload(['status' => 'failed'])), 200);

// ---------------------------------------------------------------- happy path + repeats

reset_db();
[$code, $body] = request($json(payload()));
$o = order('B-000123');
check(
    'example webhook -> 200 {"ok":true}, order paid, paid_at set, 1 operation',
    $code === 200 && $body === ['ok' => true] && $o['status'] === 'paid' && $o['paid_at'] !== null && tx_count() === 1,
    "got {$code} " . json_encode($body) . ' order=' . json_encode($o) . ' tx=' . tx_count()
);

$before = db_state();
[$code, $body] = request($json(payload()));
check(
    'same webhook again -> 200 {"ok":true,"duplicate":true}, DB unchanged',
    $code === 200 && $body === ['ok' => true, 'duplicate' => true] && db_state() === $before,
    "got {$code} " . json_encode($body)
);

[$code, $body] = request($json(payload(['transaction_id' => 'T-10002'])));
check(
    'another operation for the already paid order -> 409, DB unchanged',
    $code === 409 && db_state() === $before,
    "got {$code} " . json_encode($body)
);

[$code, $body] = request($json(payload(['order_number' => 'B-000124', 'amount' => 5000000])));
check(
    'same transaction_id reused for another order -> 409, DB unchanged',
    $code === 409 && db_state() === $before,
    "got {$code} " . json_encode($body)
);

// ---------------------------------------------------------------- concurrency

reset_db();
$results = parallel(array_fill(0, 10, $json(payload())));
$ok = count(array_filter($results, fn($r) => $r[0] === 200 && $r[1] === ['ok' => true]));
$dup = count(array_filter($results, fn($r) => $r[0] === 200 && $r[1] === ['ok' => true, 'duplicate' => true]));
check(
    '10 identical webhooks at the same time -> 1 ok + 9 duplicate, 1 operation, order paid',
    $ok === 1 && $dup === 9 && tx_count() === 1 && order('B-000123')['status'] === 'paid',
    "ok={$ok} duplicate={$dup} tx=" . tx_count() . ' codes=' . json_encode(array_column($results, 0))
);

reset_db();
$results = parallel([$json(payload(['transaction_id' => 'T-A'])), $json(payload(['transaction_id' => 'T-B']))]);
$codes = array_column($results, 0);
sort($codes);
check(
    '2 different operations for one order at the same time -> one 200, one 409, 1 operation',
    $codes === [200, 409] && tx_count() === 1,
    'codes=' . json_encode($codes) . ' tx=' . tx_count()
);

reset_db();

printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
