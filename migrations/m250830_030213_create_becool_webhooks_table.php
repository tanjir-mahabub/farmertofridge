<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250830_030213_create_becool_webhooks_table migration.
 */
class m250830_030213_create_becool_webhooks_table extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Table already exists?
        if ($this->db->tableExists('{{%becool_webhooks}}')) {
            return true;
        }

        // Create table
        $this->createTable('{{%becool_webhooks}}', [
            'id'          => $this->primaryKey(),
            'farmerId'    => $this->integer()->notNull(),
            'webhookId'   => $this->string(190)->notNull(),   // BeCool webhook id
            'webhookKey'  => $this->string(190)->null(),      // BeCool webhook key (if returned)
            'enabled'     => $this->boolean()->notNull()->defaultValue(true),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid'         => $this->uid(),
        ]);

        // Indexes
       // unique per user
           $this->createIndex(null, '{{%becool_webhooks}}', ['farmerId'], true);
        $this->createIndex(null, '{{%becool_webhooks}}', ['webhookId'], false);

    
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%becool_webhooks}}');
        return true;
    }
}
