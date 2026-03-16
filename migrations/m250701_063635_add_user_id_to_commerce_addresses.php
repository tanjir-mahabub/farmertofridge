<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250701_063635_add_user_id_to_commerce_addresses migration.
 */
class m250701_063635_add_user_id_to_commerce_addresses extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp()
    {
        // Only add the column if it doesn't already exist
        if (! $this->db->columnExists('{{%addresses}}', 'user_id')) {
            // Add the user_id column, nullable, default null, no foreign key
            $this->addColumn(
                '{{%addresses}}',
                'user_id',
                $this->integer()->null()->defaultValue(null)->after('ownerId')
            );
        }
    }

    /**
     * @inheritdoc
     */
    public function safeDown()
    {
        // Only drop if the column exists
        if ($this->db->columnExists('{{%addresses}}', 'user_id')) {
            // Drop the column (no FK to drop)
            $this->dropColumn('{{%addresses}}', 'user_id');
        }
    }
}
