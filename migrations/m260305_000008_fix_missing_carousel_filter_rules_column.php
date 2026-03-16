<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use yii\db\Query;

/**
 * Repairs missing matrix content column for carouselFilterRules field.
 */
class m260305_000008_fix_missing_carousel_filter_rules_column extends Migration
{
    public function safeUp(): bool
    {
        $db = Craft::$app->getDb();

        $field = (new Query())
            ->select(['id', 'context', 'columnSuffix'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterRules'])
            ->orderBy(['id' => SORT_DESC])
            ->one();

        if (!$field || empty($field['context']) || empty($field['columnSuffix'])) {
            return true;
        }

        $context = (string)$field['context']; // matrixBlockType:<uid>
        $parts = explode(':', $context, 2);
        if (count($parts) !== 2 || $parts[0] !== 'matrixBlockType') {
            return true;
        }

        $blockTypeUid = $parts[1];
        $blockType = (new Query())
            ->select(['fieldId', 'handle'])
            ->from('{{%matrixblocktypes}}')
            ->where(['uid' => $blockTypeUid])
            ->one();

        if (!$blockType || empty($blockType['fieldId']) || empty($blockType['handle'])) {
            return true;
        }

        $matrixFieldHandle = (new Query())
            ->select(['handle'])
            ->from('{{%fields}}')
            ->where(['id' => (int)$blockType['fieldId']])
            ->scalar();

        if (!$matrixFieldHandle) {
            return true;
        }

        $contentTable = $db->tablePrefix . 'matrixcontent_' . $matrixFieldHandle;
        $columnName = 'field_' . $blockType['handle'] . '_carouselFilterRules_' . $field['columnSuffix'];

        $schema = $db->getSchema()->getTableSchema($contentTable, true);
        if (!$schema) {
            return true;
        }

        if (!isset($schema->columns[$columnName])) {
            $this->addColumn($contentTable, $columnName, $this->text()->null());
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}

