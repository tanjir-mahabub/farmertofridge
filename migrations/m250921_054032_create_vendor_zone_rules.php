<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250921_054032_create_vendor_zone_rules migration.
 */
class m250921_054032_create_vendor_zone_rules extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createTable('{{%vendor_zone_rules}}', [
            'id'                  => $this->primaryKey(),
            'farmId'              => $this->integer()->notNull(),
            'zoneId'              => $this->integer()->notNull(),

            'enableDayChoice'     => $this->boolean()->notNull()->defaultValue(true),
            'enableTimeSlotChoice'=> $this->boolean()->notNull()->defaultValue(true),

            // store disabled days as JSON array: ["Mon","Tue",...]
            'disabledDays'        => $this->text()->null(),

            'lineHaulDelayDays'   => $this->integer()->notNull()->defaultValue(0),
            'baseCost'            => $this->decimal(10,2)->notNull()->defaultValue(0),
            'perBoxCost'          => $this->decimal(10,2)->notNull()->defaultValue(0),

            'dateCreated'         => $this->dateTime()->notNull(),
            'dateUpdated'         => $this->dateTime()->notNull(),
            'uid'                 => $this->uid(),
        ]);

        $this->createIndex(null, '{{%vendor_zone_rules}}', ['farmId','zoneId'], true);
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%vendor_zone_rules}}');
        return true;
    }
}
