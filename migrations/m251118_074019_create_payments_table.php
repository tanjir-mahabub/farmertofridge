<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m251118_074019_create_payments_table migration.
 */
class m251118_074019_create_payments_table extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createTable('{{%payments}}', [
            'id' => $this->primaryKey(),
            'completed_week_end_date' => $this->text()->null(),
        ]);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%payments}}');
        return true;
    }
}
