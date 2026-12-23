<?php

use yii\db\Migration;

/**
 * B1: every operation reported by a payment system.
 *
 * - (provider, external_id) is UNIQUE: the same operation can never be stored twice,
 *   even if two identical webhooks arrive at the same moment.
 * - external_id is ASCII with binary collation, so the unique check is exact (case-sensitive).
 * - Money is BIGINT in tiyin (same type as orders.total_tiyin), never float/decimal.
 * - FK to orders with RESTRICT: an order with payments cannot be deleted silently.
 *
 * DDL in MySQL commits implicitly, so up()/down() are used instead of safeUp()/safeDown().
 */
class m261223_100000_create_payment_transaction_table extends Migration
{
    private const TABLE = '{{%payment_transaction}}';

    public function up()
    {
        $this->createTable(self::TABLE, [
            'id' => $this->bigPrimaryKey()->unsigned(),
            'order_id' => $this->bigInteger()->unsigned()->notNull()->comment('orders.id'),
            'provider' => $this->string(32)->notNull()->comment('payment system, e.g. demo_pay'),
            // Binary collation: ids are compared exactly ("abc" and "ABC" are different operations).
            'external_id' => "VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'operation id in the payment system (transaction_id)'",
            'amount_tiyin' => $this->bigInteger()->notNull()->comment('amount in tiyin (1 sum = 100 tiyin)'),
            'status' => $this->string(16)->notNull()->comment('operation status reported by the payment system'),
            'created_at' => $this->dateTime()->notNull()->defaultExpression('CURRENT_TIMESTAMP')->comment('when we received and recorded it'),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $this->createIndex(
            'ux_payment_transaction_provider_external',
            self::TABLE,
            ['provider', 'external_id'],
            true
        );
        $this->createIndex('idx_payment_transaction_order', self::TABLE, 'order_id');

        $this->addForeignKey(
            'fk_payment_transaction_order',
            self::TABLE,
            'order_id',
            '{{%orders}}',
            'id',
            'RESTRICT',
            'RESTRICT'
        );
    }

    public function down()
    {
        $this->dropTable(self::TABLE);
    }
}
