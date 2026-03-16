<?php

namespace modules\hacmod;

use Craft;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\helpers\Assets;
use craft\helpers\Json;
use craft\models\VolumeFolder;
use craft\helpers\MoneyHelper;
use craft\elements\Entry;
use craft\elements\Address;
use craft\commerce\elements\Order;
use craft\helpers\Db;
use GuzzleHttp\Client;

class CustomFunctions {


    public static function getProductById($id){
          return Product::find()
            ->id($id)
            ->status(null)
            ->one();
    }

    public static function array_map_deep($array, $callback) {
        if( is_array($array) ) {
            $new = array();
            foreach ($array as $key => $val) {
                if (is_array($val)) {
                    $new[$key] = self::array_map_deep($val, $callback);
                } else {
                    $new[$key] = call_user_func($callback, $val);
                }
            }
            return $new;
        }
        return call_user_func($callback, $array);
    }

    //Convert addresses stored in a "address" field from the maps plugin to Craft's native address element
    public static function googleAddressToCraftAddress($addressField) {

        $countries = Craft::$app->getAddresses()->getCountryRepository()->getList();
        $countryCode = array_search($addressField->country, $countries);

        $address = new Address();
        $address->countryCode = $countryCode;
        $address->administrativeArea = $addressField->state;
        $address->postalCode = $addressField->zip;
        $address->locality = $addressField->city;
        $address->addressLine1 = $addressField->street1;
        $address->addressLine2 = $addressField->street2;
        $address->user_id = null; // Caller should set user_id if needed

        return $address;
    }
    

    public static function getOrderRun($id) {
        return true; //TESTING
        //return $id == null ? null : Entry::find()->section('orderRun')->id($id)->one();
    }

    //Returns the shipping method with the given ID
    public static function getShippingMethod($id) {
        return $id == null ? null : Entry::find()->section('shippingMethods')->id($id)->one();
    }

    //Returns the built-in F2F butcher entry, used for accessing product box cutsheets
    public static function getF2FButcher() {
        $f2f_butcher = Entry::find()->section('businesses')->slug('half-a-cow-online-butcher')->one();
        return $f2f_butcher;
    }

    //Returns the cutsheet being used by the given product (if any)
private static function getProductMeatCategories(craft\commerce\elements\Product $product): array
{
    $vals = [];
    foreach ($product->meatCategoryMultiSelect ?? [] as $opt) {
        if (!empty($opt->selected) && !empty($opt->value)) {
            $vals[] = $opt->value;
        }
    }
    return $vals;
}

public static function productGetCutsheet(craft\commerce\elements\Product $product)
{
    $meatCategories = self::getProductMeatCategories($product);

    switch ($product->type->handle) {
        case 'wholeAnimal':
            $butcherId = $product->butcherId->one()->id ?? null;
            if (!$butcherId) { return null; }
            
             return   Entry::find()
                ->section('cutsheets')
                ->type('default')
                ->butcherId($butcherId)
                ->meatCategoryMultiSelect($meatCategories)
                ->one();
            
           

        case 'productBox':
            $butcherId = self::getF2FButcher()->id ?? null;
            if (!$butcherId) { return null; }

            return Entry::find()
                ->section('cutsheets')
                ->type('productBoxCutsheet')
                ->butcherId($butcherId)
                ->meatCategoryMultiSelect($meatCategories)
                ->one();
    }

    return null;
}

    //Creates a new option for lineitems
    private static function __createLineItemBaseOption($name, $product_types, $default_value, $validator) {
        return [
            "name" => $name,
            "product_types" => $product_types, //what product types this option should be included in, empty array means all product types
            "default_value" => $default_value, //the default value for the option
            "validator" => $validator, // the function to validate this option's value
        ];
    }

    //Returns a list of the options that the given product type should have
    private static function getLineItemBaseOptions($product_type) {

        $options = [
            self::__createLineItemBaseOption("orderRun", [], null, function($id) {
                //order run should either by 'null' (unassigned) or a valid ID
                return is_null($id) || (!is_null(self::getOrderRun($id)));
            }),
            self::__createLineItemBaseOption("packingSelection", ["wholeAnimal","productBox"], null, function($id) {
                return true; //TODO
            }),
            self::__createLineItemBaseOption("wholeAnimalCutSelections", ["wholeAnimal"], [], function($selections) {
                return true; //TODO
            }),
            self::__createLineItemBaseOption("portion", ["wholeAnimal"], (int) 1, function($portion) {
                return true; //TODO
            }),
            self::__createLineItemBaseOption("butcherId", ["wholeAnimal","productBox"], null, function($portion) {
                return true; //TODO
            }),
            /*self::__createLineItemBaseOption("productBoxCutSelections", ["productBox"], [], function($selections) {
                return true; //TODO
            }),*/
        ];

        //Create list of options this lineitem should contain
        $base_options = array_filter($options, fn($op) => (empty($op["product_types"]) || in_array($product_type, $op["product_types"])));

        return $base_options;
    }

    //This function validates and enforces options on all lineitems 
    public static function lineItemEnsureOptions($lineItem) {
        
        $product = $lineItem->purchasable->product;
        $product_type = $lineItem->purchasable->product->type->handle;

        $product_options = self::getLineItemBaseOptions($product_type);

        //Get list of options currently in this lineitem
        $lineitem_options = $lineItem->getOptions();

        //Ensure only options defined in 'product_options' are included
        $product_options_names = array_values(array_column($product_options, "name"));
        $lineitem_options = array_filter($lineitem_options, fn($opName) => in_array($opName, $product_options_names), ARRAY_FILTER_USE_KEY);

        $errors = [];
        foreach($product_options as $product_option) {

            $optionName = $product_option["name"];

            //If the option doesn't exist in the lineitem options, add it with default value
            if (!array_key_exists($optionName, $lineitem_options)) {
                $lineitem_options[$optionName] = $product_option["default_value"];
            }

            $optionValue = $lineitem_options[$optionName];

            //Validate option value
            $validator = $product_option["validator"];
            $isValid = $validator($optionValue);

            if (!$isValid) {
                $errors[] = $optionName;
                continue;
            }

            if (($optionName == "butcherId") && ($optionValue == null)) {
                $lineitem_options["butcherId"] = $product->butcherId->one()->id ?? null;
            }
            
            if ($optionName == "portion") {
                $lineitem_options["portion"] = self::productEnforcePortion($optionValue);
            }
            
        }

        $lineItem->setOptions($lineitem_options);

        return $errors;
    }

    public static function moneyvalue($value) {
        $dec = MoneyHelper::toDecimal($value);
        return ($dec === false) ? 0 : floatval(preg_replace('/[^\d.]/', '',$dec));
    }

    //ensure portion is set to a valid size
    public static function productEnforcePortion($portion) {
        $portion = max(1, min($portion, 8)); //clamp between 1 and 1/8
        $portion = pow(2,ceil(log($portion,2))); //rounded to next power of 2
        return $portion;
    }
    public static function productKgPrice($product,bool $withDiscountInfo = false ){
         $price_data = self::productGetPrices($product, true,$withDiscountInfo);
        //  dd($price_data)   ;
         if ($product->type->handle == "productBox") {
                    return $price_data["1"] ?? 0;
                }
                else if ($product->type->handle == "wholeAnimal") {
                    // dd($price_data);

                    return $price_data ?? 0;

                }
                else if ($product->type->handle == "normalProduct") {
                    // Return the per-kg price or discount info for normalProduct
                    return $withDiscountInfo ? ($price_data["1"] ?? 0) : ($price_data["1"] ?? 0);
                }
                return 0;
    }

