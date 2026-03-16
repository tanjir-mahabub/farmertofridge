<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250910_030737_addons_products_unit migration.
 */
class m250910_030737_addons_products_unit extends Migration
{
    /**
     * @inheritdoc
     */
     public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%addons_products_unit}}')) {
            $this->createTable('{{%addons_products_unit}}', [
                'id'              => $this->primaryKey(),

                // FKs
                'groupAddonId'    => $this->integer()->notNull(),
                'productAddonId'  => $this->integer()->notNull(),

                // Data
                'unit'            => $this->integer()->notNull()->defaultValue(1),

                // Craft meta
                'dateCreated'     => $this->dateTime()->notNull(),
                'dateUpdated'     => $this->dateTime()->notNull(),
                'uid'             => $this->uid(),
            ]);

            // Indexes
            $this->createIndex(null, '{{%addons_products_unit}}', ['groupAddonId']);
            $this->createIndex(null, '{{%addons_products_unit}}', ['productAddonId']);


            // FKs
            $this->addForeignKey(
                null,
                '{{%addons_products_unit}}',
                'groupAddonId',
                '{{%group_addons}}',
                'id',
                'CASCADE',
                'CASCADE'
            );

        
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->tableExists('{{%addons_products_unit}}')) {
            $this->dropTable('{{%addons_products_unit}}');
            return true;
        }

        echo "m250910_030737_addons_products_unit cannot be reverted.\n";
        return false;
    }
}
