<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250923_035922_add_locations_json_to_vendor_zone_rules migration.
 */
class m250923_035922_add_locations_json_to_vendor_zone_rules extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
     $this->addColumn(
            '{{%vendor_zone_rules}}',
            'locationsJson',
            $this->mediumText()->null()
        );

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
         $this->dropColumn('{{%vendor_zone_rules}}', 'locationsJson');
        return true;
    }
}
