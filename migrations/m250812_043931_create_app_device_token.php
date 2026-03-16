<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250812_043931_create_app_device_token migration.
 */
class m250812_043931_create_app_device_token extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
         $this->createTable('{{%app_device_token}}', [
            'id' => $this->primaryKey(),
            'userId' => $this->integer()->notNull(),
            
            // Device identification
            'deviceToken' => $this->string(255)->notNull()->comment('The native push token for the device'),
            'deviceTokenType' => $this->string(50)->notNull()->comment('ios or android'),
            'expoToken' => $this->string(255)->notNull()->comment('Expo push token'),
            'installationId' => $this->string(255)->notNull()->comment('Unique installation identifier'),
            
            // Device information
            'platform' => $this->string(50)->notNull()->comment('ios or android'),
            'modelName' => $this->string(100)->comment('Device model name'),
            'osVersion' => $this->string(20)->comment('Operating system version'),
            
            // Timestamps
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            
            // Indexes
            'FOREIGN KEY (userId) REFERENCES {{%users}} (id) ON DELETE CASCADE',
        ]);

        // Create indexes for faster lookups
        $this->createIndex(null, '{{%app_device_token}}', ['userId'], false);
        $this->createIndex(null, '{{%app_device_token}}', ['deviceToken'], false);
        $this->createIndex(null, '{{%app_device_token}}', ['expoToken'], false);
        $this->createIndex(null, '{{%app_device_token}}', ['installationId'], false);
        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
      $this->dropTableIfExists('{{%app_device_token}}');
        return true;
    }
}
