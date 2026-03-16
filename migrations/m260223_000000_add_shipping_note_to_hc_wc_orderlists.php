<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m260223_000000_add_shipping_note_to_hc_wc_orderlists migration.
 */
class m260223_000000_add_shipping_note_to_hc_wc_orderlists extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'shipping_note')) {
            $this->addColumn('{{%hc_wc_orderlists}}', 'shipping_note', $this->mediumText()->null()->after('customer_note'));
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'shipping_note')) {
            $this->dropColumn('{{%hc_wc_orderlists}}', 'shipping_note');
        }
        return true;
    }
}
