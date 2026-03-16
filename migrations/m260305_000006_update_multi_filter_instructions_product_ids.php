<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use yii\db\Query;

/**
 * Updates carousel filter instructions to include product_ids in multi_filter examples.
 */
class m260305_000006_update_multi_filter_instructions_product_ids extends Migration
{
    public function safeUp(): bool
    {
        $fieldsService = Craft::$app->getFields();

        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
        if (!$matrixField) {
            return true;
        }

        $blockTypeUid = (new Query())
            ->select(['uid'])
            ->from('{{%matrixblocktypes}}')
            ->where(['fieldId' => $matrixField->id, 'handle' => 'carouselSection'])
            ->scalar();

        if (!$blockTypeUid) {
            return true;
        }

        $context = 'matrixBlockType:' . $blockTypeUid;
        $filterValueFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterValue', 'context' => $context])
            ->scalar();

        if (!$filterValueFieldId) {
            return true;
        }

        $filterValueField = $fieldsService->getFieldById((int)$filterValueFieldId);
        if (!$filterValueField) {
            return true;
        }

        $instructions = (string)$filterValueField->instructions;
        if (strpos($instructions, 'product_ids=') === false) {
            $instructions = trim($instructions . ' | multi_filter product_ids example: "product_ids=7161,9297,22430"');
            $filterValueField->instructions = $instructions;
            return $fieldsService->saveField($filterValueField);
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}

