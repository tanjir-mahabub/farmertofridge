<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\fields\Dropdown;
use yii\db\Query;

/**
 * Adds "Most Popular Packs (1 per farm)" as a carousel filter type.
 */
class m260305_000004_add_most_popular_filter_type extends Migration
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
        $exists = false;
        foreach ($options as $option) {
            if (($option['value'] ?? null) === 'most_popular') {
                $exists = true;
                break;
            }
        }

        if (!$exists) {
            $options[] = [
                'label' => 'Most Popular Packs (1 per farm)',
                'value' => 'most_popular',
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
            if ($filterValueField && strpos((string)$filterValueField->instructions, 'most_popular') === false) {
                $suffix = ' | most_popular: set per-farm cap (e.g. "1" for 1 product per farm, "2" for 2)';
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
            fn($option) => (($option['value'] ?? null) !== 'most_popular')
        ));
        $filterTypeField->options = $options;

        return $fieldsService->saveField($filterTypeField);
    }
}
