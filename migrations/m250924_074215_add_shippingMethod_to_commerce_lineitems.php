<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250924_074215_add_shippingMethod_to_commerce_lineitems migration.
 */
class m250924_074215_add_shippingMethod_to_commerce_lineitems extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
            if (!$this->db->columnExists('{{%commerce_lineitems}}', 'shippingMethodJson')) {
            // Use text() to avoid truncating JSON
            $this->addColumn('{{%commerce_lineitems}}', 'shippingMethodJson', $this->text()->after('note'));
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
    if ($this->db->columnExists('{{%commerce_lineitems}}', 'shippingMethodJson')) {
            $this->dropColumn('{{%commerce_lineitems}}', 'shippingMethodJson');
        }
        return true;
    }
}
