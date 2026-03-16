<?php

namespace modules\hacmod;

use Craft;
use craft\commerce\controllers\CartController;
use craft\commerce\events\CartEvent;
use craft\commerce\elements\Product;
use craft\commerce\elements\Order;
use craft\commerce\models\Transaction;
use craft\commerce\services\LineItems;
use craft\commerce\models\LineItem;
use craft\commerce\events\LineItemEvent;
use craft\commerce\events\AddLineItemEvent;
use craft\commerce\services\OrderAdjustments;
use craft\commerce\adjusters\Shipping;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\elements\Address;
use craft\elements\conditions\assets\UploaderConditionRule;
use craft\events\DefineFieldsEvent;
use craft\events\ElementEvent;
use craft\events\ModelEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\DefineBehaviorsEvent;
use craft\fields\Url as urlField;
use craft\helpers\Assets;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Fields;
use craft\web\UrlManager;
use craft\web\twig\variables\CraftVariable;
use craft\web\View;
use GuzzleHttp\Client;
use modules\hacmod\commerce\CouponAdjuster;
use modules\hacmod\commerce\PaymentFeeAdjuster;
use modules\hacmod\CustomFunctions;
use modules\hacmod\commerce\CustomShippingAdjuster;
use modules\hacmod\fields\AnimalCategories;
use modules\hacmod\fields\AnimalCategoriesMulti;
use yii\base\Event;
use craft\models\FieldLayout;
use craft\events\DefineFieldLayoutFieldsEvent;
use craft\fieldlayoutelements\TitleField;
use craft\fieldlayoutelements\TextField;
use yii\base\Module as BaseModule;
use modules\hacmods\controllers\OrdersController;
use modules\hacmod\controllers\CraftController;
use modules\hacmod\AddressPreservationHandler;
use modules\hacmod\behaviors\AddressProtectionBehavior;
use craft\commerce\models\payments\CreditCardPaymentForm;
use craft\events\DefineRulesEvent;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\elements\MatrixBlock;
use craft\events\MatrixEvent;
use craft\fields\Matrix;
/**
 * hac-mod module
 *
 * @method static Module getInstance()
 */
class Module extends BaseModule
{

    private $config = [];
    private static array $addressPhoneCache = [];

    public function init()
    {
        parent::init();
        
        Craft::setAlias('@modules/hacmod', __DIR__);
        
        // Register Twig extensions
        if (Craft::$app->request->isSiteRequest) {
            Craft::$app->view->registerTwigExtension(new HacmodTwigExtension());
        }

        // Set the controllerNamespace based on whether this is a console or web request
        if (Craft::$app->request->isConsoleRequest) {
            $this->controllerNamespace = 'modules\\hacmod\\console\\controllers';
        } else {
            $this->controllerNamespace = 'modules\\hacmod\\controllers';
        }

        parent::init();

        // Register the OrdersController
        Craft::$app->controllerMap['orders'] = OrdersController::class;

        if (Craft::$app->getRequest()->getIsSiteRequest()) {
            // Instantiate + register the extension:
            $extension = new twig\TwigExtension();
            Craft::$app->getView()->registerTwigExtension($extension);
        }

        // Register CP nav item (must be before onInit to ensure it fires in time)
        Event::on(
            \craft\web\twig\variables\Cp::class,
            \craft\web\twig\variables\Cp::EVENT_REGISTER_CP_NAV_ITEMS,
            function (\craft\events\RegisterCpNavItemsEvent $event) {
                $event->navItems['farm-reviews'] = [
                    'url' => 'farm-reviews',
                    'label' => 'Farm Reviews',
                    'icon' => 'star',
                    'type' => 'plugin',
                ];
            }
        );

        // Register CP template root for this module
        Event::on(
            View::class,
            View::EVENT_REGISTER_CP_TEMPLATE_ROOTS,
            function (RegisterTemplateRootsEvent $event) {
                $event->roots['hacmod'] = __DIR__ . '/templates';
            }
        );

        // Defer most setup tasks until Craft is fully initialized
        Craft::$app->onInit(function () {

            $configpath = Craft::$app->getPath()->getConfigPath();
            $this->config = require ($configpath . '/hac.php') ?? [];

            // Attach behavior to Address elements so custom DB columns (user_id, phone, isDefault) are valid properties
            Event::on(
                \craft\elements\Address::class,
                \craft\base\Element::EVENT_DEFINE_BEHAVIORS,
                function($event) {
                    $event->behaviors['addressProtection'] = AddressProtectionBehavior::class;
                }
            );

            $this->attachEventHandlers();
            $this->_registerCustomFieldTypes();
            $this->_defineFieldLayoutElements();
            $this->registerOrderCompleteHandler();

            // Initialize the address preservation handler
            // (new AddressPreservationHandler())->init();
        });
     
        Craft::$app->set('ordersController', OrdersController::class); //ABT
        Craft::$app->set('craftController', CraftController::class); //ABT
         Craft::$app->set('stripeController', CraftController::class);
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    private function attachEventHandlers(): void
    {
        // Register CP routes
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules = array_merge($event->rules, [
                    'export-order/<id>' => 'hac-mod/orders/export',
                    'farm-reviews' => 'hacmod/reviews/cp-index',
                    'farm-reviews/edit/<reviewId:\d+>' => 'hacmod/reviews/cp-edit',
                    'farm-reviews/save' => 'hacmod/reviews/cp-save',
                ]);
            }
        );

