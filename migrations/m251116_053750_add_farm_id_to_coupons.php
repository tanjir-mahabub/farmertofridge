<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251116_053750_add_farm_id_to_coupons migration.
 */
class m251116_053750_add_farm_id_to_coupons extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $table = '{{%coupon}}';

        // Only proceed if the coupon table exists
        if ($this->db->tableExists($table)) {
            // Only add if it doesn't already exist
            if (!$this->db->columnExists($table, 'farmId')) {
                // Add the column (nullable – a coupon may or may not be tied to a farm)
                $this->addColumn(
                    $table,
                    'farmId',
                    $this->integer()->after('id')->null()
                );

                // Index on farmId for faster lookups
                $indexName = $this->db->getIndexName($table, 'farmId', false);
                $this->createIndex($indexName, $table, 'farmId', false);

                // Foreign key to entries.id (your farms live in the businesses/farm section)
                $fkName = $this->db->getForeignKeyName($table, 'farmId');

                $this->addForeignKey(
                    $fkName,
                    $table,
                    'farmId',
                    '{{%entries}}', // entry ID for the farm
                    'id',
                    'SET NULL',     // if farm deleted, keep coupon but clear farmId
                    'CASCADE'       // if farm id changes, propagate
                );
            }
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $table = '{{%coupon}}';

        if ($this->db->tableExists($table) && $this->db->columnExists($table, 'farmId')) {
            $fkName    = $this->db->getForeignKeyName($table, 'farmId');
            $indexName = $this->db->getIndexName($table, 'farmId', false);

            // Drop FK + index + column (so the migration is reversible)
            $this->dropForeignKey($fkName, $table);
            $this->dropIndex($indexName, $table);
            $this->dropColumn($table, 'farmId');
        }

        return true;
    }
}
