<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251101_052405_add_shipping_phone_to_hc_wc_orderlist migration.
 */
class m251101_052405_add_shipping_phone_to_hc_wc_orderlist extends Migration
{
    /**
     * @inheritdoc
     */
     public function safeUp(): bool
    {
        $table = '{{hc_wc_orderlists}}'; // custom table (no % so we don't double-prefix)

        // Make sure the table exists
        $schema = $this->db->schema->getTableSchema($table, true);
        if ($schema === null) {
            echo "Table {$table} not found.\n";
            return false;
        }

        // Add column if it doesn't exist
        if (!isset($schema->columns['shipping_phone'])) {
            // 50 chars is generous; adjust if you prefer
            $this->addColumn(
                $table,
                'shipping_phone',
                $this->string(50)->null()->after('customer_note') // place it after customer_note
            );
            // Optional index to speed up lookups by phone
            $this->createIndex(
                'idx_hc_wc_orderlists_shipping_phone',
                $table,
                'shipping_phone',
                false
            );
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{hc_wc_orderlists}}';

        $schema = $this->db->schema->getTableSchema($table, true);
        if ($schema !== null && isset($schema->columns['shipping_phone'])) {
            $this->dropIndex('idx_hc_wc_orderlists_shipping_phone', $table);
            $this->dropColumn($table, 'shipping_phone');
        }

        return true;
    }
}