        // Listen for payment failures to debug
        if (class_exists('craft\commerce\services\Payments')) {
            Event::on(
                \craft\commerce\services\Payments::class,
                \craft\commerce\services\Payments::EVENT_BEFORE_PROCESS_PAYMENT,
                function($event) {
                    Craft::info(
                        'Processing payment for order: ' . $event->order->number,
                        'hacmod-payment-debug'
                    );
                  
                    // Log additional debug information
                    $request = Craft::$app->getRequest();
                    $cartNumber = $request->getParam('number');
                    $orderNumber = $request->getParam('orderNumber');
                    $lastCartNumber = $request->getParam('last_cart_number');
                    
                    // Store all possible order numbers/identifiers in session for recovery
                    if ($cartNumber) {
                        Craft::$app->getSession()->set('last_order_number', $cartNumber);
                    }
                    if ($orderNumber && $orderNumber !== $cartNumber) {
                        Craft::$app->getSession()->set('last_order_number_alt', $orderNumber);
                    }
                    if ($lastCartNumber && $lastCartNumber !== $cartNumber && $lastCartNumber !== $orderNumber) {
                        Craft::$app->getSession()->set('last_cart_number_recovery', $lastCartNumber);
                    }
                    
                    Craft::info(
                        "Payment debug - Request params: number=$cartNumber, orderNumber=$orderNumber, lastCartNumber=$lastCartNumber",
                        'hacmod-payment-debug'
                    );
                    
                    // Verify the order exists and can be paid
                    if (!$event->order || !$event->order->id) {
                        Craft::error(
                            'Order not found or invalid in payment process',
                            'hacmod-payment-debug'
                        );
                    }
                    
                    // If order has shipping address, store it now in case it gets lost
                    // if ($event->order && $event->order->shippingAddressId) {
                    //     Craft::$app->getSession()->set('commerce_order_shipping_address_id', $event->order->shippingAddressId);
                    // }
                    // if ($event->order && $event->order->billingAddressId) {
                    //     Craft::$app->getSession()->set('commerce_order_billing_address_id', $event->order->billingAddressId);
                    // }
                }
            );
            
            // Add a special event handler to intercept payment controller actions
            Event::on(
                \craft\commerce\controllers\PaymentsController::class,
                \craft\web\Controller::EVENT_BEFORE_ACTION,
                function($event) {
                  
                    if ($event->action->id === 'pay') {
                      
                        $request = Craft::$app->getRequest();
                        $plugin = \craft\commerce\Plugin::getInstance();
                        
                        // Check if a number param was provided
                        $number = $request->getParam('number');
                        
                        if ($number) {
                            // Try to find the order by number
                            $order = $plugin->getOrders()->getOrderByNumber($number);
                            
                            // If order wasn't found, try additional recovery methods
                            if (!$order) {
                                Craft::warning("Order not found with number $number, attempting recovery", 'hacmod-payment-debug');
                                
                                // Try alternate order numbers from the session
                                $alternateNumbers = [
                                    $request->getParam('orderNumber'),
                                    $request->getParam('last_cart_number'),
                                    Craft::$app->getSession()->get('last_order_number'),
                                    Craft::$app->getSession()->get('last_order_number_alt'),
                                    Craft::$app->getSession()->get('last_cart_number_recovery')
                                ];
                                
                                foreach ($alternateNumbers as $altNumber) {
                                    if ($altNumber && $altNumber !== $number) {
                                        $order = $plugin->getOrders()->getOrderByNumber($altNumber);
                                        if ($order) {
                                            Craft::info("Recovered order with alternate number: $altNumber", 'hacmod-payment-debug');
                                            break;
                                        }
                                    }
                                }
                                
                                // If still no order, try to get the active cart as fallback
                                if (!$order) {
                                    $order = $plugin->getCarts()->getCart();
                                    if ($order && $order->id) {
                                        Craft::info("Using active cart as fallback for payment", 'hacmod-payment-debug');
                                    }
                                }
                                
                                // If we found an order through recovery, update the request params
                                if ($order) {
                                    // Check if it has addresses
                                    if (!$order->shippingAddressId && Craft::$app->getSession()->has('commerce_order_shipping_address_id')) {
                                        $shippingAddressId = Craft::$app->getSession()->get('commerce_order_shipping_address_id');
                                        $order->shippingAddressId = $shippingAddressId;
                                        Craft::info("Restored shipping address ID $shippingAddressId to recovered order", 'hacmod-payment-debug');
                                    }
                                    
                                    // Force the correct number in all request parameters
                                    $request->setBodyParams(array_merge($request->getBodyParams(), [
                                        'number' => $order->number,
                                        'orderNumber' => $order->number
                                    ]));
                                    
                                    // Save the order to ensure it's up to date
                                    try {
                                        Craft::$app->getElements()->saveElement($order);
                                        Craft::info("Saved recovered order {$order->number}", 'hacmod-payment-debug');
                                    } catch (\Exception $e) {
                                        Craft::error("Error saving recovered order: " . $e->getMessage(), 'hacmod-payment-debug');
                                    }
                                }
                            }
                        }
                    }
                }
            );
            
            Event::on(
                \craft\commerce\services\Payments::class,
                \craft\commerce\services\Payments::EVENT_AFTER_PROCESS_PAYMENT,
                function($event) {
                    // Check transaction status instead of non-existent success property
                    if ($event->transaction && !$event->transaction->status) {
                        Craft::error(
                            'Payment failed for order: ' . $event->order->number . '. Error: ' . $event->transaction->message,
                            'hacmod-payment-debug'
                        );
                    }
                    
                    // Store the address IDs to ensure they don't get deleted during payment completion
                    if ($event->order) {
                        $order = $event->order;
                        
                        // Store the shipping and billing address IDs in the session to be restored if needed
                        if ($order->shippingAddressId) {
                            Craft::$app->getSession()->set('commerce_last_order_shipping_address_id', $order->shippingAddressId);
                            Craft::info(
                                'Stored shipping address ID ' . $order->shippingAddressId . ' for order ' . $order->number,
                                'hacmod-payment-debug'
                            );
                        }
                        
                        if ($order->billingAddressId) {
                            Craft::$app->getSession()->set('commerce_last_order_billing_address_id', $order->billingAddressId);
                        }
                    }
                }
            );
            
        Event::on(
            CreditCardPaymentForm::class,
            CreditCardPaymentForm::EVENT_DEFINE_RULES,
            function(DefineRulesEvent $e) {
                /** @var CreditCardPaymentForm $form */
                $form = $e->sender;
            
                $cardFields = ['number','month','year','cvv','firstName','lastName'];

                $e->rules = array_filter($e->rules, function($rule) use ($cardFields) {
                    // if it isn’t a `required` rule, keep it
                    if (!is_array($rule) || ($rule[1] ?? null) !== 'required') {
                        return true;
                    }
                    // if any of the attributes in this rule intersect with our card fields, drop it
                    $attrs = (array)($rule[0] ?? []);
                    return empty(array_intersect($attrs, $cardFields));
                });
            }
        );
            // Add an event handler for when orders are marked as complete after payment
            Event::on(
                \craft\commerce\elements\Order::class,
                \craft\commerce\elements\Order::EVENT_BEFORE_COMPLETE_ORDER,
                function($event) {
                    $order = $event->sender;
                    
           
                    // Check if shipping address is missing but we have it stored in session
                    if (!$order->shippingAddressId && Craft::$app->getSession()->has('commerce_last_order_shipping_address_id')) {
                        $shippingAddressId = Craft::$app->getSession()->get('commerce_last_order_shipping_address_id');
                        
                        // Restore the shipping address reference
                        $order->shippingAddressId = $shippingAddressId;
                        
                        Craft::info(
                            'Restored shipping address ID ' . $shippingAddressId . ' for order ' . $order->number,
                            'hacmod-payment-debug'
                        );
                    }
                    
                    // Check if billing address is missing but we have it stored in session
                    if (!$order->billingAddressId && Craft::$app->getSession()->has('commerce_last_order_billing_address_id')) {
                        $billingAddressId = Craft::$app->getSession()->get('commerce_last_order_billing_address_id');
                        
                        // Restore the billing address reference
                        $order->billingAddressId = $billingAddressId;
                    }
                }
            );
            
            // Add a check after order is completed to ensure addresses remain attached
            Event::on(
                \craft\commerce\elements\Order::class,
                \craft\commerce\elements\Order::EVENT_AFTER_COMPLETE_ORDER,
                function($event) {
                    $order = $event->sender;
                 $request = Craft::$app->getRequest();
                 $needsSaving = false;

    
                // if (
                //     $request->getIsSiteRequest() &&
                //     $request->getIsPost() &&
                //     $order->gatewayId 
                // ) {
               
                //     $gateway = Commerce::getInstance()
                //         ->getGateways()
                //         ->getGatewayById($order->gatewayId);
                    
                //     if ($gateway && $gateway->handle === 'Bank-Transfer') {
                //         // only for Bank-Transfer payments...
                //         $order->accountNumber = $request->getBodyParam('accountNumber');
                //         $order->bankName      = $request->getBodyParam('bankName');
                //         $order->bsb           = $request->getBodyParam('bsb');
                //         $order->accountName   = $request->getBodyParam('accountName');
                //     }
                // }

      

                    
                    // Check if shipping address is missing but we have it stored in session
                    if (!$order->shippingAddressId && Craft::$app->getSession()->has('commerce_last_order_shipping_address_id')) {
                        $shippingAddressId = Craft::$app->getSession()->get('commerce_last_order_shipping_address_id');
                        $order->shippingAddressId = $shippingAddressId;
                        $needsSaving = true;
                        
                        Craft::info(
                            'Final restoration of shipping address ID ' . $shippingAddressId . ' for order ' . $order->number,
                            'hacmod-payment-debug'
                        );
                    }
                    
                    // Check if billing address is missing but we have it stored in session
                    if (!$order->billingAddressId && Craft::$app->getSession()->has('commerce_last_order_billing_address_id')) {
                        $billingAddressId = Craft::$app->getSession()->get('commerce_last_order_billing_address_id');
                        $order->billingAddressId = $billingAddressId;
                        $needsSaving = true;
                    }
                    
                    // Save the order directly to ensure address references are preserved
                    if ($needsSaving) {
                        // Use direct database update to avoid any further event-based modifications
                        try {
                            Craft::$app->getDb()->createCommand()
                                ->update('{{%commerce_orders}}', [
                                    'shippingAddressId' => $order->shippingAddressId,
                                    'billingAddressId' => $order->billingAddressId,
                                ], ['id' => $order->id])
                                ->execute();
                                
                            Craft::info(
                                'Successfully updated order ' . $order->number . ' with preserved addresses via direct DB update',
                                'hacmod-payment-debug'
                            );
                        } catch (\Exception $e) {
                            Craft::error(
                                'Failed to update order addresses: ' . $e->getMessage(),
                                'hacmod-payment-debug'
                            );
                        }
                    }
               
                    // Now that the order is completed, clear the session variables
                    Craft::$app->getSession()->remove('commerce_last_order_shipping_address_id');
                    Craft::$app->getSession()->remove('commerce_last_order_billing_address_id');
                }
            );
            
            // Ensure addresses are preserved by making copies owned by the order
            // Event::on(
            //     \craft\commerce\elements\Order::class,
            //     \craft\commerce\elements\Order::EVENT_AFTER_COMPLETE_ORDER,
            //     function($event) {
            //         $order = $event->sender;
                    
            //         // Duplicate shipping address if it exists
            //         if ($order->shippingAddressId) {
            //             $originalAddress = \craft\elements\Address::findOne($order->shippingAddressId);
            //             if ($originalAddress) {
            //                 // Create a duplicate that's owned by the order
            //                 $newAddress = new \craft\elements\Address();
            //                 $newAddress->countryCode = $originalAddress->countryCode;
            //                 $newAddress->administrativeArea = $originalAddress->administrativeArea;
            //                 $newAddress->locality = $originalAddress->locality;
            //                 $newAddress->dependentLocality = $originalAddress->dependentLocality;
            //                 $newAddress->postalCode = $originalAddress->postalCode;
            //                 $newAddress->sortingCode = $originalAddress->sortingCode;
            //                 $newAddress->addressLine1 = $originalAddress->addressLine1;
            //                 $newAddress->addressLine2 = $originalAddress->addressLine2;
            //                 $newAddress->organization = $originalAddress->organization;
            //                 $newAddress->organizationTaxId = $originalAddress->organizationTaxId;
            //                 $newAddress->fullName = $originalAddress->fullName;
            //                 $newAddress->firstName = $originalAddress->firstName;
            //                 $newAddress->lastName = $originalAddress->lastName;
            //                 $newAddress->latitude = $originalAddress->latitude;
            //                 $newAddress->longitude = $originalAddress->longitude;
            //                 $newAddress->title = $originalAddress->title;
            //                 $newAddress->user_id = $originalAddress->user_id;
            //                 // Set the owner to be the order to ensure it's preserved
            //                 $newAddress->ownerId = $order->id;
                            
            //                 // Save the duplicate address
            //                 $success = Craft::$app->getElements()->saveElement($newAddress);
                            
            //                 if ($success) {
            //                     // Update the order reference
            //                     Craft::$app->getDb()->createCommand()
            //                         ->update('{{%commerce_orders}}', 
            //                             ['shippingAddressId' => $newAddress->id], 
            //                             ['id' => $order->id])
            //                         ->execute();
                                
            //                     Craft::info(
            //                         'Duplicated shipping address ID ' . $originalAddress->id . ' as ' . $newAddress->id . ' for order ' . $order->number . ' old address'. $originalAddress->user_id . ' new address '. $newAddress->user_id,
            //                         'hacmod-payment-debug'
            //                     );
            //                 }
            //             }
            //         }
                    
            //         // Duplicate billing address if it exists and is different from shipping
            //         if ($order->billingAddressId && $order->billingAddressId != $order->shippingAddressId) {
            //             $originalAddress = \craft\elements\Address::findOne($order->billingAddressId);
            //             if ($originalAddress) {
            //                 // Create a duplicate that's owned by the order
            //                 $newAddress = new \craft\elements\Address();
            //                 $newAddress->countryCode = $originalAddress->countryCode;
            //                 $newAddress->administrativeArea = $originalAddress->administrativeArea;
            //                 $newAddress->locality = $originalAddress->locality;
            //                 $newAddress->dependentLocality = $originalAddress->dependentLocality;
            //                 $newAddress->postalCode = $originalAddress->postalCode;
            //                 $newAddress->sortingCode = $originalAddress->sortingCode;
            //                 $newAddress->addressLine1 = $originalAddress->addressLine1;
            //                 $newAddress->addressLine2 = $originalAddress->addressLine2;
            //                 $newAddress->organization = $originalAddress->organization;
            //                 $newAddress->organizationTaxId = $originalAddress->organizationTaxId;
            //                 $newAddress->fullName = $originalAddress->fullName;
            //                 $newAddress->firstName = $originalAddress->firstName;
            //                 $newAddress->lastName = $originalAddress->lastName;
            //                 $newAddress->latitude = $originalAddress->latitude;
            //                 $newAddress->longitude = $originalAddress->longitude;
            //                 $newAddress->title = $originalAddress->title;
            //                 $newAddress->user_id = $originalAddress->user_id;
            //                 // Set the owner to be the order to ensure it's preserved
            //                 $newAddress->ownerId = $order->id;
                            
            //                 // Save the duplicate address
            //                 $success = Craft::$app->getElements()->saveElement($newAddress);
                            
            //                 if ($success) {
            //                     // Update the order reference
            //                     Craft::$app->getDb()->createCommand()
            //                         ->update('{{%commerce_orders}}', 
            //                             ['billingAddressId' => $newAddress->id], 
            //                             ['id' => $order->id])
            //                         ->execute();
                                
            //                     Craft::info(
            //                         'Duplicated billing address ID ' . $originalAddress->id . ' as ' . $newAddress->id . ' for order ' . $order->number,
            //                         'hacmod-payment-debug'
            //                     );
            //                 }
            //             }
            //         }
            //     }
            // );
            
        Event::on(Address::class, Address::EVENT_BEFORE_SAVE, function ($e) {
                    /** @var Address $address */
                    $address = $e->sender;
                    if (!$address->id) {
                        return;
                    }

                    $req = Craft::$app->getRequest();
                    $phone = $req->getBodyParam('phone', $req->getParam('phone', null));
                    if ($phone !== null) {
                        return;
                    }

                    $currentPhone = Craft::$app->getDb()->createCommand(
                        "SELECT phone FROM {{%addresses}} WHERE id = :id",
                        [':id' => $address->id]
                    )->queryScalar();

                    if ($currentPhone !== null && $currentPhone !== false) {
                        self::$addressPhoneCache[$address->id] = $currentPhone;
                    }
                });

        Event::on(Address::class, Address::EVENT_AFTER_SAVE, function ($e) {
                    /** @var Address $address */
                    $address = $e->sender;
                    $db = Craft::$app->db;
                    $req = Craft::$app->getRequest();

                    $updateFields = [];

                    // Handle phone from form submission
                    $phone = $req->getBodyParam('phone', $req->getParam('phone', null));
                    if ($phone !== null) {
                        $updateFields['phone'] = $phone;
                    } elseif (isset(self::$addressPhoneCache[$address->id])) {
                        $updateFields['phone'] = self::$addressPhoneCache[$address->id];
                        unset(self::$addressPhoneCache[$address->id]);
                    }

                    // Auto-set user_id if ownerId is a User and user_id is not already set
                    // This handles the native Craft users/save-address action
                    if ($address->ownerId) {
                        $owner = Craft::$app->getElements()->getElementById($address->ownerId);
                        if ($owner instanceof \craft\elements\User) {
                            // Check current user_id in DB
                            $currentUserId = $db->createCommand(
                                "SELECT user_id FROM {{%addresses}} WHERE id = :id",
                                [':id' => $address->id]
                            )->queryScalar();

                            // Only set if user_id is null (not already set)
                            if ($currentUserId === null || $currentUserId === false) {
                                $updateFields['user_id'] = $owner->id;
                            }
                        }
                    }

                    // Apply updates if any
                    if (!empty($updateFields)) {
                        $db->createCommand()
                            ->update('{{%addresses}}', $updateFields, ['id' => $address->id])
                            ->execute();
                    }
                });


            // Add global error handler for payment-related exceptions
            Event::on(
                \craft\commerce\controllers\PaymentsController::class,
                \craft\commerce\controllers\PaymentsController::EVENT_BEFORE_ACTION,
                function($event) {
                    try {
                        // Continue with the action
                        return true;
                    } catch (\Throwable $e) {
                        // Log the exception
                        Craft::error(
                            'Payment controller exception: ' . $e->getMessage(),
                            'hacmod-payment-debug'
                        );
                        return false;
                    }
                }
            );
            
                    
            // Prevent address deletion after order completion by preserving the address elements
            Event::on(
                \craft\elements\Address::class,
                \craft\base\Element::EVENT_BEFORE_DELETE,
                function($event) {
                    /** @var \craft\elements\Address $address */
                    $address = $event->sender;

                    // Check if this address is used by any completed orders
                    $orders = \craft\commerce\elements\Order::find()
                        ->isCompleted(true)
                        ->andWhere([
                            'or',
                            ['shippingAddressId' => $address->id],
                            ['billingAddressId' => $address->id]
                        ])
                        ->all();

                    // If this address is used by completed orders, create a duplicate
                    // and update the order references before allowing deletion
                    if (!empty($orders)) {
                        Craft::info(
                            'Address ID ' . $address->id . ' is used by ' . count($orders) . ' completed orders. Creating duplicate.',
                            'hacmod-payment-debug'
                        );

                        // Get custom fields (user_id, phone) from DB since they're not model properties
                        $db = Craft::$app->getDb();
                        $srcRecord = $db->createCommand(
                            "SELECT user_id, phone FROM {{%addresses}} WHERE id = :id",
                            [':id' => $address->id]
                        )->queryOne();

                        foreach ($orders as $order) {
                            // Create a duplicate address for the order
                            $newAddress = new \craft\elements\Address();
                            $newAddress->countryCode = $address->countryCode;
                            $newAddress->administrativeArea = $address->administrativeArea;
                            $newAddress->locality = $address->locality;
                            $newAddress->dependentLocality = $address->dependentLocality;
                            $newAddress->postalCode = $address->postalCode;
                            $newAddress->sortingCode = $address->sortingCode;
                            $newAddress->addressLine1 = $address->addressLine1;
                            $newAddress->addressLine2 = $address->addressLine2;
                            $newAddress->organization = $address->organization;
                            $newAddress->organizationTaxId = $address->organizationTaxId;
                            $newAddress->fullName = $address->fullName;
                            $newAddress->firstName = $address->firstName;
                            $newAddress->lastName = $address->lastName;
                            $newAddress->latitude = $address->latitude;
                            $newAddress->longitude = $address->longitude;
                            $newAddress->title = $address->title;
                            // Set the owner to be the order so it's preserved
                            $newAddress->ownerId = $order->id;
                            // Order-owned address should NOT have user_id
                            $newAddress->user_id = null;
                            $newAddress->phone = $srcRecord['phone'] ?? null;

                            // Save the duplicate address
                            $success = Craft::$app->getElements()->saveElement($newAddress);

                            if ($success) {

                                // Update the order reference to the new address
                                if ($order->shippingAddressId == $address->id) {
                                    $db->createCommand()
                                        ->update('{{%commerce_orders}}',
                                            ['shippingAddressId' => $newAddress->id],
                                            ['id' => $order->id])
                                        ->execute();

                                    Craft::info(
                                        'Updated order ' . $order->number . ' shipping address to duplicated address ID ' . $newAddress->id,
                                        'hacmod-payment-debug'
                                    );
                                }

                                if ($order->billingAddressId == $address->id) {
                                    $db->createCommand()
                                        ->update('{{%commerce_orders}}',
                                            ['billingAddressId' => $newAddress->id],
                                            ['id' => $order->id])
                                        ->execute();

                                    Craft::info(
                                        'Updated order ' . $order->number . ' billing address to duplicated address ID ' . $newAddress->id,
                                        'hacmod-payment-debug'
                                    );
                                }
                            } else {
                                // If we couldn't create a duplicate, prevent the deletion
                                $event->isValid = false;

                                Craft::error(
                                    'Failed to duplicate address ID ' . $address->id . ' for order ' . $order->number . '. Preserving original address.',
                                    'hacmod-payment-debug'
                                );

                                // Only need to fail once to preserve the address
                                break;
                            }
                        }
                    }
                }
            );
            
            // Preemptively fix addresses for all orders during payment, not just after completion
            Event::on(
                \craft\commerce\elements\Order::class,
                \craft\base\Element::EVENT_BEFORE_SAVE,
                function($event) {
                    $order = $event->sender;
                  

                if ($order->isCompleted) {
                    return;
                }
                $message = Craft::$app->getRequest()->getBodyParam('message');
            
                if ($message !== null) {
                    $order->message = $message;
                }
                   $shippingMessage = Craft::$app->getRequest()->getBodyParam('shippingNote');

                if ($shippingMessage !== null) {
                      $order->shippingNote = $shippingMessage;
                }


                
                    // Only process orders during checkout or after a payment was made
                    // if ($order->isCompleted || !empty($order->getTransactions())) {
                    //     $addressesChanged = false;
                        
                    //     // Handle shipping address - make a copy owned by the order
                    //     if ($order->shippingAddressId) {
                    //         $originalAddress = \craft\elements\Address::findOne($order->shippingAddressId);
                    //         if ($originalAddress && $originalAddress->ownerId != $order->id) {
                    //             // Create a duplicate that's owned by the order
                    //             $newAddress = new \craft\elements\Address();
                    //             $newAddress->countryCode = $originalAddress->countryCode;
                    //             $newAddress->administrativeArea = $originalAddress->administrativeArea;
                    //             $newAddress->locality = $originalAddress->locality;
                    //             $newAddress->dependentLocality = $originalAddress->dependentLocality;
                    //             $newAddress->postalCode = $originalAddress->postalCode;
                    //             $newAddress->sortingCode = $originalAddress->sortingCode;
                    //             $newAddress->addressLine1 = $originalAddress->addressLine1;
                    //             $newAddress->addressLine2 = $originalAddress->addressLine2;
                    //             $newAddress->organization = $originalAddress->organization;
                    //             $newAddress->organizationTaxId = $originalAddress->organizationTaxId;
                    //             $newAddress->fullName = $originalAddress->fullName;
                    //             $newAddress->firstName = $originalAddress->firstName;
                    //             $newAddress->lastName = $originalAddress->lastName;
                    //             $newAddress->latitude = $originalAddress->latitude;
                    //             $newAddress->longitude = $originalAddress->longitude;
                    //             $newAddress->title = $originalAddress->title;
                                
                    //             // Set the order as the owner
                    //             $newAddress->ownerId = $order->id;
                                
                    //             // Save the new address
                    //             $success = Craft::$app->getElements()->saveElement($newAddress);
                                
                    //             if ($success) {
                    //                 // Update the order to use the new address
                    //                 $order->shippingAddressId = $newAddress->id;
                    //                 $addressesChanged = true;
                                    
                    //                 Craft::info(
                    //                     'Preserved shipping address for order ' . $order->number . ' by creating a duplicate with ID ' . $newAddress->id,
                    //                     'hacmod-payment-debug'
                    //                 );
                    //             }
                    //         }
                    //     }
                        
                    //     // Handle billing address - make a copy owned by the order 
                    //     // Only if billing is different from shipping
                    //     if ($order->billingAddressId && $order->billingAddressId != $order->shippingAddressId) {
                    //         $originalAddress = \craft\elements\Address::findOne($order->billingAddressId);
                    //         if ($originalAddress && $originalAddress->ownerId != $order->id) {
                    //             // Create a duplicate that's owned by the order
                    //             $newAddress = new \craft\elements\Address();
                    //             $newAddress->countryCode = $originalAddress->countryCode;
                    //             $newAddress->administrativeArea = $originalAddress->administrativeArea;
                    //             $newAddress->locality = $originalAddress->locality;
                    //             $newAddress->dependentLocality = $originalAddress->dependentLocality;
                    //             $newAddress->postalCode = $originalAddress->postalCode;
                    //             $newAddress->sortingCode = $originalAddress->sortingCode;
                    //             $newAddress->addressLine1 = $originalAddress->addressLine1;
                    //             $newAddress->addressLine2 = $originalAddress->addressLine2;
                    //             $newAddress->organization = $originalAddress->organization;
                    //             $newAddress->organizationTaxId = $originalAddress->organizationTaxId;
                    //             $newAddress->fullName = $originalAddress->fullName;
                    //             $newAddress->firstName = $originalAddress->firstName;
                    //             $newAddress->lastName = $originalAddress->lastName;
                    //             $newAddress->latitude = $originalAddress->latitude;
                    //             $newAddress->longitude = $originalAddress->longitude;
                    //             $newAddress->title = $originalAddress->title;
                                
                    //             // Set the order as the owner
                    //             $newAddress->ownerId = $order->id;
                                
                    //             // Save the new address
                    //             $success = Craft::$app->getElements()->saveElement($newAddress);
                                
                    //             if ($success) {
                    //                 // Update the order to use the new address
                    //                 $order->billingAddressId = $newAddress->id;
                    //                 $addressesChanged = true;
                                    
                    //                 Craft::info(
                    //                     'Preserved billing address for order ' . $order->number . ' by creating a duplicate with ID ' . $newAddress->id,
                    //                     'hacmod-payment-debug'
                    //                 );
                    //             }
                    //         }
                    //     }
                    // }
                }
            );
            
            // Intercept setShippingAddress and setBillingAddress calls to protect addresses
            Event::on(
                \craft\commerce\elements\Order::class,
                \craft\base\Element::EVENT_DEFINE_BEHAVIORS,
                function($event) {
                    $order = $event->sender;
              
                    $behaviors = $event->behaviors;
               
               
               
                    $event->behaviors = $behaviors;
                }
            );
        }
  
        
Event::on(
    LineItems::class,
    LineItems::EVENT_POPULATE_LINE_ITEM,
    function (LineItemEvent $event) {
        $sender    = $event->sender;
        $lineItem  = $event->lineItem;
        $product   = $lineItem->purchasable->product ?? null;
        $options   = $lineItem->getOptions() ?? [];
        $prices    = CustomFunctions::productGetPrices($product, false);
        $price     = (float)$lineItem->salePrice;

        switch ($product->type->handle ?? '') {
            case 'wholeAnimal':
                $lineItem->qty = 1;
                $portion = $options['portion'] ?? 0;

                if (!isset($prices[(string)$portion])) {
                    $price = 0.0;
                } else {
                    $price = (float)$prices[(string)$portion];
                }

                // cut options
                $wholeAnimalCutSelections = $options['wholeAnimalCutSelections'] ?? null;
                if (is_array($wholeAnimalCutSelections)) {
                    foreach ($wholeAnimalCutSelections as $cutSelection) {
                        $price += (float)($cutSelection['price'] ?? 0);
                    }
                }
                break;
        }

        // packing options
        $packingSelection = $options['packingSelection'] ?? null;
        if (is_array($packingSelection)) {
            $price += (float)($packingSelection['price'] ?? 0);
        }

        // 🔥 NEW: add-ons
        $addonsTotal = 0.0;
        if (!empty($options['addons']) && is_array($options['addons'])) {
            $addonsScaleWithQty = true; // toggle if needed
            foreach ($options['addons'] as $ao) {
                $unitPrice = isset($ao['price']) ? (float)$ao['price'] : 0.0;
                $qty       = isset($ao['qty'])   ? (int)$ao['qty']   : 0;
                $row = $unitPrice * $qty;
                if ($addonsScaleWithQty) {
                    $row *= (int)$lineItem->qty;
                }
                $addonsTotal += $row;
            }
        }
        $price += $addonsTotal;

        // assign
        $lineItem->price     = $price;
        $lineItem->salePrice = $price;
    }
);


