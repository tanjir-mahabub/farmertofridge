<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250910_030653_group_addons migration.
 */
class m250910_030653_group_addons extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%group_addons}}')) {
            $this->createTable('{{%group_addons}}', [
                'id'           => $this->primaryKey(),
                'group_name'  =>  $this->string()->notNull(),
                'portion' => $this->integer()->null(),
                // requested fields
                'farmId'       => $this->integer()->notNull(),
                'productId'    => $this->integer()->notNull(),
                'group_unit'   => $this->integer()->notNull()->defaultValue(1),
                'active'       => $this->boolean()->notNull()->defaultValue(true),

                // craft meta
                'dateCreated'  => $this->dateTime()->notNull(),
                'dateUpdated'  => $this->dateTime()->notNull(),
                'uid'          => $this->uid(),
            ]);

            // indexes
            $this->createIndex(null, '{{%group_addons}}', ['farmId']);
            $this->createIndex(null, '{{%group_addons}}', ['productId']);
            // Ensure one row per (farm, product) pair

            // FK → Commerce products
            $this->addForeignKey(
                null,
                '{{%group_addons}}',
                'productId',
                '{{%commerce_products}}',
                'id',
                'CASCADE',
                'CASCADE'
            );

            // Optional FK → farms table if present
            // if ($this->db->tableExists('{{%farms}}')) {
            //     $this->addForeignKey(
            //         null,
            //         '{{%group_addons}}',
            //         'farmId',
            //         '{{%farms}}',
            //         'id',
            //         'CASCADE',
            //         'CASCADE'
            //     );
            // }
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->tableExists('{{%group_addons}}')) {
            $this->dropTable('{{%group_addons}}');
            return true;
        }

        echo "m250910_030653_group_addons cannot be reverted.\n";
        return false;
    }
}