    //returns array of prices (per KG) (keys are portion sizes)
public static function productGetPrices(
    ?craft\commerce\elements\Product $product,
    $perKg = false,
    bool $withDiscountInfo = false
) {
    if (!$product) {
        return [];
    }

    // ===============================
    // PRODUCT BOX
    // ===============================
    if ($product->type->handle == "productBox") {

        // Original/origin price (what we cross out)
        $originalPrice = (float)$product->defaultVariant->price;

        // Discount is a fixed $ amount OFF the total price
        $discountRaw = $product->discount ?? 0;
        $discount    = $discountRaw;
 
        // Clamp between 0 and original price
        $discount    = max(0, min($discount, $originalPrice));

        $finalPrice  = $originalPrice - $discount;
        $hasDiscount = $discount > 0;

        // Per-kg version
        if ($perKg && $product->weight > 0) {
    
            $originalPerKg = round($originalPrice / $product->weight, 2);
            $finalPerKg    = round($finalPrice   / $product->weight, 2);

            if ($withDiscountInfo) {
                return [
                    "1" => [
                        'original'       => $originalPerKg,
                        'final'          => $finalPerKg,
                        'discountAmount' => $originalPerKg - $finalPerKg,
                        'hasDiscount'    => $hasDiscount,
                        'weight' => $product->weight
                    ],
                ];
            }

            // Old behaviour: just return number
            return ["1" => $finalPerKg];
        }

        // Not per-kg
        if ($withDiscountInfo) {
            return [
                "1" => [
                    'original'       => $originalPrice,
                    'final'          => $finalPrice,
                    'discountAmount' => $originalPrice - $finalPrice,
                    'hasDiscount'    => $hasDiscount,
                    'weight' => $product->weight
                ],
            ];
        }

        // Old behaviour: just return number
        return ["1" => $finalPrice];
    }

    // ===============================
    // WHOLE ANIMAL
    // ===============================
    else if ($product->type->handle == "wholeAnimal") {

        $price_kg       = (float)$product->defaultVariant->price;
        $dressedWeight  = $product->dressedWeight;
        $portionControl = $product->productPortionControl->one() ?? false;
        $ops            = ["8","4","2","1"];
        $prices         = [];

        $meatCategories = self::getProductMeatCategories($product);
        $butcher_rates  = CustomFunctions::butcherGetRates($product->butcherId->one(), $meatCategories);

        $combinedflatrate =
            ($butcher_rates['flatRate']      ?? 0) +
            ($butcher_rates['processingFee'] ?? 0) +
            ($butcher_rates['transportFee']  ?? 0);

        // Discount: fixed $ amount OFF each portion’s total price
        $discountRaw   = $product->discount ?? 0;
        $portionDisc   = $discountRaw;
        $hasDiscGlobal = $portionDisc > 0;

        foreach ($ops as $portion) {
            $product_portion_enabled =
                $portionControl->fieldValues["portion{$portion}Enabled"] ?? false;
            $butcher_portion_enabled =
                $butcher_rates["portionRates"]["portion{$portion}Enabled"] ?? false;

            if ($product_portion_enabled && $butcher_portion_enabled) {
                $portionWeight = $dressedWeight / $portion;

                // Base (meat) price at original per-kg
                $basePrice = $portionWeight * $price_kg;

                $surcharge = CustomFunctions::moneyvalue(
                    $portionControl->fieldValues["portion{$portion}Surcharge"] ?? 0
                );
                $butcherPortionRate =
                    $butcher_rates["portionRates"]["portion{$portion}Cost"] ?? 0;

                $butcherFee =
                    ($portionWeight * $butcherPortionRate) +
                    ($combinedflatrate / $portion);

                // Original total price for this portion
                $originalFinal = $basePrice + $surcharge + $butcherFee;

                // Apply discount per portion AFTER everything else
                $effectiveDiscount = $hasDiscGlobal
                    ? max(0, min($portionDisc, $originalFinal))
                    : 0;

                $finalPrice = $originalFinal - $effectiveDiscount;

                // Per-kg or total?
                if ($perKg && $portionWeight > 0) {
                    $originalVal = $originalFinal / $portionWeight;
                    $val         = $finalPrice    / $portionWeight;
                } else {
                    $originalVal = $originalFinal;
                    $val         = $finalPrice;
                }

                if ($withDiscountInfo) {
                    $discountAmount = $originalVal - $val;
                    $prices[$portion] = [
                        'original'       => $originalVal,
                        'final'          => $val,
                        'discountAmount' => $discountAmount,
                        'hasDiscount'    => $discountAmount > 0,
                    ];
                } else {
                    // Old behaviour: just return number
                    $prices[$portion] = $val;
                }
            }
        }

        return $prices;
    }

    // ===============================
    // NORMAL PRODUCT
    // ===============================
    else if ($product->type->handle == "normalProduct" && $product->availableAsAddonProduct != 'only') {
        
        // Original price from variant
        $originalPrice = (float)$product->defaultVariant->price;
        $weight = (float)($product->weight ?? 0);

        // Discount is a fixed $ amount OFF the total price
        $discountRaw = $product->discount ?? 0;
      
        $discount    = max(0, min($discountRaw, $originalPrice));

        $finalPrice  = $originalPrice - $discount;
        $hasDiscount = $discount > 0;
       
        // Per-kg version
        if ($perKg && $weight > 0) {
            $originalPerKg = round($originalPrice / $weight, 2);
            $finalPerKg    = round($finalPrice / $weight, 2);

            if ($withDiscountInfo) {
                return [
                    "1" => [
                        'original'       => $originalPerKg,
                        'final'          => $finalPerKg,
                        'discountAmount' => $originalPerKg - $finalPerKg,
                        'hasDiscount'    => $hasDiscount,
                        'weight'         => $weight
                    ],
                ];
            }

            return ["1" => $finalPerKg];
        }
    
        // Not per-kg
        if ($withDiscountInfo) {
            return [
                "1" => [
                    'original'       => $originalPrice,
                    'final'          => $finalPrice,
                    'discountAmount' => $originalPrice - $finalPrice,
                    'hasDiscount'    => $hasDiscount,
                    'weight'         => $weight
                ],
            ];
        }
       
        return ["1" => $finalPrice];
    }

    // Unknown product type - return empty
    return [];
}



    //Get the cutsheet rates for a animal category at a butcher
    public static function butcherGetRates(?\craft\elements\Entry $butcher, $meatCategories = "") {

        $cutsheet = \craft\elements\Entry::find()->section('cutsheets')->butcherId($butcher->id ?? -1)->meatCategoryMultiSelect($meatCategories)->one() ?? false;
        $prs = false;

        if ($cutsheet != false) {
            $portionRates = $cutsheet->portionRates->one() ?? false;
            $prs = [];
            $ops = ["8","4","2","1"];

            foreach ($ops as $option) {
                $prs["portion" . $option . "Enabled"] = $portionRates->fieldValues["portion" . $option . "Enabled"] ?? false;
                $prs["portion" . $option . "Cost"] = self::moneyvalue($portionRates->fieldValues["portion" . $option . "Cost"] ?? 0);
            }
        }

        return [
			'flatRate' => self::moneyvalue($cutsheet->cutsheetFlatRate ?? 0),
			'processingFee' => self::moneyvalue($cutsheet->cutsheetProcessingFee ?? 0),
			'transportFee' => self::moneyvalue($cutsheet->cutsheetTransportFee ?? 0),
			'portionRates' => $prs,
		];
    }

public static function productsQuery(array $args = [])
{
    $productOwner = $args['productOwner'] ?? 'farm';

    // Parse location (allow either explicit suburb/postcode or a combined $location [postcode, suburb])

    $suburb   = trim((string)($args['suburb']   ?? ''));
    $postcode = trim((string)($args['postcode'] ?? ''));
    // dd($suburb, $postcode);
    $limit        = isset($args['limit']) ? (int)$args['limit'] : null;
    $requireStock = $args['requireStock'] ?? true;
    $eagerWith = ['image', 'farmId', 'butcherId'];
    if ($postcode !== '' || $suburb !== '') {
        $eagerWith[] = 'productShippingMethods.shippingMethodZones.zone';
    }

    // -----------------------------
    // 1) Build the base query (NO limit yet)
    // -----------------------------
    $q = Product::find()
        ->status('live') // use 'live' if you only want published products
        ->availableForPurchase(true)
        ->with($eagerWith);

    if ($requireStock) {
        $q->hasVariant(['hasStock' => true]);
    }

    if (!empty($args['type'])) {
        $q->type($args['type']);
    }

    $explicitIds = null;
    if (array_key_exists('ids', $args) && $args['ids'] !== null && $args['ids'] !== '') {
        $ids = is_array($args['ids']) ? $args['ids'] : explode(',', (string)$args['ids']);
        $ids = array_values(array_filter(array_map(static fn($id) => (int)$id, $ids), static fn($id) => $id > 0));
        $explicitIds = $ids;
        if (!empty($ids)) {
            $q->id($ids);
        } else {
            // Explicit IDs filter provided, but no valid IDs parsed -> return empty.
            $q->id(0);
        }
    }

    // Filter by farm/business ID if provided
    if (!empty($args['farmId'])) {
        $q->farmId($args['farmId']);
    }

    // if (!empty($args['animalCategory'])) {
    //     $q->animalCategory($args['animalCategory']);
    // }
      if (!empty($args['animalCategory'])) {
        $animalCategory = $args['animalCategory'];
        if (is_string($animalCategory)) {
            $parts = preg_split('/\s*(?:,|\||\+|\band\b|\bor\b)\s*/i', $animalCategory) ?: [];
            $parts = array_values(array_filter(array_map('trim', $parts), static fn($p) => $p !== ''));
            $animalCategory = count($parts) <= 1 ? ($parts[0] ?? $animalCategory) : $parts;
        } elseif (is_array($animalCategory)) {
            $parts = array_values(array_filter(array_map('trim', $animalCategory), static fn($p) => $p !== ''));
            $animalCategory = count($parts) <= 1 ? ($parts[0] ?? null) : $parts;
        }
        if (!empty($animalCategory)) {
            $q->meatCategoryMultiSelect($animalCategory);
        }
    }

    if (!empty($args['search'])) {
        $term = trim((string)$args['search']);

        // Support multi-keyword OR matching for carousel/search values like:
        // "beef,lamb", "beef|lamb", "beef + lamb", "beef and lamb", "beef or lamb"
        $parts = preg_split('/\s*(?:,|\||\+|\band\b|\bor\b)\s*/i', $term) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static fn($p) => $p !== ''));