        // Event::on(
        //     LineItem::class,
        //     LineItem::EVENT_BEFORE_VALIDATE,
        //     function (Event $event) {
        //         $lineItem = $event->sender;

        //         //Get product owner of line item
        //         $product = $lineItem->purchasable->product;
        //         $productOwner = $product->getFieldValue($product->productOwner->value . "Id")->one();

        //         //Check product owner is the same as the order business
        //         $sameOwner = $productOwner->id == $lineItem->order->businessId->one()?->id ?? null;

        //         //invalid product, reject event
        //         if ($sameOwner == false) {
        //             $lineItem->addError('Invalid Product', 'Only products that have the same owner as the order may be added.');
        //             $event->isValid = false;
        //         }

        //         $errors = CustomFunctions::lineItemEnsureOptions($lineItem);
        //         foreach ($errors as $error) {
        //             $lineItem->addError("invalidoption:" . $error, "Invalid Option Value for '{$error}'");
        //             $event->isValid = false;
        //         }
        //     }
        // );
   //Use Custom shipping for orders
    Event::on(
            OrderAdjustments::class,
            OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS,
            function (RegisterComponentTypesEvent $event) {
                $types = $event->types;

                // 1) Replace the core Shipping adjuster with your custom one
                foreach ($types as $key => $type) {
                    if ($type === Shipping::class) {
                        $types[$key] = CustomShippingAdjuster::class;
                    }
                }

                // 2) Append your CouponAdjuster so it runs as an extra adjuster
                // (this runs after the core ones – which is fine for a subtotal-based coupon)
                $types[] = CouponAdjuster::class;

                $event->types = $types;
            }
        );

     
     
        Event::on(
            OrderAdjustments::class,
            OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS,
            static function (RegisterComponentTypesEvent $event) {

                // Option A: insert right AFTER the built-in Shipping adjuster
                $types = $event->types;
                $idx = array_search(Shipping::class, $types, true);
                if ($idx !== false) {
                    array_splice($types, $idx + 1, 0, [PaymentFeeAdjuster::class]);
                } else {
                    // Fallback: append to the end if Shipping isn't present for some reason
                    $types[] = PaymentFeeAdjuster::class;
                }
                $event->types = $types;

                // ---- OR ----
                // Option B: simply append to the end
                // $event->types[] = PaymentFeeAdjuster::class;
            }
        );

        Event::on(
            Entry::class,
            Entry::EVENT_BEFORE_VALIDATE,
            function (event $event) {
                $entry = $event->sender;

                //Auto add "https://" to all url fields
                foreach ($entry->dirtyFields as $fieldhandle) {
                    $field = Craft::$app->getFields()->getFieldByHandle($fieldhandle);
                    if (is_a($field, 'craft\fields\Url') && in_array('url', $field->settings['types'])) {
                        $fieldvalue = $entry->getFieldValue($fieldhandle);
                        if ($fieldvalue != null) {
                            if (!UrlHelper::isFullUrl($fieldvalue)) {
                                $fieldvalue = StringHelper::ensureLeft($fieldvalue, 'https://');
                            }
                            $entry->setFieldValue($fieldhandle, $fieldvalue);
                        }
                    }
                }

                //BUSINESSES
                if ($entry->section->handle == 'businesses') {

                    //ENSURE BUSINESSES UNDER THE SAME VENDOR ARE CONNECTED

                    //Skip if this this business is under the pending vendor
                    if ($entry->vendorId->one()->slug == 'pending-business-vendor') {
                        return true;
                    }

                    //Get current list of connectedBusinesses
                    $connections = $entry->getFieldValue('connectedBusinesses')->ids();

                    //Get list of businesses in the same vendor (but not the same type)
                    $other_businesses = $this->_getBusinesses($entry->vendorId->one()->id, ['not', $entry->type->handle]);

                    //Ensure other businesses are in this business's connections
                    $ob_ids = array_map(fn ($b) => $b->id, $other_businesses);
                    array_push($connections, ...$ob_ids);
                    $connections = array_unique($connections);

                    //Update 'connectedBusinesses' field
                    $entry->setFieldValue('connectedBusinesses', $connections);
                }

                // CUTSHEETS: require at least one packing option
                if ($entry->section && $entry->section->handle === 'cutsheets') {
                    $hasPackingOptions = false;
                    $fields = Craft::$app->getRequest()->getBodyParam('fields');

                    if (is_array($fields) && isset($fields['cutsheetPacking']) && is_array($fields['cutsheetPacking'])) {
                        $sortOrder = array_filter((array)($fields['cutsheetPacking']['sortOrder'] ?? []), static function ($id) {
                            return $id !== null && $id !== '';
                        });
                        $hasPackingOptions = count($sortOrder) > 0;
                    }

                    if (!$hasPackingOptions) {
                        $packingFieldValue = $entry->getFieldValue('cutsheetPacking');
                        if ($packingFieldValue instanceof \craft\elements\db\MatrixBlockQuery) {
                            $hasPackingOptions = $packingFieldValue->count() > 0;
                        } elseif (is_array($packingFieldValue)) {
                            $hasPackingOptions = count($packingFieldValue) > 0;
                        }
                    }

                    if (!$hasPackingOptions) {
                        $entry->addError('cutsheetPacking', 'Please add at least one packing option before saving this cutsheet.');
                        $event->isValid = false;
                    }
                }
            }
        );





Event::on(Entry::class, Entry::EVENT_AFTER_SAVE, function (ModelEvent $event) {
    /** @var Entry $entry */
    $entry = $event->sender;

    // ——— Per-request de-dupe flags ———
    static $sentMsgThisRequest = [];    // [ticketId] => true
    static $sentStatusThisRequest = []; // [ticketId] => true

    // ─────────────────────────────────────────────────────────────
    // Section guard
    // ─────────────────────────────────────────────────────────────
    if (!$entry || !$entry->section || $entry->section->handle !== 'ticket') {
        return;
    }

    Craft::info(sprintf(
        'AFTER_SAVE ticket hook: entryId=%s, uid=%s, siteId=%s, isNew=%s, status=%s',
        (string)$entry->id,
        (string)$entry->uid,
        (string)$entry->siteId,
        $event->isNew ? '1' : '0',
        method_exists($entry, 'getStatus') ? (string)$entry->getStatus() : 'n/a'
    ), __METHOD__);

    // Common context
    $userId = (int)($entry->authorId ?? 0);
    if ($userId <= 0) {
        Craft::warning('Ticket notify skipped: missing authorId.', __METHOD__);
        return;
    }

    $canonical  = method_exists($entry, 'getCanonical') ? $entry->getCanonical() : null;
    $ticketId   = (int)($canonical ? $canonical->id : $entry->id);
    $ticketSlug = (string)$entry->slug;

    $deviceTokens = (new Query())
        ->select(['expoToken', 'platform'])
        ->from('{{%app_device_token}}')
        ->where(['userId' => $userId])
        ->all();

    Craft::info(sprintf(
        'Ticket #%d: found %d device token(s) for userId=%d',
        $ticketId,
        is_array($deviceTokens) ? count($deviceTokens) : 0,
        $userId
    ), __METHOD__);

    $sendPush = function (string $title, string $body, array $data) use ($deviceTokens, $ticketId) {
        if (!$deviceTokens) {
            Craft::info("No device tokens for user; ticket={$ticketId}", __METHOD__);
            return;
        }
        $messages = [];
        foreach ($deviceTokens as $row) {
            $to = trim((string)$row['expoToken']);
            if ($to === '') continue;
            $messages[] = [
                'to'        => $to,
                'title'     => $title,
                'body'      => $body,
                'sound'     => 'moo2.wav',
                'priority'  => 'high',
                'channelId' => 'moo_v6',
                'data'      => $data,
            ];
        }
        Craft::info(sprintf(
            'Ticket #%d: prepared %d push message(s). Title="%s"',
            $ticketId, count($messages), $title
        ), __METHOD__);
        if (!$messages) return;

        try {
            $client = new Client(['timeout' => 10]);
            $resp = $client->post('https://exp.host/--/api/v2/push/send', [
                'headers' => [
                    'Content-Type'    => 'application/json',
                    'Accept'          => 'application/json',
                    'Accept-Encoding' => 'gzip, deflate',
                ],
                'json' => $messages,
            ]);
            Craft::info("Expo push sent; ticket={$ticketId}; http={$resp->getStatusCode()}", __METHOD__);
        } catch (\Throwable $e) {
            Craft::error('Expo push failed: ' . $e->getMessage(), __METHOD__);
        }
    };

    $baseData = [
        'type'     => 'ticket',
        'screen'   => "/tickets/{$ticketId}",
        'ticketId' => $ticketId,
        'slug'     => $ticketSlug,
    ];

    // ─────────────────────────────────────────────────────────────
    // 1) PRIMARY PATH: POST new Matrix blocks (e.g., "new1")
    // ─────────────────────────────────────────────────────────────
    $didSendFromPost = false;
    try {
        $req = Craft::$app->getRequest();
        if ($req->getIsPost()) {
            $action = (string)$req->getBodyParam('action');
            $prov   = (string)$req->getBodyParam('provisional');
            Craft::info("POST detected. action={$action}, provisional={$prov}", __METHOD__);

            $tm = $req->getBodyParam('fields.ticketMessaging');
            if (is_array($tm)) {
                $blocks = $tm['blocks'] ?? [];
                Craft::info('POST ticketMessaging keys: ' . implode(',', array_keys((array)$blocks)), __METHOD__);

                $requireAdmin   = true; // set false to notify for ANY message
                $latestText     = null;
                $latestIsAdmin  = false;

                foreach ($blocks as $key => $b) {
                    $isNewKey = !preg_match('/^\d+$/', (string)$key); // only 'new1', 'new2', ...
                    if (!$isNewKey) continue;
                    if (($b['type'] ?? '') !== 'message') continue;

                    $fields  = $b['fields'] ?? [];
                    $txt     = trim((string)($fields['messageText'] ?? ''));
                    $isAdmin = (bool)($fields['isadmin'] ?? $fields['isAdmin'] ?? false);

                    Craft::info(sprintf(
                        'POST new block key=%s, isAdmin=%s, textLen=%d',
                        (string)$key, $isAdmin ? '1' : '0', strlen($txt)
                    ), __METHOD__);

                    if ($requireAdmin && !$isAdmin) continue;
                    if ($txt === '') continue;

                    $latestText    = $txt;
                    $latestIsAdmin = $isAdmin;
                }

                if ($latestText !== null) {
                    // De-dupe: message push already sent for this ticket in this request?
                    if (!empty($sentMsgThisRequest[$ticketId])) {
                        Craft::info("Dedupe(MSG/POST): already sent for ticket {$ticketId} in this request.", __METHOD__);
                    } else {
                        $title   = "🎫 New reply on Ticket #{$ticketId}";
                        $body    = mb_strimwidth($latestText, 0, 180, '…');
                        $payload = $baseData + [
                            'type' => $latestIsAdmin ? 'ticket_reply' : 'ticket_reply_user',
                            'src'  => 'post/new-block',
                        ];
                        $sendPush($title, $body, $payload);
                        $sentMsgThisRequest[$ticketId] = true; // mark sent (message)
                        $didSendFromPost = true;
                        Craft::info('Exiting early: push already sent from POST path.', __METHOD__);
                        return; // IMPORTANT: hard-exit this invocation
                    }
                } else {
                    Craft::info('POST contained no eligible new message blocks.', __METHOD__);
                }
            } else {
                Craft::info('POST had no fields.ticketMessaging array.', __METHOD__);
            }
        }
    } catch (\Throwable $e) {
        Craft::warning('POST parse for ticketMessaging failed: ' . $e->getMessage(), __METHOD__);
    }

    // ─────────────────────────────────────────────────────────────
    // 2) FALLBACK (real publish only) + STATUS CHANGE
    // ─────────────────────────────────────────────────────────────
    $isProv  = method_exists($entry, 'getIsProvisionalDraft') && $entry->getIsProvisionalDraft();
    $isDraft = method_exists($entry, 'getIsDraft') && $entry->getIsDraft();
    $isRev   = method_exists($entry, 'getIsRevision') && $entry->getIsRevision();
    Craft::info(sprintf('Fallback guard check: prov=%s draft=%s rev=%s',
        $isProv?'1':'0', $isDraft?'1':'0', $isRev?'1':'0'
    ), __METHOD__);

    if ($isProv || $isDraft || $isRev) {
        Craft::info('Skipping fallback: draft/provisional/revision.', __METHOD__);
        return;
    }
    if (method_exists($entry, 'getCanonical')) {
        $can = $entry->getCanonical();
        if ($can && (int)$entry->id !== (int)$can->id) {
            Craft::info('Skipping fallback: not canonical element.', __METHOD__);
            return;
        }
    }
    if (defined('\craft\elements\Entry::STATUS_LIVE') && $entry->getStatus() !== \craft\elements\Entry::STATUS_LIVE) {
        Craft::info('Skipping fallback: entry not Live.', __METHOD__);
        return;
    }

    // (a) Fallback new-message detection (small time window)
    $matrixChanged = (!$event->isNew && method_exists($entry, 'isFieldDirty'))
        ? (bool)$entry->isFieldDirty('ticketMessaging')
        : true;
    Craft::info('Fallback matrixChanged=' . ($matrixChanged ? '1' : '0'), __METHOD__);

    if ($matrixChanged && empty($sentMsgThisRequest[$ticketId])) {
        $updatedAt   = $entry->dateUpdated ?: new \DateTime();
        $windowStart = (clone $updatedAt)->modify('-20 seconds');

        $candidates = MatrixBlock::find()
            ->owner($entry)
            ->field('ticketMessaging')
            ->type('message')
            ->dateCreated(['and',
                '>= ' . $windowStart->format('Y-m-d H:i:s'),
                '<= ' . $updatedAt->format('Y-m-d H:i:s'),
            ])
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        Craft::info('Fallback candidates count=' . count($candidates), __METHOD__);

        if ($candidates) {
            $requireAdmin = true;
            $latestText   = null;
            $latestIsAdmin = false;

            foreach ($candidates as $block) {
                $looksNew = $block->dateCreated && $block->dateUpdated
                    && $block->dateCreated->getTimestamp() === $block->dateUpdated->getTimestamp();
                $isAdmin = (bool)$block->getFieldValue('isadmin'); // or 'isAdmin'
                $txt     = trim((string)$block->getFieldValue('messageText'));

                Craft::info(sprintf(
                    'Fallback block id=%s looksNew=%s isAdmin=%s textLen=%d',
                    (string)$block->id, $looksNew ? '1' : '0', $isAdmin ? '1' : '0', strlen($txt)
                ), __METHOD__);

                if (!$looksNew) continue;
                if ($requireAdmin && !$isAdmin) continue;
                if ($txt === '') continue;

                $latestText    = $txt;
                $latestIsAdmin = $isAdmin;
            }

            if ($latestText !== null) {
                $title = "🎫 New reply on Ticket #{$ticketId}";
                $body  = mb_strimwidth($latestText, 0, 180, '…');
                $sendPush($title, $body, $baseData + [
                    'type' => $latestIsAdmin ? 'ticket_reply' : 'ticket_reply_user',
                ]);
                $sentMsgThisRequest[$ticketId] = true; // mark sent (message)
            } else {
                Craft::info('Fallback found no eligible new message blocks.', __METHOD__);
            }
        }
    } elseif (!empty($sentMsgThisRequest[$ticketId])) {
        Craft::info("Dedupe(MSG/FALLBACK): already sent for ticket {$ticketId} in this request.", __METHOD__);
    }

    // (b) Status-change push (allow alongside one message push)
    $statusHandle = null;
    foreach (['ticketStatus', 'status'] as $h) {
        try { $entry->getFieldValue($h); $statusHandle = $h; break; } catch (\Throwable $e) {}
    }
    Craft::info('Status handle detected: ' . ($statusHandle ?? 'none'), __METHOD__);

    if ($statusHandle && !$event->isNew && method_exists($entry, 'isFieldDirty') && $entry->isFieldDirty($statusHandle)) {
        if (!empty($sentStatusThisRequest[$ticketId])) {
            Craft::info("Dedupe(STATUS): already sent for ticket {$ticketId} in this request.", __METHOD__);
        } else {
            $raw = $entry->getFieldValue($statusHandle);
            if (is_string($raw)) {
                $statusLabel = ucwords(str_replace(['_', '-'], ' ', $raw));
            } elseif (is_object($raw) && property_exists($raw, 'label')) {
                $statusLabel = (string)$raw->label;
            } elseif (is_array($raw) && isset($raw['label'])) {
                $statusLabel = (string)$raw['label'];
            } else {
                $statusLabel = trim((string)$raw);
                $statusLabel = $statusLabel !== '' ? ucwords(str_replace(['_', '-'], ' ', $statusLabel)) : 'Updated';
            }

            Craft::info('Status changed → ' . $statusLabel, __METHOD__);

            $title = "🎫 Ticket #{$ticketId} status: {$statusLabel}";
            $body  = "Your ticket status was changed to “{$statusLabel}”.";
            $sendPush($title, $body, $baseData + [
                'type'   => 'ticket_status_changed',
                'status' => $statusLabel,
            ]);
            $sentStatusThisRequest[$ticketId] = true; // mark sent (status)
        }
    } else {
        Craft::info('No status change detected (or handle not found).', __METHOD__);
    }
});
        Event::on(
            Entry::class,
            Entry::EVENT_AFTER_SAVE,
            function (event $event) {
                $entry = $event->sender;

                //BUSINESSES
                if ($entry->section->handle == 'businesses') {

                    //ENSURE BUSINESSES UNDER THE SAME VENDOR ARE CONNECTED

                    //Skip if this this business is under the pending vendor
                    if ($entry->vendorId->one()->slug == 'pending-business-vendor') {
                        return true;
                    }

                    //Get current list of connectedBusinesses
                    $connections = $entry->getFieldValue('connectedBusinesses')->ids();

                    //Get list of businesses in the same vendor (but not the same type)
                    $other_businesses = $this->_getBusinesses($entry->vendorId->one()->id, ['not', $entry->type->handle]);

                    //ensure other businesses are connected to this one
                    foreach ($other_businesses as $ob) {
                        $ob_connections = $ob->getFieldValue('connectedBusinesses')->ids();

                        if (!in_array($entry->id, $ob_connections)) {
                            //Resave business to force it to add any missing businesses
                            $success = Craft::$app->elements->saveElement($ob);

                            if (!$success) {
                                Craft::error('Couldn\'t save the entry "' . $ob->title . '"', __METHOD__);
                            }
                        }
                    }
                }
            }
        );

