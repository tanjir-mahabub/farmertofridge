<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251119_073157_add_recieved_information_to_hc_wc_orderlist migration.
 */
class m251119_073157_add_recieved_information_to_hc_wc_orderlist extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        
        $this->addColumn('{{%hc_wc_orderlists}}', 'recieved_information', $this->boolean()->defaultValue(0)->after('order_date'));
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        echo "m251119_073157_add_recieved_information_to_hc_wc_orderlist cannot be reverted.\n";
        return false;
    }
}