        if (count($parts) > 1) {
            $titleFilter = ['or'];
            foreach ($parts as $part) {
                $titleFilter[] = '*' . Db::escapeParam($part) . '*';
            }
            $q->title($titleFilter);
        } else {
            // Single term: keep contains matching on product title
            $escaped = Db::escapeParam($term);
            $q->title('*' . $escaped . '*');
        }
    }

    if (!empty($args['orderBy'])) {
        $q->orderBy($args['orderBy']);
    }

    if (!empty($args['attributes']) && is_array($args['attributes'])) {
        foreach ($args['attributes'] as $id) {
            $q->relatedTo(['targetElement' => $id, 'field' => 'pAttributes']);
        }
    }

    if (!empty($args['price'])) {
        $range = is_string($args['price']) ? explode('-', $args['price']) : $args['price'];
        if (is_array($range) && count($range) > 1) {
            $q->hasVariant(['price' => ['and', ">= {$range[0]}", "<= {$range[1]}"]]);
        } else {
            $q->hasVariant(['price' => '>= 100']);
        }
    }

    // Note: Freezer and Additives filters are applied post-query in PHP
    // because they require weight calculations and multi-value field matching
    // Store the filter values for post-processing
    $freezerFilter = null;
    if (!empty($args['freezer'])) {
        $freezerValues = is_array($args['freezer']) ? $args['freezer'] : [$args['freezer']];
        $freezerFilter = array_filter($freezerValues);
    }

    $additivesFilter = null;
    if (!empty($args['additives'])) {
        $additiveValues = is_array($args['additives']) ? $args['additives'] : [$args['additives']];
        $additivesFilter = array_filter($additiveValues);
    }

    $onSaleFilter = false;
    if (array_key_exists('onSale', $args)) {
        $onSaleRaw = $args['onSale'];
        if (is_bool($onSaleRaw)) {
            $onSaleFilter = $onSaleRaw;
        } else {
            $onSaleFilter = in_array(mb_strtolower(trim((string)$onSaleRaw)), ['1', 'true', 'yes'], true);
        }
    }

    $maxWeightLimit = null;
    if (isset($args['maxWeight']) && trim((string)$args['maxWeight']) !== '') {
        $parsedMax = (float)$args['maxWeight'];
        if ($parsedMax > 0) {
            $maxWeightLimit = $parsedMax;
        }
    }

    // -----------------------------
    // Helper: Convert freezer selections to weight ranges
    // -----------------------------
    $freezerWeightRanges = [];
    if (!empty($freezerFilter)) {
        $norm = fn($s) => str_replace([' ', '+', '/', '-'], '', mb_strtolower((string)$s));
        $tokens = array_map($norm, $freezerFilter);

        // Also get labels from field options and normalize them
        $field = \Craft::$app->fields->getFieldByHandle('maxFreezerSize');
        if ($field) {
            foreach ($field->options ?? [] as $opt) {
                $val = is_array($opt) ? ($opt['value'] ?? '') : ($opt->value ?? '');
                $lab = is_array($opt) ? ($opt['label'] ?? '') : ($opt->label ?? '');
                if (in_array($norm($val), $tokens, true)) {
                    $tokens[] = $norm($lab);
                }
            }
        }
        $tokens = array_unique($tokens);

        // Map to weight ranges
        if (in_array('chest350', $tokens, true) || in_array('chest350l', $tokens, true)) {
            $freezerWeightRanges[] = ['min' => 101, 'max' => 1000000];
        }
        if (in_array('chest200', $tokens, true) || in_array('chest200l', $tokens, true)) {
            $freezerWeightRanges[] = ['min' => 81, 'max' => 100];
        }
        if (in_array('sidebysidefridge', $tokens, true) || in_array('sidebyside', $tokens, true)) {
            $freezerWeightRanges[] = ['min' => 26, 'max' => 80];
        }
        if (in_array('topbottomfridge', $tokens, true) || in_array('topbottom', $tokens, true)) {
            $freezerWeightRanges[] = ['min' => 15, 'max' => 25];
        }
        if (in_array('tinyfreezer', $tokens, true) || in_array('tiny', $tokens, true)) {
            $freezerWeightRanges[] = ['min' => 0, 'max' => 14];
        }
    }

    // Helper: Check if product passes freezer filter
    $passesFreeze = function($product) use ($freezerWeightRanges) {
        if (empty($freezerWeightRanges)) return true;

        $typeHandle = $product->getType()->handle ?? '';
        $weight = 0.0;

        if ($typeHandle === 'wholeAnimal') {
            $weight = (float)($product->dressedWeight ?? 0);
        } else {
            $def = $product->getDefaultVariant();
            $weight = (float)($product->weight ?? ($def ? ($def->weight ?? 0) : 0));
        }

        foreach ($freezerWeightRanges as $r) {
            if ($weight >= $r['min'] && $weight <= $r['max']) {
                return true;
            }
        }
        return false;
    };

    // Helper: Check if product passes additives filter
    $passesAdditives = function($product) use ($additivesFilter) {
        if (empty($additivesFilter)) return true;

        $vals = [];
        foreach (($product->cutsheetAdditives ?? []) as $opt) {
            $vals[] = is_object($opt) ? ($opt->value ?? (string)$opt) : (string)$opt;
        }
        return count(array_intersect($vals, $additivesFilter)) > 0;
    };

    // Helper: Check if product is on sale (discount > 0)
    $passesOnSale = function($product) use ($onSaleFilter) {
        if (!$onSaleFilter) return true;
        return ((float)($product->discount ?? 0)) > 0;
    };

    // Helper: Check if product passes max-weight filter
    $passesMaxWeight = function($product) use ($maxWeightLimit) {
        if ($maxWeightLimit === null) return true;

        $typeHandle = $product->getType()->handle ?? '';
        $weight = 0.0;
        if ($typeHandle === 'wholeAnimal') {
            $weight = (float)($product->dressedWeight ?? 0);
        } else {
            $def = $product->getDefaultVariant();
            $weight = (float)($product->weight ?? ($def ? ($def->weight ?? 0) : 0));
        }
        return $weight <= $maxWeightLimit;
    };

    // -----------------------------
    // 2) If no suburb/postcode given, apply freezer/additives filter if needed
    // -----------------------------
    if ($postcode === '' && $suburb === '') {
        // If no post-query filters are active, return query directly
        if (empty($freezerWeightRanges) && empty($additivesFilter) && !$onSaleFilter && $maxWeightLimit === null) {
            if ($limit) $q->limit($limit);
            return $q;
        }

        // Need to filter by freezer/additives - fetch all and filter in PHP
        $allProducts = $q->all();
        $filteredIds = [];

        foreach ($allProducts as $product) {
            if ($passesFreeze($product) && $passesAdditives($product) && $passesOnSale($product) && $passesMaxWeight($product)) {
                $filteredIds[] = $product->id;
            }
        }

        if (empty($filteredIds)) {
            return Product::find()->id(0);
        }

        $final = Product::find()
            ->status('live')
            ->availableForPurchase(true)
            ->id($filteredIds)
            ->with(['image', 'farmId', 'butcherId']);

        if ($requireStock) {
            $final->hasVariant(['hasStock' => true]);
        }
        if (!empty($args['orderBy'])) {
            $final->orderBy($args['orderBy']);
        }
        if ($limit) {
            $final->limit($limit);
        }

        return $final;
    }

    // -----------------------------
    // 3) Zone-filtered path.
    // Build deliverability once per location, then reuse IDs across all calls.
    // -----------------------------
    static $zoneCache = [];
    static $deliverabilityCache = [];
    static $deliverableIdsByLocation = [];
    static $vendorEnabledZoneIdsByFarm = [];
    static $becoolZoneMatchCache = [];
    static $classicZoneMatchCache = [];

    $normalizedSuburb = self::normalizeSuburb($suburb);
    $locationCacheKey = $postcode . '|' . $normalizedSuburb;
    $cacheKey = md5(serialize([
        $suburb, $postcode, $productOwner,
        $args['type'] ?? null,
        $args['requireStock'] ?? true,
        $args['ids'] ?? null,
        $args['farmId'] ?? null,
        $args['animalCategory'] ?? null,
        $args['search'] ?? null,
        $args['price'] ?? null,
        $args['attributes'] ?? null,
        $args['freezer'] ?? null,
        $args['additives'] ?? null,
        $args['onSale'] ?? null,
        $args['maxWeight'] ?? null,
    ]));

    $relationOne = static function($relation) {
        if ($relation === null) {
            return null;
        }
        if (is_object($relation) && method_exists($relation, 'one')) {
            return $relation->one();
        }
        if (is_object($relation) && method_exists($relation, 'first')) {
            return $relation->first();
        }
        if (is_iterable($relation)) {
            foreach ($relation as $item) {
                return $item;
            }
        }
        return is_object($relation) ? $relation : null;
    };

    $deliveryMethodsFromField = static function($shippingMethodsField): array {
        if (!$shippingMethodsField) {
            return [];
        }
        if (is_object($shippingMethodsField) && method_exists($shippingMethodsField, 'type') && method_exists($shippingMethodsField, 'all')) {
            return $shippingMethodsField->type('deliveryMethod')->all() ?? [];
        }

        $rawMethods = [];
        if (is_object($shippingMethodsField) && method_exists($shippingMethodsField, 'all')) {
            $rawMethods = $shippingMethodsField->all() ?? [];
        } elseif (is_iterable($shippingMethodsField)) {
            $rawMethods = $shippingMethodsField;
        }

        $methods = [];
        foreach ($rawMethods as $candidateMethod) {
            if (($candidateMethod->type->handle ?? null) === 'deliveryMethod') {
                $methods[] = $candidateMethod;
            }
        }
        return $methods;
    };

    if (!array_key_exists($locationCacheKey, $deliverableIdsByLocation)) {
        $deliverableIdsByLocation[$locationCacheKey] = [];

        $allProductsForLocation = Product::find()
            ->status('live')
            ->availableForPurchase(true)
            ->with(['farmId', 'butcherId', 'productShippingMethods.shippingMethodZones.zone'])
            ->all();

        foreach ($allProductsForLocation as $product) {
            $productId = (int)$product->id;
            $hasMatchingZone = false;

            $ownerHandle = $product->productOwner ?? null;
            $ownerField  = $ownerHandle ? ($ownerHandle . 'Id') : null;
            $farm        = ($ownerField && isset($product->$ownerField)) ? $relationOne($product->$ownerField) : null;
            $vendorName  = 'Unknown';
            $farmId      = null;

            if ($farm && isset($farm->id)) {
                $farmId = (int)$farm->id;
                if (isset($farm->title)) {
                    $vendorName = preg_replace('/\s+/', '', (string)($farm->title ?? 'Unknown'));
                }
            }

            $methods = $deliveryMethodsFromField($product->getFieldValue('productShippingMethods'));

            foreach ($methods as $method) {
                $methodTitle = $method->title ?? '';
                $becoolTitle = "Becool Integration {$vendorName}";

                // ---- BeCool integration path ----
                if ($farmId && stripos($methodTitle, $becoolTitle) !== false) {
                    if (!array_key_exists($farmId, $vendorEnabledZoneIdsByFarm)) {
                        $vendorEnabledZoneIdsByFarm[$farmId] = (new Query())
                            ->select(['zoneId'])
                            ->from('{{%vendor_zone_settings}}')
                            ->where(['farmId' => $farmId, 'enabled' => 1])
                            ->column();
                    }

                    foreach ($vendorEnabledZoneIdsByFarm[$farmId] as $zoneIdRaw) {
                        $zoneId = (int)$zoneIdRaw;
                        $zoneMatchKey = $zoneId . '|' . $locationCacheKey;

                        if (!array_key_exists($zoneMatchKey, $becoolZoneMatchCache)) {
                            $zoneData = self::getDbZoneData($zoneId);
                            $becoolZoneMatchCache[$zoneMatchKey] = $zoneData
                                ? self::locationExistsInDbZone($zoneData, $postcode, $suburb)
                                : false;
                        }

                        if ($becoolZoneMatchCache[$zoneMatchKey]) {
                            $hasMatchingZone = true;
                            break 2;
                        }
                    }

                    continue;
                }

                // ---- Normal (non-BeCool) delivery method zones ----
                if (($method->type->handle ?? null) === 'deliveryMethod') {
                    $zoneRows = [];
                    if (isset($method->shippingMethodZones) && is_object($method->shippingMethodZones) && method_exists($method->shippingMethodZones, 'all')) {
                        $zoneRows = $method->shippingMethodZones->all() ?? [];
                    } elseif (isset($method->shippingMethodZones) && is_iterable($method->shippingMethodZones)) {
                        $zoneRows = $method->shippingMethodZones;
                    }

                    foreach ($zoneRows as $zoneRow) {
                        $zone = isset($zoneRow->zone) ? $relationOne($zoneRow->zone) : null;
                        if (!$zone || !isset($zone->id)) {
                            continue;
                        }

                        $zoneMatchKey = (int)$zone->id . '|' . $locationCacheKey;
                        if (!array_key_exists($zoneMatchKey, $classicZoneMatchCache)) {
                            $classicZoneMatchCache[$zoneMatchKey] = self::zoneHasSuburb($zone, $postcode, $suburb);
                        }

                        if ($classicZoneMatchCache[$zoneMatchKey]) {
                            $hasMatchingZone = true;
                            break 2;
                        }
                    }
                }
            }

            $deliverabilityCache[$locationCacheKey][$productId] = $hasMatchingZone;
            if ($hasMatchingZone) {
                $deliverableIdsByLocation[$locationCacheKey][] = $productId;
            }
        }
    }

    $deliverableIds = $deliverableIdsByLocation[$locationCacheKey] ?? [];
    if ($explicitIds !== null) {
        $deliverableIds = array_values(array_intersect($deliverableIds, $explicitIds));
    }
    if (empty($deliverableIds)) {
        return Product::find()->id(0);
    }

    // Apply deliverability constraint once, then let DB handle remaining query filters.
    $q->id($deliverableIds);

    // No PHP-level filters needed: return optimized query directly.
    if (empty($freezerWeightRanges) && empty($additivesFilter) && !$onSaleFilter && $maxWeightLimit === null) {
        if ($limit) {
            $q->limit($limit);
        }
        return $q;
    }

    if (!array_key_exists($cacheKey, $zoneCache)) {
        $products = $q->all();
        $filteredIds = [];
        foreach ($products as $product) {
            if ($passesFreeze($product) && $passesAdditives($product) && $passesOnSale($product) && $passesMaxWeight($product)) {
                $filteredIds[] = $product->id;
            }
        }
        $zoneCache[$cacheKey] = $filteredIds;
    }

    $filteredIds = $zoneCache[$cacheKey] ?? [];
    if (empty($filteredIds)) {
        return Product::find()->id(0);
    }

    $final = Product::find()
        ->status('live')
        ->availableForPurchase(true)
        ->id($filteredIds)
        ->with(['image', 'farmId', 'butcherId']);

    if ($requireStock) {
        $final->hasVariant(['hasStock' => true]);
    }
    if (!empty($args['orderBy'])) {
        $final->orderBy($args['orderBy']);
    }
    if ($limit) {
        $final->limit($limit);
    }
    return $final;
}


