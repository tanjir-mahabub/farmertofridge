<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250925_020533_add_production_date_to_hc_wc_orderlists migration.
 */
class m250925_020533_add_production_date_to_hc_wc_orderlists extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
        if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'production_date')) {
            $this->addColumn('{{%hc_wc_orderlists}}', 'production_date', $this->date()->after('shipDay'));
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
                 if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'production_date')) {
            $this->dropColumn('{{%hc_wc_orderlists}}', 'production_date');
        }

            return true;
    }
}
