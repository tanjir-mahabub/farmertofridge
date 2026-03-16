<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250824_024952_create_order_sequence migration.
 */
class m250824_024952_create_order_sequence extends Migration
{
 public const TABLE = '{{%order_sequence}}';

    public function safeUp(): bool
    {
        // Create sequence table if not exists
        if (!$this->db->tableExists(self::TABLE)) {
            $this->createTable(self::TABLE, [
                'id' => $this->primaryKey(),
                'last_number' => $this->integer()->unsigned()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            // Seed to 99999, so next becomes 100000
            $this->insert(self::TABLE, ['last_number' => 99999]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        // If you ever need to rollback:
        if ($this->db->tableExists(self::TABLE)) {
            $this->dropTable(self::TABLE);
        }
        return true;
    }
}