        //PRODUCT VALIDATION
        Event::on(
            Product::class,
            Product::EVENT_BEFORE_SAVE,
            function (ModelEvent $event) {
                $product = $event->sender;

                //Check butcher is valid before allowing product to be availableForPurchase 
                if ($product->availableForPurchase == true) {
                    $butcher = $product->butcherId->one();
                    if ($butcher == null) {
                        $product->addError('butcherId', 'Cannot publish product, no butcher has been set');
                        $product->addError('fields[butcherId][]', 'No butcher has been set');
                        $event->isValid = false;
                    } else {
                        if ($product->productOwner == 'farm') {
                            $farmId = $product->farmId->one()->id ?? 0;
                            $connected = $butcher->connectedBusinesses->id($farmId)->exists();
                            if (!$connected) {
                                $product->addError('butcherId', 'Cannot publish product, selected butcher is not connected');
                                $product->addError('fields[butcherId][]', 'Selected butcher is not connected');
                                $event->isValid = false;
                            }
                        }
                    }
                }
            }
        );

        //Set vendor ID for assets
Event::on(
    Asset::class,
    Asset::EVENT_BEFORE_SAVE,
    function (ModelEvent $event) {
              if (Craft::$app->getRequest()->getIsSiteRequest()) {
                    //Get the new asset
                    $new_asset = $event->sender;
                    if ($new_asset->id == null) { //check this is a new asset
                        $user = Craft::$app->getUser()->getIdentity();
                        //Get vendor ID
                        $vendorId = Craft::$app->getRequest()->getBodyParam('vendorId', null);
                        //Assign Vendor to asset
                        // $new_asset->vendorId = ($vendorId == null) ? [] : [$vendorId];
                           if ($vendorId !== null) {
                    // Get extension (lowercase)
                            $ext = strtolower(pathinfo($new_asset->filename, PATHINFO_EXTENSION));

                            // If it's NOT a pdf/doc/docx, treat it like an image-ish file
                            if (!in_array($ext, ['pdf', 'doc', 'docx'], true)) {
                                // Only do this if you REALLY have an asset field with handle "vendorId"
                                $new_asset->vendorId = [$vendorId];
                                // (or better/safer, if it's a custom field: $new_asset->setFieldValue('vendorId', [$vendorId]);)
                            }
                        }
                        
                        //Get root folder of target volume
                        $root_folder = Craft::$app->getAssets()->getRootFolderByVolumeId($new_asset->volumeId);
                        //Set target folder as vendorId (v00000) folder within the volume, folder is created if it doesn't already exist
                        $target_folder = CustomFunctions::folderCreate("vendor/v" . strval($vendorId), $root_folder);
                        //Update asset name to include vendor
                        if ($vendorId != null) {
                            $vendor = \craft\elements\Entry::find()->section('vendors')->status(null)->id($vendorId)->one();
                            $newFileName = Assets::prepareAssetName($vendor->title . "-" . $new_asset->fileName, true);
                            error_log("new photo", 0);
                            error_log(print_r($vendorId, true), 0);
                            error_log(print_r($newFileName, true), 0);
                            $new_asset->fileName = $newFileName;
                        }
                        //Update asset location to target folder
                        $new_asset->newLocation = "{folder:$target_folder->id}$new_asset->fileName";
                        //ob_start();
                        // var_dump($new_asset);
                        //error_log(ob_get_clean(),0);

                    }
                }
    }
);

        //Ensure user has permission to delete the asset
        Event::on(
            Asset::class,
            Asset::EVENT_BEFORE_DELETE,
            function (ModelEvent $event) {

                //If the user is not an admin, then vendorId of asset and the user must match
                //Admins can delete any asset
                $user = Craft::$app->getUser()->getIdentity();

                if ($user->admin == false) {

                    $asset = $event->sender;
                    $asset_vendorId = $asset->getFieldValue('vendorId')->one()->id ?? -1;

                    $user_vendorId = $user->getFieldValue('vendorId')->one()->id ?? -2;

                    $event->isValid = ($asset_vendorId == $user_vendorId);
                }
            }
        );

        //Set user group on registration
        Event::on(
            User::class,
            User::EVENT_AFTER_SAVE,
            function (ModelEvent $event) {

                if (Craft::$app->getRequest()->getIsConsoleRequest()) {
                    return;
                }

                // Get the "grp" parameter
                $grp = Craft::$app->getRequest()->getBodyParam('grp');
                if (!$grp) {
                    return;
                }

                // Get the group to add the user to
                $group = Craft::$app->getUserGroups()->getGroupByHandle($grp);
                if (!$group) {
                    return;
                }

                // Get the user
                $user = $event->sender;

                // Assign user to group
                Craft::$app->getUsers()->assignUserToGroups($user->id, [$group->id]);

                // Check if this is a new user
                if ($event->isNew) {

                    //create new vendor entry is this is a new vendor account
                    if ($group->handle == 'vendors') {
                        $vndr = new \craft\elements\Entry();
                        $vndr->title = Craft::$app->getRequest()->getBodyParam('businessName', 'New Vendor');
                        $vndr->sectionId = Craft::$app->sections->getSectionByHandle('vendors')->id;
                        $vndr->authorId = $user->id;
                        $vndr->enabled = true;
                        $success = Craft::$app->elements->saveElement($vndr);
                        if (!$success) {
                            Craft::error('Couldn\'t save the entry "' . $vndr->title . '"', __METHOD__);
                        } else {
                            $user->setFieldValue('vendorId', [$vndr->id]);
                            Craft::$app->elements->saveElement($user);
                        }
                    }

                    if ($user->active == false) {
                        Craft::$app->users->sendActivationEmail($user);
                    }
                }
            }
        );
    }

    private function _defineFieldLayoutElements(): void
    {
    }

    private function _registerCustomFieldTypes()
    {
        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types[] = AnimalCategories::class;
                $event->types[] = AnimalCategoriesMulti::class;
            }
        );
    }

    private function _getBusinesses($vendorId = null, $type = null)
    {
        $businesses = \craft\elements\Entry::find()->section('businesses')->vendorId($vendorId)->type($type)->status(null)->all();
        return $businesses;
    }


    // Save to RUN

private static function duplicateAddressForOrder(int $sourceAddressId, int $orderId, int $userId): ?int
{
    if (!$sourceAddressId || !$orderId) {
        return null;
    }

    $db = Craft::$app->getDb();

    // Get source address directly from DB to get all fields including custom ones
    $src = $db->createCommand(
        "SELECT * FROM {{%addresses}} WHERE id = :id",
        [':id' => $sourceAddressId]
    )->queryOne();

    if (!$src) {
        Craft::warning("No source address {$sourceAddressId} to duplicate for order {$orderId}.", __METHOD__);
        return null;
    }

    // Create new Address element using Craft's native approach
    $dup = new Address();
    $dup->ownerId            = $orderId;
    $dup->user_id            = null; // Order-owned address - no user association
    $dup->title              = $src['fullName'] ?: "Order {$orderId} Address";
    $dup->countryCode        = $src['countryCode'] ?? '';
    $dup->administrativeArea = $src['administrativeArea'];
    $dup->locality           = $src['locality'];
    $dup->dependentLocality  = $src['dependentLocality'];
    $dup->postalCode         = $src['postalCode'];
    $dup->sortingCode        = $src['sortingCode'];
    $dup->addressLine1       = $src['addressLine1'];
    $dup->addressLine2       = $src['addressLine2'];
    $dup->organization       = $src['organization'];
    $dup->organizationTaxId  = $src['organizationTaxId'];
    $dup->fullName           = $src['fullName'];
    $dup->firstName          = $src['firstName'];
    $dup->lastName           = $src['lastName'];
    $dup->latitude           = $src['latitude'];
    $dup->longitude          = $src['longitude'];
    $dup->phone              = $src['phone'];

    if (!Craft::$app->getElements()->saveElement($dup)) {
        Craft::error(
            "Failed duplicating address {$sourceAddressId} for order {$orderId}: " . Json::encode($dup->getErrors()),
            __METHOD__
        );
        return null;
    }

    Craft::info("Duplicated address {$sourceAddressId} -> new {$dup->id} for order {$orderId} (user_id set to null).", __METHOD__);
    return (int)$dup->id;
}

/**
 * Duplicate an address for a user (creates a new address the user can reuse/edit)
 */
private static function duplicateAddressForUser(int $sourceAddressId, int $userId): ?int
{
    if (!$sourceAddressId || !$userId) {
        return null;
    }

    $db = Craft::$app->getDb();

    // Get source address directly from DB to get all fields including custom ones
    $src = $db->createCommand(
        "SELECT * FROM {{%addresses}} WHERE id = :id",
        [':id' => $sourceAddressId]
    )->queryOne();

    if (!$src) {
        Craft::warning("No source address {$sourceAddressId} to duplicate for user {$userId}.", __METHOD__);
        return null;
    }

    // Create new Address element for the user
    $dup = new Address();
    $dup->ownerId            = $userId;
    $dup->user_id            = $userId; // User's address - associate with user
    $dup->title              = $src['fullName'] ?: "User Address";
    $dup->countryCode        = $src['countryCode'] ?? '';
    $dup->administrativeArea = $src['administrativeArea'];
    $dup->locality           = $src['locality'];
    $dup->dependentLocality  = $src['dependentLocality'];
    $dup->postalCode         = $src['postalCode'];
    $dup->sortingCode        = $src['sortingCode'];
    $dup->addressLine1       = $src['addressLine1'];
    $dup->addressLine2       = $src['addressLine2'];
    $dup->organization       = $src['organization'];
    $dup->organizationTaxId  = $src['organizationTaxId'];
    $dup->fullName           = $src['fullName'];
    $dup->firstName          = $src['firstName'];
    $dup->lastName           = $src['lastName'];
    $dup->latitude           = $src['latitude'];
    $dup->longitude          = $src['longitude'];
    $dup->phone              = $src['phone'];

    if (!Craft::$app->getElements()->saveElement($dup)) {
        Craft::error(
            "Failed duplicating address {$sourceAddressId} for user {$userId}: " . Json::encode($dup->getErrors()),
            __METHOD__
        );
        return null;
    }

    Craft::info("Duplicated address {$sourceAddressId} -> new {$dup->id} for user {$userId}.", __METHOD__);
    return (int)$dup->id;
}

//     public static function registerOrderCompleteHandler()
//     {
//     Craft::info('[AFTER_COMPLETE] Registering handler1', __METHOD__);

//     Event::on(
//         Order::class,
//         Order::EVENT_AFTER_COMPLETE_ORDER,
//         function ($event) {
//             /** @var Order $order */
//             $order = $event->sender;

//             // ---- guard & basic context ----
//             if (!$order instanceof \craft\commerce\elements\Order) {
//                 Craft::warning('[AFTER_COMPLETE] Event sender is not an Order', __METHOD__);
//                 return;
//             }

//             Craft::info(sprintf(
//                 '[AFTER_COMPLETE] Fired for order id=%s number=%s short=%s isCompleted=%s email=%s gatewayId=%s total=%s',
//                 $order->id,
//                 $order->number,
//                 $order->shortNumber,
//                 $order->isCompleted ? '1' : '0',
//                 $order->email ?? 'n/a',
//                 $order->gatewayId ?? 'null',
//                 (string)$order->total
//             ), __METHOD__);

//             $db = Craft::$app->getDb();
//             $shippingTypes = [];
//             $deliveryType  = null;

//             // ==========================
//             // 1) Sequential order number
//             // ==========================
//             $seqNumber = null;
//             $seqTx = $db->beginTransaction();
//             try {
//                 Craft::info('[AFTER_COMPLETE] Allocating sequential order number...', __METHOD__);

//                 $row = $db->createCommand('SELECT id, last_number FROM {{%order_sequence}} WHERE id = 1 FOR UPDATE')->queryOne();
//                 Craft::info('[AFTER_COMPLETE] Sequence row: ' . Json::encode($row), __METHOD__);

//                 if (!$row) {
//                     Craft::info('[AFTER_COMPLETE] Seeding order_sequence with last_number=99999', __METHOD__);
//                     $db->createCommand()->insert('{{%order_sequence}}', ['id' => 1, 'last_number' => 99999])->execute();
//                     $row = ['id' => 1, 'last_number' => 99999];
//                 }
//                 $next = (int)$row['last_number'] + 1;
//                 $db->createCommand()
//                     ->update('{{%order_sequence}}', ['last_number' => $next], ['id' => (int)$row['id']])
//                     ->execute();
//                 $seqTx->commit();
//                 $seqNumber = (string)$next;

//                 Craft::info("[AFTER_COMPLETE] ✅ Allocated sequential number={$seqNumber}", __METHOD__);
//                 } catch (\Throwable $e) {
//                     if ($seqTx->isActive) {
//                         $seqTx->rollBack();
//                     }
//                     Craft::error('[AFTER_COMPLETE] ❌ Failed to allocate order sequence: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString(), __METHOD__);
//                     $seqNumber = $order->reference ?: (string)($order->number ?? '0');
//                     Craft::info("[AFTER_COMPLETE] Falling back to order reference/number={$seqNumber}", __METHOD__);
//                 }

//             $ordernumber = $seqNumber;

//             // ==========================
//             // 2) Addresses & base fields
//             // ==========================
//             $billingAddress  = $order->getBillingAddress();
//             $shippingAddress = $order->getShippingAddress();
//             $user            = $order->getUser();

//             Craft::info(sprintf(
//                 '[AFTER_COMPLETE] Address snapshot: billingId=%s shippingId=%s userId=%s',
//                 $order->billingAddressId ?? 'null',
//                 $order->shippingAddressId ?? 'null',
//                 $user->id ?? 'guest'
//             ), __METHOD__);

//             // Safely deref address fields
//             $billaddressLine1       = $billingAddress['addressLine1'] ?? '';
//             $billaddressLine2       = $billingAddress['addressLine2'] ?? '';
//             $billlocality           = $billingAddress['locality'] ?? '';
//             $billadministrativeArea = $billingAddress['administrativeArea'] ?? '';
//             $billpostalCode         = $billingAddress['postalCode'] ?? '';
//             $billcountryCode        = $billingAddress['countryCode'] ?? '';
//             $billfirstName          = $billingAddress['firstName'] ?? ($user->firstName ?? '');
//             $billlastName           = $billingAddress['lastName'] ?? ($user->lastName ?? '');
//             $billingcompany         = $billingAddress['company'] ?? '';
//             $billingphone           = $billingAddress['phone'] ?? '';
//             $billingemail           = $order->email ?? ($user->email ?? '');

