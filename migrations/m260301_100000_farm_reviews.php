<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * m260301_100000_farm_reviews migration.
 */
class m260301_100000_farm_reviews extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        // Create farm reviews table
        $this->createTable('{{%farm_reviews}}', [
            'id' => $this->primaryKey(),
            'farmId' => $this->integer()->notNull(),
            'customerId' => $this->integer()->notNull(),
            'orderId' => $this->integer()->null(),
            'ratingOverall' => $this->tinyInteger()->notNull(),
            'ratingQuality' => $this->tinyInteger()->null(),
            'ratingShipping' => $this->tinyInteger()->null(),
            'title' => $this->string(255)->null(),
            'body' => $this->text()->null(),
            'isPublic' => $this->tinyInteger(1)->defaultValue(1),
            'status' => "ENUM('pending','approved','rejected') DEFAULT 'approved'",
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, '{{%farm_reviews}}', 'farmId');
        $this->createIndex(null, '{{%farm_reviews}}', 'customerId');
        $this->createIndex(null, '{{%farm_reviews}}', ['farmId', 'status']);

        // Create farm review replies table
        $this->createTable('{{%farm_review_replies}}', [
            'id' => $this->primaryKey(),
            'reviewId' => $this->integer()->notNull(),
            'userId' => $this->integer()->notNull(),
            'body' => $this->text()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
        ]);

        // One reply per review
        $this->createIndex(null, '{{%farm_review_replies}}', 'reviewId', true);

        return true;
    }

    /**
     * @inheritdoc
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%farm_review_replies}}');
        $this->dropTableIfExists('{{%farm_reviews}}');
        return true;
    }
}
