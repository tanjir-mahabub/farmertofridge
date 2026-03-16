<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251009_081931_create_becool_zone_location migration.
 */
class m251009_081931_create_becool_zone_location extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Place migration code here...
        
     if (!$this->db->tableExists('{{%becool_zones}}')) {
            $this->createTable('{{%becool_zones}}', [
                'id'                => $this->primaryKey(),
                'zone_id'           => $this->integer()->notNull()->unique(),   // External BeCool zone ID
                'name'              => $this->string(255)->notNull(),           // e.g. TOOWOOMBA
                'region_id'         => $this->integer(),
                'region_name'       => $this->string(255),
                'depot_id'          => $this->integer(),
                'depot_name'        => $this->string(255),
                'depot_code'        => $this->string(32),
                'locations_json'    => $this->json()->notNull()->defaultValue('[]'),
                'time_windows_json' => $this->json()->notNull()->defaultValue('[]'),
                'dateCreated'       => $this->dateTime()->notNull(),
                'dateUpdated'       => $this->dateTime()->notNull(),
                'uid'               => $this->uid(),
            ]);

            $this->createIndex(null, '{{%becool_zones}}', ['zone_id'], true);
            $this->createIndex(null, '{{%becool_zones}}', ['name']);
            $this->createIndex(null, '{{%becool_zones}}', ['region_id']);
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
           if ($this->db->tableExists('{{%becool_zones}}')) {
            $this->dropTable('{{%becool_zones}}');
        }

        return true;
    }
}
