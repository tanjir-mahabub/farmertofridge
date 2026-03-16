<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\elements\MatrixBlock;
use yii\db\Query;

/**
 * Seeds the Shop Page carousel sections from a local snapshot.
 */
class m260306_000012_seed_shop_page_sections_snapshot extends Migration
{
    public function safeUp(): bool
    {
        $globalsService = Craft::$app->getGlobals();
        $fieldsService = Craft::$app->getFields();
        $elementsService = Craft::$app->getElements();
        $sitesService = Craft::$app->getSites();

        $shopPage = $globalsService->getSetByHandle('shopPage');
        if (!$shopPage) {
            Craft::warning('shopPage global set not found. Skipping seeder.', __METHOD__);
            return true;
        }

        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
        if (!$matrixField) {
            Craft::warning('shopCarouselSections field not found. Skipping seeder.', __METHOD__);
            return true;
        }

        $blockType = null;
        foreach ($matrixField->getBlockTypes() as $bt) {
            if ($bt->handle === 'carouselSection') {
                $blockType = $bt;
                break;
            }
        }
        if (!$blockType) {
            Craft::warning('carouselSection block type not found. Skipping seeder.', __METHOD__);
            return true;
        }

        // Ensure matrixcontent columns exist for this environment's field suffixes.
        $fieldLayout = $blockType->getFieldLayout();
        $customFields = $fieldLayout ? $fieldLayout->getCustomFields() : [];
        $this->ensureMatrixContentColumns(
            $matrixField->handle,
            $blockType->handle,
            (string)$blockType->uid,
            (int)($blockType->fieldLayoutId ?? 0),
            $customFields
        );

        $existingBlocks = MatrixBlock::find()
            ->fieldId((int)$matrixField->id)
            ->ownerId((int)$shopPage->id)
            ->status(null)
            ->site('*')
            ->all();

        foreach ($existingBlocks as $existing) {
            $elementsService->deleteElement($existing, true);
        }

        $primarySiteId = (int)$sitesService->getPrimarySite()->id;
        $sections = $this->seedSections();

        foreach ($sections as $index => $row) {
            $title = trim((string)($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $block = new MatrixBlock();
            $block->fieldId = (int)$matrixField->id;
            $block->ownerId = (int)$shopPage->id;
            $block->primaryOwnerId = (int)$shopPage->id;
            $block->siteId = $primarySiteId;
            $block->typeId = (int)$blockType->id;

            $rules = [];
            if (!empty($row['rules']) && is_array($row['rules'])) {
                foreach ($row['rules'] as $rule) {
                    if (!is_array($rule)) {
                        continue;
                    }
                    $ruleType = trim((string)($rule['type'] ?? ''));
                    $ruleValue = trim((string)($rule['value'] ?? ''));
                    if ($ruleType !== '' && $ruleValue !== '') {
                        $rules[] = [
                            'filterType' => $ruleType,
                            'filterValue' => $ruleValue,
                        ];
                    }
                }
            }

            $block->setFieldValue('carouselEnabled', (bool)($row['enabled'] ?? true));
            $block->setFieldValue('carouselTitle', $title);
            $block->setFieldValue('carouselEmoji', (string)($row['emoji'] ?? ''));
            $block->setFieldValue('carouselTagline', (string)($row['tagline'] ?? ''));
            $block->setFieldValue('carouselFilterType', (string)($row['filterType'] ?? 'all'));
            $block->setFieldValue('carouselFilterValue', (string)($row['filterValue'] ?? ''));
            $block->setFieldValue('carouselItemLimit', (int)($row['itemLimit'] ?? 16));
            $block->setFieldValue('carouselAccentText', (string)($row['accentText'] ?? ''));
            $block->setFieldValue('carouselFilterRules', $rules);

            if (!$elementsService->saveElement($block, false)) {
                Craft::error('Failed seeding section "' . $title . '": ' . json_encode($block->getErrors()), __METHOD__);
                return false;
            }

            Craft::$app->getDb()->createCommand()
                ->update('{{%matrixblocks_owners}}', ['sortOrder' => $index + 1], [
                    'blockId' => (int)$block->id,
                    'ownerId' => (int)$shopPage->id,
                ])
                ->execute();
        }

        Craft::info('Shop Page sections seeded from snapshot.', __METHOD__);
        return true;
    }

    public function safeDown(): bool
    {
        return true;
    }

    /**
     * Snapshot from local dev DB (shopPage global set).
     */
    private function seedSections(): array
    {
        return [
            [
                'enabled' => true,
                'title' => 'Sales here we go!',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'on_sale',
                'filterValue' => '1',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Slow Cooker Selections',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'multi_filter',
                'filterValue' => 'product_type=productBox;search=slow cook cuts mix;search=silverside;search=gravy beef',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [
                    ['type' => 'product_type', 'value' => 'productBox'],
                    ['type' => 'search', 'value' => 'slow cook cuts mix'],
                    ['type' => 'search', 'value' => 'silverside'],
                    ['type' => 'search', 'value' => 'gravy beef'],
                ],
            ],
            [
                'enabled' => true,
                'title' => 'Grilling and Chilling',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'multi_filter',
                'filterValue' => 'product_type=productBox;search=scotch fillet;search=prime cuts mix;search=porterhouse',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [
                    ['type' => 'product_type', 'value' => 'productBox'],
                    ['type' => 'search', 'value' => 'scotch fillet'],
                    ['type' => 'search', 'value' => 'prime cuts mix'],
                    ['type' => 'search', 'value' => 'porterhouse'],
                ],
            ],
            [
                'enabled' => true,
                'title' => 'Something a bit... random',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'random',
                'filterValue' => '1',
                'itemLimit' => 30,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => "Don't go bacon my heart",
                'emoji' => '',
                'tagline' => 'pork and pork combo boxes',
                'filterType' => 'multi_filter',
                'filterValue' => 'animal_category=pork;product_type=productBox',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [
                    ['type' => 'animal_category', 'value' => 'pork'],
                    ['type' => 'product_type', 'value' => 'productBox'],
                ],
            ],
            [
                'enabled' => true,
                'title' => 'The steaks are high',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'price_range',
                'filterValue' => '300-500',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Most popular packs',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'most_popular',
                'filterValue' => '1',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Farmer To Fridge picks',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'choose_products',
                'filterValue' => '165810,73000,64591,123686,165800,165768,160678,73010,93323,177396,109301,126590,106576,166423,85949,154873,154861,154880,154868,114343,90893,97110,97103,154846,73013,95719,73354',
                'itemLimit' => 26,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'not meat..',
                'emoji' => '',
                'tagline' => "Everything that isn't meat",
                'filterType' => 'animal_category',
                'filterValue' => 'fruit,vegetables,eggs',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Cool Combos',
                'emoji' => '',
                'tagline' => 'Products with more than one category (e.g. beef + lamb)',
                'filterType' => 'animal_category',
                'filterValue' => 'beef,lamb',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Fill that Chest Freezer',
                'emoji' => '',
                'tagline' => '20kg+ sizes',
                'filterType' => 'freezer_size',
                'filterValue' => '20,0-100',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Small freezer friendly',
                'emoji' => '',
                'tagline' => '5kg sized and under',
                'filterType' => 'max_weight',
                'filterValue' => '5',
                'itemLimit' => 16,
                'accentText' => '#b90428',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Making ends Meat',
                'emoji' => '',
                'tagline' => 'boxes under $200',
                'filterType' => 'price_range',
                'filterValue' => '100-200',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Lambtastic',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'animal_category',
                'filterValue' => 'lamb',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Big bulk boxes',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'product_type',
                'filterValue' => 'wholeAnimal',
                'itemLimit' => 16,
                'accentText' => 'text-green-800',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Big bulk boxes',
                'emoji' => ':package:',
                'tagline' => '',
                'filterType' => 'product_type',
                'filterValue' => 'wholeAnimal',
                'itemLimit' => 16,
                'accentText' => '',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Lambtastic',
                'emoji' => ':sheep:',
                'tagline' => '',
                'filterType' => 'search',
                'filterValue' => 'lamb',
                'itemLimit' => 16,
                'accentText' => '',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Making ends Meat',
                'emoji' => ':moneybag:',
                'tagline' => '',
                'filterType' => 'price_range',
                'filterValue' => '0-200',
                'itemLimit' => 6,
                'accentText' => '',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Cool Combos',
                'emoji' => '',
                'tagline' => '',
                'filterType' => 'animal_category',
                'filterValue' => 'lamb,beef',
                'itemLimit' => 16,
                'accentText' => '',
                'rules' => [],
            ],
            [
                'enabled' => true,
                'title' => 'Most popular eggs',
                'emoji' => ':fire:',
                'tagline' => '',
                'filterType' => 'search',
                'filterValue' => 'eggs',
                'itemLimit' => 30,
                'accentText' => '',
                'rules' => [],
            ],
        ];
    }

    private function ensureMatrixContentColumns(
        string $matrixFieldHandle,
        string $blockTypeHandle,
        string $blockTypeUid,
        int $blockTypeFieldLayoutId,
        array $customFields
    ): void
    {
        $db = Craft::$app->getDb();
        $tableCandidates = array_values(array_unique([
            '{{%matrixcontent_' . $matrixFieldHandle . '}}',
            '{{%matrixcontent_' . strtolower($matrixFieldHandle) . '}}',
        ]));

        $table = null;
        $schema = null;
        foreach ($tableCandidates as $candidate) {
            $candidateSchema = $db->getSchema()->getTableSchema($candidate, true);
            if ($candidateSchema) {
                $table = $candidate;
                $schema = $candidateSchema;
                break;
            }
        }

        if (!$schema) {
            Craft::warning(
                'Matrix content table not found for handle ' . $matrixFieldHandle . '. Tried: ' . implode(', ', $tableCandidates),
                __METHOD__
            );
            return;
        }

        $targetHandles = [
            'carouselTitle',
            'carouselEmoji',
            'carouselTagline',
            'carouselFilterType',
            'carouselFilterValue',
            'carouselItemLimit',
            'carouselAccentText',
            'carouselEnabled',
            'carouselFilterRules',
        ];

        $handleSet = array_fill_keys($targetHandles, true);
        $fieldsByHandle = [];

        foreach ($customFields as $customField) {
            $handle = trim((string)($customField->handle ?? ''));
            $suffix = trim((string)($customField->columnSuffix ?? ''));
            if ($handle !== '' && $suffix !== '' && isset($handleSet[$handle])) {
                $fieldsByHandle[$handle] = [
                    'handle' => $handle,
                    'columnSuffix' => $suffix,
                ];
            }
        }

        if (count($fieldsByHandle) < count($targetHandles)) {
            $context = 'matrixBlockType:' . $blockTypeUid;
            $rows = (new Query())
                ->select(['handle', 'columnSuffix'])
                ->from('{{%fields}}')
                ->where(['context' => $context])
                ->andWhere(['handle' => $targetHandles])
                ->all();

            foreach ($rows as $row) {
                $handle = trim((string)($row['handle'] ?? ''));
                $suffix = trim((string)($row['columnSuffix'] ?? ''));
                if ($handle !== '' && $suffix !== '' && isset($handleSet[$handle])) {
                    $fieldsByHandle[$handle] = [
                        'handle' => $handle,
                        'columnSuffix' => $suffix,
                    ];
                }
            }
        }

        if (count($fieldsByHandle) < count($targetHandles) && $blockTypeFieldLayoutId > 0) {
            $rows = (new Query())
                ->select(['f.handle', 'f.columnSuffix'])
                ->from(['f' => '{{%fields}}'])
                ->innerJoin(['flf' => '{{%fieldlayoutfields}}'], '[[flf.fieldId]] = [[f.id]]')
                ->where(['flf.layoutId' => $blockTypeFieldLayoutId])
                ->andWhere(['f.handle' => $targetHandles])
                ->all();

            foreach ($rows as $row) {
                $handle = trim((string)($row['handle'] ?? ''));
                $suffix = trim((string)($row['columnSuffix'] ?? ''));
                if ($handle !== '' && $suffix !== '' && isset($handleSet[$handle])) {
                    $fieldsByHandle[$handle] = [
                        'handle' => $handle,
                        'columnSuffix' => $suffix,
                    ];
                }
            }
        }

        foreach ($fieldsByHandle as $field) {
            $handle = (string)$field['handle'];
            $suffix = (string)$field['columnSuffix'];
            $columnName = 'field_' . $blockTypeHandle . '_' . $handle . '_' . $suffix;

            if ($this->db->columnExists($table, $columnName)) {
                continue;
            }

            switch ($handle) {
                case 'carouselEmoji':
                    $columnType = $this->string(32)->null();
                    break;
                case 'carouselFilterType':
                    $columnType = $this->string(255)->null();
                    break;
                case 'carouselAccentText':
                    $columnType = $this->string(100)->null();
                    break;
                case 'carouselEnabled':
                    $columnType = $this->tinyInteger(1)->null()->defaultValue(1);
                    break;
                case 'carouselItemLimit':
                    $columnType = $this->double()->null();
                    break;
                default:
                    $columnType = $this->text()->null();
                    break;
            }

            $this->addColumn($table, $columnName, $columnType);
            echo "  Added missing column: {$columnName}\n";
        }
    }
}