/** Fetch zone from DB instead of API */

/**
 * Fetch BeCool API Zone Data
 */
private static function fetchBeCoolZone(string $url, string $apiKey): ?array
{
    try {
        $client = new \GuzzleHttp\Client(['timeout' => 8]);
        $response = $client->get($url, [
            'headers' => [
                'Accept'     => 'application/json',
                'X-Api-Key'  => $apiKey,
            ],
            'query' => ['timewindow' => 1],
        ]);

        if ($response->getStatusCode() === 200) {
            return json_decode($response->getBody()->getContents(), true);
        }
    } catch (\Throwable $e) {
        Craft::error("BeCool zone fetch failed: " . $e->getMessage(), __METHOD__);
    }

    return null;
}

/**
 * Check if BeCool zone contains suburb/postcode
 */
private static function beCoolZoneMatchesLocation(array $zoneData, $postcode, string $suburb = ''): bool
{
    $postcode = (string) trim((string)$postcode);
    $suburb   = trim(mb_strtoupper($suburb));

    if ($postcode === '' && $suburb === '') {
        return true;
    }

    $locations = $zoneData['locations'] ?? [];
 
    foreach ($locations as $loc) {
        $locPostcode = (string) ($loc['postcode'] ?? '');
        
        $postcodeOk = ($postcode === '' || $locPostcode === $postcode);

        if ($postcodeOk) {
            return true;
        }
    }

    return false;
}

