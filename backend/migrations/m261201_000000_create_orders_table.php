<?php

use yii\db\Migration;

/**
 * Baseline: the `orders` table that "already exists" in task B1, reproduced exactly
 * so the local environment can be built from scratch.
 */
class m261201_000000_create_orders_table extends Migration
{
    public function safeUp()
    {
        $this->execute(<<<'SQL'
CREATE TABLE orders (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  number      VARCHAR(20) NOT NULL,                -- номер заказа, например B-000123
  total_tiyin BIGINT      NOT NULL,                -- сумма заказа в тийинах (1 сум = 100 тийин)
  status      VARCHAR(16) NOT NULL DEFAULT 'new',  -- new | paid | canceled
  paid_at     DATETIME    NULL,
  created_at  DATETIME    NOT NULL,
  UNIQUE KEY ux_orders_number (number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    }

    public function safeDown()
    {
        $this->dropTable('{{%orders}}');
    }
}
