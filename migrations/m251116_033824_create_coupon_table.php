<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251116_033824_create_coupon_table migration.
 */
class m251116_033824_create_coupon_table extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $tableName = '{{%coupon}}';

        // Only create if it doesn't already exist
        if (!$this->db->tableExists($tableName)) {
            $this->createTable($tableName, [
                'id' => $this->primaryKey(),

                // Craft housekeeping
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid'         => $this->uid(),

                // Core coupon fields
                'code'           => $this->string(64)->notNull(),           // e.g. "WELCOME10"
                'description'    => $this->text()->null(),

                // 'percent' or 'fixed'
                'discountType'   => $this->string(20)->notNull()->defaultValue('percent'),

                // e.g. 10.00 (10% or $10 depending on type)
                'discountAmount' => $this->decimal(14, 4)->notNull()->defaultValue(0),

                // Limits
                'maxRedemptions' => $this->integer()->null(),               // total uses allowed
                'perUserLimit'   => $this->integer()->null(),               // max per user/email

                // Validity window
                'validFrom'      => $this->dateTime()->null(),
                'validTo'        => $this->dateTime()->null(),

                // Status
                'isActive'       => $this->boolean()->notNull()->defaultValue(true),
            ]);

            // Indexes
            $this->createIndex(
                $this->db->getIndexName($tableName, 'code', true),
                $tableName,
                'code',
                true // unique
            );

            $this->createIndex(
                $this->db->getIndexName($tableName, 'isActive', false),
                $tableName,
                'isActive',
                false
            );

            $this->createIndex(
                $this->db->getIndexName($tableName, 'validTo', false),
                $tableName,
                'validTo',
                false
            );
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $tableName = '{{%coupon}}';

        if ($this->db->tableExists($tableName)) {
            $this->dropTable($tableName);
        }

        return true;
    }
}