/**
 * Return only matched BeCool locations
 */

    public static function productsWithBeCoolQuery(array $args = [])
    {
        $limit        = (int)($args['limit'] ?? 12);
        $productOwner = $args['productOwner'] ?? 'farm';
        $requireStock = array_key_exists('requireStock', $args) ? (bool)$args['requireStock'] : true;

        // Location parsing (we expect location[0] = suburb, location[1] = postcode)
        $location = $args['location'] ?? [];
        $suburb   = trim((string)($args['suburb']   ?? ($location[0] ?? '')));
        $postcode = trim((string)($args['postcode'] ?? ($location[1] ?? '')));

        // Get shipping methods for suburb/postcode using your existing helper
        // NOTE: suburb first, postcode second
        $methods   = self::suburbGetMethods($suburb, $postcode) ?? []; // <-- use your existing function/namespace here
        $methodIds = array_map(fn($m) => $m->id, $methods);

        $hasLocation     = ($suburb !== '' || $postcode !== '');
        $productMethods  = (!empty($methodIds) || !$hasLocation) ? $methodIds : [-1];

        // Base query
        $q = Product::find()
            ->productOwner($productOwner)
            ->availableForPurchase(true)
            ->limit($limit)
            ->productShippingMethods(value: $productMethods);

        if ($requireStock) {
            $q->hasVariant(['hasStock' => true]);
        }

        // Optional filters (mirror your Twig)
        if (!empty($args['type'])) {
            $q->type($args['type']);
        }

        if (!empty($args['ids'])) {
            $ids = is_array($args['ids']) ? $args['ids'] : explode(',', (string)$args['ids']);
            $ids = array_values(array_filter(array_map(static fn($id) => (int)$id, $ids), static fn($id) => $id > 0));
            if (!empty($ids)) {
                $q->id($ids);
            }
        }

        if (!empty($args['animalCategory'])) {
            $animalCategory = $args['animalCategory'];
            if (is_string($animalCategory)) {
                $parts = preg_split('/\s*(?:,|\||\+|\band\b|\bor\b)\s*/i', $animalCategory) ?: [];
                $parts = array_values(array_filter(array_map('trim', $parts), static fn($p) => $p !== ''));
                $animalCategory = count($parts) <= 1 ? ($parts[0] ?? $animalCategory) : $parts;
            } elseif (is_array($animalCategory)) {
                $parts = array_values(array_filter(array_map('trim', $animalCategory), static fn($p) => $p !== ''));
                $animalCategory = count($parts) <= 1 ? ($parts[0] ?? null) : $parts;
            }
            if (!empty($animalCategory)) {
                $q->meatCategoryMultiSelect($animalCategory);
            }
        }

        if (!empty($args['price'])) {
            $range = $args['price'];
            if (is_string($range)) {
                $range = explode('-', $range);
            }
            if (is_array($range) && count($range) > 1) {
                $q->hasVariant(['price' => ['and', ">= {$range[0]}", "<= {$range[1]}"]]);
            } else {
                // match your original fallback
                $q->hasVariant(['price' => '>= 100']);
            }
        }

        if (!empty($args['search'])) {
            $q->search($args['search']);
        }

        if (!empty($args['attributes']) && is_array($args['attributes'])) {
            foreach ($args['attributes'] as $id) {
                $q->relatedTo(['targetElement' => $id, 'field' => 'pAttributes']);
            }
        }

        if (!empty($args['orderBy'])) {
            $q->orderBy($args['orderBy']);
        }

        return $q;
    }


    //Return a list of all the shipping methods that cover the given suburb
    public static function suburbGetMethods(?string $postcode = "", ?string $suburb = "") {
        $methods = \craft\elements\Entry::find()->section('shippingMethods')->all();
        // dump($methods);
        $included_methods = [];
        foreach ($methods as $method) {
            // dump($method);
            // if($method->title == '')
            $method_zones = self::methodGetSuburbZones($method, $postcode, $suburb);
            if (count($method_zones) > 0) {
                $included_methods[] = $method;
            }
        }
        return $included_methods;
    }

    //Return all methods that include the given suburb for the given product
public static function productGetSuburbDeliveryMethods(
    ?craft\commerce\elements\Product $product,
    ?string $postcode = "",
    ?string $suburb = ""
) {
    if (!$product) return [];

    $methods = $product->productShippingMethods->type('deliveryMethod')->all() ?? [];
    $available_methods = [];

    // Resolve farm/vendor + API key once (apiKey no longer required for DB)
    $farmEntry = $product->farmId->one() ?? null; // adjust handle if different
    $farmId    = $farmEntry?->id ?? ($product->owner->id ?? null);
    $vendor    = $farmId ? \craft\elements\Entry::find()->id($farmId)->section('businesses')->status(null)->one() : null;

    // Build the new expected integration title e.g. "Becool Integration TwoCreeksBeef"
    $vendorTitleCompact = $farmEntry ? preg_replace('/\s+/', '', (string)$farmEntry->title) : '';
    $expectedIntegrationTitle = $vendorTitleCompact !== ''
        ? "Becool Integration {$vendorTitleCompact}"
        : null;

    foreach ($methods as $method) {
        $title = trim((string)$method->title);

        // --- SPECIAL: vendor-specific BeCool integration ---
        $isBecoolIntegration = ($expectedIntegrationTitle && strcasecmp($title, $expectedIntegrationTitle) === 0);

        if ($isBecoolIntegration) {
            if ($farmId) {
                $rulesByZone = self::getVendorZoneRulesByZone($farmId);

                $method_data = [
                    "id"            => $method->id,
                    "type"          => $method->type->handle,
                    "title"         => $method->title,
                    "customerTitle" => $method->customerTitle,
                    "zones"         => [],
                ];
                
  
                foreach ($rulesByZone as $zoneId => $rule) {
                    // ✅ read from DB instead of API
                    $zoneData = self::getDbZoneData((int)$zoneId);

                    if (!$zoneData) {
                        continue;
                    }
                    $disabledDays = (array)($rule['disabledDays'] ?? []); 
                    // If postcode/suburb provided, ensure the location exists in this zone
                    $locationOk = ($postcode === '' && $suburb === '')
                        ? true
                        : self::locationExistsInDbZone($zoneData, (string)$postcode, (string)$suburb);
                    // dd($locationOk);
                    if ($locationOk) {
                        $method_data["zones"][] = [
                            "zone"                 => (int)$zoneId,
                            "cost"                 => (float)($rule['baseCost'] ?? 0),
                            "additionalItemCost"   => (float)($rule['perBoxCost'] ?? 0),
                            "lineHaulDelayDays"    => (int)($rule['lineHaulDelayDays'] ?? 0),
                            "enableDayChoice"      => (bool)($rule['enableDayChoice'] ?? false),
                            "enableTimeSlotChoice" => (bool)($rule['enableTimeSlotChoice'] ?? false),
                            // build from DB-stored time windows
                    
                            "daysAvailable" => self::daysAvailableFromTimeWindows($zoneData, $disabledDays),
                            "timeslots"            => !empty($rule['enableTimeSlotChoice'])
                                ? self::getTimeslotsForZone((int)$zoneId, $farmId)
                                : [],
                        ];
                    }
                }

                if (!empty($method_data["zones"])) {
                    \Craft::info("✅ Adding BeCool method: {$method->title} with " . count($method_data["zones"]) . " zones", __METHOD__);
                    $available_methods[] = $method_data;
                } else {
                    \Craft::info("❌ Skipping BeCool method: {$method->title} - No zones available for postcode: {$postcode}, suburb: {$suburb}", __METHOD__);
                }
            }
            continue; // next method
        }

        // --- Non-Becool methods (unchanged) ---
        $method_data = [
            "id"            => $method->id,
            "type"          => $method->type->handle,
            "title"         => $method->title,
            "customerTitle" => $method->customerTitle,
            "zones"         => [],
        ];
        // Debug: Check all zones before filtering
        $all_zone_rows = $method->shippingMethodZones->all() ?? [];
        \Craft::info("🔍 Method: {$method->title} - Total zones attached: " . count($all_zone_rows), __METHOD__);
        \Craft::info("🔍 Filtering for - Postcode: '{$postcode}', Suburb: '{$suburb}'", __METHOD__);
        
        $zone_rows = self::methodGetSuburbZones($method, $postcode, $suburb);
        \Craft::info("Method: {$method->title} (ID: {$method->id}, Type: {$method->type->handle}) - Postcode: {$postcode}, Suburb: {$suburb} - Zone rows found after filtering: " . count($zone_rows), __METHOD__);
        
        foreach ($zone_rows as $zone_row) {
            $zone = $zone_row->zone->one();
            if (!$zone) continue;

            $lineHaulDelayDays    = (int)($zone_row->lineHaulDelayDays ?? 0);
            $enableDayChoice      = (bool)($zone_row->enableDayChoice ?? false);
            $enableTimeSlotChoice = (bool)($zone_row->enableTimeSlotChoice ?? false);
            
            $method_data["zones"][] = [
                "zone"                 => (int)$zone->id,
                "cost"                 => self::moneyvalue($zone_row->cost),
                "additionalItemCost"   => self::moneyvalue($zone_row->additionalItemCost),
                "lineHaulDelayDays"    => $lineHaulDelayDays,
                "enableDayChoice"      => $enableDayChoice,
                "enableTimeSlotChoice" => $enableTimeSlotChoice,
                "daysAvailable"        => $zone_row->daysAvailable->getOptions() ?? [],
                "timeslots"            => $enableTimeSlotChoice
                    ? self::getTimeslotsForZone((int)$zone->id, $farmId)
                    : [],
            ];
        }
      
        if (!empty($method_data["zones"])) {
            \Craft::info("✅ Adding method: {$method->title} with " . count($method_data["zones"]) . " zones", __METHOD__);
            $available_methods[] = $method_data;
        } else {
            \Craft::info("❌ Skipping method: {$method->title} - No zones available", __METHOD__);
        }
    }

    \Craft::info("📦 Total methods before filtering: " . count($available_methods), __METHOD__);
    
    // Filter out methods with empty zones and ensure only delivery methods
    $available_methods = array_filter($available_methods, function($method) {
        $hasZones = !empty($method['zones']);
        $isDeliveryType = isset($method['type']) && $method['type'] === 'deliveryMethod';
        
        if (!$hasZones) {
            \Craft::info("🚫 Filtering out: {$method['title']} - No zones", __METHOD__);
        } elseif (!$isDeliveryType) {
            \Craft::info("🚫 Filtering out: {$method['title']} - Not delivery type (type: {$method['type']})", __METHOD__);
        }
        
        return $hasZones && $isDeliveryType;
    });

    // Sort by ID to get latest first
    usort($available_methods, function($a, $b) {
        return ($b['id'] ?? 0) - ($a['id'] ?? 0);
    });
    
    // Re-index array after filtering
    $final_methods = array_values($available_methods);
    
    \Craft::info("✅ Final available delivery methods: " . count($final_methods), __METHOD__);
    foreach ($final_methods as $m) {
        \Craft::info("   - {$m['title']} (ID: {$m['id']}) with " . count($m['zones']) . " zones", __METHOD__);
    }
    
    return $final_methods;
}


