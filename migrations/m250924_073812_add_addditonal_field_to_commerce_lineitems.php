<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m250924_073812_add_addditonal_field_to_commerce_lineitems migration.
 */
class m250924_073812_add_addditonal_field_to_commerce_lineitems extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
          if (!$this->db->columnExists('{{%commerce_lineitems}}', 'shipDay')) {
            $this->addColumn('{{%commerce_lineitems}}', 'shipDay', $this->string()->after('note'));
        }

        if (!$this->db->columnExists('{{%commerce_lineitems}}', 'shipTimeSlot')) {
            $this->addColumn('{{%commerce_lineitems}}', 'shipTimeSlot', $this->string()->after('shipDay'));
        }

        if (!$this->db->columnExists('{{%commerce_lineitems}}', 'portion')) {
            $this->addColumn('{{%commerce_lineitems}}', 'portion', $this->string()->after('shipTimeSlot'));
        }

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
          if ($this->db->columnExists('{{%commerce_lineitems}}', 'portion')) {
            $this->dropColumn('{{%commerce_lineitems}}', 'portion');
        }

        if ($this->db->columnExists('{{%commerce_lineitems}}', 'shipTimeSlot')) {
            $this->dropColumn('{{%commerce_lineitems}}', 'shipTimeSlot');
        }

        if ($this->db->columnExists('{{%commerce_lineitems}}', 'shipDay')) {
            $this->dropColumn('{{%commerce_lineitems}}', 'shipDay');
        }

        return true;
    }
}
