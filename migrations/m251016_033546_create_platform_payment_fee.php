<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251016_033546_create_platform_payment_fee migration.
 */
class m251016_033546_create_platform_payment_fee extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
     $this->createTable('{{%payment_fee_transactions}}', [
            'id'            => $this->primaryKey(),
            'transactionId' => $this->integer()->notNull(),
            'orderId'       => $this->integer()->notNull(),
            'gatewayId'     => $this->integer(),
            'percentage'    => $this->decimal(8,4)->null(),   // e.g. 2.5 => 2.5000
            'feeAmount'     => $this->decimal(14,4)->notNull()->defaultValue(0),
            'platformFee'  => $this->decimal(14,4)->notNull()->defaultValue(0),
            'additionalPlatformFee' => $this->decimal(14,4)->notNull()->defaultValue(0),
            'dateCreated'   => $this->dateTime()->notNull(),
            'dateUpdated'   => $this->dateTime()->notNull(),
            'uid'           => $this->uid(),
        ]);

        $this->createIndex(null, '{{%payment_fee_transactions}}', ['transactionId'], true);
        $this->addForeignKey(null, '{{%payment_fee_transactions}}', 'transactionId', '{{%commerce_transactions}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, '{{%payment_fee_transactions}}', 'orderId',       '{{%commerce_orders}}',       'id', 'CASCADE', 'CASCADE');
        
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
         $this->dropTableIfExists('{{%payment_fee_transactions}}');
        return false;
    }
}
