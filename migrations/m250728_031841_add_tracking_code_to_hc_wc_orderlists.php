<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250728_031841_add_tracking_code_to_hc_wc_orderlists migration.
 */
class m250728_031841_add_tracking_code_to_hc_wc_orderlists extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
        $this->addColumn('{{%hc_wc_orderlists}}', 'tracking_code', $this->string(255)->null()->after('order_number'));
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
      $this->dropColumn('{{%hc_wc_orderlists}}', 'tracking_code');
        return true;
    }
}