/** Get vendor_zone_rules rows keyed by zoneId for a farm. */
private static function getTimeslotsForZone(int $zoneId, ?int $farmId = null): array
{
    // You can tweak labels/hours as needed
    $slots = [
        ['label' => 'Morning (8–12)',     'value' => 'morning'],
        ['label' => 'Afternoon (12–5)',   'value' => 'afternoon'],
        ['label' => 'Evening (5–8)',      'value' => 'evening'],
    ];

    // Normalize into the UI-friendly shape
    return array_map(static fn($s) => [
        'label'    => $s['label'],
        'value'    => $s['value'],
        'selected' => true,   // default selectable
        'valid'    => true,   // mark as valid
    ], $slots);
}

private static function getVendorZoneRulesByZone(int $farmId): array
{
    $rows = (new Query())
        ->from('{{%vendor_zone_rules}}')
        ->where(['farmId' => $farmId])
        ->orderBy(['zoneId' => SORT_ASC])
        ->all();

    $byZone = [];
    foreach ($rows as $r) {
        // Coerce scalar types
        $r['enableDayChoice']      = (bool)($r['enableDayChoice'] ?? true);
        $r['enableTimeSlotChoice'] = (bool)($r['enableTimeSlotChoice'] ?? true);
        $r['lineHaulDelayDays']    = (int)($r['lineHaulDelayDays'] ?? 0);
        $r['baseCost']             = (float)($r['baseCost'] ?? 0);
        $r['perBoxCost']           = (float)($r['perBoxCost'] ?? 0);

        // 🔧 Parse disabledDays (JSON in DB -> array)
        $disabled = $r['disabledDays'] ?? [];
        if (is_string($disabled)) {
            $decoded = json_decode($disabled, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $disabled = $decoded;
            } else {
                $disabled = [];
            }
        }

        // Normalize to title-case day names
        $normalize = static fn($d) => ucfirst(strtolower(trim((string)$d)));
        $disabled = array_values(array_unique(array_map($normalize, $disabled)));

        $r['disabledDays'] = $disabled;

        $byZone[(int)$r['zoneId']] = $r;
    }
    return $byZone;
}

/** Call BeCool API to ensure (suburb, postcode) exists in zone’s locations. Uses X-Api-Key header. */
private static function getDbZoneData(int $zoneId): ?array
{
    static $zoneDataCache = [];
    if (array_key_exists($zoneId, $zoneDataCache)) {
        return $zoneDataCache[$zoneId];
    }

    $row = (new Query())
        ->from('{{%becool_zones}}')
        ->where(['zone_id' => $zoneId])
        ->one();

    if (!$row) {
        $zoneDataCache[$zoneId] = null;
        return null;
    }

    $zoneDataCache[$zoneId] = [
        'id'           => (int)$row['zone_id'],
        'name'         => (string)$row['name'],
        'region_id'    => $row['region_id'],
        'region_name'  => $row['region_name'],
        'depot_id'     => $row['depot_id'],
        'depot_name'   => $row['depot_name'],
        'depot_code'   => $row['depot_code'],
        'locations'    => is_array($row['locations_json'])
            ? $row['locations_json']
            : (Json::decodeIfJson((string)$row['locations_json'], true) ?: []),
        'time_windows' => is_array($row['time_windows_json'])
            ? $row['time_windows_json']
            : (Json::decodeIfJson((string)$row['time_windows_json'], true) ?: []),
    ];

    return $zoneDataCache[$zoneId];
}

