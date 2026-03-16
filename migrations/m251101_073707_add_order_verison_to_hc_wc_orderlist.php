<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251101_073707_add_order_verison_to_hc_wc_orderlist migration.
 */
class m251101_073707_add_order_verison_to_hc_wc_orderlist extends Migration
{
    /**
     * @inheritdoc
     */
   public function safeUp(): bool
    {
        // Use prefix-aware table token
        $table = '{{%hc_wc_orderlists}}';

        $schema = $this->db->schema->getTableSchema($table, true);
        if ($schema === null) {
            echo "Table {$table} not found. Skipping.\n";
            return true; // don't fail the migration chain
        }

        if (!isset($schema->columns['orderversion'])) {
            // Build column; place AFTER a known column on MySQL only (optional)
            $col = $this->string(50)->null();

            if ($this->db->getIsMysql()) {
                // prefer after 'customer_note' if present; otherwise skip AFTER
                if (isset($schema->columns['customer_note'])) {
                    $col->after('customer_note');
                } elseif (isset($schema->columns['unverifiedEmail'])) {
                    $col->after('unverifiedEmail');
                }
            }

            $this->addColumn($table, 'orderversion', $col);
            echo "Added column 'orderversion' to {$table}.\n";
        } else {
            echo "Column 'orderversion' already exists on {$table}. Skipping.\n";
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%hc_wc_orderlists}}';

        $schema = $this->db->schema->getTableSchema($table, true);
        if ($schema !== null && isset($schema->columns['orderversion'])) {
            $this->dropColumn($table, 'orderversion');
            echo "Dropped column 'orderversion' from {$table}.\n";
        } else {
            echo "Column 'orderversion' not found on {$table}. Nothing to drop.\n";
        }

        return true;
    }
}
