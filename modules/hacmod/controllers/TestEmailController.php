<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\commerce\elements\Order;
use yii\web\Response;

class TestEmailController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function beforeAction($action): bool
    {
        // Allow open URL-based test endpoints without CSRF token.
        if (in_array($action->id, ['open-order-confirmation', 'open-farmer-order-confirmation', 'order-confirmation'], true)) {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * Test email configuration
     */
    public function actionIndex(): Response
    {
        $mailer = Craft::$app->getMailer();
        $transport = $mailer->getTransport();
        
        $info = [
            'Transport Class' => get_class($transport),
            'From Email' => App::env('DEFAULT_FROM_EMAIL'),
            'Admin Email' => App::env('ADMIN_EMAIL'),
            'Environment' => App::env('CRAFT_ENVIRONMENT'),
        ];
        
        return $this->asJson([
            'success' => true,
            'mailer_info' => $info,
        ]);
    }
    
    /**
     * Send a test email
     */
    public function actionSend(): Response
    {
        try {
            $to = Craft::$app->getRequest()->getParam('to', 'test@example.com');
            
            $sent = Craft::$app->getMailer()
                ->compose()
                ->setFrom([App::env('DEFAULT_FROM_EMAIL') => 'Test'])
                ->setTo($to)
                ->setSubject('Test Email from Craft CMS')
                ->setHtmlBody('<h1>Test Email</h1><p>This is a test email from your Craft CMS installation.</p>')
                ->send();
            
            return $this->asJson([
                'success' => $sent,
                'message' => $sent ? 'Email sent successfully!' : 'Email send returned false',
                'to' => $to
            ]);
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * Send a test order confirmation email using a real order
     * Usage: /test-email/order-confirmation?to=email@example.com&orderNumber=ABC123
     *   - to: recipient email (required)
     *   - orderNumber: specific order number (optional, uses latest completed order if omitted)
     */
    public function actionOrderConfirmation(): Response
    {
        try {
            $req = Craft::$app->getRequest();
            $to = $req->getParam('to');
            $orderNumber = $req->getParam('orderNumber');

            if (!$to) {
                return $this->asJson(['success' => false, 'error' => 'Missing "to" parameter']);
            }

            // Find the order
            $db = Craft::$app->getDb();
            $order = null;
            if ($orderNumber) {
                // Try Commerce order lookups
                $order = Order::find()->status(null)->shortNumber($orderNumber)->one()
                    ?: Order::find()->status(null)->number($orderNumber)->one()
                    ?: Order::find()->status(null)->reference($orderNumber)->one();

                // If not found, try looking up via hc_wc_orderlists to get the Commerce orderId
                if (!$order) {
                    $wcRow = $db->createCommand(
                        "SELECT orderId, order_number FROM hc_wc_orderlists WHERE order_number = :num LIMIT 1",
                        [':num' => $orderNumber]
                    )->queryOne();

                    if ($wcRow && !empty($wcRow['orderId'])) {
                        $order = Order::find()->status(null)->id((int)$wcRow['orderId'])->one();
                    }
                }

                if (!$order) {
                    return $this->asJson([
                        'success' => false,
                        'error' => 'Order not found in Commerce. Tried shortNumber, number, reference, and hc_wc_orderlists lookup.',
                        'searchedFor' => $orderNumber,
                    ]);
                }
            } else {
                // Get the latest completed order
                $order = Order::find()->isCompleted(true)->orderBy('dateOrdered DESC')->one();
                if (!$order) {
                    return $this->asJson(['success' => false, 'error' => 'No completed orders found']);
                }
            }

            // Get farm names from hc_wc_orderlists
            $farmNames = [];
            $itemFarmMap = []; // purchasableId => farm name

            $wcRows = $db->createCommand(
                "SELECT product_id, product_seller FROM hc_wc_orderlists WHERE order_number = :num AND product_seller IS NOT NULL AND product_seller != ''",
                [':num' => $order->number]
            )->queryAll();

            if (empty($wcRows)) {
                $wcRows = $db->createCommand(
                    "SELECT product_id, product_seller FROM hc_wc_orderlists WHERE order_number = :num AND product_seller IS NOT NULL AND product_seller != ''",
                    [':num' => $order->shortNumber]
                )->queryAll();
            }

            foreach ($wcRows as $wc) {
                $itemFarmMap[(int)$wc['product_id']] = $wc['product_seller'];
            }
            $farmNames = array_values(array_unique(array_filter(array_column($wcRows, 'product_seller'))));

            // Render the email
            $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'order' => $order,
                'orderNumber' => $order->shortNumber ?: $order->number,
                'orderTotal' => (float)$order->total,
                'shippingTypes' => [],
                'deliveryType' => 'delivery',
                'type' => 'customer',
                'farmNames' => $farmNames,
                'itemFarmMap' => $itemFarmMap,
                'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $order->shortNumber . '?success=true'),
            ]);

            // Send
            $sent = Craft::$app->getMailer()
                ->compose()
                ->setTo($to)
                ->setSubject('TEST - Order Confirmation #' . ($order->shortNumber ?: $order->number))
                ->setHtmlBody($htmlContent)
                ->send();

            // Debug: gather all available customer data
            $billingAddr = $order->billingAddress;
            $shippingAddr = $order->shippingAddress;

            $debug = [
                'billing' => $billingAddr ? [
                    'fullName' => $billingAddr->fullName ?? null,
                    'firstName' => $billingAddr->firstName ?? null,
                    'lastName' => $billingAddr->lastName ?? null,
                    'phone' => $billingAddr->phone ?? null,
                    'addressLine1' => $billingAddr->addressLine1 ?? null,
                ] : 'NO BILLING ADDRESS',
                'shipping' => $shippingAddr ? [
                    'fullName' => $shippingAddr->fullName ?? null,
                    'firstName' => $shippingAddr->firstName ?? null,
                    'lastName' => $shippingAddr->lastName ?? null,
                    'phone' => $shippingAddr->phone ?? null,
                    'addressLine1' => $shippingAddr->addressLine1 ?? null,
                ] : 'NO SHIPPING ADDRESS',
                'orderEmail' => $order->email ?? null,
                'billingAddressId' => $order->billingAddressId ?? null,
                'shippingAddressId' => $order->shippingAddressId ?? null,
            ];

            return $this->asJson([
                'success' => $sent,
                'message' => $sent ? 'Order confirmation email sent!' : 'Email send returned false',
                'to' => $to,
                'orderNumber' => $order->shortNumber ?: $order->number,
                'commerceNumber' => $order->number,
                'orderTotal' => (float)$order->total,
                'farmNames' => $farmNames,
                'debug' => $debug,
            ]);
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    /**
     * Open route: Send order confirmation email to any custom recipient using orderId.
     * Usage: /open/order-confirmation?to=email@example.com&orderId=12345
     *   - to: recipient email (required)
     *   - orderId: Commerce order id OR order number/short number/reference OR hc_wc_orderlists id (required)
     */
    public function actionOpenOrderConfirmation(): Response
    {
        try {
            $req = Craft::$app->getRequest();
            $to = trim((string)$req->getParam('to', ''));
            $orderIdParam = trim((string)$req->getParam('orderId', ''));

            if ($to === '') {
                return $this->asJson(['success' => false, 'error' => 'Missing "to" parameter']);
            }
            if ($orderIdParam === '') {
                return $this->asJson(['success' => false, 'error' => 'Missing "orderId" parameter']);
            }

            $db = Craft::$app->getDb();
            $order = null;

            // 1) Try direct Commerce id if numeric
            if (ctype_digit($orderIdParam)) {
                $order = Order::find()->status(null)->id((int)$orderIdParam)->one();
            }

            // 2) Try as order numbers/references
            if (!$order) {
                $order = Order::find()->status(null)->shortNumber($orderIdParam)->one()
                    ?: Order::find()->status(null)->number($orderIdParam)->one()
                    ?: Order::find()->status(null)->reference($orderIdParam)->one();
            }

            // 3) Try hc_wc_orderlists mapping (row id/orderId/order_number)
            if (!$order) {
                $where = 'order_number = :orderNumber';
                $params = [':orderNumber' => $orderIdParam];
                if (ctype_digit($orderIdParam)) {
                    $where = '(id = :rowId OR orderId = :commerceId OR order_number = :orderNumber)';
                    $params[':rowId'] = (int)$orderIdParam;
                    $params[':commerceId'] = (int)$orderIdParam;
                }

                $wcRow = $db->createCommand(
                    "SELECT id, orderId, order_number FROM hc_wc_orderlists WHERE {$where} LIMIT 1",
                    $params
                )->queryOne();

                if ($wcRow) {
                    if (!empty($wcRow['orderId'])) {
                        $order = Order::find()->status(null)->id((int)$wcRow['orderId'])->one();
                    }
                    if (!$order && !empty($wcRow['order_number'])) {
                        $mappedNumber = (string)$wcRow['order_number'];
                        $order = Order::find()->status(null)->shortNumber($mappedNumber)->one()
                            ?: Order::find()->status(null)->number($mappedNumber)->one()
                            ?: Order::find()->status(null)->reference($mappedNumber)->one();
                    }
                }
            }

            if (!$order) {
                return $this->asJson([
                    'success' => false,
                    'error' => 'Order not found for provided orderId.',
                    'orderId' => $orderIdParam,
                ]);
            }

            // Get farm names from hc_wc_orderlists
            $farmNames = [];
            $itemFarmMap = [];

            $wcRows = $db->createCommand(
                "SELECT product_id, product_seller FROM hc_wc_orderlists WHERE order_number = :num AND product_seller IS NOT NULL AND product_seller != ''",
                [':num' => $order->number]
            )->queryAll();

            if (empty($wcRows) && !empty($order->shortNumber)) {
                $wcRows = $db->createCommand(
                    "SELECT product_id, product_seller FROM hc_wc_orderlists WHERE order_number = :num AND product_seller IS NOT NULL AND product_seller != ''",
                    [':num' => $order->shortNumber]
                )->queryAll();
            }

            foreach ($wcRows as $wc) {
                $itemFarmMap[(int)$wc['product_id']] = $wc['product_seller'];
            }
            $farmNames = array_values(array_unique(array_filter(array_column($wcRows, 'product_seller'))));

            $publicOrderNumber = $order->shortNumber ?: $order->number;

            $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                'order' => $order,
                'orderNumber' => $publicOrderNumber,
                'orderTotal' => (float)$order->total,
                'shippingTypes' => [],
                'deliveryType' => 'delivery',
                'type' => 'customer',
                'farmNames' => $farmNames,
                'itemFarmMap' => $itemFarmMap,
                'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $publicOrderNumber . '?success=true'),
            ]);

            $sent = Craft::$app->getMailer()
                ->compose()
                ->setTo($to)
                ->setSubject('Order Confirmation #' . $publicOrderNumber)
                ->setHtmlBody($htmlContent)
                ->send();

            return $this->asJson([
                'success' => $sent,
                'message' => $sent ? 'Order confirmation email sent!' : 'Email send returned false',
                'to' => $to,
                'orderId' => $orderIdParam,
                'orderNumber' => $publicOrderNumber,
                'commerceOrderId' => (int)$order->id,
                'commerceNumber' => $order->number,
                'orderTotal' => (float)$order->total,
            ]);
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    /**
     * Open route: Send farmer/vendor order confirmation email(s) using orderId.
     * Usage: /open/farmer-order-confirmation?orderId=12345[&to=email1@example.com,email2@example.com]
     *   - orderId: Commerce order id OR order number/short number/reference OR hc_wc_orderlists id (required)
     *   - to: optional comma-separated recipient list. If omitted, farm contact emails are auto-resolved.
     */
    public function actionOpenFarmerOrderConfirmation(): Response
    {
        try {
            $req = Craft::$app->getRequest();
            $orderIdParam = trim((string)$req->getParam('orderId', ''));
            $toRaw = trim((string)$req->getParam('to', ''));

            if ($orderIdParam === '') {
                return $this->asJson(['success' => false, 'error' => 'Missing "orderId" parameter']);
            }

            $order = $this->resolveOrderFromParam($orderIdParam);
            if (!$order) {
                return $this->asJson([
                    'success' => false,
                    'error' => 'Order not found for provided orderId.',
                    'orderId' => $orderIdParam,
                ]);
            }

            $recipients = [];
            if ($toRaw !== '') {
                foreach (preg_split('/[\s,;]+/', $toRaw, -1, PREG_SPLIT_NO_EMPTY) as $email) {
                    $email = trim((string)$email);
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($email)] = [
                            'email' => $email,
                            'vendorName' => 'Farmer',
                        ];
                    }
                }
            } else {
                foreach ($this->collectFarmerRecipientsFromOrder($order) as $recipient) {
                    $recipients[strtolower($recipient['email'])] = $recipient;
                }
            }

            if (empty($recipients)) {
                return $this->asJson([
                    'success' => false,
                    'error' => 'No farmer recipient emails found for this order.',
                    'orderId' => $orderIdParam,
                ]);
            }

            $publicOrderNumber = $order->shortNumber ?: $order->number;
            $sent = [];
            $failed = [];

            foreach (array_values($recipients) as $recipient) {
                $vendorName = (string)($recipient['vendorName'] ?? 'Farmer');
                $email = (string)($recipient['email'] ?? '');
                if ($email === '') {
                    continue;
                }

                $htmlContent = Craft::$app->getView()->renderTemplate('_email/orderConfirmation', [
                    'vendorName' => $vendorName,
                    'order' => $order,
                    'orderNumber' => $publicOrderNumber,
                    'orderTotal' => (float)$order->total,
                    'type' => 'vendor',
                    'orderViewUrl' => UrlHelper::siteUrl('shop/customer/orders/' . $publicOrderNumber . '?success=true'),
                ]);

                $ok = Craft::$app->getMailer()
                    ->compose()
                    ->setTo($email)
                    ->setSubject('New Order #' . $publicOrderNumber . ' for ' . $vendorName)
                    ->setHtmlBody($htmlContent)
                    ->send();

                if ($ok) {
                    $sent[] = $email;
                } else {
                    $failed[] = $email;
                }
            }

            return $this->asJson([
                'success' => !empty($sent) && empty($failed),
                'orderId' => $orderIdParam,
                'orderNumber' => $publicOrderNumber,
                'commerceOrderId' => (int)$order->id,
                'sentCount' => count($sent),
                'failedCount' => count($failed),
                'sent' => $sent,
                'failed' => $failed,
            ]);
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    private function resolveOrderFromParam(string $orderIdParam): ?Order
    {
        $orderIdParam = trim($orderIdParam);
        if ($orderIdParam === '') {
            return null;
        }

        $db = Craft::$app->getDb();
        $order = null;

        if (ctype_digit($orderIdParam)) {
            $order = Order::find()->status(null)->id((int)$orderIdParam)->one();
        }

        if (!$order) {
            $order = Order::find()->status(null)->shortNumber($orderIdParam)->one()
                ?: Order::find()->status(null)->number($orderIdParam)->one()
                ?: Order::find()->status(null)->reference($orderIdParam)->one();
        }

        if (!$order) {
            $where = 'order_number = :orderNumber';
            $params = [':orderNumber' => $orderIdParam];
            if (ctype_digit($orderIdParam)) {
                $where = '(id = :rowId OR orderId = :commerceId OR order_number = :orderNumber)';
                $params[':rowId'] = (int)$orderIdParam;
                $params[':commerceId'] = (int)$orderIdParam;
            }

            $wcRow = $db->createCommand(
                "SELECT id, orderId, order_number FROM hc_wc_orderlists WHERE {$where} LIMIT 1",
                $params
            )->queryOne();

            if ($wcRow) {
                if (!empty($wcRow['orderId'])) {
                    $order = Order::find()->status(null)->id((int)$wcRow['orderId'])->one();
                }
                if (!$order && !empty($wcRow['order_number'])) {
                    $mappedNumber = (string)$wcRow['order_number'];
                    $order = Order::find()->status(null)->shortNumber($mappedNumber)->one()
                        ?: Order::find()->status(null)->number($mappedNumber)->one()
                        ?: Order::find()->status(null)->reference($mappedNumber)->one();
                }
            }
        }

        return $order;
    }

    /**
     * Resolve unique farmer emails for an order from product->farm->contactDetails.
     *
     * @return array<int,array{email:string,vendorName:string}>
     */
    private function collectFarmerRecipientsFromOrder(Order $order): array
    {
        $recipientMap = [];

        foreach ($order->getLineItems() as $lineItem) {
            $variant = $lineItem->getPurchasable();
            $product = $variant ? $variant->getProduct() : null;
            if (!$product) {
                continue;
            }

            $ownerHandle = trim((string)($product->productOwner ?? ''));
            if ($ownerHandle === '') {
                continue;
            }

            $dynamicField = $ownerHandle . 'Id';
            if (!isset($product->$dynamicField)) {
                continue;
            }

            $farm = null;
            try {
                $relation = $product->$dynamicField;
                if ($relation && method_exists($relation, 'one')) {
                    $farm = $relation->one();
                }
            } catch (\Throwable $e) {
                $farm = null;
            }
            if (!$farm) {
                continue;
            }

            $vendorName = trim((string)($farm->title ?? 'Farmer'));
            $email = '';
            try {
                $contact = $farm->contactDetails->one();
                $email = trim((string)($contact->email ?? ''));
            } catch (\Throwable $e) {
                $email = '';
            }
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $recipientMap[strtolower($email)] = [
                'email' => $email,
                'vendorName' => $vendorName !== '' ? $vendorName : 'Farmer',
            ];
        }

        return array_values($recipientMap);
    }
}
