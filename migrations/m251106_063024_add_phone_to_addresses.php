<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251106_063024_add_phone_to_addresses migration.
 */
class m251106_063024_add_phone_to_addresses extends Migration
{
    /**
     * @inheritdoc
     */
  public function safeUp(): bool
    {
        $table = '{{%addresses}}';

        if (!$this->db->columnExists($table, 'phone')) {
            // VARCHAR(32) NULL to preserve +, leading zeros, etc.
            $this->addColumn(
                $table,
                'phone',
                $this->string(32)->null()->after('longitude') // adjust 'after' if needed
            );
        
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%addresses}}';

        if ($this->db->columnExists($table, 'phone')) {
          
            $this->dropColumn($table, 'phone');
        }

        return true;
    }
}