//             $shipaddressLine1       = $shippingAddress['addressLine1'] ?? '';
//             $shipaddressLine2       = $shippingAddress['addressLine2'] ?? '';
//             $shiplocality           = $shippingAddress['locality'] ?? '';
//             $shipadministrativeArea = $shippingAddress['administrativeArea'] ?? '';
//             $shippostalCode         = $shippingAddress['postalCode'] ?? '';
//             $shipcountryCode        = $shippingAddress['countryCode'] ?? '';
//             $shipfirstName          = $shippingAddress['firstName'] ?? ($user->firstName ?? '');
//             $shiplastName           = $shippingAddress['lastName'] ?? ($user->lastName ?? '');
//             $shipPhone              = $shippingAddress['phone'] ?? '';

//             $orderstatus    = 'Processing';
//             $orderdate      = $order->dateOrdered?->format('Y-m-d H:i') ?? '';
//             $customerNote   = $order->customerNotes ?? '';
//             $customerMsg    = $order->message ?? '';
//             $custnote       = $customerNote ?: $customerMsg;
//             $ordertotal     = number_format((float)$order->total, 2, '.', '');

//             $billingaddressStr = trim($billaddressLine1 . (strlen($billaddressLine2) ? " , " . $billaddressLine2 : ''));
//             $billingcity       = $billlocality;
//             $billingstatecode  = $billadministrativeArea;
//             $billingpostcode   = $billpostalCode;
//             $billingcountry    = $billcountryCode;
//             $billingfirstname  = $billfirstName;
//             $billinglastname   = $billlastName;

//             $shippingfirstname = $shipfirstName;
//             $shippinglastname  = $shiplastName;
//             $shippingaddressStr= trim($shipaddressLine1 . (strlen($shipaddressLine2) ? " , " . $shipaddressLine2 : ''));
//             $shippingcity      = $shiplocality;
//             $shippingstatecode = $shipadministrativeArea;
//             $shippingpostcode  = $shippostalCode;
//             $shippingcountry   = $shipcountryCode;

//             $deliveryaddress = trim($shippingaddressStr . ", " . $shippingcity . ", " . $shippingpostcode . ", " . $shippingstatecode . " " . $shippingcountry, " ,");

//             $shippingmethod = '';
//             if ($method = $order->getShippingMethod()) {
//                 $shippingmethod = ($method->handle ?? '') . ' - ' . ($method->name ?? '');
//                 $shippingmethod = trim($shippingmethod, ' -');
//             }
//             $shippingmethodaddress = '';

//             // ==========================
//             // 3) Write hc_wc_orderlists
//             // ==========================
//             $vendorData = [];
//             $tx = $db->beginTransaction();
//             try {
//                 $lineItems = $order->getLineItems();
//                 Craft::info('[AFTER_COMPLETE] Line items count: ' . count($lineItems), __METHOD__);

//                 foreach ($lineItems as $idx => $item) {
//                     Craft::info(sprintf(
//                         '[AFTER_COMPLETE] LI#%d purchasableId=%s qty=%s desc=%s',
//                         $idx + 1,
//                         $item->purchasableId ?? 'null',
//                         $item->qty,
//                         $item->description
//                     ), __METHOD__);

//                     $options = $item->getOptions();
//                     $optLog  = Json::encode($options);
//                     if (strlen($optLog) > 2000) {
//                         $optLog = substr($optLog, 0, 2000) . '…[truncated]';
//                     }
//                     Craft::info('[AFTER_COMPLETE] LI options: ' . $optLog, __METHOD__);

//                     $shipDay        = $options['shipDay'] ?? null;
//                     $slot           = $options['shipTimeSlot'] ?? null;
//                     $shipTimeSlot   = is_array($slot) ? ($slot['label'] ?? ($slot['value'] ?? Json::encode($slot))) : $slot;
//                     $shippingMethodOpt  = $options['shippingMethod'] ?? null;
//                     $shippingMethodJson = is_string($shippingMethodOpt) ? $shippingMethodOpt : ($shippingMethodOpt ? Json::encode($shippingMethodOpt) : null);

//                     // Build metadata
//                     $formattedSelections = [];
//                     if (!empty($options['packingSelection'])) {
//                         $packing = $options['packingSelection'];
//                         $type  = isset($packing['type'][0]) ? $packing['type'][0] : '';
//                         $name  = $packing['name'] ?? '';
//                         $price = isset($packing['price']) ? (float)$packing['price'] : 0;
//                         $formatted = "Packing: {$name}";
//                         if ($type)  { $formatted .= " ({$type})"; }
//                         if ($price > 0) { $formatted .= " - +{$price}"; }
//                         $formattedSelections[] = $formatted;
//                     }
//                     if (!empty($options['shippingType'])) {
//                         $formattedSelections[] = "Shipping: " . ucfirst($options['shippingType']);
//                     }
//                     $cutSelections = $options['wholeAnimalCutSelections'] ?? [];
//                     if (!empty($cutSelections) && is_array($cutSelections)) {
//                         foreach ($cutSelections as $selection) {
//                             $type = $selection['type']   ?? null;
//                             $opt  = $selection['option'] ?? null;
//                             if ($type && $opt) {
//                                 $formattedSelections[] = "{$type}: {$opt}";
//                             }
//                         }
//                     }
//                     if (!empty($options['portion']))             { $formattedSelections[] = "Packing Options: Packed for {$options['portion']}"; }
//                     if (!empty($options['addToBox']))            { $formattedSelections[] = "Add to your box!: {$options['addToBox']}"; }
//                     if (!empty($options['bones']))               { $formattedSelections[] = "Bones: {$options['bones']}"; }
//                     if (!empty($options['deliveryOrPickup']))    { $formattedSelections[] = "Delivery or Pickup: {$options['deliveryOrPickup']}"; }

//                     $metadata = implode(' | ', $formattedSelections);

//                     // Product/vendor resolution
//                     $productId = $item->purchasableId;
//                     $itemname  = $item->description;
//                     $quantity  = $item->qty;
//                     $itemcost  = number_format((float)$item->total, 2, '.', '');

//                     $variant = $item->getPurchasable();
//                     $product = $variant ? $variant->getProduct() : null;

//                     $WCownerID = '';
//                     $VendorNameset = '';
//                     $farm = null;

//                     if ($product) {
//                         $productOwner = $product->productOwner ?? null; // e.g. "farm"
//                         $dynamicField = $productOwner ? ($productOwner . 'Id') : null; // "farmId"
//                         $farm = $dynamicField && isset($product->$dynamicField) ? $product->$dynamicField->one() : null;

//                         if ($farm) {
//                             $vendor = $farm->vendorId->one();
//                             if ($vendor) {
//                                 $VendorNameset = ($vendor->title ?? $vendor->fullName ?? 'Unknown');
//                                 $wcVendorId    = $vendor->wc_vendor_id ?? null;
//                                 $WCownerID     = $wcVendorId ?: $vendor->id;

//                                 $vendorTitle = $VendorNameset;
//                                 if ($vendorTitle) {
//                                     if (!isset($vendorData[$vendorTitle])) {
//                                         $vendorData[$vendorTitle] = ['name' => $vendorTitle, 'items' => []];
//                                     }
//                                     $vendorData[$vendorTitle]['items'][] = [
//                                         'name'     => $itemname,
//                                         'quantity' => $quantity,
//                                         'price'    => $itemcost,
//                                     ];
//                                 }
//                             }
//                         }
//                     }

//                     if ($deliveryType === null) {
//                         $dOrP = $options['deliveryOrPickup'] ?? null;
//                         if (is_string($dOrP) && $dOrP !== '') {
//                             $deliveryType = strtolower($dOrP);
//                         } elseif (!empty($lineShippingTypes)) {
//                             $guess = $lineShippingTypes[0];
//                             $deliveryType = ($guess === 'pickup' || $guess === 'pick_up') ? 'pickup' : 'delivery';
//                         }
//                     }

//                     $baseRow = [
//                         'vendor_id'             => $WCownerID,
//                         'farm_id'               => $farm->id ?? null,
//                         'product_seller'        => $VendorNameset,
//                         'num_box'               => 0,
//                         'user_email'            => $billingemail,
//                         'billing_first_name'    => $billingfirstname ?: $shippingfirstname,
//                         'billing_last_name'     => $billinglastname,
//                         'orderId'               => $order->id,
//                         'order_number'          => $ordernumber,
//                         'order_status'          => $orderstatus,
//                         'order_date'            => $orderdate,
//                         'customer_note'         => $custnote,
//                         'shipping_method_title' => $shippingmethod,
//                         'order_total_amount'    => $ordertotal,
//                         'billing_company_name'  => $billingcompany,
//                         'billing_address'       => $billingaddressStr,
//                         'billing_city'          => $billingcity,
//                         'billing_state_code'    => $billingstatecode,
//                         'billing_postcode'      => $billingpostcode,
//                         'billing_country_code'  => $billingcountry,
//                         'billing_email'         => $billingemail,
//                         'billing_phone'         => $billingphone,
//                         'shipping_first_name'   => $shippingfirstname,
//                         'shipping_last_name'    => $shippinglastname,
//                         'shipping_address'      => $shippingaddressStr,
//                         'shipping_city'         => $shippingcity,
//                         'shipping_state_code'   => $shippingstatecode,
//                         'shipping_postcode'     => $shippingpostcode,
//                         'shipping_country_code' => $shippingcountry,
//                         'deliveryaddress'       => $deliveryaddress,
//                         'shippingmethod'        => $shippingmethod,
//                         'shippingmethodaddress' => $shippingmethodaddress,
//                         'dtimport'              => date("Y-m-d H:i:s"),
//                         'shipDay'               => $shipDay,
//                         'shipTimeSlot'          => $shipTimeSlot,
//                         'shippingMethodJson'    => $shippingMethodJson,
//                         'shipping_phone'        => $shipPhone,
//                     ];

//                     // parent row
//                     $parentRow = array_merge($baseRow, [
//                         'product_id'  => $productId,
//                         'item_name'   => $itemname,
//                         'quantity'    => $quantity,
//                         'item_cost'   => $itemcost,
//                         'metadata'    => $metadata,
//                         'addonsStatus'=> false,
//                     ]);

//                     try {
//                         $db->createCommand()->insert('hc_wc_orderlists', $parentRow)->execute();
//                         Craft::info('[AFTER_COMPLETE] Inserted parent row for productId=' . $productId, __METHOD__);
//                     } catch (\Throwable $e) {
//                         Craft::error('[AFTER_COMPLETE] Parent row insert failed: ' . $e->getMessage() . ' ROW=' . Json::encode($parentRow), __METHOD__);
//                     }

//                     // addon rows
//                     $addons = $options['addons'] ?? null;
//                     if (is_array($addons) && !empty($addons)) {
//                         foreach ($addons as $a) {
//                             try {
//                                 $addonProductId = (int)($a['id'] ?? 0);
//                                 $addonProductDetails = Product::find()->id($addonProductId)->status(null)->one();
//                                 $addonQty       = (int)($a['qty']   ?? 1);
//                                 $addonUnit      = (int)($a['unit']  ?? 1);
//                                 $addonPrice     = number_format((float)($a['price'] ?? 0), 2, '.', '');
//                                 $addonMeta = trim("Addon for: {$itemname} | Unit: {$addonUnit}" . (strlen($metadata) ? " | {$metadata}" : ''), ' |');

//                                 $addonRow = array_merge($baseRow, [
//                                     'product_id' => $addonProductId,
//                                     'item_name'  => ($addonProductDetails->title ?? 'Addon') . ' (Addon)',
//                                     'quantity'   => $addonQty,
//                                     'item_cost'  => $addonPrice,
//                                     'metadata'   => $addonMeta,
//                                     'addonsStatus'=> true,
//                                 ]);

//                                 $db->createCommand()->insert('hc_wc_orderlists', $addonRow)->execute();
//                                 Craft::info('[AFTER_COMPLETE] Inserted addon row for productId=' . $addonProductId, __METHOD__);
//                             } catch (\Throwable $e) {
//                                 Craft::error('[AFTER_COMPLETE] Addon row insert failed: ' . $e->getMessage(), __METHOD__);
//                             }
//                         }
//                     }
//                 }

//                 $tx->commit();
//                 Craft::info('[AFTER_COMPLETE] ✅ hc_wc_orderlists transaction committed', __METHOD__);

//                 // ==========================
//                 // 4) Payment fee side-table
//                 // ==========================
//                 try {
//                     // pick last successful purchase
//                     $purchaseTx = null;
//                     $txs = $order->getTransactions();
//                     Craft::info('[AFTER_COMPLETE] Transactions on order: ' . count($txs), __METHOD__);

//                     foreach ($txs as $t) {
//                         if ($t->status == 'success' && $t->type == 'purchase') {
//                             $purchaseTx = $t;
//                         }
//                     }
//                     Craft::info('[AFTER_COMPLETE] Selected purchaseTx id=' . ($purchaseTx->id ?? 'none'), __METHOD__);

//                     if ($purchaseTx) {
//                         $paymentFeeTotal = 0.0;
//                         $pct = null;
//                         foreach ($order->getAdjustmentsByType('paymentFee') as $adj) {
//                             if ($pct === null && isset($adj->sourceSnapshot['pct'])) {
//                                 $pct = (float)$adj->sourceSnapshot['pct'];
//                             }
//                         }

//                         // business rules
//                         $platformFeeTotal            = 0.06;
//                         $additionalPlatformFeeTotal  = 2.00;

//                         $now = new \DateTimeImmutable();
//                         $data = [
//                             'transactionId'         => $purchaseTx->id,
//                             'orderId'               => $order->id,
//                             'gatewayId'             => $purchaseTx->gatewayId ?? $order->gatewayId ?? 0,
//                             'percentage'            => $pct,
//                             'feeAmount'             => $paymentFeeTotal,
//                             'platformFee'           => $platformFeeTotal,
//                             'additionalPlatformFee' => $additionalPlatformFeeTotal,
//                             'dateUpdated'           => $now->format('Y-m-d H:i:s'),
//                         ];

//                         $exists = $db->createCommand("SELECT 1 FROM {{%payment_fee_transactions}} WHERE transactionId = :txId", [
//                             ':txId' => $purchaseTx->id
//                         ])->queryScalar();

//                         if (!$exists) {
//                             $data['dateCreated'] = $now->format('Y-m-d H:i:s');
//                         }

//                         $rows = $db->createCommand()->upsert(
//                             '{{%payment_fee_transactions}}',
//                             $data,
//                             [
//                                 'gatewayId'             => $data['gatewayId'],
//                                 'percentage'            => $data['percentage'],
//                                 'feeAmount'             => $data['feeAmount'],
//                                 'platformFee'           => $data['platformFee'],
//                                 'additionalPlatformFee' => $data['additionalPlatformFee'],
//                                 'dateUpdated'           => $data['dateUpdated'],
//                             ]
//                         )->execute();

//                         Craft::info('[AFTER_COMPLETE] ✅ Upsert payment_fee_transactions rows=' . $rows . ' payload=' . Json::encode($data), __METHOD__);
//                     }
//                 } catch (\Throwable $e) {
//                     Craft::error('[AFTER_COMPLETE] ❌ Failed to persist payment fee transaction: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString(), __METHOD__);
//                 }

//                 // ==========================
//                 // 5) Duplicate addresses to order
//                 // ==========================
//                 // try {
//                 //     $billingSrcId  = (int)($order->billingAddressId ?? 0);
//                 //     $shippingSrcId = (int)($order->shippingAddressId ?? 0);

//                 //     $newBillingId  = $billingSrcId  ? self::duplicateAddressForOrder($billingSrcId,  (int)$order->id, (int)($user->id ?? 0)) : null;
//                 //     $newShippingId = $shippingSrcId ? self::duplicateAddressForOrder($shippingSrcId, (int)$order->id, (int)($user->id ?? 0)) : null;

//                 //     Craft::info(sprintf(
//                 //         '[AFTER_COMPLETE] Duplicated addresses billing: %s->%s, shipping: %s->%s',
//                 //         $billingSrcId ?: 'n/a', $newBillingId ?: 'n/a',
//                 //         $shippingSrcId ?: 'n/a', $newShippingId ?: 'n/a'
//                 //     ), __METHOD__);
//                 // } catch (\Throwable $e) {
//                 //     Craft::error('[AFTER_COMPLETE] Address duplication error: ' . $e->getMessage(), __METHOD__);
//                 // }

//                 // ==========================
//                 // 6) Emails
//                 // ==========================
//                 try {
//                     $shippingTypesArr = array_keys($shippingTypes);
//                     if ($deliveryType === null) {
//                         $deliveryType = in_array('pickup', $shippingTypesArr, true) ? 'pickup' : 'delivery';
//                     }

//                     $orderTotalFloat = (float)$order->total;

//                     // Trigger Brevo Automation - Add customer to Brevo
//                     Craft::info('[BREVO] 🚀 Triggering Brevo automation for ' . $billingemail, __METHOD__);
//                     $brevoResult = self::triggerBrevoAutomation($order, $billingemail, $ordernumber, $orderTotalFloat);
//                     if ($brevoResult) {
//                         Craft::info('[BREVO] ✅ Brevo automation triggered successfully', __METHOD__);
//                     } else {
//                         Craft::warning('[BREVO] ⚠️ Brevo automation returned false', __METHOD__);
//                     }

