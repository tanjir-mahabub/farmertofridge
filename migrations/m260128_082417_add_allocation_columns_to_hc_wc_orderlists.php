<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m260128_082417_add_allocation_columns_to_hc_wc_orderlists migration.
 */
class m260128_082417_add_allocation_columns_to_hc_wc_orderlists extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $table = 'hc_wc_orderlists'; // Custom table name

        if (!$this->db->columnExists($table, 'shipping_cost')) {
            $this->addColumn($table, 'shipping_cost', $this->decimal(10, 2)->defaultValue(0)->after('item_cost'));
        }
        if (!$this->db->columnExists($table, 'discount_amount')) {
            $this->addColumn($table, 'discount_amount', $this->decimal(10, 2)->defaultValue(0)->after('shipping_cost'));
        }
        if (!$this->db->columnExists($table, 'payment_fee_amount')) {
            $this->addColumn($table, 'payment_fee_amount', $this->decimal(10, 2)->defaultValue(0)->after('discount_amount'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $table = 'hc_wc_orderlists';

        if ($this->db->columnExists($table, 'payment_fee_amount')) {
            $this->dropColumn($table, 'payment_fee_amount');
        }
        if ($this->db->columnExists($table, 'discount_amount')) {
            $this->dropColumn($table, 'discount_amount');
        }
        if ($this->db->columnExists($table, 'shipping_cost')) {
            $this->dropColumn($table, 'shipping_cost');
        }

        return true;
    }
}
