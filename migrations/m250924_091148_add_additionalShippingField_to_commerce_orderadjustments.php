<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250924_091148_add_additionalShippingField_to_commerce_orderadjustments migration.
 */
class m250924_091148_add_additionalShippingField_to_commerce_orderadjustments extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
         if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'shipDay')) {
            $this->addColumn('{{%hc_wc_orderlists}}', 'shipDay', $this->string()->after('addonsStatus'));
        }

        if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'shipTimeSlot')) {
            $this->addColumn('{{%hc_wc_orderlists}}', 'shipTimeSlot', $this->string()->after('shipDay'));
        }

        // if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'portion')) {
        //     $this->addColumn('{{%hc_wc_orderlists}}', 'portion', $this->string()->after('shipTimeSlot'));
        // }
                if (!$this->db->columnExists('{{%hc_wc_orderlists}}', 'shippingMethodJson')) {
            // Use text() to avoid truncating JSON
            $this->addColumn('{{%hc_wc_orderlists}}', 'shippingMethodJson', $this->text()->after('addonsStatus'));
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        //    if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'portion')) {
        //     $this->dropColumn('{{%hc_wc_orderlists}}', 'portion');
        // }

        if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'shipTimeSlot')) {
            $this->dropColumn('{{%hc_wc_orderlists}}', 'shipTimeSlot');
        }

        if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'shipDay')) {
            $this->dropColumn('{{%hc_wc_orderlists}}', 'shipDay');
        }
         if ($this->db->columnExists('{{%hc_wc_orderlists}}', 'shippingMethodJson')) {
            $this->dropColumn('{{%hc_wc_orderlists}}', 'shippingMethodJson');
        }

        return true;
    }
}
