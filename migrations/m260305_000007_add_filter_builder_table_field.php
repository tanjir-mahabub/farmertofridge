<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\fields\Dropdown;
use craft\fields\Table;
use craft\fieldlayoutelements\CustomField;
use yii\db\Query;

/**
 * Adds a user-friendly table-based filter builder to Shop Page carousel blocks.
 */
class m260305_000007_add_filter_builder_table_field extends Migration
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

        // 1) Add "Filter Builder" option to Filter Type dropdown
        $options = $filterTypeField->options ?? [];
        $hasFilterBuilder = false;
        foreach ($options as $option) {
            if (($option['value'] ?? null) === 'filter_builder') {
                $hasFilterBuilder = true;
                break;
            }
        }

        if (!$hasFilterBuilder) {
            $options[] = [
                'label' => 'Filter Builder',
                'value' => 'filter_builder',
                'default' => false,
            ];
            $filterTypeField->options = $options;

            if (!$fieldsService->saveField($filterTypeField)) {
                Craft::error('Failed to save carouselFilterType: ' . json_encode($filterTypeField->getErrors()), __METHOD__);
                return false;
            }
        }

        // 2) Create table field used by Filter Builder mode
        $tableFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterRules', 'context' => $context])
            ->scalar();

        $tableField = $tableFieldId ? $fieldsService->getFieldById((int)$tableFieldId) : null;

        if (!$tableField) {
            $tableField = new Table([
                'name' => 'Filter Builder Rules',
                'handle' => 'carouselFilterRules',
                'instructions' => 'Use "Add Filter" to stack multiple rules. Example values: product_type => wholeAnimal,productBox | animal_category => lamb,beef | additives => glutenfree,noMsg | attributes => Black Angus,Grass Fed (or IDs) | product_ids => 7161,9297 | most_popular => 1 | per_farm => 1 | random => 0',
                'addRowLabel' => 'Add Filter',
                'maxRows' => null,
                'minRows' => null,
                'staticRows' => false,
                'columns' => [
                    'col1' => [
                        'heading' => 'Filter',
                        'handle' => 'filterType',
                        'width' => '35%',
                        'type' => 'dropdown',
                        'options' => [
                            ['label' => 'Product Type', 'value' => 'product_type', 'default' => false],
                            ['label' => 'Animal Category', 'value' => 'animal_category', 'default' => false],
                            ['label' => 'Search', 'value' => 'search', 'default' => false],
                            ['label' => 'Price Range', 'value' => 'price_range', 'default' => false],
                            ['label' => 'Freezer Size', 'value' => 'freezer_size', 'default' => false],
                            ['label' => 'Additives', 'value' => 'additives', 'default' => false],
                            ['label' => 'Attributes', 'value' => 'attributes', 'default' => false],
                            ['label' => 'Max Weight', 'value' => 'max_weight', 'default' => false],
                            ['label' => 'Most Popular Toggle', 'value' => 'most_popular', 'default' => false],
                            ['label' => 'Per Farm Cap', 'value' => 'per_farm', 'default' => false],
                            ['label' => 'Random Toggle', 'value' => 'random', 'default' => false],
                            ['label' => 'Product IDs', 'value' => 'product_ids', 'default' => false],
                        ],
                    ],
                    'col2' => [
                        'heading' => 'Value',
                        'handle' => 'filterValue',
                        'width' => '65%',
                        'type' => 'singleline',
                    ],
                ],
                'defaults' => [],
            ]);
            $tableField->context = $context;
            $tableField->groupId = $filterTypeField->groupId;

            if (!$fieldsService->saveField($tableField)) {
                Craft::error('Failed to save carouselFilterRules: ' . json_encode($tableField->getErrors()), __METHOD__);
                return false;
            }
        }

        // 3) Ensure the table field is on the block layout
        $layoutId = (new Query())
            ->select(['fieldLayoutId'])
            ->from('{{%matrixblocktypes}}')
            ->where(['uid' => $blockTypeUid])
            ->scalar();

        if ($layoutId) {
            $layout = $fieldsService->getLayoutById((int)$layoutId);
            if ($layout) {
                $tabs = $layout->getTabs();
                $alreadyAdded = false;

                foreach ($tabs as $tab) {
                    foreach ($tab->getElements() as $el) {
                        if ($el instanceof CustomField && $el->fieldUid === $tableField->uid) {
                            $alreadyAdded = true;
                            break 2;
                        }
                    }
                }

                if (!$alreadyAdded && !empty($tabs)) {
                    $elements = $tabs[0]->getElements();
                    $elements[] = Craft::createObject([
                        'class' => CustomField::class,
                        'fieldUid' => $tableField->uid,
                    ]);
                    $tabs[0]->setElements($elements);
                    $layout->setTabs($tabs);

                    if (!$fieldsService->saveLayout($layout)) {
                        Craft::error('Failed to update block layout: ' . json_encode($layout->getErrors()), __METHOD__);
                        return false;
                    }
                }
            }
        }

        // 4) Update old filterValue helper text to point users to Filter Builder mode
        $filterValueFieldId = (new Query())
            ->select(['id'])
            ->from('{{%fields}}')
            ->where(['handle' => 'carouselFilterValue', 'context' => $context])
            ->scalar();

        if ($filterValueFieldId) {
            $filterValueField = $fieldsService->getFieldById((int)$filterValueFieldId);
            if ($filterValueField) {
                $instructions = (string)$filterValueField->instructions;
                if (strpos($instructions, 'filter_builder') === false) {
                    $instructions = trim($instructions . ' | filter_builder: use the "Filter Builder Rules" table below (Add Filter button)');
                    $filterValueField->instructions = $instructions;
                    if (!$fieldsService->saveField($filterValueField)) {
                        Craft::error('Failed to update carouselFilterValue instructions: ' . json_encode($filterValueField->getErrors()), __METHOD__);
                        return false;
                    }
                }
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }
}