//                     // Use Brevo automation instead of Craft mailer
//                     Craft::info('[EMAIL] 📧 Sending customer email via Brevo to ' . $billingemail . ' orderNo=' . $ordernumber, __METHOD__);
//                     $customerEmailResult = self::sendCustomerEmailViaBrevo($order, $billingemail, $ordernumber, $orderTotalFloat, $shippingTypesArr, $deliveryType);
//                     if ($customerEmailResult) {
//                         Craft::info('[EMAIL] ✅ Customer email sent successfully', __METHOD__);
//                     } else {
//                         Craft::error('[EMAIL] ❌ Customer email failed', __METHOD__);
//                     }
                    
//                     Craft::info('[EMAIL] 📧 Sending admin notification via Brevo', __METHOD__);
//                     $adminEmailResult = self::sendAdminNotificationViaBrevo($order, $ordernumber, $orderTotalFloat);
//                     if ($adminEmailResult) {
//                         Craft::info('[EMAIL] ✅ Admin notification sent successfully', __METHOD__);
//                     } else {
//                         Craft::error('[EMAIL] ❌ Admin notification failed', __METHOD__);
//                     }

//                     foreach ($vendorData as $vd) {
//                         $vEmail = $vd['email'] ?? '';
//                         $vName  = $vd['name']  ?? 'Vendor';
//                         if ($vEmail) {
//                             Craft::info('[EMAIL] 📧 Sending vendor email via Brevo to ' . $vEmail . ' (' . $vName . ')', __METHOD__);
//                             $vendorEmailResult = self::sendVendorEmailViaBrevo($vEmail, $vName, $vd['items'] ?? [], $ordernumber, $order);
//                             if ($vendorEmailResult) {
//                                 Craft::info('[EMAIL] ✅ Vendor email sent to ' . $vEmail, __METHOD__);
//                             } else {
//                                 Craft::error('[EMAIL] ❌ Vendor email failed for ' . $vEmail, __METHOD__);
//                             }
//                         }
//                     }
//                 } catch (\Throwable $e) {
//                     Craft::error('[AFTER_COMPLETE] ❌ Email/Brevo dispatch error: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine() . ' | Trace: ' . $e->getTraceAsString(), __METHOD__);
//                 }
//                 // try {
//                 //     $shippingTypesArr = array_keys($shippingTypes);
//                 //     if ($deliveryType === null) {
//                 //         $deliveryType = in_array('pickup', $shippingTypesArr, true) ? 'pickup' : 'delivery';
//                 //     }

//                 //     $orderTotalFloat = (float)$order->total;

//                 //     Craft::info('[AFTER_COMPLETE] Sending customer email to ' . $billingemail . ' orderNo=' . $ordernumber, __METHOD__);
//                 //     self::sendCustomerEmail($order, $billingemail, $ordernumber, $orderTotalFloat, $shippingTypesArr, $deliveryType);

//                 //     Craft::info('[AFTER_COMPLETE] Sending admin notification', __METHOD__);
//                 //     self::sendAdminNotification($order, $ordernumber, $orderTotalFloat);

//                 //     foreach ($vendorData as $vd) {
//                 //         $vEmail = $vd['email'] ?? '';
//                 //         $vName  = $vd['name']  ?? 'Vendor';
//                 //         if ($vEmail) {
//                 //             Craft::info('[AFTER_COMPLETE] Sending vendor email to ' . $vEmail . ' (' . $vName . ')', __METHOD__);
//                 //             self::sendVendorEmail($vEmail, $vName, $vd['items'] ?? [], $ordernumber, $order);
//                 //         }
//                 //     }
//                 // } catch (\Throwable $e) {
//                 //     Craft::error('[AFTER_COMPLETE] Email dispatch error: ' . $e->getMessage(), __METHOD__);
//                 // }

//                 // ==========================
//                 // 7) Clear cart
//                 // ==========================
//                 Commerce::getInstance()->getCarts()->forgetCart();
//                 Craft::info('[AFTER_COMPLETE] ✅ Cart cleared for order number=' . $order->number . ' short=' . $order->shortNumber, __METHOD__);

//             } catch (\Throwable $e) {
//                 if (isset($tx) && $tx->isActive) {
//                     $tx->rollBack();
//                 }
//                 Craft::error('[AFTER_COMPLETE] ❌ FATAL ERROR during order processing: ' . $e->getMessage() . ' | File: ' . $e->getFile() . ' | Line: ' . $e->getLine() . ' | Trace: ' . $e->getTraceAsString(), __METHOD__);
//             }

//             Craft::info('[AFTER_COMPLETE] ========== ORDER COMPLETION HANDLER FINISHED ==========', __METHOD__);
//         }
//     );
// }

