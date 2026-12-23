<?php

namespace b1\controllers;

use Yii;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\db\Transaction;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/**
 * B1: Demo Pay webhook, POST /payment/webhook.
 *
 * Response rules (from the task):
 *   400  body is not JSON or required fields are missing / invalid
 *   403  signature is wrong
 *   404  order with this number not found
 *   422  amount differs from the order total
 *   409  order already paid by another operation, or canceled
 *   200  {"ok":true}                   operation recorded, order -> paid, paid_at set
 *   200  {"ok":true,"duplicate":true}  repeat of an already processed operation
 *   200  status is not "paid"          nothing changes (other statuses are out of scope)
 * Only the "all correct" case changes the database.
 *
 * Protection against repeats, including simultaneous identical requests:
 *   1) the order row is locked (SELECT ... FOR UPDATE) for the whole transaction,
 *      so requests for the same order are processed one after another;
 *   2) the operation is looked up only after the lock is taken (READ COMMITTED sees
 *      what the previous request committed), and a repeat answers "duplicate";
 *   3) UNIQUE (provider, external_id) in payment_transaction is the last line of defence.
 * Recording the operation and changing the order status happen in one transaction:
 * both are committed or neither.
 */
class PaymentController extends Controller
{
    private const PROVIDER = 'demo_pay';
    private const LOG = 'payment';
    private const MYSQL_DUPLICATE_KEY = 1062;

    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['webhook' => ['POST']],
            ],
        ];
    }

    public function actionWebhook(): Response
    {
        $secret = Yii::$app->params['demoPay']['secret'] ?? null;
        if (!is_string($secret) || $secret === '') {
            Yii::error('Demo Pay secret is not configured (DEMO_PAY_SECRET)', self::LOG);
            return $this->reply(500, ['ok' => false, 'error' => 'not_configured']);
        }

        $payload = $this->parsePayload(Yii::$app->request->getRawBody());
        if ($payload === null) {
            Yii::warning('Demo Pay webhook: invalid body', self::LOG);
            return $this->reply(400, ['ok' => false, 'error' => 'bad_request']);
        }

        if (!hash_equals($this->sign($payload, $secret), strtolower($payload['sign']))) {
            $this->log('warning', 'invalid signature', $payload);
            return $this->reply(403, ['ok' => false, 'error' => 'invalid_signature']);
        }

        if ($payload['status'] !== 'paid') {
            $this->log('info', "status '{$payload['status']}' ignored", $payload);
            return $this->reply(200, ['ok' => true]);
        }

        return $this->applyPayment(Yii::$app->db, $payload);
    }

    /**
     * Records a "paid" operation and marks the order as paid, atomically.
     */
    private function applyPayment(Connection $db, array $p): Response
    {
        $transaction = $db->beginTransaction(Transaction::READ_COMMITTED);

        try {
            [$status, $body, $commit] = $this->processLocked($db, $p);
            $commit ? $transaction->commit() : $transaction->rollBack();
        } catch (IntegrityException $e) {
            $transaction->rollBack();
            if (($e->errorInfo[1] ?? null) !== self::MYSQL_DUPLICATE_KEY) {
                throw $e;
            }
            // A parallel request recorded the same operation first (safety net, normally
            // unreachable because of the order lock). Answer as for a repeat.
            [$status, $body] = $this->answerForExisting($db, $p, $this->findOrderId($db, $p['order_number']));
        } catch (\Throwable $e) {
            if ($transaction->isActive) {
                $transaction->rollBack();
            }
            $this->log('error', 'failed: ' . get_class($e), $p);
            throw $e;
        }

        $this->log($status === 200 ? 'info' : 'warning', "-> {$status} " . json_encode($body), $p);

        return $this->reply($status, $body);
    }

    /**
     * Runs inside the transaction. Returns [httpStatus, body, commit].
     */
    private function processLocked(Connection $db, array $p): array
    {
        // Lock the order: concurrent webhooks for this order wait here until we finish.
        $order = $db->createCommand(
            'SELECT id, total_tiyin, status FROM orders WHERE number = :number FOR UPDATE',
            [':number' => $p['order_number']]
        )->queryOne();

        if ($order === false) {
            return [404, ['ok' => false, 'error' => 'order_not_found'], false];
        }

        // Repeat of an operation we already have? (Checked before 422/409: after the first
        // successful call the order is "paid", and a repeat must still get 200 duplicate.)
        if ($this->findOperation($db, $p['transaction_id']) !== null) {
            [$status, $body] = $this->answerForExisting($db, $p, (int) $order['id']);
            return [$status, $body, false];
        }

        if ((int) $order['total_tiyin'] !== $p['amount']) {
            return [422, ['ok' => false, 'error' => 'amount_mismatch'], false];
        }

        if ($order['status'] !== 'new') {
            // "paid" by another operation, or "canceled".
            return [409, ['ok' => false, 'error' => 'order_not_payable'], false];
        }

        $now = new Expression('NOW()');

        $db->createCommand()->insert('payment_transaction', [
            'order_id' => $order['id'],
            'provider' => self::PROVIDER,
            'external_id' => $p['transaction_id'],
            'amount_tiyin' => $p['amount'],
            'status' => $p['status'],
            'created_at' => $now,
        ])->execute();

        $updated = $db->createCommand()->update(
            'orders',
            ['status' => 'paid', 'paid_at' => $now],
            ['id' => $order['id'], 'status' => 'new']
        )->execute();

        if ($updated !== 1) {
            // Cannot happen while we hold the row lock; never leave a half-applied payment.
            return [409, ['ok' => false, 'error' => 'order_not_payable'], false];
        }

        return [200, ['ok' => true], true];
    }

    /**
     * The operation is already stored. Same order and amount -> harmless repeat (200 duplicate).
     * Same transaction_id with different data -> conflict, change nothing.
     */
    private function answerForExisting(Connection $db, array $p, ?int $orderId): array
    {
        $existing = $this->findOperation($db, $p['transaction_id']);

        if ($existing !== null
            && $orderId !== null
            && (int) $existing['order_id'] === $orderId
            && (int) $existing['amount_tiyin'] === $p['amount']
        ) {
            return [200, ['ok' => true, 'duplicate' => true]];
        }

        return [409, ['ok' => false, 'error' => 'transaction_conflict']];
    }

    private function findOperation(Connection $db, string $externalId): ?array
    {
        $row = $db->createCommand(
            'SELECT order_id, amount_tiyin FROM payment_transaction WHERE provider = :provider AND external_id = :external',
            [':provider' => self::PROVIDER, ':external' => $externalId]
        )->queryOne();

        return $row === false ? null : $row;
    }

    private function findOrderId(Connection $db, string $number): ?int
    {
        $id = $db->createCommand('SELECT id FROM orders WHERE number = :number', [':number' => $number])->queryScalar();

        return $id === false ? null : (int) $id;
    }

    /**
     * Returns normalized payload, or null if the body is not a JSON object with valid fields.
     */
    private function parsePayload(string $raw): ?array
    {
        try {
            // JSON_BIGINT_AS_STRING: an amount that does not fit into int becomes a string and is rejected.
            $data = json_decode($raw, true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($data) || array_is_list($data)) {
            return null; // must be a non-empty JSON object
        }

        // Visible ASCII only, max length = DB column. Excluded: "|" (the signature separator) and
        // spaces/control chars (these values go into logs, a newline could forge log lines).
        foreach (['transaction_id' => 64, 'order_number' => 20, 'status' => 16] as $field => $maxLength) {
            $value = $data[$field] ?? null;
            if (!is_string($value) || !preg_match('/^[\x21-\x7B\x7D\x7E]{1,' . $maxLength . '}$/', $value)) {
                return null;
            }
        }

        // Money: integer tiyin only. 14999000.0 or "14999000" are rejected, no float anywhere.
        if (!is_int($data['amount'] ?? null) || $data['amount'] <= 0) {
            return null;
        }

        if (!is_string($data['sign'] ?? null) || !preg_match('/^[0-9a-fA-F]{64}$/', $data['sign'])) {
            return null;
        }

        return [
            'transaction_id' => $data['transaction_id'],
            'order_number' => $data['order_number'],
            'amount' => $data['amount'],
            'status' => $data['status'],
            'sign' => $data['sign'],
        ];
    }

    /**
     * HMAC-SHA256 of "transaction_id|order_number|amount|status" with the shared secret.
     */
    private function sign(array $p, string $secret): string
    {
        $data = implode('|', [$p['transaction_id'], $p['order_number'], $p['amount'], $p['status']]);

        return hash_hmac('sha256', $data, $secret);
    }

    /**
     * Logs operation ids and outcome only: no request body, no signature, no secret, no personal data.
     */
    private function log(string $level, string $message, array $p): void
    {
        $text = sprintf('Demo Pay webhook tx=%s order=%s: %s', $p['transaction_id'], $p['order_number'], $message);

        match ($level) {
            'error' => Yii::error($text, self::LOG),
            'warning' => Yii::warning($text, self::LOG),
            default => Yii::info($text, self::LOG),
        };
    }

    private function reply(int $statusCode, array $body): Response
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->statusCode = $statusCode;
        $response->data = $body;

        return $response;
    }
}
