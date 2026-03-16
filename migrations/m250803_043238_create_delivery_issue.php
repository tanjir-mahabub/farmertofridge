<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250803_043238_create_delivery_issue migration.
 */
class m250803_043238_create_delivery_issue extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
      $this->createTable('{{%delivery_issues}}', [
        'id' => $this->primaryKey(),
        'order_id' => $this->string()->notNull(),
        'user_id' => $this->integer()->notNull(),
        'message' => $this->text()->notNull(),
        'image_path' => $this->string(),
        'date_created' => $this->dateTime()->notNull(),
        'status' => $this->string()->defaultValue('pending'),
        'type' => $this->string()
    ]);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m250803_043238_create_delivery_issue cannot be reverted.\n";
        return false;
    }
}
