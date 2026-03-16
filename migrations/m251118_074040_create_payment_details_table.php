<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251118_074040_create_payment_details_table migration.
 */
class m251118_074040_create_payment_details_table extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createTable('{{%payment_details}}', [
            'id' => $this->primaryKey(),
            'payment_id' => $this->integer()->null(),
            'farm_id' => $this->integer()->null(),
            'amount' => $this->decimal(14,2)->notNull()->defaultValue(0),
            'note' => $this->text()->null(),
            'date' => $this->date()->null(),
        ]);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%payment_details}}');
        return true;
    }
}
