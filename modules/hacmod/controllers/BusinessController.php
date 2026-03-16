<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use craft\elements\Entry;
use craft\commerce\elements\Product;
use modules\hacmod\CustomFunctions;

class BusinessController extends Controller
{
    protected array|bool|int $allowAnonymous = ['get-products', 'get-farm-products'];

    private $currentUser;
    private $vendor;

    public function init(): void
    {
        parent::init();
        if (!Craft::$app->getUser()->getIsGuest()) {
            $this->currentUser = Craft::$app->getUser()->getIdentity();
            if ($this->currentUser && $this->currentUser->vendorId) {
                $this->vendor = $this->currentUser->vendorId->one();
            }
        }
    }

    //Checks if user has permission to edit this business
    private function hasPermission($business)
    {
        //check if user vendor ID doesn't match business vendor ID (so therefore they don't have permission)
        if (($this->currentUser->admin == false) && ($this->vendor->id != $business->vendorId->one()->id)) {
            return false;
        }
        return true;
    }

    //Get all business entry types or a specific one if handle is given
    private function getEntryType($handle = null)
    {
        $b_section = Craft::$app->sections->getSectionByHandle('businesses');
        $b_entrytypes = $b_section->getEntryTypes();
        if ($handle === null) {
            return $b_entrytypes;
        }
        $et_key = array_search($handle, array_column($b_entrytypes, 'handle'));
        return ($et_key === false) ? null : $b_entrytypes[$et_key];
    }

    //Get a business entry by ID
    private function getBusiness($businessId)
    {
        return is_numeric($businessId) ? Entry::find()->section('businesses')->status(null)->id(intval($businessId))->one() : null;
    }

    //Change the connection status between two businesses 
    //businessId is the one we are editing, connectionId is the business we are connecting to
    //action is the action we want to take, add, block etc
    private function connectionChange($businessId, $connectionId, $action)
    {

        //get business we want to edit
        $business = $this->getBusiness($businessId);
        if ($business == null) {
            return $this->asFailure("Invalid business ID.");
        }

        //check if user has permission to edit this business
        if ($this->hasPermission($business) == false) {
            return $this->asFailure("Invalid business permission.");
        }

        //get the business we want to connect to
        $connect_business = $this->getBusiness($connectionId);
        if ($connect_business == null) {
            return $this->asFailure("Invalid business ID for connection.");
        }

        //check business we're connecting to is a different type
        if ($connect_business->type->id == $business->type->id) {
            return $this->asFailure("Both businesses are type {$business->type->handle}. Connection business must by a different type from the base business");
        }

        //Get current list of connectedBusinesses
        $connections = array_values($business->getFieldValue('connectedBusinesses')->ids());
        //Get current list of blockedBusinesses
        $blocked = array_values($business->getFieldValue('blockedBusinesses')->ids());

        $success_message = "Connections Updated.";

        switch ($action) {

            case 'add':

                //Check business we're connecting to is open to connections or it has already added this business
                if (($connect_business->getFieldValue('openToConnections') == false)
                    && ($connect_business->getFieldValue('connectedBusinesses')->id($business->id)->exists() == false)
                ) {
                    return $this->asFailure("Connection business is not open to connections.");
                }
                //Check business we're connecting to hasn't blocked this one
                if (in_array($business->id, $connect_business->getFieldValue('blockedBusinesses')->ids())) {
                    return $this->asFailure("Connection business has blocked this business.");
                }
                //Remove connection business ID from blocked (if present)
                $blocked = array_diff($blocked, [$connect_business->id]);
                //Add connection business ID
                array_push($connections, $connect_business->id);
                $connections = array_unique($connections);

                $success_message = "Added '{$connect_business->id}' to connections";
                break;

            case 'unadd':
                //Remove connection business ID from connections list
                $connections = array_diff($connections, [$connect_business->id]);
                $success_message = "Unadded '{$connect_business->id}' from connections";
                break;

            case 'block':

                //Remove connection business ID from connections
                $connections = array_diff($connections, [$connect_business->id]);
                //Add connection business ID to blocked list
                array_push($blocked, $connect_business->id);
                $blocked = array_unique($blocked);

                $success_message = "Blocked '{$connect_business->id}' from connections";

                //Disabled products where both businesses are assigned
                $cb_field = $connect_business->type->handle . "Id"; //becomes 'farmID' or 'butcherId'
                $b_field = $business->type->handle . "Id"; //becomes 'farmID' or 'butcherId'

                $products = Product::find()->status(null)->$cb_field($connect_business->id)->$b_field($business->id);

                foreach ($products as $product) {

                    //Product belongs to base business
                    if ($product->productOwner == $business->type->handle) {
                        $product->setFieldValue($cb_field, []); //remove connected business from this product
                    }
                    //Product belongs to blocked business
                    else {
                        $product->setFieldValue($b_field, []); //remove base business from this product
                    }

                    //deactivate product
                    $product->enabled = false;
                    //save the changes to the product
                    Craft::$app->elements->saveElement($product);
                }

                break;

            case 'unblock':
                //Remove connection business ID from blocked list
                $blocked = array_diff($blocked, [$connect_business->id]);
                $success_message = "Unblocked '{$connect_business->id}' from connections";
                break;

            default:
                return $this->asFailure("Invalid connection action: '{$action}'");
                break;
        }

        //Update fields
        $business->setFieldValue('connectedBusinesses', $connections);
        $business->setFieldValue('blockedBusinesses', $blocked);

        //Save the business
        $success = Craft::$app->elements->saveElement($business);

        return $success ? $this->asSuccess($success_message, ['connections' => $connections, 'blocked' => $blocked])
            : $this->asFailure("Couldn't update business connections");
    }

