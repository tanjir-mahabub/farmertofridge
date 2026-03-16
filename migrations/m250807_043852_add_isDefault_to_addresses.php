<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250807_043852_add_isDefault_to_addresses migration.
 */
class m250807_043852_add_isDefault_to_addresses extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
        if (!$this->db->columnExists('{{%addresses}}', 'isDefault')) {
            $this->addColumn('{{%addresses}}', 'isDefault', $this->boolean()->defaultValue(false)->after('longitude'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
          if ($this->db->columnExists('{{%addresses}}', 'isDefault')) {
            $this->dropColumn('{{%addresses}}', 'isDefault');
        }

        return true;
    }
}
