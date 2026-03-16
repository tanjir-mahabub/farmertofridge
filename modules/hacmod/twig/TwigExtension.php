<?php

namespace modules\hacmod\twig;

use Craft;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;
use modules\hacmod\CustomFunctions;


class TwigExtension extends AbstractExtension
{
    public function __construct() {
        
    }

    public function getFilters(): array
    {
        return [
            // First argument is the filter name; second is a callable:
            new TwigFilter('array_column','array_column'),
            new TwigFilter('parseDate', [$this, 'parseDate']),
        ];
    }

    /**
     * Parse a date string that may be in various formats (DD/MM/YYYY, MM/DD/YYYY, Y-m-d, etc.)
     *
     * @param string|null $dateString The date string to parse
     * @param string $outputFormat The desired output format (default: 'd M Y')
     * @return string The formatted date or the original string if parsing fails
     */
    public function parseDate($dateString, string $outputFormat = 'd M Y'): string
    {
        if (empty($dateString)) {
            return '';
        }

        // If it's already a DateTime object, just format it
        if ($dateString instanceof \DateTime || $dateString instanceof \DateTimeInterface) {
            return $dateString->format($outputFormat);
        }

        // Try common date formats
        $formats = [
            'd/m/Y',      // 31/12/2025 (DD/MM/YYYY)
            'd-m-Y',      // 31-12-2025
            'Y-m-d',      // 2025-12-31
            'm/d/Y',      // 12/31/2025 (MM/DD/YYYY)
            'd/m/Y H:i',  // 31/12/2025 14:30
            'd/m/Y H:i:s', // 31/12/2025 14:30:00
            'Y-m-d H:i:s', // 2025-12-31 14:30:00
        ];

        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $dateString);
            if ($date !== false) {
                return $date->format($outputFormat);
            }
        }

        // Try PHP's strtotime as a fallback
        $timestamp = strtotime($dateString);
        if ($timestamp !== false) {
            return date($outputFormat, $timestamp);
        }

        // Return original string if all parsing fails
        return $dateString;
    }

    public function getFunctions(): array
    {
        return [
            // First argument is the function name; second is a callable:
            //new TwigFunction('fdfn', [CustomFunctions::class,'folderFind']),
            //new TwigFunction('fdcr', [CustomFunctions::class,'folderCreate']),
            new TwigFunction('getimg', function($id, $size = '') {
                $img = \craft\elements\Asset::find()
                ->kind('image')
                ->id($id)
                ->one();
                return $img->getUrl($size) ?? 'invalid image or size';
            }),
            new TwigFunction('getfield', [CustomFunctions::class,'getfield']),
            new TwigFunction('fieldInstructions', [CustomFunctions::class,'fieldInstructions']),
            new TwigFunction('fieldError', function($fieldname, $msg = '') {
                ob_start(); ?>
                <div id="error-msg-<?= $fieldname ?>" class="error-msg" hidden="hidden"><?= $msg ?></div>
                <?php
                return new \Twig\Markup(ob_get_clean(),'UTF-8');
            }),
            new TwigFunction('finish','exit'),
            new TwigFunction('moneyvalue', [CustomFunctions::class,'moneyvalue']),
            new TwigFunction('is_int', function($value) {
                return is_numeric($value) && is_int($value + 0);
            }),
            new TwigFunction('dirname', function($path){
                if (!str_contains($path,".")) {
                    $path .= "/index.twig";
                }
                return dirname($path) . "/"; 
            }),
            new TwigFunction('duplicate_matrix_block', function($matrixBlockA) {

                $matrixBlockB = new craft\elements\MatrixBlock();
                $matrixBlockB->fieldId = $matrixBlockA->fieldId;
                $matrixBlockB->typeId = $matrixBlockA->typeId;
                $matrixBlockB->ownerId = $matrixBlockA->ownerId;
                $matrixBlockB->siteId = $matrixBlockA->siteId;
                $matrixBlockB->enabled = $matrixBlockA->enabled;
                $matrixBlockB->sortOrder = $matrixBlockA->sortOrder;
                $matrixBlockB->setFieldValues($matrixBlockA->getFieldValues());

                return $matrixBlockB; //Craft::$app->getElements()->saveElement($matrixBlockB);
            }),
            new TwigFunction('tinymce', function($field = false) {
                $oldMode = Craft::$app->view->getTemplateMode();
                //Craft::$app->view->setTemplateMode('cp');
                $basefield = Craft::$app->getFields()->getFieldByHandle('textTest');
                $html = $basefield->getInputHtml($field);
                //Craft::$app->view->setTemplateMode($oldMode);
                return $html;
            }),
            new TwigFunction('sharedvendor', function() {
                return \craft\elements\Entry::find()->section('vendors')->search("title:sharedvendor")->one();
            }),
            new TwigFunction('isVendor', function() {
                $groups = array_column(Craft::$app->getUser()->getIdentity()->getGroups(), 'handle');
                return in_array('vendors', $groups);
            }),
            new TwigFunction('getVendor', function() {
                return Craft::$app->getUser()->getIdentity()->vendorId->one() ?? false;
            }),
            new TwigFunction('shopCarouselSectionsSafe', function(string $globalHandle = 'shopPage', string $fieldHandle = 'shopCarouselSections') {
                try {
                    $set = Craft::$app->getGlobals()->getSetByHandle($globalHandle);
                    if (!$set) {
                        return [];
                    }

                    $query = $set->getFieldValue($fieldHandle);
                    if ($query && method_exists($query, 'all')) {
                        return $query->all();
                    }

                    return [];
                } catch (\Throwable $e) {
                    Craft::warning('Unable to read ' . $globalHandle . '.' . $fieldHandle . ': ' . $e->getMessage(), 'shop-carousel');
                    return [];
                }
            }),
            new TwigFunction('get_images_json', function($images, $size = "") {
                $image_arr = [];
                foreach ($images as $image) {
                    $image_arr[] = [
                        "id" => $image->id,
                        "url" => $image->getUrl($size),
                        "filename" => $image->filename
                    ];
                }
                return json_encode($image_arr);
            }),
            new TwigFunction('butcherGetRates', [CustomFunctions::class,'butcherGetRates']),
            new TwigFunction('butcherGetOrders', [CustomFunctions::class,'butcherGetOrders']),
            new TwigFunction('zoneHasSuburb', [CustomFunctions::class,'zoneHasSuburb']),
            new TwigFunction('suburbGetMethods', [CustomFunctions::class,'suburbGetMethods']),
            new TwigFunction('productsQuery', [CustomFunctions::class,'productsQuery']),
            new TwigFunction('productGetCutsheet', [CustomFunctions::class,'productGetCutsheet']),
            
            new TwigFunction('getProductById', [CustomFunctions::class,'getProductById']),
            new TwigFunction('productGetSuburbDeliveryMethods', [CustomFunctions::class,'productGetSuburbDeliveryMethods']),
            new TwigFunction('productGetPickupMethods', [CustomFunctions::class,'productGetPickupMethods']),
            new TwigFunction('productGetPrices', [CustomFunctions::class,'productGetPrices']),
           new TwigFunction('productGetKgPrice', function($product, bool $withDiscountInfo = false) {
                $price_data = CustomFunctions::productGetPrices($product, true, $withDiscountInfo);

                if (!$product) {
                    return $withDiscountInfo ? [] : 0;
                }

                if ($product->type->handle === "productBox") {
                    // Per-kg data is always under key "1"
                    return $price_data["1"] ?? ($withDiscountInfo ? [
                        'original'       => 0,
                        'final'          => 0,
                        'discountAmount' => 0,
                        'hasDiscount'    => false,
                    ] : 0);
                }

                if ($product->type->handle === "wholeAnimal") {
                    // All portions with or without discount info
                    return $price_data ?? ($withDiscountInfo ? [] : 0);
                }

                return $withDiscountInfo ? [] : 0;
            }),
            
        ];
    }

    public function getTests(): array
    {
        return [];
    }
}

?>
