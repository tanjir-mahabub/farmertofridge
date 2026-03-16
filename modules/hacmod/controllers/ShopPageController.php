<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\commerce\elements\Product;
use craft\elements\GlobalSet;
use craft\elements\MatrixBlock;
use craft\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class ShopPageController extends Controller
{
    private const ALLOWED_EMAILS = [
        'nenad.halfacow@gmail.com',
        'moo@halfacow.farm',
    ];

    private function getDropdownValuesFromField(string $handle): array
    {
        $field = Craft::$app->getFields()->getFieldByHandle($handle);
        if (!$field || !property_exists($field, 'options')) {
            return [];
        }

        $values = [];
        foreach (($field->options ?? []) as $opt) {
            $value = '';
            if (is_object($opt)) {
                $value = trim((string)($opt->value ?? ''));
            } elseif (is_array($opt)) {
                $value = trim((string)($opt['value'] ?? ''));
            }
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    private function requireAllowedUser(): void
    {
        $this->requireLogin();
        $user = Craft::$app->getUser()->getIdentity();
        $email = mb_strtolower(trim((string)($user->email ?? '')));
        if (!in_array($email, self::ALLOWED_EMAILS, true)) {
            throw new ForbiddenHttpException('You are not allowed to access this page.');
        }
    }

    private function getShopPageGlobalSet(): GlobalSet
    {
        $set = Craft::$app->getGlobals()->getSetByHandle('shopPage');
        if (!$set) {
            throw new NotFoundHttpException('Shop Page global set not found.');
        }
        return $set;
    }

    public function actionIndex(): Response
    {
        $this->requireAllowedUser();

        $shopPage = $this->getShopPageGlobalSet();
        $sections = [];

        $blocks = [];
        try {
            $query = $shopPage->shopCarouselSections ?? null;
            $blocks = $query ? $query->all() : [];
        } catch (\Throwable $e) {
            Craft::warning('Unable to read shop carousel sections: ' . $e->getMessage(), __METHOD__);
        }
        foreach ($blocks as $block) {
            $rules = [];
            $rawRules = $block->carouselFilterRules ?? [];
            if (is_array($rawRules)) {
                foreach ($rawRules as $row) {
                    $ruleType = trim((string)($row['filterType'] ?? $row['col1'] ?? ''));
                    $ruleValue = trim((string)($row['filterValue'] ?? $row['col2'] ?? ''));
                    if ($ruleType !== '' && $ruleValue !== '') {
                        $rules[] = ['type' => $ruleType, 'value' => $ruleValue];
                    }
                }
            }

            $sections[] = [
                'enabled' => (bool)($block->carouselEnabled ?? false),
                'title' => (string)($block->carouselTitle ?? ''),
                'emoji' => (string)($block->carouselEmoji ?? ''),
                'tagline' => (string)($block->carouselTagline ?? ''),
                'filterType' => (string)($block->carouselFilterType ?? 'filter_builder'),
                'filterValue' => (string)($block->carouselFilterValue ?? ''),
                'itemLimit' => (int)($block->carouselItemLimit ?: 16),
                'accentText' => (string)($block->carouselAccentText ?? ''),
                'rules' => $rules,
            ];
        }

        $filterTypeOptions = [
            ['value' => 'filter_builder', 'label' => 'Filter Builder (Recommended)'],
            ['value' => 'choose_products', 'label' => 'Choose From All Products'],
            ['value' => 'on_sale', 'label' => 'On Sale Products'],
            ['value' => 'most_popular', 'label' => 'Most Popular Packs (1 per farm)'],
            ['value' => 'multi_filter', 'label' => 'Multi Filter (legacy text)'],
            ['value' => 'product_type', 'label' => 'Product Type'],
            ['value' => 'search', 'label' => 'Keyword Search'],
            ['value' => 'price_range', 'label' => 'Price Range'],
            ['value' => 'freezer_size', 'label' => 'Freezer Size'],
            ['value' => 'animal_category', 'label' => 'Animal Category'],
            ['value' => 'max_weight', 'label' => 'Max Weight (kg)'],
            ['value' => 'random', 'label' => 'Random'],
            ['value' => 'all', 'label' => 'All Products'],
        ];

        $ruleOptions = [
            ['value' => 'product_type', 'label' => 'Product Type', 'hint' => 'wholeAnimal,productBox,normalProduct'],
            ['value' => 'animal_category', 'label' => 'Animal Category', 'hint' => 'lamb,beef,pork'],
            ['value' => 'search', 'label' => 'Search', 'hint' => 'lamb or beef'],
            ['value' => 'price_range', 'label' => 'Price Range', 'hint' => '0-200'],
            ['value' => 'freezer_size', 'label' => 'Freezer Size', 'hint' => 'tinyfreezer,topbottomfridge'],
            ['value' => 'additives', 'label' => 'Additives', 'hint' => 'glutenfree,noMsg'],
            ['value' => 'attributes', 'label' => 'Attributes', 'hint' => 'Black Angus,Grass Fed or IDs'],
            ['value' => 'product_ids', 'label' => 'Product IDs', 'hint' => '7161,9297,22430'],
            ['value' => 'max_weight', 'label' => 'Max Weight', 'hint' => '20'],
            ['value' => 'most_popular', 'label' => 'Most Popular Toggle', 'hint' => '1 or 0'],
            ['value' => 'on_sale', 'label' => 'On Sale Toggle', 'hint' => '1 or 0'],
            ['value' => 'per_farm', 'label' => 'Per Farm Cap', 'hint' => '1'],
            ['value' => 'random', 'label' => 'Random Toggle', 'hint' => '1 or 0'],
        ];

        $productTypeValues = ['wholeAnimal', 'productBox', 'normalProduct'];
        $animalCategoryValues = $this->getDropdownValuesFromField('meatCategoryMultiSelect');
        if (empty($animalCategoryValues)) {
            $animalCategoryValues = ['lamb', 'beef', 'pork', 'chicken'];
        }

        $freezerSizeValues = $this->getDropdownValuesFromField('maxFreezerSize');
        if (!in_array('tinyfreezer', $freezerSizeValues, true)) {
            $freezerSizeValues[] = 'tinyfreezer';
        }

        $additivesValues = $this->getDropdownValuesFromField('cutsheetAdditives');

        $attributeValues = [];
        $attributeEntries = \craft\elements\Entry::find()
            ->section('productAttributes')
            ->status(null)
            ->limit(200)
            ->all();
        foreach ($attributeEntries as $attr) {
            $title = trim((string)($attr->title ?? ''));
            if ($title !== '') {
                $attributeValues[] = $title;
            }
        }
        $attributeValues = array_values(array_unique($attributeValues));

        $productIdOptions = [];
        $allProducts = Product::find()
            ->status(null)
            ->orderBy('title asc')
            ->limit(500)
            ->all();
        foreach ($allProducts as $product) {
            $pid = (int)($product->id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $productIdOptions[] = [
                'value' => (string)$pid,
                'label' => trim((string)($product->title ?? 'Product')) . ' (#' . $pid . ')',
            ];
        }

        $filterValueOptions = [
            'choose_products' => $productIdOptions,
            'product_type' => $productTypeValues,
            'animal_category' => $animalCategoryValues,
            'freezer_size' => $freezerSizeValues,
            'price_range' => ['0-100', '100-200', '200-300', '300-500'],
            'max_weight' => ['5', '10', '15', '20', '25'],
            'most_popular' => ['1', '2', '3'],
            'on_sale' => ['1'],
            'per_farm' => ['1', '2', '3'],
            'random' => ['1', '0'],
            'additives' => $additivesValues,
            'attributes' => $attributeValues,
            'product_ids' => $productIdOptions,
        ];

        return $this->renderTemplate('shop/page-manager/index', [
            'sectionsJson' => json_encode($sections),
            'filterTypeOptionsJson' => json_encode($filterTypeOptions),
            'ruleOptionsJson' => json_encode($ruleOptions),
            'filterValueOptionsJson' => json_encode($filterValueOptions),
            'allowedEmails' => self::ALLOWED_EMAILS,
        ]);
    }

    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireAllowedUser();

        $request = Craft::$app->getRequest();
        $sectionsJson = (string)$request->getBodyParam('sectionsJson', '[]');
        $decoded = json_decode($sectionsJson, true);
        if (!is_array($decoded)) {
            Craft::$app->getSession()->setError('Invalid section payload.');
            return $this->redirect($request->getReferrer() ?: 'adminv2/shop-page-management');
        }

        $shopPage = $this->getShopPageGlobalSet();
        $fieldsService = Craft::$app->getFields();
        $elementsService = Craft::$app->getElements();
        $sitesService = Craft::$app->getSites();

        $matrixField = $fieldsService->getFieldByHandle('shopCarouselSections');
        if (!$matrixField) {
            Craft::$app->getSession()->setError('shopCarouselSections field not found.');
            return $this->redirect($request->getReferrer() ?: 'adminv2/shop-page-management');
        }

        $blockType = null;
        foreach ($matrixField->getBlockTypes() as $bt) {
            if ($bt->handle === 'carouselSection') {
                $blockType = $bt;
                break;
            }
        }
        if (!$blockType) {
            Craft::$app->getSession()->setError('carouselSection block type not found.');
            return $this->redirect($request->getReferrer() ?: 'adminv2/shop-page-management');
        }

        try {
            $existingBlocks = MatrixBlock::find()
                ->fieldId((int)$matrixField->id)
                ->ownerId((int)$shopPage->id)
                ->status(null)
                ->site('*')
                ->all();

            foreach ($existingBlocks as $existing) {
                $elementsService->deleteElement($existing, true);
            }
        } catch (\Throwable $e) {
            Craft::warning('Unable to load existing carousel blocks before save: ' . $e->getMessage(), __METHOD__);
        }

        $primarySiteId = $sitesService->getPrimarySite()->id;
        $allowedFilterTypes = [
            'filter_builder', 'choose_products', 'on_sale', 'most_popular', 'multi_filter', 'product_type', 'search',
            'price_range', 'freezer_size', 'animal_category', 'max_weight', 'random', 'all',
        ];

        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }

            $title = trim((string)($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $filterType = trim((string)($row['filterType'] ?? 'filter_builder'));
            if (!in_array($filterType, $allowedFilterTypes, true)) {
                $filterType = 'filter_builder';
            }

            $rules = [];
            if (isset($row['rules']) && is_array($row['rules'])) {
                foreach ($row['rules'] as $rule) {
                    if (!is_array($rule)) {
                        continue;
                    }
                    $type = trim((string)($rule['type'] ?? ''));
                    $value = trim((string)($rule['value'] ?? ''));
                    if ($type !== '' && $value !== '') {
                        $rules[] = [
                            'filterType' => $type,
                            'filterValue' => $value,
                        ];
                    }
                }
            }

            $block = new MatrixBlock();
            $block->fieldId = (int)$matrixField->id;
            $block->ownerId = (int)$shopPage->id;
            $block->primaryOwnerId = (int)$shopPage->id;
            $block->siteId = (int)$primarySiteId;
            $block->typeId = (int)$blockType->id;

            $block->setFieldValue('carouselEnabled', (bool)($row['enabled'] ?? true));
            $block->setFieldValue('carouselTitle', $title);
            $block->setFieldValue('carouselEmoji', trim((string)($row['emoji'] ?? '')));
            $block->setFieldValue('carouselTagline', trim((string)($row['tagline'] ?? '')));
            $block->setFieldValue('carouselFilterType', $filterType);
            $block->setFieldValue('carouselFilterValue', trim((string)($row['filterValue'] ?? '')));
            $itemLimit = (int)($row['itemLimit'] ?? 16);
            $block->setFieldValue('carouselItemLimit', $itemLimit > 0 ? $itemLimit : 16);
            $block->setFieldValue('carouselAccentText', trim((string)($row['accentText'] ?? '')));
            $block->setFieldValue('carouselFilterRules', $rules);

            if (!$elementsService->saveElement($block, false)) {
                $errorSummary = implode(' ', $block->getErrorSummary(true));
                Craft::$app->getSession()->setError('Could not save section "' . $title . '". ' . $errorSummary);
                return $this->redirect($request->getReferrer() ?: 'adminv2/shop-page-management');
            }
        }

        Craft::$app->getSession()->setNotice('Shop Page sections saved.');
        return $this->redirect($request->getReferrer() ?: 'adminv2/shop-page-management');
    }
}
