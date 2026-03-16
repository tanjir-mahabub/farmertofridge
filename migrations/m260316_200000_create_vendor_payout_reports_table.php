<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

class m260316_200000_create_vendor_payout_reports_table extends Migration
{
    public const TABLE = '{{%vendor_payout_reports}}';

    public function safeUp(): bool
    {
        if ($this->db->tableExists(self::TABLE)) {
            return true;
        }

        $this->createTable(self::TABLE, [
            'id' => $this->primaryKey(),
            'vendorId' => $this->integer()->notNull(),
            'userId' => $this->integer()->notNull(),
            'dateFrom' => $this->dateTime()->notNull(),
            'dateTo' => $this->dateTime()->notNull(),
            'status' => $this->string(20)->notNull()->defaultValue('pending'),
            'filePath' => $this->string(1024)->null(),
            'errorMessage' => $this->text()->null(),
            'requestedAt' => $this->dateTime()->notNull(),
            'completedAt' => $this->dateTime()->null(),
            'expiresAt' => $this->dateTime()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE, ['vendorId']);
        $this->createIndex(null, self::TABLE, ['userId']);
        $this->createIndex(null, self::TABLE, ['status']);
        $this->createIndex(null, self::TABLE, ['expiresAt']);

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->tableExists(self::TABLE)) {
            $this->dropTable(self::TABLE);
        }

        return true;
    }
}

