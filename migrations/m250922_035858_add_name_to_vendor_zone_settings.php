<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250922_035858_add_name_to_vendor_zone_settings migration.
 */
class m250922_035858_add_name_to_vendor_zone_settings extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
         if (!$this->db->columnExists('{{%vendor_zone_settings}}', 'zoneName')) {
            $this->addColumn('{{%vendor_zone_settings}}', 'zoneName', $this->string()->after('zoneId'));
        }
        return true;

     
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%vendor_zone_settings}}', 'zoneName')) {
            $this->dropColumn('{{%vendor_zone_settings}}', 'zoneName');
        }
        return true;
    }
}
