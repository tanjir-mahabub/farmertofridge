<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250803_020859_add_push_notification_token_to_users migration.
 */
class m250803_020859_add_push_notification_token_to_users extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp()
    {
        // Add column if it doesn't exist
        if (!$this->db->columnExists('{{%users}}', 'pushNotificationToken')) {
            $this->addColumn('{{%users}}', 'pushNotificationToken', $this->string()->after('password'));
            $this->createIndex(null, '{{%users}}', ['pushNotificationToken']);
        }
        
        return true; // ← THIS IS THE CRITICAL FIX
    }

    public function safeDown()
    {
        if ($this->db->columnExists('{{%users}}', 'pushNotificationToken')) {
            $this->dropColumn('{{%users}}', 'pushNotificationToken');
        }
        
        return true; // ← Also ensure safeDown returns boolean
    }
}

