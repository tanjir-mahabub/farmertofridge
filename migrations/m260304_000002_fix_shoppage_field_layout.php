<?php

namespace craft\contentmigrations;

use Craft;
use craft\db\Migration;
use craft\elements\GlobalSet;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use yii\db\Query;

/**
 * Re-assigns the shopCarouselSections matrix field to the Shop Page global set layout.
 */
class m260304_000002_fix_shoppage_field_layout extends Migration
{
    public function safeUp(): bool
    {
        try {
            $fieldsService  = Craft::$app->getFields();
            $globalsService = Craft::$app->getGlobals();

            // Get the global set
            $globalSet = $globalsService->getSetByHandle('shopPage');
            if (!$globalSet) {
                echo "  ERROR: shopPage global set not found.\n";
                return false;
            }
            echo "  Found global set id={$globalSet->id}\n";

            // Get the matrix field
            $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
            if (!$matrixField) {
                echo "  ERROR: shopCarouselSections field not found.\n";
                return false;
            }
            echo "  Found matrix field id={$matrixField->id} uid={$matrixField->uid}\n";

            // Delete existing layout if any
            if ($globalSet->fieldLayoutId) {
                $existing = $fieldsService->getLayoutById($globalSet->fieldLayoutId);
                if ($existing) {
                    $fieldsService->deleteLayout($existing);
                    echo "  Deleted old layout id={$globalSet->fieldLayoutId}\n";
                }
            }

            // Create a fresh layout with the matrix field
            $layout = new FieldLayout(['type' => GlobalSet::class]);
            $tab    = new FieldLayoutTab(['name' => 'Carousels']);
            $layout->setTabs([$tab]);
            $tab->setElements([
                Craft::createObject([
                    'class'    => \craft\fieldlayoutelements\CustomField::class,
                    'fieldUid' => $matrixField->uid,
                ]),
            ]);

            if (!$fieldsService->saveLayout($layout)) {
                echo '  ERROR saving layout: ' . json_encode($layout->getErrors()) . "\n";
                return false;
            }
            echo "  Saved new layout id={$layout->id}\n";

            // Attach to global set
            $globalSet->fieldLayoutId = $layout->id;
            if (!$globalsService->saveSet($globalSet)) {
                echo '  ERROR saving global set: ' . json_encode($globalSet->getErrors()) . "\n";
                return false;
            }
            echo "  Global set updated — fieldLayoutId={$layout->id}\n";

            echo "  Done — check Globals > Shop Page in the CP.\n";
            return true;
        } catch (\Throwable $e) {
            echo 'EXCEPTION: ' . $e->getMessage() . "\n";
            echo $e->getFile() . ':' . $e->getLine() . "\n";
            return false;
        }
    }

    public function safeDown(): bool
    {
        return true;
    }
}
