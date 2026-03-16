<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250731_034217_user_becool_notication migration.
 */
class m250731_034217_user_becool_notication extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
        $this->createTable('{{%user_becool_notification}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'data' => $this->json()->notNull(), // Stores the full notification JSON
            'is_read' => $this->boolean()->defaultValue(0)->notNull(), // 0 = unread, 1 = read
            'date_created' => $this->dateTime()->notNull(),
            'date_updated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->addForeignKey(
            'fk_user_becool_notification_user_id',
            '{{%user_becool_notification}}',
            'user_id',
            '{{%users}}',
            'id',
            'CASCADE',
            'CASCADE'
        );

        return true; // Add this line
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%user_becool_notification}}');
        return true; // Add this line
    }
}