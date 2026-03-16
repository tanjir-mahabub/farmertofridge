<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250917_050448_add_addons_status_for_hc_wc_orderlists migration.
 */
class m250917_050448_add_addons_status_for_hc_wc_orderlists extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->addColumn(
            '{{%hc_wc_orderlists}}',
            'addonsStatus',
            $this->boolean()->defaultValue(false)->notNull() // adjust "after" as needed
        );

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
             $this->dropColumn('{{%hc_wc_orderlists}}', 'addonsStatus');
        return false;
    }
}
