<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\fields\Dropdown;
use yii\db\Query;

/**
 * Adds "Multi Filter" option to Shop Page carousel filter type dropdown.
 */
class m260305_000005_add_multi_filter_carousel_type extends Migration
{
    public function safeUp(): bool
    {
        $fieldsService = Craft::$app->getFields();

        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
        if (!$matrixField) {
            Craft::warning('shopCarouselSections field not found. Skipping.', __METHOD__);
            return true;
        }

        $blockTypeUid = (new Query())
            ->select(['uid'])
            ->from('{{%matrixblocktypes}}')
            ->where(['fieldId' => $matrixField->id, 'handle' => 'carouselSection'])
            ->scalar();

        if (!$blockTypeUid) {
            Craft::warning('carouselSection block type not found. Skipping.', __METHOD__);
            return true;
        }

        $context = 'matrixBlockType:' . $blockTypeUid;

        $filterTypeFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterType', 'context' => $context])
            ->scalar();

        if (!$filterTypeFieldId) {
            Craft::warning('carouselFilterType field not found. Skipping.', __METHOD__);
            return true;
        }

        $filterTypeField = $fieldsService->getFieldById((int)$filterTypeFieldId);
        if (!$filterTypeField instanceof Dropdown) {
            Craft::warning('carouselFilterType is not a Dropdown field. Skipping.', __METHOD__);
            return true;
        }

        $options = $filterTypeField->options ?? [];
        $hasMulti = false;
        foreach ($options as $option) {
            if (($option['value'] ?? null) === 'multi_filter') {
                $hasMulti = true;
                break;
            }
        }

        if (!$hasMulti) {
            $options[] = [
                'label' => 'Multi Filter',
                'value' => 'multi_filter',
                'default' => false,
            ];
            $filterTypeField->options = $options;

            if (!$fieldsService->saveField($filterTypeField)) {
                Craft::error('Failed to save carouselFilterType: ' . json_encode($filterTypeField->getErrors()), __METHOD__);
                return false;
            }
        }

        $filterValueFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterValue', 'context' => $context])
            ->scalar();

        if ($filterValueFieldId) {
            $filterValueField = $fieldsService->getFieldById((int)$filterValueFieldId);
            if ($filterValueField && strpos((string)$filterValueField->instructions, 'multi_filter') === false) {
                $suffix = ' | multi_filter: "product_type=wholeAnimal,productBox;animal_category=lamb,beef;price_range=0-300;search=lamb;freezer_size=tinyfreezer;additives=glutenfree,noMsg;attributes=Black Angus,Grass Fed (or IDs);max_weight=20;most_popular=1;per_farm=1;random=0"';
                $filterValueField->instructions = trim((string)$filterValueField->instructions . $suffix);
                if (!$fieldsService->saveField($filterValueField)) {
                    Craft::error('Failed to save carouselFilterValue instructions: ' . json_encode($filterValueField->getErrors()), __METHOD__);
                    return false;
                }
            }
        }

        return true;
    }

    public function safeDown(): bool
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
        $filterTypeFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterType', 'context' => $context])
            ->scalar();

        if (!$filterTypeFieldId) {
            return true;
        }

        $filterTypeField = $fieldsService->getFieldById((int)$filterTypeFieldId);
        if (!$filterTypeField instanceof Dropdown) {
            return true;
        }

        $options = array_values(array_filter(
            $filterTypeField->options ?? [],
            fn($option) => (($option['value'] ?? null) !== 'multi_filter')
        ));
        $filterTypeField->options = $options;

        return $fieldsService->saveField($filterTypeField);
    }
}
