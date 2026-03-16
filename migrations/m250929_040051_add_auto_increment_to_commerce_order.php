<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250929_040051_add_auto_increment_to_commerce_order migration.
 */
class m250929_040051_add_auto_increment_to_commerce_order extends Migration
{
    /**
     * @inheritdoc
     */
     public function safeUp()
    {
        $this->execute("ALTER TABLE {{%commerce_orders}} AUTO_INCREMENT = 10001");
    }

    public function safeDown()
    {
        // optional: roll back to next after current MAX(id)
        $max = (new \craft\db\Query())->from('{{%commerce_orders}}')->max('id');
        $next = (int)$max + 1;
        $this->execute("ALTER TABLE {{%commerce_orders}} AUTO_INCREMENT = {$next}");
    }
}