public static function registerOrderCompleteHandler()
{
    Craft::info('[AFTER_COMPLETE] Registering handler', __METHOD__);
  
    Event::on(
        Order::class,
        Order::EVENT_AFTER_COMPLETE_ORDER,
        function ($event) {
            /** @var Order $order */
            $order = $event->sender;

            // ---- guard & basic context ----
            if (!$order instanceof \craft\commerce\elements\Order) {
                Craft::warning('[AFTER_COMPLETE] Event sender is not an Order', __METHOD__);
                return;
            }

            // ---- duplicate processing guard ----
            // Check if this order has already been processed (prevents duplicate inserts for PayPal/webhook flows)
            $db = Craft::$app->getDb();
            $alreadyProcessed = (bool)$db->createCommand(
                'SELECT 1 FROM hc_wc_orderlists WHERE orderId = :orderId LIMIT 1',
                [':orderId' => $order->id]
            )->queryScalar();

            if ($alreadyProcessed) {
                Craft::info(sprintf(
                    '[AFTER_COMPLETE] SKIPPING - Order already processed: id=%s number=%s',
                    $order->id,
                    $order->number
                ), __METHOD__);
                return;
            }

            Craft::info(sprintf(
                '[AFTER_COMPLETE] Fired for order id=%s number=%s short=%s isCompleted=%s email=%s gatewayId=%s total=%s',
                $order->id,
                $order->number,
                $order->shortNumber,
                $order->isCompleted ? '1' : '0',
                $order->email ?? 'n/a',
                $order->gatewayId ?? 'null',
                (string)$order->total
            ), __METHOD__);

            // ---- activate account if pending ----
            $customer = $order->getCustomer();
            if ($customer && $customer->pending) {
                if (Craft::$app->getUsers()->activateUser($customer)) {
                    Craft::info(sprintf(
                        '[AFTER_COMPLETE] Activated pending account for user id=%s email=%s',
                        $customer->id,
                        $customer->email
                    ), __METHOD__);
                } else {
                    Craft::warning(sprintf(
                        '[AFTER_COMPLETE] Failed to activate account for user id=%s email=%s',
                        $customer->id,
                        $customer->email
                    ), __METHOD__);
                }
            }

            $shippingTypes = [];
            $deliveryType  = null;

            // ==========================
            // 1) Sequential order number
            // ==========================
            $seqNumber = null;
            $seqTx = $db->beginTransaction();
            try {
                Craft::info('[AFTER_COMPLETE] Allocating sequential order number...', __METHOD__);

                $row = $db->createCommand('SELECT id, last_number FROM {{%order_sequence}} WHERE id = 1 FOR UPDATE')->queryOne();
                Craft::info('[AFTER_COMPLETE] Sequence row: ' . Json::encode($row), __METHOD__);

                if (!$row) {
                    Craft::info('[AFTER_COMPLETE] Seeding order_sequence with last_number=99999', __METHOD__);
                    $db->createCommand()->insert('{{%order_sequence}}', ['id' => 1, 'last_number' => 99999])->execute();
                    $row = ['id' => 1, 'last_number' => 99999];
                }
                $next = (int)$row['last_number'] + 1;
                $db->createCommand()
                    ->update('{{%order_sequence}}', ['last_number' => $next], ['id' => (int)$row['id']])
                    ->execute();
                $seqTx->commit();
                $seqNumber = (string)$next;

                Craft::info("[AFTER_COMPLETE] Allocated sequential number={$seqNumber}", __METHOD__);
            } catch (\Throwable $e) {
                if ($seqTx->isActive) {
                    $seqTx->rollBack();
                }
                Craft::error('[AFTER_COMPLETE] Failed to allocate order sequence: ' . $e->getMessage(), __METHOD__);
                $seqNumber = $order->reference ?: (string)($order->number ?? '0');
                Craft::info("[AFTER_COMPLETE] Falling back to order reference/number={$seqNumber}", __METHOD__);
            }
            $ordernumber = $seqNumber;

            // ==========================
            // 2) Addresses & base fields
            // ==========================
            $billingAddress  = $order->getBillingAddress();
            $shippingAddress = $order->getShippingAddress();
            $user            = $order->getUser();

            Craft::info(sprintf(
                '[AFTER_COMPLETE] Address snapshot: billingId=%s shippingId=%s userId=%s',
                $order->billingAddressId ?? 'null',
                $order->shippingAddressId ?? 'null',
                $user->id ?? 'guest'
            ), __METHOD__);

            // Safely deref address fields
            $billaddressLine1       = $billingAddress['addressLine1'] ?? '';
            $billaddressLine2       = $billingAddress['addressLine2'] ?? '';
            $billlocality           = $billingAddress['locality'] ?? '';
            $billadministrativeArea = $billingAddress['administrativeArea'] ?? '';
            $billpostalCode         = $billingAddress['postalCode'] ?? '';
            $billcountryCode        = $billingAddress['countryCode'] ?? '';
            $billfirstName          = $billingAddress['firstName'] ?? ($user->firstName ?? '');
            $billlastName           = $billingAddress['lastName'] ?? ($user->lastName ?? '');
            $billingcompany         = $billingAddress['company'] ?? '';
            $addressPhone           = $billingAddress['phone'] ?? ($shippingAddress['phone'] ?? '');
            if (!$addressPhone) {
                $phoneRow = $db->createCommand(
                    'SELECT phone FROM {{%addresses}} WHERE id = :id',
                    [':id' => (int)($order->billingAddressId ?? 0)]
                )->queryScalar();
                if (!$phoneRow) {
                    $phoneRow = $db->createCommand(
                        'SELECT phone FROM {{%addresses}} WHERE id = :id',
                        [':id' => (int)($order->shippingAddressId ?? 0)]
                    )->queryScalar();
                }
                $addressPhone = $phoneRow ?: '';
            }
            $billingphone           = $addressPhone;
            $billingemail           = $order->email ?? ($user->email ?? '');

            $shipaddressLine1       = $shippingAddress['addressLine1'] ?? '';
            $shipaddressLine2       = $shippingAddress['addressLine2'] ?? '';
            $shiplocality           = $shippingAddress['locality'] ?? '';
            $shipadministrativeArea = $shippingAddress['administrativeArea'] ?? '';
            $shippostalCode         = $shippingAddress['postalCode'] ?? '';
            $shipcountryCode        = $shippingAddress['countryCode'] ?? '';
            $shipfirstName          = $shippingAddress['firstName'] ?? ($user->firstName ?? '');
            $shiplastName           = $shippingAddress['lastName'] ?? ($user->lastName ?? '');
            $shipPhone              = $addressPhone;

            $orderstatus    = 'Processing';
            $orderdate      = $order->dateOrdered?->format('Y-m-d H:i') ?? '';
            $customerNote   = $order->customerNotes ?? '';
            $customerMsg    = $order->message ?? '';
            $custnote       = $customerNote ?: $customerMsg;
            $shippingNote   = $order->shippingNote ?? '';
            $ordertotal     = number_format((float)$order->total, 2, '.', '');

            $billingaddressStr = trim($billaddressLine1 . (strlen($billaddressLine2) ? " , " . $billaddressLine2 : ''));
            $billingcity       = $billlocality;
            $billingstatecode  = $billadministrativeArea;
            $billingpostcode   = $billpostalCode;
            $billingcountry    = $billcountryCode;
            $billingfirstname  = $billfirstName;
            $billinglastname   = $billlastName;

            $shippingfirstname = $shipfirstName;
            $shippinglastname  = $shiplastName;
            $shippingaddressStr= trim($shipaddressLine1 . (strlen($shipaddressLine2) ? " , " . $shipaddressLine2 : ''));
            $shippingcity      = $shiplocality;
            $shippingstatecode = $shipadministrativeArea;
            $shippingpostcode  = $shippostalCode;
            $shippingcountry   = $shipcountryCode;

            $deliveryaddress = trim($shippingaddressStr . ", " . $shippingcity . ", " . $shippingpostcode . ", " . $shippingstatecode . " " . $shippingcountry, " ,");

            $shippingmethod = '';
            if ($method = $order->getShippingMethod()) {
                $shippingmethod = ($method->handle ?? '') . ' - ' . ($method->name ?? '');
                $shippingmethod = trim($shippingmethod, ' -');
            }
            $shippingmethodaddress = '';

            // ==========================
            // 3) Write hc_wc_orderlists
            // ==========================
            $tx = $db->beginTransaction();
            try {
                $lineItems = $order->getLineItems();
                Craft::info('[AFTER_COMPLETE] Line items count: ' . count($lineItems), __METHOD__);

                // -- A) Pre-fetch Adjustments for Allocation --
                $adjustments = $order->getAdjustments();
                $shippingBreakdown = [];
                $orderDiscountTotal = 0.0;
                $paymentFeePct = 0.0;

                foreach ($adjustments as $adj) {
                    if ($adj->type === 'shipping') {
                        $shippingBreakdown = $adj->sourceSnapshot['breakdown'] ?? [];
                    } elseif ($adj->type === 'discount') {
                        $orderDiscountTotal += abs((float)$adj->amount);
                    } elseif ($adj->type === 'paymentFee') {
                        $paymentFeePct = (float)($adj->sourceSnapshot['pct'] ?? 0);
                    }
                }

                // -- B) First Pass: Map items to vendors and calculate subtotals --
                $vendorItems = [];
                $orderItemSubtotal = (float)$order->getItemSubtotal();

                foreach ($lineItems as $idx => $item) {
                    $variant = $item->getPurchasable();
                    $product = $variant ? $variant->getProduct() : null;
                    
                    $vendorTitle = 'Unknown';
                    $WCownerID = '';
                    $farmId = null;
                    $vendorEmail = '';

                    if ($product) {
                        $productOwner = $product->productOwner ?? null;
                        $dynamicField = $productOwner ? ($productOwner . 'Id') : null;
                        $farm = $dynamicField && isset($product->$dynamicField) ? $product->$dynamicField->one() : null;
                        if ($farm) {
                            $farmId = $farm->id;
                            $vendor = $farm->vendorId->one();
                            if ($vendor) {
                                $vendorTitle = ($vendor->title ?? $vendor->fullName ?? 'Unknown');
                                $wcVendorId  = $vendor->wc_vendor_id ?? null;
                                $WCownerID   = $wcVendorId ?: $vendor->id;
                                $contact = $farm->contactDetails->one();
                                $vendorEmail = $contact->email ?? '';
                            }
                        }
                    }

                    // Use vendor+farm bucket so mixed-farm carts never collapse into the first farm.
                    $vendorKey = (string)($WCownerID ?: '0') . ':' . (string)($farmId ?: 0);

                    if (!isset($vendorItems[$vendorKey])) {
                        $vendorItems[$vendorKey] = [
                            'vendor_id'   => $WCownerID,
                            'farm_id'     => $farmId,
                            'vendor_name' => $vendorTitle,
                            'vendor_email'=> $vendorEmail,
                            'subtotal'    => 0.0,
                            'items'       => []
                        ];
                    }
                    
                    $liSubtotal = (float)$item->total;
                    $vendorItems[$vendorKey]['subtotal'] += $liSubtotal;
                    $vendorItems[$vendorKey]['items'][] = [
                        'item'     => $item,
                        'subtotal' => $liSubtotal
                    ];
                }

                // -- C) Second Pass: Calculate allocations and insert --
                $vendorData = []; // for emails

                // Build farmId => shipping cost lookup from breakdown
                $farmShippingCosts = [];
                foreach ($shippingBreakdown as $b) {
                    $bFarmId = $b['farmId'] ?? 0;
                    if ($bFarmId) {
                        $farmShippingCosts[$bFarmId] = (float)($b['lineTotal'] ?? 0);
                    }
                }
                Craft::info('[AFTER_COMPLETE] Farm shipping costs from breakdown: ' . Json::encode($farmShippingCosts), __METHOD__);

                foreach ($vendorItems as $vendorKey => $vData) {
                    $vTitle = (string)($vData['vendor_name'] ?? 'Unknown');
                    $vSubtotal = $vData['subtotal'];
                    $vFarmId = $vData['farm_id'];

                    // Allocate Discount (proportional to subtotal)
                    $vDiscount = $orderItemSubtotal > 0 ? ($vSubtotal / $orderItemSubtotal) * $orderDiscountTotal : 0;

                    // Get shipping cost directly from farm breakdown (each farm has its own shipping policy)
                    $vShipping = $farmShippingCosts[$vFarmId] ?? 0.0;
                    Craft::info("[AFTER_COMPLETE] Farm '{$vTitle}' (id={$vFarmId}) shipping from breakdown: {$vShipping}", __METHOD__);

                    // Calculate per-item shipping allocation (proportional within farm)
                    $itemShippings = [];
                    foreach ($vData['items'] as $liData) {
                        $li = $liData['item'];
                        // Allocate farm's shipping proportionally among its items
                        $liShip = $vSubtotal > 0 ? ($liData['subtotal'] / $vSubtotal) * $vShipping : 0.0;
                        $itemShippings[$li->id] = $liShip;
                    }

                    // Allocate Payment Fee (Customer chooses payment option)
                    // Payer cost = Subtotal + Shipping - Discount
                    $vBaseForFee = max(0, $vSubtotal + $vShipping - $vDiscount);
                    $vPaymentFee = round($vBaseForFee * ($paymentFeePct / 100), 2);

                    // Final Vendor Portion Total
                    $vVendorTotal = $vSubtotal + $vShipping - $vDiscount + $vPaymentFee;

                    // Prep email data
                    if (!isset($vendorData[$vTitle])) {
                        $vendorData[$vTitle] = ['name' => $vTitle, 'email' => $vData['vendor_email'], 'items' => []];
                    }

                    // Insert Rows
                    foreach ($vData['items'] as $liData) {
                        /** @var \craft\commerce\elements\LineItem $item */
                        $item = $liData['item'];
                        $options = $item->getOptions();
                        
                        // Metadata processing (already identified selections)
                        $metadata = self::_buildLineItemMetadata($options, $item->description, $shippingTypes);

                        $shipDay      = $options['shipDay'] ?? null;
                        $slot         = $options['shipTimeSlot'] ?? null;
                        $shipTimeSlot = is_array($slot) ? ($slot['label'] ?? ($slot['value'] ?? Json::encode($slot))) : $slot;
                        $shippingMethodOpt  = $options['shippingMethod'] ?? null;
                        $shippingMethodJson = is_string($shippingMethodOpt) ? $shippingMethodOpt : ($shippingMethodOpt ? Json::encode($shippingMethodOpt) : null);

                        // Prefer per-line shipping snapshot for mixed carts (pickup + delivery).
                        $lineShipFirstName    = $shippingfirstname;
                        $lineShipLastName     = $shippinglastname;
                        $lineShipAddressLine1 = $shipaddressLine1;
                        $lineShipAddressLine2 = $shipaddressLine2;
                        $lineShipCity         = $shippingcity;
                        $lineShipState        = $shippingstatecode;
                        $lineShipPostcode     = $shippingpostcode;
                        $lineShipCountry      = $shippingcountry;
                        $lineShipPhoneValue   = $shipPhone;

                        $lineShipSnapshot = $options['shippingAddress'] ?? null;
                        if (is_string($lineShipSnapshot)) {
                            $decodedSnapshot = Json::decodeIfJson($lineShipSnapshot);
                            $lineShipSnapshot = is_array($decodedSnapshot) ? $decodedSnapshot : null;
                        }

                        if (is_array($lineShipSnapshot) && !empty($lineShipSnapshot)) {
                            $lineShipFirstName    = (string)($lineShipSnapshot['firstName'] ?? $lineShipFirstName);
                            $lineShipLastName     = (string)($lineShipSnapshot['lastName'] ?? $lineShipLastName);
                            $lineShipAddressLine1 = (string)($lineShipSnapshot['addressLine1'] ?? $lineShipAddressLine1);
                            $lineShipAddressLine2 = (string)($lineShipSnapshot['addressLine2'] ?? $lineShipAddressLine2);
                            $lineShipCity         = (string)($lineShipSnapshot['locality'] ?? $lineShipCity);
                            $lineShipState        = (string)($lineShipSnapshot['administrativeArea'] ?? $lineShipState);
                            $lineShipPostcode     = (string)($lineShipSnapshot['postalCode'] ?? $lineShipPostcode);
                            $lineShipCountry      = (string)($lineShipSnapshot['countryCode'] ?? $lineShipCountry);
                            $lineShipPhoneValue   = (string)($lineShipSnapshot['phone'] ?? $lineShipPhoneValue);
                        }

                        $lineShippingAddressStr = trim($lineShipAddressLine1 . (strlen($lineShipAddressLine2) ? " , " . $lineShipAddressLine2 : ''));
                        $lineDeliveryAddress = trim(
                            $lineShippingAddressStr . ", " . $lineShipCity . ", " . $lineShipPostcode . ", " . $lineShipState . " " . $lineShipCountry,
                            " ,"
                        );

                        $liShippingAlloc = $itemShippings[$item->id] ?? 0.0;
                        $liDiscountAlloc = $vSubtotal > 0 ? ($liData['subtotal'] / $vSubtotal) * $vDiscount : 0.0;
                        $liFeeAlloc      = $vSubtotal > 0 ? ($liData['subtotal'] / $vSubtotal) * $vPaymentFee : 0.0;

                        $baseRow = [
                            'vendor_id'             => $vData['vendor_id'],
                            'farm_id'               => $vData['farm_id'],
                            'product_seller'        => $vTitle,
                            'num_box'               => 0,
                            'user_email'            => $billingemail,
                            'billing_first_name'    => $billingfirstname ?: $shippingfirstname,
                            'billing_last_name'     => $billinglastname,
                            'orderId'               => $order->id,
                            'order_number'          => $ordernumber,
                            'order_status'          => $orderstatus,
                            'order_date'            => $orderdate,
                            'customer_note'         => $custnote,
                            'shipping_note'         => $shippingNote,
                            'shipping_method_title' => $shippingmethod,
                            'order_total_amount'    => number_format((float)$vVendorTotal, 2, '.', ''),
                            'billing_company_name'  => $billingcompany,
                            'billing_address'       => $billingaddressStr,
                            'billing_city'          => $billingcity,
                            'billing_state_code'    => $billingstatecode,
                            'billing_postcode'      => $billingpostcode,
                            'billing_country_code'  => $billingcountry,
                            'billing_email'         => $billingemail,
                            'billing_phone'         => $billingphone,
                            'shipping_first_name'   => $lineShipFirstName,
                            'shipping_last_name'    => $lineShipLastName,
                            'shipping_address'      => $lineShippingAddressStr,
                            'shipping_city'         => $lineShipCity,
                            'shipping_state_code'   => $lineShipState,
                            'shipping_postcode'     => $lineShipPostcode,
                            'shipping_country_code' => $lineShipCountry,
                            'deliveryaddress'       => $lineDeliveryAddress,
                            'shippingmethod'        => $shippingmethod,
                            'shippingmethodaddress' => $shippingmethodaddress,
                            'dtimport'              => date("Y-m-d H:i:s"),
                            'shipDay'               => $shipDay,
                            'shipTimeSlot'          => $shipTimeSlot,
                            'shippingMethodJson'    => $shippingMethodJson,
                            'shipping_phone'        => $lineShipPhoneValue,
                            'shipping_cost'         => number_format($liShippingAlloc, 2, '.', ''),
                            'discount_amount'       => number_format($liDiscountAlloc, 2, '.', ''),
                            'payment_fee_amount'    => number_format($liFeeAlloc, 2, '.', ''),
                        ];

                        $parentRow = array_merge($baseRow, [
                            'product_id'  => $item->purchasableId,
                            'item_name'   => $item->description,
                            'quantity'    => $item->qty,
                            'item_cost'   => number_format((float)$item->total, 2, '.', ''),
                            'metadata'    => $metadata,
                            'addonsStatus'=> false,
                        ]);

                        $db->createCommand()->insert('hc_wc_orderlists', $parentRow)->execute();
                        
                        // Add to email data
                        $vendorData[$vTitle]['items'][] = [
                            'name'     => $item->description,
                            'quantity' => $item->qty,
                            'price'    => number_format((float)$item->total, 2, '.', ''),
                        ];

                        // Addon rows
                        $addons = $options['addons'] ?? null;
                        if (is_array($addons) && !empty($addons)) {
                            foreach ($addons as $a) {
                                $addonProductId = (int)($a['id'] ?? 0);
                                $addonProductDetails = Product::find()->id($addonProductId)->status(null)->one();
                                $addonQty   = (int)($a['qty']   ?? 1);
                                $addonPrice = number_format((float)($a['price'] ?? 0), 2, '.', '');
                                $addonMeta  = trim("Addon for: {$item->description} | " . $metadata, ' |');

                                $addonRow = array_merge($baseRow, [
                                    'product_id' => $addonProductId,
                                    'item_name'  => ($addonProductDetails->title ?? 'Addon') . ' (Addon)',
                                    'quantity'   => $addonQty,
                                    'item_cost'  => $addonPrice,
                                    'metadata'   => $addonMeta,
                                    'addonsStatus'=> true,
                                    // Shipping/Discount for addons usually 0 as they are part of the parent's cost often
                                    'shipping_cost' => '0.00',
                                    'discount_amount' => '0.00',
                                    'payment_fee_amount' => '0.00',
                                ]);
                                $db->createCommand()->insert('hc_wc_orderlists', $addonRow)->execute();
                            }
                        }
                    }
                }

                $tx->commit();
                Craft::info('[AFTER_COMPLETE] hc_wc_orderlists transaction committed', __METHOD__);

                // ==========================
                // 4) Payment fee side-table
                // ==========================
                try {
                    // pick last successful purchase
                    $purchaseTx = null;
                    $txs = $order->getTransactions();
                    Craft::info('[AFTER_COMPLETE] Transactions on order: ' . count($txs), __METHOD__);

                    foreach ($txs as $t) {
                        if ($t->status == 'success' && $t->type == 'purchase') {
                            $purchaseTx = $t;
                        }
                    }
                    Craft::info('[AFTER_COMPLETE] Selected purchaseTx id=' . ($purchaseTx->id ?? 'none'), __METHOD__);

                    if ($purchaseTx) {
                        $paymentFeeTotal = 0.0;
                        $pct = null;
                        foreach ($order->getAdjustmentsByType('paymentFee') as $adj) {
                            if ($pct === null && isset($adj->sourceSnapshot['pct'])) {
                                $pct = (float)$adj->sourceSnapshot['pct'];
                            }
                        }

                        // business rules
                        $platformFeeTotal            = 0.06;
                        $additionalPlatformFeeTotal  = 2.00;

                        $now = new \DateTimeImmutable();
                        $data = [
                            'transactionId'         => $purchaseTx->id,
                            'orderId'               => $order->id,
                            'gatewayId'             => $purchaseTx->gatewayId ?? $order->gatewayId ?? 0,
                            'percentage'            => $pct,
                            'feeAmount'             => $paymentFeeTotal,
                            'platformFee'           => $platformFeeTotal,
                            'additionalPlatformFee' => $additionalPlatformFeeTotal,
                            'dateUpdated'           => $now->format('Y-m-d H:i:s'),
                        ];

                        $exists = $db->createCommand("SELECT 1 FROM {{%payment_fee_transactions}} WHERE transactionId = :txId", [
                            ':txId' => $purchaseTx->id
                        ])->queryScalar();

                        if (!$exists) {
                            $data['dateCreated'] = $now->format('Y-m-d H:i:s');
                        }

                        $rows = $db->createCommand()->upsert(
                            '{{%payment_fee_transactions}}',
                            $data,
                            [
                                'gatewayId'             => $data['gatewayId'],
                                'percentage'            => $data['percentage'],
                                'feeAmount'             => $data['feeAmount'],
                                'platformFee'           => $data['platformFee'],
                                'additionalPlatformFee' => $data['additionalPlatformFee'],
                                'dateUpdated'           => $data['dateUpdated'],
                            ]
                        )->execute();

                        Craft::info('[AFTER_COMPLETE] Upsert payment_fee_transactions rows=' . $rows . ' payload=' . Json::encode($data), __METHOD__);
                    }
                } catch (\Throwable $e) {
                    Craft::error('[AFTER_COMPLETE] Failed to persist payment fee transaction: ' . $e->getMessage(), __METHOD__);
                }

                // ==========================
                // 5) Handle addresses: Order keeps originals, create new copies for user
                // ==========================
                // Store IDs for later - we'll null user_id at the VERY END after all operations
                // $originalAddressIds = array_filter([
                //     (int)($order->billingAddressId ?? 0),
                //     (int)($order->shippingAddressId ?? 0)
                // ]);

                // try {
                //     $billingSrcId  = (int)($order->billingAddressId ?? 0);
                //     $shippingSrcId = (int)($order->shippingAddressId ?? 0);
                //     $userId = (int)($user->id ?? 0);

                //     // Create NEW duplicate addresses for the user (so they can reuse/edit them)
                //     $newBillingId  = $billingSrcId  ? self::duplicateAddressForUser($billingSrcId, $userId) : null;
                //     $newShippingId = ($shippingSrcId && $shippingSrcId !== $billingSrcId)
                //         ? self::duplicateAddressForUser($shippingSrcId, $userId)
                //         : null;

                //     Craft::info(sprintf(
                //         '[AFTER_COMPLETE] Order keeps original addresses (billing:%s, shipping:%s). Created new user addresses (billing:%s, shipping:%s).',
                //         $billingSrcId ?: 'n/a', $shippingSrcId ?: 'n/a',
                //         $newBillingId ?: 'n/a', $newShippingId ?: 'n/a'
                //     ), __METHOD__);
                // } catch (\Throwable $e) {
                //     Craft::error('[AFTER_COMPLETE] Address duplication error: ' . $e->getMessage(), __METHOD__);
                // }

                // ==========================
                // 6) Emails
                // ==========================
                try {
                    $shippingTypesArr = array_keys($shippingTypes);
                    if ($deliveryType === null) {
                        $deliveryType = in_array('pickup', $shippingTypesArr, true) ? 'pickup' : 'delivery';
                    }

                    $orderTotalFloat = (float)$order->total;

                    // Collect farm names and per-item farm map from vendorData
                    $farmNames = array_values(array_unique(array_map(fn($vd) => $vd['name'] ?? '', $vendorData)));
                    $farmNames = array_filter($farmNames, fn($n) => $n !== '');

                    // Build purchasableId => farm name map for per-item display
                    $itemFarmMap = [];
                    foreach ($vendorItems as $vTitle => $vData) {
                        foreach ($vData['items'] as $liData) {
                            $itemFarmMap[$liData['item']->purchasableId] = $vTitle;
                        }
                    }

                    Craft::info('[AFTER_COMPLETE] Sending customer email to ' . $billingemail . ' orderNo=' . $ordernumber, __METHOD__);
                    self::sendCustomerEmail($order, $billingemail ?? '', $ordernumber ?? '', $orderTotalFloat ?? 0, $shippingTypesArr ?? [], $deliveryType ?? 'delivery', $farmNames, $itemFarmMap);
                    Craft::info('[AFTER_COMPLETE] Sending admin notification', __METHOD__);
                    self::sendAdminNotification($order, $ordernumber, $orderTotalFloat);
                  
                    foreach ($vendorData as $vd) {
                        $vEmail = $vd['email'] ?? '';
                        $vName  = $vd['name']  ?? 'Vendor';
                 
                        if ($vEmail) {
                            Craft::info('[AFTER_COMPLETE] Sending vendor email to ' . $vEmail . ' (' . $vName . ')', __METHOD__);
                            self::sendVendorEmail($vEmail, $vName, $vd['items'] ?? [], $ordernumber, $order);
                        }
                    }
                } catch (\Throwable $e) {
                    Craft::error('[AFTER_COMPLETE] Email dispatch error: ' . $e->getMessage(), __METHOD__);
                }

                // ==========================
                // 7) Brevo Automation Integration
                // ==========================
                try {
                    Craft::info('[AFTER_COMPLETE] Starting Brevo automation integration for order ' . $ordernumber, __METHOD__);
                    
                    // Prepare order items for Brevo
                    $brevoItems = [];
                    foreach ($lineItems as $item) {
                        $brevoItems[] = [
                            'name' => $item->description,
                            'quantity' => $item->qty,
                            'price' => number_format((float)$item->total, 2, '.', ''),
                            'sku' => $item->sku ?? ''
                        ];
                    }
                    
                    // 1) Add/Update contact with order attributes
                    $contactAttributes = [
                        'FIRSTNAME' => $billingfirstname ?: $shippingfirstname,
                        'LASTNAME' => $billinglastname ?: $shippinglastname,
                        'PHONE' => $billingphone ?: $shipPhone,
                        'LAST_ORDER_DATE' => $orderdate ?? '',
                        'LAST_ORDER_AMOUNT' => $ordertotal ?? '',
                        'LAST_ORDER_NUMBER' => $ordernumber ?? '',
                        'SHIPPING_ADDRESS' => $deliveryaddress ?? '',
                        'DELIVERY_TYPE' => $deliveryType ?? 'delivery'
                    ];
                    
                    // Add contact to Brevo (you can specify list IDs for automation triggers)
                    $contactAdded = \modules\brevo\Module::addContactToAutomation([
                        'email' => $billingemail,
                        'attributes' => $contactAttributes,
                        'listIds' => [] // Add specific list IDs here if needed for automation
                    ]);
                    
                    if ($contactAdded) {
                        Craft::info('[AFTER_COMPLETE] ✅ Brevo contact added/updated: ' . $billingemail, __METHOD__);
                    } else {
                        Craft::warning('[AFTER_COMPLETE] ⚠️ Brevo contact add/update failed for: ' . $billingemail, __METHOD__);
                    }

                   
                    
                    // 2) Track "order_completed" event for automation workflows
                    $eventData = [
                        'order_number' => $ordernumber,
                        'order_id' => (string)$order->id,
                        'order_total' => $ordertotal,
                        'order_date' => $orderdate,
                        'order_status' => $orderstatus,
                        'delivery_type' => $deliveryType ?? 'delivery',
                        'shipping_method' => $shippingmethod,
                        'ship_day' => $shipDay ?? '',
                        'ship_time_slot' => $shipTimeSlot ?? '',
                        'customer_note' => $custnote,
                        'items_count' => count($lineItems),
                        'items' => $brevoItems,
                        'billing_address' => [
                            'first_name' => $billingfirstname,
                            'last_name' => $billinglastname,
                            'address' => $billingaddressStr ?? '',
                            'city' => $billingcity,
                            'state' => $billingstatecode,
                            'postcode' => $billingpostcode,
                            'country' => $billingcountry
                        ],
                        'shipping_address' => [
                            'first_name' => $shippingfirstname,
                            'last_name' => $shippinglastname,
                            'address' => $shippingaddressStr ?? '',
                            'city' => $shippingcity,
                            'state' => $shippingstatecode,
                            'postcode' => $shippingpostcode,
                            'country' => $shippingcountry
                        ]
                    ];
                    
                    // Track event using formatted method
                    $eventTracked = \modules\brevo\Module::trackEventWithFormat([
                        'event_name' => 'order_completed',
                        'identifiers' => [
                            'email_id' => $billingemail ?? '',
                        ],
                        // 'contact_properties' => $contactAttributes,
                        // 'event_properties' => $eventData
                    ]);

                    Craft::info('Brevo event tracked: ' . $eventTracked);
                    if ($eventTracked) {
                        Craft::info('[AFTER_COMPLETE] ✅ Brevo event tracked: order_completed for ' . $billingemail, __METHOD__);
                    } else {
                        Craft::warning('[AFTER_COMPLETE] ⚠️ Brevo event tracking failed for: ' . $billingemail, __METHOD__);
                    }
                    
                    // 3) Optional: Track vendor-specific events for each vendor in the order
                    foreach ($vendorData as $vd) {
                        $vendorName = $vd['name'] ?? 'Unknown Vendor';
                        $vendorEventData = [
                            'order_number' => $ordernumber,
                            'vendor_name' => $vendorName,
                            'items' => $vd['items'] ?? []
                        ];
                        
                        \modules\brevo\Module::trackEvent(
                            $billingemail,
                            'vendor_order_placed',
                            $vendorEventData
                        );
                        
                        Craft::info('[AFTER_COMPLETE] Brevo vendor event tracked for: ' . $vendorName, __METHOD__);
                    }
                    
                    Craft::info('[AFTER_COMPLETE] ✅ Brevo automation integration completed successfully', __METHOD__);
                    
                } catch (\Throwable $e) {
                    Craft::error('[AFTER_COMPLETE] ⚠️ Brevo automation integration error (non-critical): ' . $e->getMessage(), __METHOD__);
                    // Don't fail the entire order process if Brevo fails
                }

                // ==========================
                // 8) Clear cart
                // ==========================
                Commerce::getInstance()->getCarts()->forgetCart();
                Craft::info('[AFTER_COMPLETE] Cart cleared for order number=' . $order->number . ' short=' . $order->shortNumber, __METHOD__);

                // ==========================
                // 9) FINAL: Set user_id to null on original addresses
                // ==========================
                // This MUST be the last operation to ensure nothing restores user_id
                // if (!empty($originalAddressIds)) {
                //     $db->createCommand()
                //         ->update('{{%addresses}}', ['user_id' => null], ['id' => $originalAddressIds])
                //         ->execute();
                //     Craft::info('[AFTER_COMPLETE] Final step: Set user_id=null on original addresses: ' . implode(',', $originalAddressIds), __METHOD__);
                // }

            } catch (\Throwable $e) {
                if (isset($tx) && $tx->isActive) {
                    $tx->rollBack();
                }
                Craft::error('[AFTER_COMPLETE] Failed during hc_wc_orderlists transaction: ' . $e->getMessage(), __METHOD__);
            }
        }
    );
}