private static function locationExistsInDbZone(array $zone, string $postcode, string $suburb): bool
{
    $postcode = trim($postcode);
    $suburb   = self::normalizeSuburb($suburb);

    $locations = $zone['locations'] ?? [];

    // ✅ Decode if JSON string
    if (is_string($locations)) {
        $decoded = json_decode($locations, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $locations = $decoded;
        } else {
            $locations = [];
        }
    }

    if (!is_array($locations)) {
        $locations = [];
    }

    foreach ($locations as $loc) {
        $locPost = (string)($loc['postcode'] ?? '');
        $locSub  = self::normalizeSuburb((string)($loc['suburb'] ?? ''));
        if ($locPost === $postcode && $locSub === $suburb) {
            return true;
        }
    }

    return false;
}
/** Build daysAvailable based on DB-stored time_windows */
private static function daysAvailableFromTimeWindows(array $zoneData, array $disabledDays = []): array
{
    $allDays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

    // Normalize disabled list once
    $normalize = static fn($d) => ucfirst(strtolower(trim((string)$d)));
    $disabledDays = array_values(array_unique(array_map($normalize, $disabledDays)));

    // Decode time windows if needed
    $timeWindows = $zoneData['time_windows'] ?? [];
    if (is_string($timeWindows)) {
        $decoded = json_decode($timeWindows, true);
        $timeWindows = (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : [];
    }

    // If no windows, fall back to all days minus disabled
    if (empty($timeWindows)) {
        $available = array_values(array_diff($allDays, $disabledDays));
        return self::formatAvailableDays($available ?: []); // empty if all disabled
    }

    // Collect enabled window days
    $availableDays = [];
    foreach ($timeWindows as $w) {
        if (($w['in_use'] ?? false) && !empty($w['day'])) {
            $day = $normalize($w['day']);
            if (in_array($day, $allDays, true)) {
                $availableDays[] = $day;
            }
        }
    }

    // If none detected, fall back to all
    if (empty($availableDays)) $availableDays = $allDays;

    // 🚫 Remove disabled days
    $availableDays = array_values(array_diff(array_unique($availableDays), $disabledDays));

    return self::formatAvailableDays($availableDays);
}

private static function locationExistsInZoneData(array $zoneData, string $postcode, string $suburb): bool
{
    $postcode = trim((string)$postcode);
    $suburb   = self::normalizeSuburb($suburb);

    // Support either top-level "locations" or nested "zone.locations"
    $locations = $zoneData['locations'] ?? ($zoneData['zone']['locations'] ?? []);
    if (!is_array($locations)) {
        $locations = [];
    }

    foreach ($locations as $loc) {
        $locPost = (string)($loc['postcode'] ?? '');
        $locSub  = self::normalizeSuburb((string)($loc['suburb'] ?? ''));
        if ($locPost === $postcode && $locSub === $suburb) {
            return true;
        }
    }

    return false;
}



private static function formatAvailableDays(array $days): array
{
    return array_map(static function ($day) {
        return [
            'label'    => $day,
            'value'    => strtolower($day),
            'selected' => true,
            'valid'    => true,
        ];
    }, $days);
}


/** Build daysAvailable array by removing disabled days from full week. Accepts JSON or array. */
private static function daysAvailableFromDisabled($disabledDays): array
{
    $all = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

    if (is_string($disabledDays) && $disabledDays !== '') {
        $disabledDays = Json::decode($disabledDays) ?: [];
    }
    if (!is_array($disabledDays)) {
        $disabledDays = [];
    }

    $disabled = array_map(
        static fn($d) => ucfirst(strtolower(trim((string)$d))),
        $disabledDays
    );

    $available = array_values(array_diff($all, $disabled));

    return array_map(static function ($day) {
        return [
            'label'    => $day,
            'value'    => strtolower($day),
            'selected' => true,
            'valid'    => true,
        ];
    }, $available);
}

/** Normalize suburb names: uppercase, collapse spaces, strip common punctuation. */
private static function normalizeSuburb(string $s): string
{
    $s = strtoupper(trim($s));
    $s = preg_replace('/\s+/', ' ', $s);
    $s = str_replace(['.', ',', '\'', '"'], '', $s);
    return $s;
}
//     private static function getVendorZoneRulesByZone(int $farmId): array
// {
//     $rows = (new Query())
//         ->from('{{%vendor_zone_rules}}')
//         ->where(['farmId' => $farmId])
//         ->orderBy(['zoneId' => SORT_ASC])
//         ->all();

//     $byZone = [];
//     foreach ($rows as $r) {
//         // normalize/parse
//         $r['enableDayChoice']       = (bool)$r['enableDayChoice'];
//         $r['enableTimeSlotChoice']  = (bool)$r['enableTimeslotChoice'];
//         $r['lineHaulDelayDays']     = (int)$r['lineHaulDelayDays'];
//         $r['baseCost']              = (float)$r['baseCost'];
//         $r['perBoxCost']            = (float)$r['perBoxCost'];
//         $r['disabledDays']          = $r['disabledDays'] ? (Json::decode($r['disabledDays']) ?: []) : [];

//         $byZone[(int)$r['zoneId']] = $r;
//     }

//     return $byZone;
// }

/**
 * Returns all vendor_zone_settings (unique zones) for a farm.
 * Shape: [ [ 'id' => zoneId, 'name' => zoneName ], ... ]
 */

    //Return all pickup methods for a product
    public static function productGetPickupMethods(?craft\commerce\elements\Product $product) {
        
        $methods = $product->productShippingMethods->type('pickupMethod')->all() ?? [];
        $available_methods = [];

        foreach ($methods as $method) {
            $method_zones = [];

            $method_data = [
                "id" => $method->id,
                "type" => $method->type->handle,
                "title" => $method->title,
                "customerTitle" => $method->customerTitle,
                "pickups" => [],
            ];

            foreach ($method->shippingMethodPickups->all() as $pickup_row) {
                $pkup_location = $pickup_row->pickupLocation->one();
    
                if ($pkup_location) {

                    $address = self::googleAddressToCraftAddress($pkup_location->zonePickupLocation);

                    $method_data["pickups"][] = [
                        "id" => $pickup_row->id,
                        "pickupLocation" => [
                            'id' => $pkup_location->id,
                            'title' => $pkup_location->title,
                            'address' => [
                                "countryCode" => $address->countryCode,
                                "administrativeArea" => $address->administrativeArea,
                                "postalCode" => $address->postalCode,
                                "locality" => $address->locality,
                                "addressLine1" => $address->addressLine1,
                                "addressLine2" => $address->addressLine2,
                            ],
                        ],
                        "cost" => self::moneyvalue($pickup_row->cost),
                        "additionalItemCost" => self::moneyvalue($pickup_row->additionalItemCost),
                        "daysAvailable" => $pickup_row->daysAvailable->getOptions(),
                    ];
                }
            }

            if (count($method_data['pickups']) > 0) {
                $available_methods[] = $method_data;
            }
        }
    
        return $available_methods;
    }

    //Returns a list of all the zones within the given method that contains the given suburb
    public static function methodGetSuburbZones(?\craft\elements\Entry $method, ?string $postcode = "", ?string $suburb = "") {
        $included_zones = [];
        if ($method->type->handle == 'deliveryMethod') {
            $zone_rows = $method->shippingMethodZones->all() ?? [];
            \Craft::info("🔎 methodGetSuburbZones for '{$method->title}' - Total zones: " . count($zone_rows) . ", Looking for postcode: '{$postcode}', suburb: '{$suburb}'", __METHOD__);
            
            // If no postcode/suburb provided, return ALL zones
            if ($postcode === '' && $suburb === '') {
                \Craft::info("  ℹ️ No postcode/suburb filter - returning all zones", __METHOD__);
                return $zone_rows;
            }
            
            foreach ($zone_rows as $index => $zone_row) {
                $zone = $zone_row->zone->one();
                if (!$zone) {
                    \Craft::info("  ⚠️ Zone #{$index} - Zone object is null", __METHOD__);
                    continue;
                }
                
                \Craft::info("  🌍 Zone #{$index}: {$zone->title} (ID: {$zone->id})", __METHOD__);
                $has_suburb = self::zoneHasSuburb($zone, $postcode, $suburb);
                
                if ($has_suburb) {
                    \Craft::info("    ✅ MATCH - Adding zone", __METHOD__);
                    $included_zones[] = $zone_row;
                } else {
                    \Craft::info("    ❌ NO MATCH - Skipping zone", __METHOD__);
                }
            }
            
            \Craft::info("🔎 methodGetSuburbZones result: " . count($included_zones) . " zones matched", __METHOD__);
        }
        return $included_zones;
    }

    //Returns whether or not a zone contains the given suburb
    public static function zoneHasSuburb(?\craft\elements\Entry $zone, ?string $postcode = "", ?string $suburb = "") {
        $suburb = strtolower(trim((string)$suburb));
        $postcodes = $zone->zonePostcodes ?? [];
        if (is_string($postcodes)) { $postcodes = json_decode($postcodes, true); }
        $pc_suburbs = $postcodes[$postcode] ?? [];

        return in_array($suburb, $pc_suburbs, true);
    }

    //Find folder via complete path or within given parent folder
    public static function folderFind($folderPath, ?VolumeFolder $parentFolder = null) {
        $assets = Craft::$app->getAssets();
        $folders = array_filter(explode('/',$folderPath));
        $folder = $parentFolder;
        while ($folderName = array_shift($folders)) {
            $criteria = ['name' => $folderName];
            if ($folder != null) { $criteria['parentId'] = $folder->id; }
            $folder = $assets->findFolder($criteria);
            if ($folder == null) { break; }
        }
        return $folder;
    }

    //Create folders recursively from given path, will return folder if it already exists
    public static function folderCreate($folderPath, ?VolumeFolder $parentFolder = null) {

        $assets = Craft::$app->getAssets();
        $folders = array_filter(explode('/',$folderPath),'strlen');
        $folder = null;

        //var_dump($folders);

        while ($folderName = array_shift($folders)) {

            $criteria = ['name' => $folderName];
            if ($parentFolder != null) { $criteria['parentId'] = $parentFolder->id; }
            $folder = $assets->findFolder($criteria);

            //Folder doesn't exist, create it
            if ($folder == null) {

                if ($parentFolder == null) {
                    error_log('cannot create new root folder',0);
                    return null;
                }
                else {
                    $newfolderName = Assets::prepareAssetName($folderName, false);
                    error_log('creating folder: ' . $newfolderName, 0);
                    $folder = new VolumeFolder();
                    $folder->name = $newfolderName;
                    $folder->parentId = $parentFolder->id;
                    $folder->volumeId = $parentFolder->volumeId;
                    $folder->path = $parentFolder->path . $newfolderName . '/';
                    $assets->createFolder($folder);
                }
            }

            $parentFolder = $folder; //set current folder as parent for next loop
        }
        
        return $folder;
    }

    //Returns the "instructions" content for the given field (set in the control panel)
    //To return the raw string, set "stringonly" to true, otherwise HTML will be returned
    public static function fieldInstructions(string $fieldhandle, $entry = null, bool $stringonly = false) {

        //get global field
        $field = self::getfield($fieldhandle);
        $instructions = $field->instructions ?? "";

        if ($entry != null && is_a($entry,'\craft\elements\Entry')) { //check if entry type has its own instructions
            
            $entry_type_tabs = $entry->type->getFieldLayout()->getTabs();
            
            $entry_elements = call_user_func_array("array_merge", array_column($entry_type_tabs,'elements'));
            
            $entry_elements = array_filter($entry_elements, fn($el) => (preg_match('(HorizontalRule|Heading)',get_class($el)) == 0));

            $entry_elements_keys = array_map(function ($el) {
                return str_contains(get_class($el), 'EntryTitleField') ? 'title' : $el->field->handle;
            }, $entry_elements);
            
            $entry_elements = array_combine($entry_elements_keys, $entry_elements);

            //get entry instructions
            $entry_instructions = $entry_elements[$fieldhandle]->instructions ?? "";
            if ($entry_instructions != "") { $instructions = $entry_instructions; }
        }
        else if ($entry != null && is_a($entry, 'craft\commerce\elements\Product')) { //check if entry type has its own instructions
            
            $entry_type_tabs = $entry->type->getFieldLayout()->getTabs();
            
            $entry_elements = call_user_func_array("array_merge", array_column($entry_type_tabs,'elements'));
            
            $entry_elements = array_filter($entry_elements, fn($el) => (preg_match('(HorizontalRule|Heading)',get_class($el)) == 0));

            $entry_elements_keys = array_map(function ($el) {
                if (str_contains(get_class($el), 'ProductTitleField')) {
                    return 'title';
                } else if (str_contains(get_class($el), 'VariantsField')) {
                    return 'VariantsField';
                } else {
                    return $el->field->handle;
                }
            }, $entry_elements);
            
            $entry_elements = array_combine($entry_elements_keys, $entry_elements);

            //get entry instructions
            $entry_instructions = $entry_elements[$fieldhandle]->instructions ?? "";
            if ($entry_instructions != "") { $instructions = $entry_instructions; }
        }

        if ($stringonly) {
            return $instructions;
        }
        else {
            ob_start(); ?>
            
            <div style="display: inline" x-data="{o:true}">
                <span class="inline-flex justify-center items-center w-5 h-5 text-xs font-bold leading-none text-white bg-green-600 rounded-full border-2 border-blue-600 cursor-pointer hover:bg-green-500" x-on:click="o=!o">?</span>
                <span x-show="o" x-collapse class="field-label-desc"><?= nl2br($instructions) ?></span>
            </div>

            <?php
            return new \Twig\Markup(ob_get_clean(),'UTF-8');
        }
    }

    //Allows for getting subfields within matrices and supertables using dot notation
    public static function getfield($query = null) {
        if (gettype($query) == "integer") {
            return Craft::$app->getFields()->getFieldById($query);
        }
        $query_arr = explode(".",$query);
        $parentfield = null;
        foreach ($query_arr as $idx=>$fieldname) {

            //echo $fieldname;

            //no parent field, get from globals
            if ($parentfield == null) {
                $field = Craft::$app->getFields()->getFieldByHandle($fieldname);
            }
            else {
                $classparts = explode("\\",get_class($parentfield));
                $fieldtype = end($classparts);
                
                switch ($fieldtype) {
                    case "SuperTableField":
                        $blockfields = $parentfield->blockTypes[0]->getFieldLayout();
                        if ($fieldname == "all") {
                            $field = $blockfields->customfields;
                            $field = array_combine(array_column($field, "handle"),$field);
                        }
                        else {
                            $field = $blockfields->getFieldByHandle($fieldname);
                        }
                    break;

                    case "Matrix":
                        $blockfields = $parentfield->blockTypes[0]->getFieldLayout();
                        if ($fieldname == "all") {
                            $field = $blockfields->customfields;
                            $field = array_combine(array_column($field, "handle"),$field);
                        }
                        else {
                            $field = $blockfields->getFieldByHandle($fieldname);
                        }
                    break;
                }
            }

            //did we find the field?
            if ($field != null) {
                //dump($field);
                if ($idx === array_key_last($query_arr)) {
                    return $field;
                }
                else {
                    $parentfield = $field;
                    $field = null;
                }
            } else {
                return null;
            }
        }
    }

    //Get a list of the orders that have lineitems that use that butcher
    //TODO implement a more performant query search, as this is currently looping through all orders
    //Data storage method of the butcherId may need to be changed
    public static function butcherGetOrders($butcherId) {
        $all_orders = Order::find()->isCompleted(true)->withLineItems(true)->all();
        $butcher_orders = [];
        foreach ($all_orders as $order) {
            foreach ($order->getLineItems() as $lineItem) {
                if ($lineItem->options['butcherId'] == $butcherId) {
                    $butcher_orders[] = $order;
                    break;
                }
            }
        }
        return $butcher_orders;
    }

    /**
     * Preserves order addresses when completing an order payment
     * This helps prevent addresses from being deleted during payment completion
     * 
     * @param \craft\commerce\elements\Order $order The order being processed
     * @param string|null $preservedShippingAddress Preserved shipping address data (optional)
     * @param string|null $preservedBillingAddress Preserved billing address data (optional)
     * @return bool Whether addresses were successfully preserved
     */
    // public static function preserveOrderAddresses($order, $preservedShippingAddress = null, $preservedBillingAddress = null)
    // {
    //     // If the order doesn't have addresses, we can't preserve them
    //     if (!$order) {
    //         return false;
    //     }

    //     $addressesPreserved = false;
        
    //     // Check if the order still has shipping address - if not and we have preserved data, create a new one
    //     if (!$order->getShippingAddress() && $preservedShippingAddress) {
    //         \Craft::warning('Order shipping address was lost during payment, attempting to recreate from preserved data', 'order-address-preservation');
            
    //         try {
    //             // Create a new address owned by the order
    //             $shippingAddress = new Address();
    //             $shippingAddress->ownerId = $order->id;
                
    //             // Parse basic info from preserved data
    //             // This is simplified - in real-world you might want more robust parsing
    //             if (preg_match('/([^,]+),\s*([^,]+),\s*([^,]+)/', $preservedShippingAddress, $matches)) {
    //                 $shippingAddress->addressLine1 = $matches[1] ?? '';
    //                 $shippingAddress->locality = $matches[2] ?? '';
    //                 $shippingAddress->postalCode = $matches[3] ?? '';
    //             }
                
    //             // Set a default country code if none exists
    //             $shippingAddress->countryCode = 'US';
                
    //             if (\Craft::$app->getElements()->saveElement($shippingAddress)) {
    //                 $order->setShippingAddress($shippingAddress);
    //                 $addressesPreserved = true;
    //                 \Craft::info('Successfully recreated shipping address for order ' . $order->id, 'order-address-preservation');
    //             }
    //         } catch (\Exception $e) {
    //             \Craft::error('Failed to recreate shipping address: ' . $e->getMessage(), 'order-address-preservation');
    //         }
    //     }
        
    //     // Check if the order still has billing address - if not and we have preserved data, create a new one
    //     if (!$order->getBillingAddress() && $preservedBillingAddress) {
    //         \Craft::warning('Order billing address was lost during payment, attempting to recreate from preserved data', 'order-address-preservation');
            
    //         try {
    //             // Create a new address owned by the order
    //             $billingAddress = new Address();
    //             $billingAddress->ownerId = $order->id;
                
    //             // Parse basic info from preserved data
    //             if (preg_match('/([^,]+),\s*([^,]+),\s*([^,]+)/', $preservedBillingAddress, $matches)) {
    //                 $billingAddress->addressLine1 = $matches[1] ?? '';
    //                 $billingAddress->locality = $matches[2] ?? '';
    //                 $billingAddress->postalCode = $matches[3] ?? '';
    //             }
                
    //             // Set a default country code if none exists
    //             $billingAddress->countryCode = 'US';
                
    //             if (\Craft::$app->getElements()->saveElement($billingAddress)) {
    //                 $order->setBillingAddress($billingAddress);
    //                 $addressesPreserved = true;
    //                 \Craft::info('Successfully recreated billing address for order ' . $order->id, 'order-address-preservation');
    //             }
    //         } catch (\Exception $e) {
    //             \Craft::error('Failed to recreate billing address: ' . $e->getMessage(), 'order-address-preservation');
    //         }
    //     }
        
    //     // Save the order if we made changes
    //     if ($addressesPreserved) {
    //         try {
    //             \Craft::$app->getElements()->saveElement($order);
    //             return true;
    //         } catch (\Exception $e) {
    //             \Craft::error('Failed to save order with preserved addresses: ' . $e->getMessage(), 'order-address-preservation');
    //         }
    //     }
        
    //     return $addressesPreserved;
    // }

}
?>