    public function actionChangeConnection()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();
        return $this->connectionChange($request->getBodyParam('id'), $request->getBodyParam('connectionId'), $request->getBodyParam('connectionAction'));
    }

    public function actionGetConnections()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        //get business
        $business = $this->getBusiness($request->getBodyParam('id'));
        if ($business == null) {
            return $this->asFailure("Invalid business ID.");
        }

        //check if user has permission to edit this business
        if ($this->hasPermission($business) == false) {
            return $this->asFailure("Invalid business permission.");
        }

        //Get current list of connectedBusinesses
        $connections = array_values($business->getFieldValue('connectedBusinesses')->ids());
        //Get current list of blockedBusinesses
        $blocked = array_values($business->getFieldValue('blockedBusinesses')->ids());

        return $this->asSuccess("Success", ['connections' => $connections, 'blocked' => $blocked]);
    }

    //Get a list of all the businesses open to connections
    public function actionGetAvailableConnections()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        //get business
        $business = $this->getBusiness($request->getBodyParam('id'));
        if ($business == null) {
            return $this->asFailure("Invalid business ID.");
        }

        //check if user has permission to edit this business
        if ($this->hasPermission($business) == false) {
            return $this->asFailure("Invalid business permission.");
        }

        //get list of available businesses to connect with
        $businesses = Entry::find()->section('businesses')
            ->status(null)
            ->id(['not', $business->id])
            ->type(['not', $business->type->handle])
            ->orderBy('title ASC')
            ->all();

        //remove any businesses that have same vendor
        $businesses = array_filter($businesses, fn($b) => ($b->vendorId->one()->id != $this->vendor->id));

        //remove any businesses that have blocked current business
        $businesses = array_filter($businesses, fn($b) => !in_array($business->id, $b->blockedBusinesses->ids()));

        //process business data into usable format
        $businesses_data = array_map(
            function ($b) use ($business) {

                $bdata = [
                    "id" => $b->id,
                    "title" => $b->title,
                    "type" => $b->type->handle,
                    "description" => $b->shortDescription,
                    "logo" => $b->businessLogo?->one()?->getUrl('thumb') ?? '',
                    "addedBusiness" => in_array($business->id, $b->connectedBusinesses->ids()),
                    "address" => ($b->location->city ?? '') . ', ' . ($b->location->state ?? '') . ', ' . ($b->location->zip ?? ''),
                    "lat" =>  $b->location->lat ?? -25,
                    "lng" => $b->location->lng ?? 133,
                    "openToConnections" => $b->openToConnections,
                ];

                //if butcher, get cutsheets supported
                if ($bdata["type"] == "butcher") {
                    $bdata["cutsheet_animals"] = array_unique(array_map(fn($ct) => $ct->animalCategory->value, Entry::find()->section('cutsheets')->butcherId($b->id)->all()));
                }

                return $bdata;
            },
            $businesses
        );

        //remove any businesses that are not open to connections, unless we've already connected to them
        $businesses_data = array_filter($businesses_data, fn($b) => ($b["openToConnections"] || $b["addedBusiness"]));

        return $this->asSuccess("Success", ["businesses" => array_values($businesses_data)]);
    }

    //Add Off-Platform Connection
    public function actionOpConnection()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        //get business we want to edit
        $business = $this->getBusiness($request->getBodyParam('id'));
        if ($business == null) {
            return $this->asFailure("Invalid business ID.");
        }

        //check if user has permission to edit this business
        if ($this->hasPermission($business) == false) {
            return $this->asFailure("Invalid business permission.");
        }

        //ensure valid op business name
        $opName = trim($request->getBodyParam('businessName', ''));
        if ($opName == '') {
            return $this->asFailure("Invalid business name.");
        }

        //ensure valid op business type
        $opTypeHandle = trim($request->getBodyParam('businessType', ''));

        //only 'butcher' or 'processor' is allowed
        if (!in_array($opTypeHandle, ['butcher', 'processor'])) {
            return $this->asFailure("Invalid business type. Use 'butcher' or 'processor'.");
        }

        //get the entry type data
        $opType = $this->getEntryType($opTypeHandle);
        if ($opType === null) {
            return $this->asFailure("Business type doesn't exist.");
        }

        //Create a new off platform business
        $opBusiness = new \craft\elements\Entry();
        $opBusiness->title = $opName;
        $opBusiness->sectionId = Craft::$app->sections->getSectionByHandle('businesses')->id;
        $opBusiness->typeId  = $opType->id;
        $opBusiness->authorId = $this->currentUser->id;
        $opBusiness->enabled = true;

        //Assign to the "pending business vendor"
        $pbv = Entry::find()->section('vendors')->status(null)->slug('pending-business-vendor')->one();
        $opBusiness->setFieldValue('vendorId', [$pbv->id]);

        //Add current business as connection
        $opBusiness->setFieldValue('connectedBusinesses', [$business->id]);

        //Set any additional fields given
        $opBusiness->setFieldValuesFromRequest('fields');

        //Save the new off platform business
        $success = Craft::$app->elements->saveElement($opBusiness);
        if (!$success) {
            return $this->asFailure("Couldn't create op business");
        }

        //Add newly created OP business to current business's connections
        $connections = array_values($business->getFieldValue('connectedBusinesses')->ids());
        array_push($connections, $opBusiness->id);
        $business->setFieldValue('connectedBusinesses', $connections);
        $success = Craft::$app->elements->saveElement($business);
        if (!$success) {
            return $this->asFailure("Couldn't add op business to connection");
        }

        return $this->asSuccess("Made OPB and added to connections", ["opbId" => $opBusiness->id]);
    }

    //Set the given business to be open to connections
    public function actionSetOpen()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        //get business
        $business = $this->getBusiness($request->getBodyParam('id'));
        if ($business == null) {
            return $this->asFailure("Invalid business ID.");
        }

        //check if user has permission to edit this business
        if ($this->hasPermission($business) == false) {
            return $this->asFailure("Invalid business permission.");
        }

        $open = (bool) $request->getBodyParam('open');
        $business->setFieldValue("openToConnections", $open);

        $success = Craft::$app->elements->saveElement($business);
        if (!$success) {
            return $this->asFailure("Couldn't update business");
        }

        return $this->asSuccess("Updated Visiblity", ["openToConnections" => $open]);
    }

    public function actionSave()
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $request = Craft::$app->getRequest();
        $params = $request->getBodyParams();

        //check if business ID has been given
        if (!isset($params["id"])) {
            return null;
        }

        //get business
        $business = Entry::find()->section('businesses')->status(null)->id($params["id"])->one() ?? false;

        $currentUser = Craft::$app->getUser()->getIdentity();

        //get user vendor
        $vendor = Craft::$app->getUser()->getIdentity()->vendorId->one() ?? false;

        //check if user vendor ID doesn't match business vendor ID (so therefore they don't have permission)
        if (($currentUser->admin == false) && ($vendor->id != $business->vendorId->one()->id)) {
            return null;
        }

        //handle changes to connected businesses
        if (isset($params['fields']['blockedBusinesses']) && is_array($params['fields']['blockedBusinesses'])) {

            //get current business connections
            /*$currentConnectedBusinesses =  array_map(function($bn) {
                return $bn->id;
            } ,$business->connectedBusinesses->all());*/
            $currentBlockedBusinesses =  array_map(function ($bn) {
                return $bn->id;
            }, $business->blockedBusinesses->all());

            //get new settings
            //$newConnectedBusinesses = $params['fields']['connectedBusinesses'];
            $newBlockedBusinesses = $params['fields']['blockedBusinesses'];

            //get changes
            $blockedConnections = array_diff($newBlockedBusinesses, $currentBlockedBusinesses);

            //process each new blocked connection
            foreach ($blockedConnections as $connectionId) {
                $blockedBusiness = Entry::find()->section('businesses')->status(null)->id($connectionId)->one() ?? false;

                //get list of connections in the blocked businesss
                $blockedBusinessConnections = array_map(function ($bn) {
                    return $bn->id;
                }, $blockedBusiness->connectedBusinesses->all());

                //remove current business from their list
                $blockedBusinessConnections = array_filter($blockedBusinessConnections, fn($cn) => ($cn != $business->id));

                //update the list
                $blockedBusiness->setFieldValue('connectedBusinesses', $blockedBusinessConnections);

                //save the changes to the business
                Craft::$app->elements->saveElement($blockedBusiness);

                //if these are two different types of busineses, deactivate related products
                if ($blockedBusiness->type->id != $business->type->id) {

                    //get blocked business's products
                    $products = [];

                    if ($blockedBusiness->type->handle == 'farm') {
                        $products = Product::find()->status(null)->productOwner('farm')->farmId($blockedBusiness->id);
                    } else if ($blockedBusiness->type->handle == 'butcher') {
                        $products = Product::find()->status(null)->productOwner('butcher')->butcherId($blockedBusiness->id);
                    }

                    if ($business->type->handle == 'farm') {
                        $products = $products->farmId($business->id);
                    } else if ($business->type->handle == 'butcher') {
                        $products = $products->butcherId($business->id);
                    }

                    foreach ($products as $product) {

                        //remove our business from this product
                        if ($business->type->handle == 'farm') {
                            $product->setFieldValue('farmId', []);
                        } else if ($business->type->handle == 'butcher') {
                            $product->setFieldValue('butcherId', []);
                        }

                        //deactivate product
                        $product->enabled = false;

                        //save the changes to the product
                        Craft::$app->elements->saveElement($product);
                    }
                }
            }
        }


        //Update business settings
        $business->setFieldValuesFromRequest('fields');

        if ($business->validate()) {

            $success = Craft::$app->elements->saveElement($business);

            if (!$success) {
                return null;
                Craft::error('Couldn’t save the entry "' . $business->title . '"', __METHOD__);
            } else {
                return $this->redirectToPostedUrl();
            }
        } else {
            /*Craft::$app->getUrlManager()->setRouteParams([
            'vendor' => $vendor
            ]);*/
        }
    }

    /**
     * Get products for a specific farm with pagination
     * Public endpoint accessible without authentication
     */
    public function actionGetProducts()
    {
        // dd('hello');
        Craft::$app->response->headers->set('Content-Type', 'application/json');

        try {
            $farmId  = Craft::$app->request->getParam('farmId');
            $page    = max(1, (int)Craft::$app->request->getParam('page', 1));
            $perPage = max(1, (int)Craft::$app->request->getParam('perPage', 4));

            if (!$farmId) {
                return $this->asJson(['success' => false, 'error' => 'Farm ID is required']);
            }

            $farm = Entry::find()->section('businesses')->id($farmId)->one();
            if (!$farm) {
                return $this->asJson(['success' => false, 'error' => 'Farm not found']);
            }

            $offset = ($page - 1) * $perPage;

            // ✅ Add explicit ordering so pagination is stable
            $baseQuery = Product::find()
                ->farmId($farmId)
                ->status('live')
                ->availableForPurchase(true)
                ->hasVariant(['hasStock' => true])
                ->orderBy('elements.dateCreated desc'); // or 'title asc' — choose one and stick to it

            $totalCount = (clone $baseQuery)->count();

            // Clamp page if out of range
            if ($totalCount > 0 && $offset >= $totalCount) {
                $page   = (int)ceil($totalCount / $perPage);
                $offset = ($page - 1) * $perPage;
            }

            $products = (clone $baseQuery)->offset($offset)->limit($perPage)->all();

            $formatted = [];

            foreach ($products as $p) {
                try {
                    // Image
                    $imageUrl = null;
                    if ($p->image && ($img = $p->image->one())) {
                        $imageUrl = $img->getUrl('medium');
                    }

                    // Type
                    $type      = $p->getType();
                    $typeName  = $type ? $type->name   : 'Product';
                    $typeHandle = $type ? $type->handle : 'normalProduct';

                    // Owner
                    $ownerTitle = '';
                    $ownerUrl = '';
                    if ($p->farmId && ($owner = $p->farmId->one())) {
                        $ownerTitle = $owner->title ?? '';
                        $ownerUrl   = $owner->url ?? '';
                    }

                    // Stock: don’t exclude by default variant — sum across variants (or use hasStock=true as truthy)
                    $stockTotal = 0;
                    foreach ($p->getVariants() as $v) {
                        $stockTotal += max(0, (int)($v->stock ?? 0));
                    }

                    // Prices (your helpers)
                    $kg_price   = null;
                    $final_price = null;
                    try {
                        $kg_price    = CustomFunctions::productKgPrice($p, true);       // may be map/scalar
                        $final_price = CustomFunctions::productGetPrices($p, false, true); // may be map/scalar
                    } catch (\Exception $e) {
                        Craft::error("Price error for product {$p->id}: " . $e->getMessage(), __METHOD__);
                    }
                    // dd($kg_price);
                    // Normalize price display
                    $formattedPrice       = $final_price;
                    $formattedPerKgPrice  = $kg_price;

                        if ($typeHandle === 'wholeAnimal' && is_array($final_price) && !empty($final_price)) {
                            $keys = array_keys($final_price);
                            $maxK = max($keys);
                            $formattedPrice      = $final_price[$maxK] ?? null;
                            $formattedPerKgPrice = is_array($kg_price) && isset($kg_price[$maxK]) ? $kg_price[$maxK] : $kg_price;
                        } elseif (is_array($final_price) && !empty($final_price)) {
                            $firstK              = array_key_first($final_price);
                            $formattedPrice      = $final_price[$firstK] ?? null;
                            $formattedPerKgPrice = is_array($kg_price) && isset($kg_price[$firstK]) ? $kg_price[$firstK] : $kg_price;
                        }

                        // It’s okay if perKgPrice is null for non-wholeAnimal; front-end handles it.
                        if ($formattedPrice === null) {
                            // As a fallback, use defaultPrice/first purchasable variant
                            $variant     = $p->getDefaultVariant() ?? $p->getVariants()[0] ?? null;
                            $formattedPrice = $p->defaultPrice ?? ($variant ? $variant->price : 0);
                        }

                        $formatted[] = [
                            'id'             => $p->id,
                            'image'          => $imageUrl,
                            'title'          => $p->title ?? 'Untitled',
                            'url'            => $p->url ?? '',
                            'price'          => $formattedPrice,
                            'perKgPrice'     => $formattedPerKgPrice,
                            'type'           => $typeName,
                            'typeHandle'     => $typeHandle,
                            'ownerTitle'     => $ownerTitle,
                            'ownerUrl'       => $ownerUrl,
                            'defaultPrice'   => $p->defaultPrice ?? null,
                            'stock'          => $stockTotal,
                            'shortDescription' => $p->shortDescription ? strip_tags($p->shortDescription) : '',
                        ];
                } catch (\Exception $ex) {
                    Craft::error("Product {$p->id} format error: " . $ex->getMessage(), __METHOD__);
                    continue;
                }
            }

            // ✅ With stable pages (no skipping), hasMore is simple and accurate
            $hasMore = ($page * $perPage) < $totalCount;

            return $this->asJson([
                'success'     => true,
                'products'    => $formatted,
                'page'        => $page,
                'perPage'     => $perPage,
                'total'       => count($formatted),
                'totalCount'  => $totalCount,
                'hasMore'     => $hasMore,
                'pageCount'   => (int)ceil($totalCount / $perPage),
            ]);
        } catch (\Exception $e) {
            Craft::error('Error in actionGetProducts: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);
            return $this->asJson(['success' => false, 'error' => 'An error occurred while fetching products: ' . $e->getMessage()]);
        }
    }
public function actionGetFarmProducts()
{
    Craft::$app->response->headers->set('Content-Type', 'application/json');

    try {
        $farmId  = (int)Craft::$app->request->getParam('farmId');
        $page    = max(1, (int)Craft::$app->request->getParam('page', 1));
        $perPage = max(1, (int)Craft::$app->request->getParam('perPage', 8));

        if (!$farmId) {
            return $this->asJson(['success' => false, 'error' => 'Farm ID is required']);
        }

        $baseQuery = \craft\commerce\elements\Product::find()
            ->farmId($farmId)
            ->status('live')
            ->availableForPurchase(true)
            ->hasVariant(['hasStock' => true]);

        $type       = Craft::$app->request->getParam('type');
        $search     = Craft::$app->request->getParam('q');
        $attributes = Craft::$app->request->getParam('attributes') ?? [];
        $price      = Craft::$app->request->getParam('price');
        $category   = Craft::$app->request->getParam('category');
        $sort       = Craft::$app->request->getParam('sort');
        $freezer    = Craft::$app->request->getParam('freezer') ?? [];
        $additives  = Craft::$app->request->getParam('additives') ?? [];

        if ($type) {
            $baseQuery->type($type);
        }

        if ($search) {
            $escaped = \craft\helpers\Db::escapeParam(trim((string)$search));
            // Use wildcards on both sides for "contains" matching
            $baseQuery->title('*' . $escaped . '*');
        }

        if (is_array($attributes)) {
            foreach ($attributes as $id) {
                $baseQuery->relatedTo(['targetElement' => $id, 'field' => 'pAttributes']);
            }
        }

        if ($price) {
            $range = is_string($price) ? explode('-', $price) : $price;
            if (is_array($range) && count($range) > 1) {
                $baseQuery->hasVariant(['price' => ['and', ">= {$range[0]}", "<= {$range[1]}"]]);
            } else {
                $baseQuery->hasVariant(['price' => '>= 100']);
            }
        }

        if ($category) {
            $baseQuery->meatCategoryMultiSelect($category);
        }

        if ($sort) {
            $orderBy = $sort === 'price_asc'  ? 'commerce_products.defaultPrice asc'
                : ($sort === 'price_desc' ? 'commerce_products.defaultPrice desc'
                    : ($sort === 'title_asc'  ? 'title asc'
                        : ($sort === 'title_desc' ? 'title desc' : 'elements.dateCreated desc')));
            $baseQuery->orderBy($orderBy);
        } else {
            $baseQuery->orderBy('commerce_products.defaultPrice asc');
        }

        $all = (clone $baseQuery)->all();

        // -----------------------------
        // Freezer filters (weight range)
        // -----------------------------
        $freezer = is_array($freezer)
            ? array_filter($freezer, fn($v) => (string)$v !== '')
            : (($freezer !== '' && $freezer !== null) ? [$freezer] : []);

        $field    = Craft::$app->fields->getFieldByHandle('maxFreezerSize');
        $opts     = $field?->options ?? [];
        $labelMap = [];

        foreach ($opts as $opt) {
            $val = is_array($opt) ? ($opt['value'] ?? '') : ($opt->value ?? '');
            $lab = is_array($opt) ? ($opt['label'] ?? '') : ($opt->label ?? '');
            if ($val !== '') {
                $labelMap[$val] = $lab;
            }
        }

        $labelsChosen = array_map(fn($v) => ($labelMap[$v] ?? (string)$v), $freezer);

        $norm = function ($s) {
            return str_replace([' ', '+', '/', '-'], '', mb_strtolower((string)$s));
        };

        $valueTokens = array_map($norm, $freezer);
        $labelTokens = array_map($norm, $labelsChosen);
        $tokens      = array_unique(array_merge($valueTokens, $labelTokens));

        $doChest350   = in_array('chest350', $tokens, true) || in_array('chest350l', $tokens, true);
        $doChest200   = in_array('chest200', $tokens, true) || in_array('chest200l', $tokens, true);
        $doSideBySide = in_array('sidebysidefridge', $tokens, true) || in_array('sidebyside', $tokens, true);
        $doTopBottom  = in_array('topbottomfridge', $tokens, true) || in_array('topbottom', $tokens, true);
        $doTiny       = in_array('tinyfreezer', $tokens, true) || in_array('tiny', $tokens, true);

        $ranges = [];
        if (!empty($tokens)) {
            if ($doChest350)   { $ranges[] = ['min' => 101, 'max' => 1000000]; }
            if ($doChest200)   { $ranges[] = ['min' => 81,  'max' => 100]; }
            if ($doSideBySide) { $ranges[] = ['min' => 26,  'max' => 80]; }
            if ($doTopBottom)  { $ranges[] = ['min' => 15,  'max' => 25]; }
            if ($doTiny)       { $ranges[] = ['min' => 0,   'max' => 14]; }
        }

        // ----------------------------------------------------
        // Helper: pick the "lowest portion" key for wholeAnimal
        // Prefer 8 -> 4 -> 2 -> 1, else fallback smartly.
        // ----------------------------------------------------
        $pickWholeAnimalPortionKey = function (array $priceMap): ?string {
            $preferred = ['8', '4', '2', '1'];
            foreach ($preferred as $k) {
                if (array_key_exists($k, $priceMap)) return $k;
            }

            // fallback for keys like "1/8", "1/4" etc
            $keys = array_keys($priceMap);

            $rank = function ($k): int {
                if (is_numeric($k)) return (int)$k;
                if (preg_match('~\d+\s*/\s*(\d+)~', (string)$k, $m)) return (int)$m[1];
                return 0;
            };

            // higher denominator means smaller portion (1/8 smaller than 1/2)
            usort($keys, fn($a, $b) => $rank($b) <=> $rank($a));

            return isset($keys[0]) ? (string)$keys[0] : null;
        };

        // ----------------------------------------------------
        // FILTER PRODUCTS (includes: exclude addon rule)
        // ----------------------------------------------------
        $filtered = array_filter($all, function ($p) use ($ranges, $additives) {

            $typeHandle = $p->getType()->handle ?? '';

            // ✅ EXCLUDE: normalProduct where availableAsAddonProduct === 'only' (addon-only products hidden from main listing)
            if ($typeHandle === 'normalProduct') {
                $addon = $p->availableAsAddonProduct ?? null;

                // normalize value (supports string / option object / array)
                if (is_array($addon)) {
                    $vals = [];
                    foreach ($addon as $opt) {
                        $vals[] = is_object($opt) ? ($opt->value ?? (string)$opt) : (string)$opt;
                    }
                    $addonVal = (string)($vals[0] ?? '');
                } elseif (is_object($addon)) {
                    $addonVal = (string)($addon->value ?? '');
                } else {
                    $addonVal = (string)$addon;
                }

                // Filter out addon-only products from the main listing
                if ($addonVal === 'only') {
                    return false;
                }
            }

            $ok = true;

            // Apply weight-based filtering whenever any freezer option is selected
            if (!empty($ranges)) {
                $w = 0.0;

                if ($typeHandle === 'wholeAnimal') {
                    $w = (float)($p->dressedWeight ?? 0);
                } else {
                    $def = $p->getDefaultVariant();
                    $w = (float)($p->weight ?? ($def ? ($def->weight ?? 0) : 0));
                }

                $ok = false;
                foreach ($ranges as $r) {
                    $min = $r['min'] ?? 0.0;
                    $max = $r['max'] ?? 1000000.0;
                    if ($w >= $min && $w <= $max) { $ok = true; break; }
                }
            }

            if ($ok && is_array($additives) && !empty($additives)) {
                $vals = [];
                foreach (($p->cutsheetAdditives ?? []) as $opt) {
                    $vals[] = $opt->value ?? $opt;
                }
                $ok = count(array_intersect($vals, $additives)) > 0;
            }

            return $ok;
        });

        // ----------------------------------------------------
        // SORT (by "From" price OR $/kg, before pagination)
        // ----------------------------------------------------
        $sortParam = $sort ?: 'price_desc';
        if ($sortParam === 'price_high_low') {
            $sortParam = 'price_asc';
        } elseif ($sortParam === 'price_kg_high_low') {
            $sortParam = 'price_per_kg_asc';
        }

        if (in_array($sortParam, ['price_asc', 'price_desc', 'price_per_kg_asc', 'price_per_kg_desc'], true)) {

            $getFinalNumber = function ($v): float {
                if (is_array($v)) {
                    $n = $v['final'] ?? $v['original'] ?? 0;
                    return is_numeric($n) ? (float)$n : 0.0;
                }
                return is_numeric($v) ? (float)$v : 0.0;
            };

            $getFromPrice = function ($p) use ($getFinalNumber) {
                try {
                    $finalPrice = \modules\hacmod\CustomFunctions::productGetPrices($p, false, true);
                } catch (\Exception $e) {
                    $finalPrice = null;
                }

                if (is_array($finalPrice) && !empty($finalPrice)) {
                    $vals = array_map($getFinalNumber, array_values($finalPrice));
                    $minVal = min($vals);
                    return is_numeric($minVal) ? (float)$minVal : 0.0;
                }

                if (is_numeric($finalPrice)) {
                    return (float)$finalPrice;
                }

                $variant = $p->getDefaultVariant() ?? ($p->getVariants()[0] ?? null);
                return (float)($p->defaultPrice ?? ($variant ? $variant->price : 0));
            };

            $getPerKgPrice = function ($p) use ($pickWholeAnimalPortionKey, $getFinalNumber, $getFromPrice) {
                $typeHandle = $p->getType()->handle ?? '';

                // productBox: derive $/kg from selected row (prefer key "1")
                if ($typeHandle === 'productBox') {
                    try {
                        $priceMap = \modules\hacmod\CustomFunctions::productGetPrices($p, false, true);
                    } catch (\Exception $e) {
                        $priceMap = null;
                    }

                    if (is_array($priceMap) && !empty($priceMap)) {
                        $row    = $priceMap['1'] ?? reset($priceMap);
                        $final  = $getFinalNumber($row);
                        $weight = 0.0;

                        if (is_array($row) && isset($row['weight']) && is_numeric($row['weight'])) {
                            $weight = (float)$row['weight'];
                        }

                        if ($weight <= 0) {
                            $def = $p->getDefaultVariant();
                            $weight = (float)($p->weight ?? ($def ? ($def->weight ?? 0) : 0));
                        }

                        return ($weight > 0) ? ($final / $weight) : $getFromPrice($p);
                    }
                }

                // wholeAnimal: use smallest portion per-kg key
                if ($typeHandle === 'wholeAnimal') {
                    try {
                        $kgMap = \modules\hacmod\CustomFunctions::productKgPrice($p, true);
                    } catch (\Exception $e) {
                        $kgMap = null;
                    }

                    if (is_array($kgMap) && !empty($kgMap)) {
                        $k = $pickWholeAnimalPortionKey($kgMap) ?? array_key_first($kgMap);
                        return $getFinalNumber($kgMap[$k] ?? reset($kgMap));
                    }

                    if (is_numeric($kgMap)) {
                        return (float)$kgMap;
                    }
                }

                // normal products: per-kg helper may be scalar or map
                try {
                    $kgValue = \modules\hacmod\CustomFunctions::productKgPrice($p, true);
                } catch (\Exception $e) {
                    $kgValue = null;
                }

                if (is_array($kgValue) && !empty($kgValue)) {
                    $first = reset($kgValue);
                    $n = $getFinalNumber($first);
                    return $n > 0 ? $n : $getFromPrice($p);
                }

                if (is_numeric($kgValue)) {
                    return (float)$kgValue;
                }

                return $getFromPrice($p);
            };

            $isPerKgSort = strpos($sortParam, 'price_per_kg') === 0;
            $isDesc = $sortParam === 'price_desc' || $sortParam === 'price_per_kg_desc';

            // array_filter keeps keys; usort reindexes internally (fine)
            usort($filtered, function ($a, $b) use ($getFromPrice, $getPerKgPrice, $isPerKgSort, $isDesc) {
                $aKey = $isPerKgSort ? $getPerKgPrice($a) : $getFromPrice($a);
                $bKey = $isPerKgSort ? $getPerKgPrice($b) : $getFromPrice($b);
                $cmp = $aKey <=> $bKey;
                return $isDesc ? -$cmp : $cmp;
            });
        }

        // ----------------
        // Pagination slice
        // ----------------
        $offset     = ($page - 1) * $perPage;
        $totalCount = count($filtered);

        if ($totalCount > 0 && $offset >= $totalCount) {
            $page   = (int)ceil($totalCount / $perPage);
            $offset = ($page - 1) * $perPage;
        }

        $products = array_slice($filtered, $offset, $perPage);

        // ---------------
        // Format response
        // ---------------
        $formatted = [];

        foreach ($products as $p) {
            $imageUrl = null;
            if ($p->image && ($img = $p->image->one())) {
                $imageUrl = $img->getUrl('medium');
            }

            $type       = $p->getType();
            $typeName   = $type ? $type->name : 'Product';
            $typeHandle = $type ? $type->handle : 'normalProduct';

            $ownerTitle = $p->farmId->one()->title ?? '';
            $ownerUrl   = $p->farmId->one()->url ?? '';

            $stockTotal = 0;
            foreach ($p->getVariants() as $v) {
                $stockTotal += max(0, (int)($v->stock ?? 0));
            }

            $kg_price    = \modules\hacmod\CustomFunctions::productKgPrice($p, true);
            $final_price = \modules\hacmod\CustomFunctions::productGetPrices($p, false, true);

            $formattedPrice      = $final_price;
            $formattedPerKgPrice = $kg_price;

            // ✅ wholeAnimal lowest portion price (1/8 preferred)
            if ($typeHandle === 'wholeAnimal' && is_array($final_price) && !empty($final_price)) {
                $portionKey = $pickWholeAnimalPortionKey($final_price) ?? array_key_first($final_price);

                $formattedPrice = $final_price[$portionKey] ?? null;

                $formattedPerKgPrice = (is_array($kg_price) && array_key_exists($portionKey, $kg_price))
                    ? $kg_price[$portionKey]
                    : $kg_price;

            } elseif (is_array($final_price) && !empty($final_price)) {
                $firstK = array_key_first($final_price);
                $formattedPrice      = $final_price[$firstK] ?? null;
                $formattedPerKgPrice = (is_array($kg_price) && isset($kg_price[$firstK])) ? $kg_price[$firstK] : $kg_price;
            }

            if ($formattedPrice === null) {
                $variant = $p->getDefaultVariant() ?? ($p->getVariants()[0] ?? null);
                $formattedPrice = $p->defaultPrice ?? ($variant ? $variant->price : 0);
            }

            $def = $p->getDefaultVariant();
            $w = ($typeHandle === 'wholeAnimal')
                ? (float)($p->dressedWeight ?? 0)
                : (float)($p->weight ?? ($def ? ($def->weight ?? 0) : 0));

            $freezerLabel = '';
            if ($w > 100) {
                $freezerLabel = 'Chest 350L+';
            } elseif ($w > 25) {
                $freezerLabel = 'Chest 200L+';
            } elseif ($w <= 14) {
                $freezerLabel = 'Tiny Freezer';
            } elseif ($w <= 25) {
                $freezerLabel = 'Top/Bottom Fridge';
            } elseif ($w <= 80) {
                $freezerLabel = 'Side By Side Fridge';
            }

            $formatted[] = [
                'id'               => $p->id,
                'image'            => $imageUrl,
                'title'            => $p->title ?? 'Untitled',
                'url'              => $p->url ?? '',
                'price'            => $formattedPrice,
                'perKgPrice'       => $formattedPerKgPrice,
                'type'             => $typeName,
                'typeHandle'       => $typeHandle,
                'ownerTitle'       => $ownerTitle,
                'ownerUrl'         => $ownerUrl,
                'defaultPrice'     => $p->defaultPrice ?? null,
                'stock'            => $stockTotal,
                'shortDescription' => $p->shortDescription ? strip_tags($p->shortDescription) : '',
                'weight'           => $w,
                'freezerLabel'     => $freezerLabel,
            ];
        }

        $hasMore = ($page * $perPage) < $totalCount;

        return $this->asJson([
            'success'     => true,
            'products'    => $formatted,
            'page'        => $page,
            'perPage'     => $perPage,
            'total'       => count($formatted),
            'totalCount'  => $totalCount,
            'hasMore'     => $hasMore,
            'pageCount'   => (int)ceil($totalCount / $perPage),
        ]);

    } catch (\Exception $e) {
        Craft::error('Error in actionGetFarmProducts: ' . $e->getMessage(), __METHOD__);
        return $this->asJson(['success' => false, 'error' => 'An error occurred: ' . $e->getMessage()]);
    }
}


}
class InputController extends Controller
{
    // This action handles processing the input data
    public function actionProcessInput()
    {
        $this->requirePostRequest();
        $inputData = Craft::$app->request->getBodyParam('inputData');

        return $this->redirect('display-input', ['inputData' => $inputData]);
    }
}