/**
 * Send customer email via Brevo
 */
private static function sendCustomerEmailViaBrevo(
    Order $order,
    string $email,
    string $orderNumber,
    float $orderTotal,
    array $shippingTypes = [],
    string $deliveryType = 'delivery',
    array $farmNames = []
): bool {
    try {
        Craft::info('[CUSTOMER_EMAIL] 📧 Preparing customer email for: ' . $email . ' | Order: ' . $orderNumber, __METHOD__);

        // Render HTML content
        $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
            'order' => $order,
            'orderNumber' => $orderNumber,
            'orderTotal' => $orderTotal,
            'shippingTypes' => $shippingTypes,
            'deliveryType' => $deliveryType,
            'type' => 'customer',
            'farmNames' => $farmNames,
            'orderViewUrl' => \craft\helpers\UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
        ]);
        
        Craft::info('[CUSTOMER_EMAIL] ✅ Email template rendered successfully', __METHOD__);

        // Send via Brevo
        $emailParams = [
            'to' => [['email' => $email]],
            'cc' => [['email' => 'nenad.halfacow@gmail.com']],
            'subject' => Craft::t('app', 'Order Confirmation #{number}', ['number' => $orderNumber]),
            'htmlContent' => $htmlContent,
        ];
        
        Craft::info('[CUSTOMER_EMAIL] 📤 Sending email via Brevo to: ' . $email, __METHOD__);
        $result = \modules\brevo\Module::sendBrevoEmail($emailParams);
        
        if ($result) {
            Craft::info('[CUSTOMER_EMAIL] ✅ Email sent successfully to: ' . $email, __METHOD__);
        } else {
            Craft::error('[CUSTOMER_EMAIL] ❌ Email send returned false for: ' . $email, __METHOD__);
        }
        
        return $result;
    } catch (\Throwable $e) {
        Craft::error("[CUSTOMER_EMAIL] ❌ Failed to send customer email via Brevo: {$e->getMessage()} | File: {$e->getFile()} | Line: {$e->getLine()} | Trace: " . $e->getTraceAsString(), __METHOD__);
        return false;
    }
}

    /**
     * Send vendor email via Brevo
     */
    private static function sendVendorEmailViaBrevo(
        string $vendorEmail, 
        string $vendorName, 
        array $items, 
        string $orderNumber, 
        Order $order
    ): bool {
        try {
            if ($vendorEmail === '') {
                return false;
            }

            $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'vendorName' => $vendorName,
                'items' => $items,
                'orderNumber' => $orderNumber,
                'order' => $order,
                'type' => 'vendor',
                'orderViewUrl' => \craft\helpers\UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
            ]);

            return \modules\brevo\Module::sendBrevoEmail([
                'to' => [['email' => $vendorEmail]],
                'cc' => [['email' => 'nenad.halfacow@gmail.com']],
                'subject' => Craft::t('app', 'New Order #{number} for {vendor}', [
                    'number' => $orderNumber,
                    'vendor' => $vendorName
                ]),
                'htmlContent' => $htmlContent
            ]);
        } catch (\Throwable $e) {
            Craft::error("Failed to send vendor email via Brevo: {$e->getMessage()}", __METHOD__);
            return false;
        }
    }

    /**
     * Send admin notification via Brevo
     */
    private static function sendAdminNotificationViaBrevo(
        Order $order, 
        string $orderNumber, 
        float $orderTotal
    ): bool {
        try {
            $adminEmail = Craft::$app->getConfig()->getGeneral()->adminEmail ?? 'nenad.halfacow@gmail.com';
            
            $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'order' => $order,
                'orderNumber' => $orderNumber,
                'orderTotal' => $orderTotal,
                'type' => 'admin',
                'orderViewUrl' => \craft\helpers\UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
            ]);

            return \modules\brevo\Module::sendBrevoEmail([
                'to' => [['email' => $adminEmail]],
                'cc' => [['email' => 'nenad.halfacow@gmail.com']],
                'subject' => Craft::t('app', 'New Order Completed #{number}', ['number' => $orderNumber]),
                'htmlContent' => $htmlContent
            ]);
        } catch (\Throwable $e) {
            Craft::error("Failed to send admin notification via Brevo: {$e->getMessage()}", __METHOD__);
            return false;
        }
    }

    /**
     * Trigger Brevo Automation - Add contact and track purchase event
     */
    private static function triggerBrevoAutomation(
        Order $order,
        string $email,
        string $orderNumber,
        float $orderTotal
    ): bool {
        try {
            Craft::info('[BREVO_AUTOMATION] ========== START BREVO AUTOMATION ==========', __METHOD__);
            Craft::info('[BREVO_AUTOMATION] Order ID: ' . $order->id . ' | Order Number: ' . $orderNumber . ' | Email: ' . $email . ' | Total: $' . $orderTotal, __METHOD__);
         
            // Get customer information
            $customer = $order->customer ?? $order->user;
            $firstName = '';
            $lastName = '';
            $phone = '';

            if ($customer) {
                $firstName = $customer->firstName ?? '';
                $lastName = $customer->lastName ?? '';
            }

            // Get phone from billing address if available
            if ($order->billingAddress) {
                $phone = $order->billingAddress->phone ?? '';
                if (!$firstName && $order->billingAddress->firstName) {
                    $firstName = $order->billingAddress->firstName;
                }
                if (!$lastName && $order->billingAddress->lastName) {
                    $lastName = $order->billingAddress->lastName;
                }
            }

            // Prepare order items data
            $products = [];
            $categories = [];
            $productNames = [];
            $productSkus = [];
            
            foreach ($order->lineItems as $item) {
                $itemName = $item->description ?? $item->sku ?? 'Unknown Product';
                $products[] = $itemName;
                $productNames[] = $itemName;
                $productSkus[] = $item->sku ?? '';
                
                if ($item->purchasable && method_exists($item->purchasable, 'getProduct')) {
                    $product = $item->purchasable->getProduct();
                    if ($product) {
                        foreach ($product->getCategories() as $cat) {
                            $categories[] = $cat->title;
                        }
                    }
                }
            }
            
            // Remove duplicate categories
            $categories = array_unique($categories);

            // Prepare Brevo data in the correct format for Brevo API
            // Format: email, eventName, and properties/attributes
            $brevoData = [
                'email' => 'nenad.halfacow@gmail.com',  // Use email directly, not in identifiers
                'eventName' => 'order_completed',  // Use camelCase eventName
                'properties' => [  // Use 'properties' instead of 'contact_properties'
                    'FIRSTNAME' => $firstName ?: '',
                    'LASTNAME' => $lastName ?: '',
                    'PHONE' => $phone ?: '',
                    'LAST_ORDER_NUMBER' => $orderNumber,
                    'LAST_ORDER_TOTAL' => (string)$orderTotal,
                    'ORDER_ID' => (string)$order->id,
                    'ORDER_DATE' => $order->dateOrdered ? $order->dateOrdered->format('Y-m-d H:i:s') : '',
                ],
                'eventData' => [  // Additional event-specific data
                    'order_id' => $order->id,
                    'order_number' => $orderNumber,
                    'order_total' => $orderTotal,
                    'order_date' => $order->dateOrdered ? $order->dateOrdered->format('Y-m-d H:i:s') : '',
                    'products' => $productNames,
                    'product_skus' => array_filter($productSkus),
                    'categories' => array_values($categories),
                    'line_items_count' => count($order->lineItems),
                ]
            ];

            Craft::info('[BREVO_AUTOMATION] Customer data: FirstName=' . $firstName . ' | LastName=' . $lastName . ' | Phone=' . $phone, __METHOD__);
            Craft::info('[BREVO_AUTOMATION] 📤 Sending data to Brevo for: ' . $email . ' | Data: ' . Json::encode($brevoData), __METHOD__);
            
            $eventResult = \modules\brevo\Module::trackEventWithFormat($brevoData);
            
            if ($eventResult) {
                Craft::info('[BREVO_AUTOMATION] ✅ Event data sent successfully to Brevo', __METHOD__);
            } else {
                Craft::error('[BREVO_AUTOMATION] ❌ Event tracking returned false - check Brevo API response', __METHOD__);
            }

            Craft::info('[BREVO_AUTOMATION] ========== BREVO AUTOMATION COMPLETED ==========', __METHOD__);
            return $eventResult !== false;  // Return actual result, not always true

        } catch (\Throwable $e) {
            Craft::error("[BREVO_AUTOMATION] ❌ FAILED: {$e->getMessage()} | File: {$e->getFile()} | Line: {$e->getLine()} | Trace: " . $e->getTraceAsString(), __METHOD__);
            return false;
        }
    }


    private static function sendCustomerEmail(Order $order, string $email, string $orderNumber, float $orderTotal, array $shippingTypes = [],
        string $deliveryType = 'delivery', array $farmNames = [], array $itemFarmMap = []): bool
    {
        try {

            return Craft::$app->getMailer()
                ->compose()
                ->setTo($email)
                ->setCc('customersupport@farmertofridge.com.au')
                ->setSubject(Craft::t('app', 'Order Confirmation #{number}', ['number' => $orderNumber]))
                ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                    'order' => $order,
                    'orderNumber' => $orderNumber,
                    'orderTotal' => $orderTotal,
                    'shippingTypes' => $shippingTypes,
                    'deliveryType'  => $deliveryType,
                    'type' => 'customer',
                    'farmNames' => $farmNames,
                    'itemFarmMap' => $itemFarmMap,
                    'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
                ]))
                ->send();
        } catch (\Throwable $e) {
            Craft::error("Failed to send customer email: {$e->getMessage()}", __METHOD__);
            return false;
        }
    }

private static function sendVendorEmail(string $vendorEmail, string $vendorName, array $items, string $orderNumber, Order $order): bool
{
    try {
        if($vendorEmail !== "") {
        return Craft::$app->getMailer()
            ->compose()
            ->setTo($vendorEmail)
            ->setCc('customersupport@farmertofridge.com.au')
            ->setSubject(Craft::t('app', 'New Order #{number} for {vendor}', [
                'number' => $orderNumber,
                'vendor' => $vendorName
            ]))
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'vendorName' => $vendorName,
                'items' => $items,
                'orderNumber' => $orderNumber,
                'order' => $order,
                'orderTotal' => (float)$order->total,
                'type' => 'vendor',
                'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
            ]))
            ->send();
        }
          return false;
    } catch (\Throwable $e) {
        Craft::error("Failed to send vendor email: {$e->getMessage()}", __METHOD__);
        return false;
    }
}


/**
 * Send notification to platform admin
 */
private static function sendAdminNotification(Order $order, string $orderNumber, float $orderTotal): bool
{
    try {
        // $settings = Craft::$app->getSystemSettings()->getEmailSettings();
        $adminEmail = Craft::$app->getConfig()->getGeneral()->adminEmail ?? 'customersupport@farmertofridge.com.au';
        
        return Craft::$app->getMailer()
            ->compose()
            ->setTo( $adminEmail)
            ->setCc('customersupport@farmertofridge.com.au')
            ->setSubject(Craft::t('app', 'New Order Completed #{number}', ['number' => $orderNumber]))
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'order' => $order,
                'orderNumber' => $orderNumber,
                'orderTotal' => $orderTotal,
                'type' => 'admin',
               'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true')
            ]))
            ->send();
    } catch (\Throwable $e) {
        Craft::error("Failed to send admin notification: {$e->getMessage()}", __METHOD__);
        return false;
    }
}
    private static function _buildLineItemMetadata(array $options, string $itemDescription, array &$shippingTypes): string
    {
        $formattedSelections = [];

        // 1. Packing Selection
        if (!empty($options['packingSelection'])) {
            $packing = $options['packingSelection'];
            $type    = isset($packing['type'][0]) ? $packing['type'][0] : '';
            $name    = $packing['name'] ?? '';
            $price   = isset($packing['price']) ? (float)$packing['price'] : 0;
            $formatted = "Packing: {$name}";
            if ($type) { $formatted .= " ({$type})"; }
            if ($price > 0) { $formatted .= " - +{$price}"; }
            $formattedSelections[] = $formatted;
        }

        // 2. Shipping Type
        if (!empty($options['shippingType'])) {
            $formattedSelections[] = "Shipping: " . ucfirst($options['shippingType']);
            $shippingTypes[$options['shippingType']] = true;
        }

        // 3. Whole Animal Cut Selections
        $cutSelections = $options['wholeAnimalCutSelections'] ?? [];
        if (!empty($cutSelections) && is_array($cutSelections)) {
            foreach ($cutSelections as $selection) {
                $type = $selection['type']   ?? null;
                $opt  = $selection['option'] ?? null;
                if ($type && $opt) {
                    $formattedSelections[] = "{$type}: {$opt}";
                }
            }
        }

        // 4. Other options
        if (!empty($options['portion']))          { $formattedSelections[] = "Packing Options: Packed for {$options['portion']}"; }
        if (!empty($options['addToBox']))         { $formattedSelections[] = "Add to your box!: {$options['addToBox']}"; }
        if (!empty($options['bones']))            { $formattedSelections[] = "Bones: {$options['bones']}"; }
        if (!empty($options['deliveryOrPickup'])) { $formattedSelections[] = "Delivery or Pickup: {$options['deliveryOrPickup']}"; }

        return implode(' | ', $formattedSelections);
    }
}
