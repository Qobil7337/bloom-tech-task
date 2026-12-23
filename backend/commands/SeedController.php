<?php

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo data for local testing.
 *
 *   php yii seed          insert demo orders that are missing (safe to run repeatedly)
 *   php yii seed/reset    put demo orders back into their initial state
 */
class SeedController extends Controller
{
    /** number => [total_tiyin, status] */
    private const ORDERS = [
        'B-000123' => [14999000, 'new'],      // matches the Demo Pay webhook example (149 990 сум)
        'B-000124' => [5000000, 'paid'],      // already paid  -> webhook must answer 409
        'B-000125' => [2500000, 'canceled'],  // canceled      -> webhook must answer 409
    ];

    public function actionIndex(): int
    {
        $db = Yii::$app->db;
        $inserted = 0;

        foreach (self::ORDERS as $number => [$total, $status]) {
            $inserted += $db->createCommand(
                'INSERT IGNORE INTO orders (number, total_tiyin, status, paid_at, created_at)
                 VALUES (:number, :total, :status, :paidAt, NOW())',
                [
                    ':number' => $number,
                    ':total' => $total,
                    ':status' => $status,
                    ':paidAt' => $status === 'paid' ? date('Y-m-d H:i:s') : null,
                ]
            )->execute();
        }

        $this->stdout("Demo orders inserted: {$inserted}\n");

        return ExitCode::OK;
    }

    public function actionReset(): int
    {
        $db = Yii::$app->db;

        $db->transaction(function () use ($db) {
            foreach (self::ORDERS as $number => [$total, $status]) {
                $db->createCommand()->update('orders', [
                    'total_tiyin' => $total,
                    'status' => $status,
                    'paid_at' => $status === 'paid' ? date('Y-m-d H:i:s') : null,
                ], ['number' => $number])->execute();
            }
        });

        $this->stdout("Demo orders reset.\n");

        return $this->actionIndex();
    }
}
