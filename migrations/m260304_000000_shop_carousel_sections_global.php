<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\fields\Dropdown;
use craft\fields\Lightswitch;
use craft\fields\Matrix;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\models\FieldGroup;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\elements\GlobalSet;
use craft\models\MatrixBlockType;
use yii\db\Query;

class m260304_000000_shop_carousel_sections_global extends Migration
{
    public function safeUp(): bool
    {
        try {
            return $this->_run();
        } catch (\Throwable $e) {
            Craft::error('Migration failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);
            echo 'ERROR: ' . $e->getMessage() . "\n";
            echo 'File: ' . $e->getFile() . ':' . $e->getLine() . "\n";
            return false;
        }
    }

    private function _run(): bool
    {
        $fieldsService  = Craft::$app->getFields();
        $globalsService = Craft::$app->getGlobals();

        // ------------------------------------------------------------------
        // 1. Field group — reuse if already exists
        // ------------------------------------------------------------------
        echo "  > Creating field group...\n";
        $group = null;
        foreach ($fieldsService->getAllGroups() as $g) {
            if ($g->name === 'Shop Carousels') {
                $group = $g;
                echo "    (reusing existing group id={$g->id})\n";
                break;
            }
        }
        if (!$group) {
            $group = new FieldGroup(['name' => 'Shop Carousels']);
            if (!$fieldsService->saveGroup($group)) {
                echo '    ERROR: ' . json_encode($group->getErrors()) . "\n";
                return false;
            }
            echo "    Created group id={$group->id}\n";
        }

        // ------------------------------------------------------------------
        // 2. Matrix field — skip if already exists
        // ------------------------------------------------------------------
        echo "  > Creating Matrix field...\n";
        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');

        if (!$matrixField) {
            $blockType            = new MatrixBlockType();
            $blockType->name      = 'Carousel Section';
            $blockType->handle    = 'carouselSection';
            $blockType->sortOrder = 1;

            $matrixField = new Matrix([
                'groupId' => $group->id,
                'name'    => 'Carousel Sections',
                'handle'  => 'shopCarouselSections',
            ]);
            $matrixField->setBlockTypes([$blockType]);

            // Validate and dump all errors including block types
            if (!$matrixField->validate()) {
                echo '    MATRIX ERRORS: ' . json_encode($matrixField->getErrors()) . "\n";
                foreach ($matrixField->getBlockTypes() as $bt) {
                    echo '    BLOCK TYPE ERRORS [' . $bt->handle . ']: ' . json_encode($bt->getErrors()) . "\n";
                }
                return false;
            }

            try {
                $result = $fieldsService->saveField($matrixField);
            } catch (\Throwable $e) {
                echo '    EXCEPTION: ' . $e->getMessage() . "\n";
                echo '    ' . $e->getFile() . ':' . $e->getLine() . "\n";
                return false;
            }

            if (!$result) {
                echo '    ERROR after save: ' . json_encode($matrixField->getErrors()) . "\n";
                return false;
            }
            echo "    Created matrix field id={$matrixField->id}\n";
        } else {
            echo "    (reusing existing matrix field id={$matrixField->id})\n";
        }

        // ------------------------------------------------------------------
        // 3. Get the block type UID
        // ------------------------------------------------------------------
        echo "  > Getting block type UID...\n";
        $blockTypeUid = (new Query())
            ->select(['uid'])
            ->from('{{%matrixblocktypes}}')
            ->where(['fieldId' => $matrixField->id, 'handle' => 'carouselSection'])
            ->scalar();

        if (!$blockTypeUid) {
            echo "    ERROR: block type not found for fieldId={$matrixField->id}\n";
            return false;
        }
        echo "    Block type uid={$blockTypeUid}\n";

        $blockTypeContext = 'matrixBlockType:' . $blockTypeUid;

        // ------------------------------------------------------------------
        // 4. Save sub-fields (skip any that already exist for this context)
        // ------------------------------------------------------------------
        echo "  > Creating sub-fields...\n";

        $subFieldDefs = [
            [
                'class'        => PlainText::class,
                'name'         => 'Section Title',
                'handle'       => 'carouselTitle',
                'required'     => true,
            ],
            [
                'class'        => PlainText::class,
                'name'         => 'Emoji',
                'handle'       => 'carouselEmoji',
                'instructions' => 'A single emoji, e.g. 🐄',
            ],
            [
                'class'        => PlainText::class,
                'name'         => 'Tagline',
                'handle'       => 'carouselTagline',
                'instructions' => 'Short description under the heading.',
            ],
            [
                'class'        => Dropdown::class,
                'name'         => 'Filter Type',
                'handle'       => 'carouselFilterType',
                'options'      => [
                    ['label' => 'Product Type',    'value' => 'product_type',    'default' => true],
                    ['label' => 'Keyword Search',  'value' => 'search',          'default' => false],
                    ['label' => 'Price Range',     'value' => 'price_range',     'default' => false],
                    ['label' => 'Freezer Size',    'value' => 'freezer_size',    'default' => false],
                    ['label' => 'Animal Category', 'value' => 'animal_category', 'default' => false],
                    ['label' => 'Max Weight (kg)', 'value' => 'max_weight',      'default' => false],
                    ['label' => 'Random',          'value' => 'random',          'default' => false],
                    ['label' => 'All Products',    'value' => 'all',             'default' => false],
                ],
            ],
            [
                'class'        => PlainText::class,
                'name'         => 'Filter Value',
                'handle'       => 'carouselFilterValue',
                'instructions' => 'product_type: "wholeAnimal,productBox" | search: "lamb" | price_range: "0-200" | freezer_size: "tinyfreezer,topbottomfridge" | animal_category: "lamb" | max_weight: "5" | random/all: leave blank',
            ],
            [
                'class'        => Number::class,
                'name'         => 'Items to Show',
                'handle'       => 'carouselItemLimit',
                'defaultValue' => 16,
                'min'          => 1,
                'max'          => 60,
                'instructions' => 'Max products in carousel (default 16).',
            ],
            [
                'class'        => PlainText::class,
                'name'         => 'Accent Colour Class',
                'handle'       => 'carouselAccentText',
                'instructions' => 'Tailwind class e.g. "text-green-800". Leave blank for default.',
            ],
            [
                'class'        => Lightswitch::class,
                'name'         => 'Enabled',
                'handle'       => 'carouselEnabled',
                'default'      => true,
                'instructions' => 'Uncheck to hide this section without deleting it.',
            ],
        ];

        $savedSubFields = [];
        foreach ($subFieldDefs as $def) {
            $class = $def['class'];
            unset($def['class']);

            // Check if field already exists for this context
            $existing = (new Query())
                ->select(['id'])
                ->from('{{%fields}}')
                ->where(['handle' => $def['handle'], 'context' => $blockTypeContext])
                ->scalar();

            if ($existing) {
                echo "    (skipping {$def['handle']} — already exists)\n";
                $f = $fieldsService->getFieldById((int)$existing);
                if ($f) { $savedSubFields[] = $f; }
                continue;
            }

            /** @var \craft\base\Field $field */
            $field          = new $class($def);
            $field->context = $blockTypeContext;
            $field->groupId = $group->id;

            if (!$fieldsService->saveField($field)) {
                echo "    ERROR saving {$def['handle']}: " . json_encode($field->getErrors()) . "\n";
                return false;
            }
            echo "    Created sub-field {$field->handle} id={$field->id}\n";
            $savedSubFields[] = $field;
        }

        // ------------------------------------------------------------------
        // 5. Field layout for the block type
        // ------------------------------------------------------------------
        echo "  > Creating block type field layout...\n";

        $existingLayoutId = (new Query())
            ->select(['fieldLayoutId'])
            ->from('{{%matrixblocktypes}}')
            ->where(['uid' => $blockTypeUid])
            ->scalar();

        if (!$existingLayoutId && !empty($savedSubFields)) {
            $layoutElements = array_map(fn($f) => Craft::createObject([
                'class'    => \craft\fieldlayoutelements\CustomField::class,
                'fieldUid' => $f->uid,
            ]), $savedSubFields);

            $blockLayout = new FieldLayout(['type' => \craft\elements\MatrixBlock::class]);
            $blockTab = new FieldLayoutTab(['name' => 'Content']);
            // Associate tab with layout first (required before setElements)
            $blockLayout->setTabs([$blockTab]);
            $blockTab->setElements($layoutElements);

            if (!$fieldsService->saveLayout($blockLayout)) {
                echo '    ERROR: ' . json_encode($blockLayout->getErrors()) . "\n";
                return false;
            }

            Craft::$app->getDb()->createCommand()
                ->update('{{%matrixblocktypes}}', ['fieldLayoutId' => $blockLayout->id], ['uid' => $blockTypeUid])
                ->execute();

            echo "    Block layout id={$blockLayout->id} assigned\n";
        } else {
            echo "    (block type layout already set or no sub-fields)\n";
        }

        // ------------------------------------------------------------------
        // 6. Global Set — skip if already exists
        // ------------------------------------------------------------------
        echo "  > Creating global set...\n";
        $globalSet = $globalsService->getSetByHandle('shopPage');

        if (!$globalSet) {
            $globalSet         = new GlobalSet();
            $globalSet->name   = 'Shop Page';
            $globalSet->handle = 'shopPage';

            if (!$globalsService->saveSet($globalSet)) {
                echo '    ERROR: ' . json_encode($globalSet->getErrors()) . "\n";
                return false;
            }
            echo "    Created global set id={$globalSet->id}\n";
        } else {
            echo "    (reusing existing global set id={$globalSet->id})\n";
        }

        // ------------------------------------------------------------------
        // 7. Attach Matrix field to Global Set layout (if not already done)
        // ------------------------------------------------------------------
        echo "  > Attaching field to global set layout...\n";

        if (!$globalSet->fieldLayoutId) {
            $globalLayout = new FieldLayout(['type' => GlobalSet::class]);
            $globalTab = new FieldLayoutTab(['name' => 'Carousels']);
            $globalLayout->setTabs([$globalTab]);
            $globalTab->setElements([
                Craft::createObject([
                    'class'    => \craft\fieldlayoutelements\CustomField::class,
                    'fieldUid' => $matrixField->uid,
                ]),
            ]);

            if (!$fieldsService->saveLayout($globalLayout)) {
                echo '    ERROR: ' . json_encode($globalLayout->getErrors()) . "\n";
                return false;
            }

            $globalSet->fieldLayoutId = $globalLayout->id;
            if (!$globalsService->saveSet($globalSet)) {
                echo '    ERROR: ' . json_encode($globalSet->getErrors()) . "\n";
                return false;
            }
            echo "    Global layout id={$globalLayout->id} assigned\n";
        } else {
            echo "    (global set already has a layout — skipping)\n";
        }

        echo "  Migration completed successfully.\n";
        return true;
    }

    public function safeDown(): bool
    {
        $fieldsService  = Craft::$app->getFields();
        $globalsService = Craft::$app->getGlobals();

        $globalSet = $globalsService->getSetByHandle('shopPage');
        if ($globalSet) {
            Craft::$app->getElements()->deleteElement($globalSet);
        }

        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
        if ($matrixField) { $fieldsService->deleteField($matrixField); }

        foreach (['carouselTitle','carouselEmoji','carouselTagline','carouselFilterType',
                  'carouselFilterValue','carouselItemLimit','carouselAccentText','carouselEnabled'] as $handle) {
            $field = $fieldsService->getFieldByHandle($handle);
            if ($field) { $fieldsService->deleteField($field); }
        }

        foreach ($fieldsService->getAllGroups() as $g) {
            if ($g->name === 'Shop Carousels') {
                $fieldsService->deleteGroup($g);
                break;
            }
        }

        return true;
    }
}
