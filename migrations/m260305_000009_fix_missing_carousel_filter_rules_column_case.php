<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;

/**
 * Ensures matrixcontent_shopcarouselsections has the carouselFilterRules column.
 */
class m260305_000009_fix_missing_carousel_filter_rules_column_case extends Migration
{
    public function safeUp(): bool
    {
        $db = Craft::$app->getDb();
        $table = $db->tablePrefix . 'matrixcontent_shopcarouselsections';
        $column = 'field_carouselSection_carouselFilterRules_iarhfvex';

        $schema = $db->getSchema()->getTableSchema($table, true);
        if (!$schema) {
            return true;
        }

        if (!isset($schema->columns[$column])) {
            $this->addColumn($table, $column, $this->text()->null());
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}

