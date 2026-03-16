<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250921_040308_create_vendor_zone_setting migration.
 */
class m250921_040308_create_vendor_zone_setting extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createTable('{{%vendor_zone_settings}}', [
            'id'         => $this->primaryKey(),
            'farmId'     => $this->integer()->notNull(),
            'zoneId'     => $this->integer()->notNull(),
            'enabled'    => $this->boolean()->notNull()->defaultValue(true),
            'dateCreated'=> $this->dateTime()->notNull(),
            'dateUpdated'=> $this->dateTime()->notNull(),
            'uid'        => $this->uid(),
        ]);

        // one row per farm+zone
        $this->createIndex(null, '{{%vendor_zone_settings}}', ['farmId', 'zoneId'], true);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%vendor_zone_settings}}');
        return true;
    }
}
