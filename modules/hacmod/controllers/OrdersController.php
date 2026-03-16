<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\commerce\elements\Variant;
use craft\commerce\models\Transaction;
use craft\elements\MatrixBlock;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Yii;
use craft\web\Controller;
use craft\elements\Entry;
use craft\elements\User;
use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Product;
use craft\commerce\elements\Order;
use craft\helpers\Json;
use \craft\elements\Address;
use modules\hacmod\CustomFunctions;
use yii\caching\TagDependency;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\db\Query;
use yii\web\ForbiddenHttpException;
use yii\db\Expression;
use craft\web\View;
use craft\commerce\elements\Order as CommerceOrder;
use craft\commerce\records\Transaction as TransactionRecord;
// namespace app\controllers;
// // use Craft;
// use yii\web\Controller;
// use modules\custommodule\BrevoService;


class OrdersController extends Controller
{
    private const DEFAULT_PLATFORM_COST = 6.6;
    private const INVOICE_ALLOWED_EMAILS = [
        'nenad.halfacow@gmail.com',
        'moo@halfacow.farm',
        'hello@prospecthouse.com.au',
    ];
    private const INVOICE_MANAGE_ALLOWED_EMAILS = [
        'nenad.halfacow@gmail.com',
        'moo@halfacow.farm',
    ];

    private $currentUser;
    private $vendor;

    protected array|int|bool $allowAnonymous = true;

    public function init(): void
    {
        parent::init();

        $this->currentUser = Craft::$app->getUser()->getIdentity();

        if ($this->currentUser) {
            // Try getting vendor the same way as the template does
            $vendorRelation = $this->currentUser->vendorId;

            if ($vendorRelation) {
                // If it's already loaded as a collection/array, get first item
                if (is_array($vendorRelation)) {
                    $this->vendor = $vendorRelation[0] ?? null;
                } elseif ($vendorRelation instanceof \Traversable && method_exists($vendorRelation, 'one')) {
                    $this->vendor = $vendorRelation->one();
                } elseif (is_object($vendorRelation) && !method_exists($vendorRelation, 'one')) {
                    // It's already a vendor object
                    $this->vendor = $vendorRelation;
                } else {
                    $this->vendor = null;
                }
            } else {
                $this->vendor = null;
            }
        } else {
            $this->vendor = null;
        }
    }

    private function isInvoiceSuperAdmin(): bool
    {
        $this->requireLogin();
        $user = Craft::$app->getUser()->getIdentity();
        $email = mb_strtolower(trim((string)($user->email ?? '')));
        return in_array($email, self::INVOICE_ALLOWED_EMAILS, true);
    }

    private function requireInvoiceSuperAdmin(): void
    {
        if (!$this->isInvoiceSuperAdmin()) {
            throw new ForbiddenHttpException('You are not allowed to access this page.');
        }
    }

    private function canManageInvoiceAdminSections(): bool
    {
        $this->requireLogin();
        $user = Craft::$app->getUser()->getIdentity();
        $email = mb_strtolower(trim((string)($user->email ?? '')));
        return in_array($email, self::INVOICE_MANAGE_ALLOWED_EMAILS, true);
    }

    private function requireInvoiceAdminManager(): void
    {
        if (!$this->canManageInvoiceAdminSections()) {
            throw new ForbiddenHttpException('You are not allowed to access this page.');
        }
    }

    private function getCurrentVendorEntryId(): int
    {
        if (is_object($this->vendor) && isset($this->vendor->id)) {
            return (int)$this->vendor->id;
        }
        if (is_array($this->vendor) && !empty($this->vendor['id'])) {
            return (int)$this->vendor['id'];
        }
        return 0;
    }

    /**
     * Returns farm IDs the current user is allowed to see in invoice exports.
     * Super admins get all farms (empty array means no farm restriction is needed).
     */
    private function getScopedInvoiceFarmIds(bool $isSuperAdmin): array
    {
        if ($isSuperAdmin) {
            return [];
        }

        $vendorEntryId = $this->getCurrentVendorEntryId();
        if ($vendorEntryId <= 0) {
            return [];
        }

        return \craft\elements\Entry::find()
            ->section('businesses')
            ->type('farm')
            ->status(null)
            ->vendorId($vendorEntryId)
            ->ids();
    }

    public function actionArchiveRows(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $rows = $request->getBodyParam('rows');

        if ($rows) {
            foreach ($rows as $row) {
                $archivedOrder = new ArchivedOrder();
                $archivedOrder->id = $row['id'];
                $archivedOrder->customerName = $row['customerName'];
                $archivedOrder->product = $row['product'];
                $archivedOrder->orderPlaced = $row['orderPlaced'];
                $archivedOrder->price = $row['price'];
                $archivedOrder->weightQuantity = $row['weightQuantity'];
                $archivedOrder->address = $row['address'];
                $archivedOrder->orderNumber = $row['orderNumber'];
                $archivedOrder->customerNotes = $row['customerNotes'];
                $archivedOrder->save();
            }
            return $this->asJson(['success' => true]);
        }

        return $this->asJson(['success' => false, 'message' => 'No rows data received.']);
    }

    public function actionProcessInput()
    {
        $this->requirePostRequest();
        $request = Craft::$app->request;
        $inputData = $request->getBodyParam('inputData');

        return $this->redirect(['display-input', 'inputData' => $inputData]);
    }



    public function actionOrders()
    {

        $orders = Entry::find()
            ->section('orders')
            ->orderBy('postDate desc')
            ->all();

        return $this->renderTemplate('_vendor/orders/index', [
            'orders' => $orders,
        ]);
    }

    public function actionExport($id)
    {
        $run = CustomFunctions::getOrderRun($id);

        // Prepare the export data and set appropriate headers

        return $this->render('export', ['run' => $run]);
    }

    public function actionList()
    {
        $runs = CustomFunctions::butcherGetOrders(Yii::$app->user->identity->getId());

        return $this->render('list', ['runs' => $runs]);
    }

    public static function getOrderRun($id)
    {
        return $id == null ? null : Entry::find()->section('orderRun')->id($id)->one();
    }

    public function actionSaveTrackingCodes()
    {
        $this->requireAcceptsJson();
        $this->requirePostRequest();

        // Get the already-decoded array directly
        $arr = Craft::$app->request->getBodyParam('arr');

        foreach ($arr as $order) {
            $orderId = $order['id'];
            $trackingCode = $order['tracking_code'] ?? null;

            if ($trackingCode !== null) {
                Craft::$app->db->createCommand()
                    ->update('hc_wc_orderlists', [
                        'tracking_code' => $trackingCode,
                    ], ['id' => $orderId])
                    ->execute();
            }
        }

        return $this->asJson(['success' => true, 'message' => 'Tracking codes saved.']);
    }

    // public function actionExportCsva()
    // {
    //     $runId = craft()->request->getParam('id');
    //     $run = OrderRunQuery::create()->findOne($runId);

    //     if (!$run) {
    //         throw new HttpException(404, 'Run not found.');
    //     }

    //     $filename = "run_{$runId}.csv";
    //     $tempFile = tempnam(sys_get_temp_dir(), 'runData_');

    //     $handle = fopen($tempFile, 'w+');
    //     // Add headers
    //     fputcsv($handle, ['ID', 'Status', 'Date', 'Farm', 'Orders', 'Weight']);

    //     // Add row data
    //     fputcsv($handle, [
    //         $run->id,
    //         $run->status,
    //         $run->date,
    //         $run->farm->name,
    //         // ... Add other fields as necessary
    //     ]);

    //     fclose($handle);

    //     // Set headers to force download
    //     craft()->request->sendFile($filename, file_get_contents($tempFile), [], true);

    //     // Delete temporary file
    //     unlink($tempFile);
    // }

    // public function actionTestexportcsv($vid,$rid,$filename)


    public function actionExportordercsv($vid, $rid, $filename, $type)
    {
        // Build safe path + ensure dir exists
        $safeName  = str_replace('/', '_', $filename);
        $dir       = 'web/run_customer_orders';
        if (!file_exists($dir)) {
            mkdir($dir, 0777, true);
        }
        $filepath  = "{$dir}/{$vid}-{$type}-{$safeName}.csv";
        $file      = fopen($filepath, 'w+');

        // Base query
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid])
            // Sort by billing_city, fallback to shipping_city if billing empty
            ->orderBy(new Expression("COALESCE(NULLIF(billing_city,''), shipping_city) ASC"));

        // Helper: prefer billing value, fallback to shipping value
        $prefer = static function (array $row, string $billingKey, string $shippingKey, string $default = ''): string {
            $b = trim((string)($row[$billingKey] ?? ''));
            if ($b !== '') return $b;
            $s = trim((string)($row[$shippingKey] ?? ''));
            return $s !== '' ? $s : $default;
        };

        if ($type === 'delivery') {
            // Header for delivery CSV
            fputcsv($file, [
                'Name',
                'Company',
                'Address',
                'Address2',
                'Suburb',
                'State',
                'Postcode',
                'Phone',
                'Time Window Start',
                'Time Window End',
                'Delivery Date',
                'Instructions',
                'Shipping Note',
                'Invoice',
                'Item Name',
                'SKU',
                'Serial',
                'Production Date',
                'Consolidation Depot'
            ]);

            foreach ($query->all() as $row) {
                $first    = $prefer($row, 'billing_first_name',   'shipping_first_name');
                $last     = $prefer($row, 'billing_last_name',    'shipping_last_name');
                $custname = trim($first . ' ' . $last);

                $company  = $prefer($row, 'billing_company_name', 'shipping_company_name');
                $address1 = $prefer($row, 'billing_address',      'shipping_address');
                $city     = $prefer($row, 'billing_city',         'shipping_city');
                $state    = $prefer($row, 'billing_state_code',   'shipping_state_code');
                $postcode = $prefer($row, 'billing_postcode',     'shipping_postcode');
                $phone    = $prefer($row, 'billing_phone',        'shipping_phone');

                fputcsv($file, [
                    $custname,
                    $company,
                    $address1,
                    '',
                    $city,
                    $state,
                    $postcode,
                    $phone,
                    '',
                    '',
                    '',                                // Time windows + date (blank)
                    $row['customer_note'] ?? '',
                    $row['shipping_note'] ?? '',
                    $row['order_number'] ?? '',
                    $row['item_name'] ?? '',
                    self::resolveSkuForRow($row),
                    '',
                    '',
                    ''                                 // Serial, Production Date, Depot (blank)
                ]);
            }
        } else {
            fputcsv($file, [
                'Order Number',
                'Customer Name',
                'Product Name',
                'Phone Number',
                'Address',
                'Postcode',
                'City',
                'State',
                'Customer Notes',
                'Shipping Note',
                'Manifest Date',
                'SKU',
                'Quantity',
                'Price',
                'Price Total',
                'Order Status'
            ]);


            foreach ($query->all() as $row) {
                $first    = $prefer($row, 'billing_first_name',   'shipping_first_name');
                $last     = $prefer($row, 'billing_last_name',    'shipping_last_name');
                $custname = trim($first . ' ' . $last);

                $address1 = $prefer($row, 'billing_address',      'shipping_address');
                $city     = $prefer($row, 'billing_city',         'shipping_city');
                $state    = $prefer($row, 'billing_state_code',   'shipping_state_code');
                $postcode = $prefer($row, 'billing_postcode',     'shipping_postcode');
                $phone    = $prefer($row, 'billing_phone',        'shipping_phone');
                $shipDay  = $prefer($row, 'shipDay', 'shipDay');
                if ($shipDay) {
                    $orderDate = $row['order_date'] ?? date('Y-m-d');

                    $manifest_date = self::calculateNextManifestDate($orderDate, $shipDay);
                }

                $qty   = (int)($row['quantity'] ?? 1);
                $boxes = (int)($row['num_box']  ?? 1);
                $lines = max($qty * $boxes, 1);

                // Lookup SKU (portion-aware for whole animals)
                $sku = self::resolveSkuForRow($row);

                // Calculate price values
                $itemCost = (float)($row['item_cost'] ?? 0);
                $priceTotal = (float)($row['order_total_amount'] ?? ($itemCost * $qty));

                for ($x = 1; $x <= $lines; $x++) {
                    fputcsv($file, [
                        $row['order_number'] ?? '',
                        $custname,
                        $row['item_name'] ?? '',
                        $phone,
                        $address1,
                        $postcode,
                        $city,
                        $state,
                        $row['customer_note'] ?? '',
                        $row['shipping_note'] ?? '',
                        $manifest_date ?? '',
                        $sku,
                        $qty,
                        number_format($itemCost, 2, '.', ''),
                        number_format($priceTotal, 2, '.', ''),
                        $row['order_status'] ?? ''
                    ]);
                }
            }
        }

        fclose($file);

        // Stream + cleanup
        if (file_exists($filepath)) {
            header('Content-Description: File Transfer');
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="' . basename($filepath) . '"');
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            header('Content-Length: ' . filesize($filepath));
            readfile($filepath);
            unlink($filepath);
            exit;
        }
    }
    private function calculateNextManifestDate($orderDate, $preferredDay)
    {
        $orderTimestamp = strtotime($orderDate);
        $preferredDay = strtolower(trim($preferredDay));

        // Map day names to PHP's day representations
        $dayMap = [
            'monday' => 'monday',
            'tuesday' => 'tuesday',
            'wednesday' => 'wednesday',
            'thursday' => 'thursday',
            'friday' => 'friday',
            'saturday' => 'saturday',
            'sunday' => 'sunday'
        ];

        // If no preferred day or invalid day, use next available shipping day
        if (empty($preferredDay) || !isset($dayMap[$preferredDay])) {
            // You might want to set a default day here, e.g., next Friday
            return date('Y-m-d', strtotime('next friday', $orderTimestamp));
        }

        // Calculate next occurrence of the preferred day
        $nextDate = strtotime("next " . $dayMap[$preferredDay], $orderTimestamp);

        return date('Y-m-d', $nextDate);
    }

    /**
     * Resolve the SKU for an order-list row.
     * For wholeAnimal products the SKU depends on the portion size stored in metadata.
     * For all other products, use the variant's default SKU.
     */
    private static function resolveSkuForRow(array $row): string
    {
        if (empty($row['product_id'])) {
            return '';
        }

        $variant = Variant::find()->id($row['product_id'])->one();
        if (!$variant) {
            return '';
        }

        $product = $variant->getProduct();
        if (!$product) {
            return '';
        }

        // Non-whole-animal: use the product's SKU if set
        if ($product->type->handle !== 'wholeAnimal') {
            return $product->sku ?? '';
        }

        // Whole animal: resolve portion-specific SKU from metadata
        $portionMap = [
            'whole' => '1', 'half' => '2', 'quarter' => '4', 'eighth' => '8',
            '1' => '1', '2' => '2', '4' => '4', '8' => '8',
            '1/2' => '2', '1/4' => '4', '1/8' => '8',
        ];

        $metadata = strtolower(trim((string)($row['metadata'] ?? $row['metadeta'] ?? '')));
        $portionKey = null;

        // Try: "packing options: packed for <portion>"
        if ($metadata !== '' && preg_match('/packing options:\\s*packed for\\s*([^|]+)/', $metadata, $m)) {
            $raw = trim($m[1]);
            if (preg_match('/\\b(1\\/8|1\\/4|1\\/2|whole|half|quarter|eighth|8|4|2|1)\\b/', $raw, $m2)) {
                $portionKey = $portionMap[$m2[1]] ?? null;
            } else {
                $portionKey = $portionMap[$raw] ?? (ctype_digit($raw) ? $raw : null);
            }
        }

        // Fallback: "packed for <portion>"
        if (!$portionKey && $metadata !== '' && preg_match('/packed for\\s*([^|]+)/', $metadata, $m)) {
            $raw = trim($m[1]);
            if (preg_match('/\\b(1\\/8|1\\/4|1\\/2|whole|half|quarter|eighth|8|4|2|1)\\b/', $raw, $m2)) {
                $portionKey = $portionMap[$m2[1]] ?? null;
            } else {
                $portionKey = $portionMap[$raw] ?? (ctype_digit($raw) ? $raw : null);
            }
        }

        // Last resort: any portion keyword in metadata
        if (!$portionKey && $metadata !== '') {
            if (preg_match('/\\b(1\\/8|1\\/4|1\\/2|whole|half|quarter|eighth|8|4|2|1)\\b/', $metadata, $m3)) {
                $portionKey = $portionMap[$m3[1]] ?? null;
            }
        }

        if ($portionKey) {
            $block = $product->productPortionControl->one();
            if ($block) {
                $handle = 'portion' . $portionKey . 'sku';
                $fieldValue = $block->getFieldValue($handle);
                return is_string($fieldValue) ? $fieldValue : (string)($fieldValue ?? '');
            }
        }

        return '';
    }

    public function actionExportmanifestcsv2($vid, $rid, $filename)
    {
        $filename = str_replace('/', '_', $filename);
        $filename = "web/run_customer_orders/" . $vid . "-manifest-" . $filename . ".csv";
        if (!file_exists('web/run_customer_orders')) {
            mkdir('web/run_customer_orders', 0777, true);
        }

        // if (!file_exists($filename)) {
        //   touch($filename);
        // }

        //$tempFile = tempnam(sys_get_temp_dir(), 'runData_');
        $file = fopen($filename, 'w+');

        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid]);

        fputcsv($file, [
            'ID',
            'Order Number',
            'Item Name',
            'SKU',
            'Quantity',
            'Item Cost',
            'Total Amount',
            'Number of Box',
            'Order Status',
            'Order Date',
            'Customer Note',
            'Shipping Note',
            'Customer Firstname',
            'Customer Lastname',
            'Email',
            'Phone',
            'Company Name',
            'Address',
            'City',
            'State Code',
            'Postcode',
            'Country Code'
        ]);
        foreach ($query->all() as $row) {
            $totamount = ($row['item_cost'] * $row['quantity']);
            fputcsv(
                $file,
                [
                    $row['id'],
                    $row['order_number'],
                    $row['item_name'],
                    self::resolveSkuForRow($row),
                    $row['quantity'],
                    $row['item_cost'],
                    $totamount,
                    $row['num_box'],
                    $row['order_status'],
                    $row['order_date'],
                    $row['customer_note'] ?? '',
                    $row['shipping_note'] ?? '',
                    $row['shipping_first_name'],
                    $row['shipping_last_name'],
                    $row['shipping_email'],
                    $row['shipping_phone'],
                    $row['shipping_company_name'],
                    $row['shipping_address'],
                    $row['shipping_city'],
                    $row['shipping_state_code'],
                    $row['shipping_postcode'],
                    $row['shipping_country_code']
                ]
            );
        }
        fclose($file);

        //echo "CSV Created"."<br>";

        header('Content-Type: application/csv');
        header("Content-Transfer-Encoding: utf-8");
        header("Content-disposition: attachment; filename=\"" . basename($filename) . "\"");
        readfile($filename);

        return "success";

        //exit();

        //unlink($tempFile);
        //return $this->redirect('v/orders/my-run');
    }


    // public function actionExportordercsvpacking222($vid,$rid,$filename)
    // {

    //     $filename = str_replace('/', '_', $filename);
    //     $filename = "web/printpacking/".$vid."-".$filename.".csv";
    //     if (!file_exists('web/printpacking')) {
    //         mkdir('web/printpacking', 0777, true);
    //     }




    //     // $file = fopen($filename, 'w+');
    //     // $query = (new Query())
    //     // ->select('*')
    //     // ->from('hc_wc_orderlists')
    //     // ->where(['vendor_id' => $vid])
    //     // ->andWhere(['runid' => $rid])
    //     // ->orderby('order_date DESC');;

    //     //     fputcsv($file, [
    //     //         'Order Number',
    //     //         'FirstName',
    //     //         'LastName',
    //     //         'Shipping Address',
    //     //         'State',
    //     //         'Order Items',
    //     //         'Customer Notes',
    //     //         'Order Metadata']);   
    //     //     foreach ($query->all() as $row) {
    //     //         fputcsv($file, [
    //     //             $row['order_number'],
    //     //             $row['billing_first_name'],
    //     //             $row['billing_last_name'], 
    //     //             $row['billing_address'].' '.$row['billing_city'],
    //     //             $row['billing_state_code'],
    //     //             $row['item_name'],
    //     //             $row['customer_note'],
    //     //             $row['metadata']
    //     //         ]); 
    //     //     }
    //     //     fclose($file);

    //     //     if (file_exists($filename)) {
    //     //         header('Content-Description: File Transfer');
    //     //         header('Content-Type: text/csv');
    //     //         header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
    //     //         header('Expires: 0');
    //     //         header('Cache-Control: must-revalidate');
    //     //         header('Pragma: public');
    //     //         header('Content-Length: ' . filesize($filename));
    //     //         readfile($filename);
    //     //         unlink($filename);
    //     //         exit;
    //     //     }

    // }



    public function actionExportordercsvpacking2($vid, $rid, $filename)
    {

        $filename = str_replace('/', '_', $filename);
        $filename = "web/printpacking/" . $vid . "-" . $filename . ".csv";
        if (!file_exists('web/printpacking')) {
            mkdir('web/printpacking', 0777, true);
        }

        $tempate_id = "57677b2335b07294";
        $api_key = "0f6aMjQzODQ6MjE1MjQ6Z25tQjlaZTNxZnVSV0pjbA=";
        // $data='{"message": "The greatest glory in living lies not in never falling","author": "Nelson Mandela"}';

        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid])
            ->orderby('item_name ASC');

        $rows = [];
        foreach ($query->all() as $row) {

            $rows[] = [
                'ordernumb' => $row['order_number'],
                'fname' => $row['billing_first_name'],
                'lname' => $row['billing_last_name'],
                'phone' => $row['billing_phone'],
                'address' => $row['billing_address'] . ' ' . $row['billing_city'],
                'state' => $row['billing_state_code'],
                'itemname' => $row['item_name'],
                'note' => $row['customer_note'],
                'metadata' => $row['metadata']
            ];
        }

        $data = '{
                 "orders":  ' . json_encode($rows) . '
            }';

        // echo "<pre>";
        // var_dump($data);
        // echo "</pre>";
        // exit;

        // $data='{
        //     "orders": [
        //         {
        //             "key": "1",
        //             "value": "Apple"
        //         },
        //         {
        //             "key": "2",
        //             "value": "Banana"
        //         },
        //         {
        //             "key": "3",
        //             "value": "Orange"
        //         }
        //     ]
        // }';


        // echo $tempate_id;

        $url = "https://api.apitemplate.io/v1/create?template_id=" . $tempate_id;
        $headers = array("X-API-KEY: " . $api_key);
        $curl = curl_init();
        if ($data) curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        $result = curl_exec($curl);
        curl_close($curl);

        // echo $result."<br><br>";

        if (!$result) {
            return null;
            echo $result;
            // return $this->redirect('v/orders/my-run');
        } else {
            $json_result = json_decode($result, 1);
            if ($json_result["status"] == "success") {
                // return $json_result["download_url"];
                // echo $json_result["download_url"];

                $newURL = $json_result["download_url"];
                // header('Location: '.$newURL);
                echo "<a href='" . $newURL . "' target='_blank' style='background-color: #04AA6D; 
                border: none;
                color: white;
                padding: 15px 32px;
                text-align: center;
                text-decoration: none;
                display: inline-block;
                font-size: 25px; border-radius:8px;'
                >Download PDF File</a>";
            } else {
                return null;
                echo $result;
                // return $this->redirect('v/orders/my-run');
            }
        }
    }

    public function actionExportordercsvpacking($vid, $rid, $filename)
    {

        $filename = str_replace('/', '_', $filename);
        $filename = "web/printpacking/" . $vid . "-" . $filename . ".csv";
        if (!file_exists('web/printpacking')) {
            mkdir('web/printpacking', 0777, true);
        }

        $tempate_id = "57677b2335b07294";
        $api_key = "0f6aMjQzODQ6MjE1MjQ6Z25tQjlaZTNxZnVSV0pjbA=";
        // $data='{"message": "The greatest glory in living lies not in never falling","author": "Nelson Mandela"}';

        $vid1 = base64_decode($vid);
        $rid1 = base64_decode($rid);

        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid1])
            ->andWhere(['runid' => $rid1])
            ->orderby('item_name ASC');
    }

    public function actionExportpacking($vid, $rid, $file)
    {
        $info = [
            'vid' => $vid,
            'rid' => $rid,
            'file' => $file
        ];
        return $this->renderTemplate('_vendor/orders/_export_csv_packing', [
            'info' => $info
        ]);
    }

    public function actionExportpackingsheet($vid, $rid, $file)
    {
        $info = [
            'vid' => $vid,
            'rid' => $rid,
            'file' => $file,
            'vendor' => $this->vendor
        ];

        return $this->renderTemplate('_vendor/orders/_export_packing_sheet', [
            'info' => $info
        ]);
    }

    public function actionExportpackingpersheet($vid, $rid, $uid)
    {
        $info = [
            'vid' => $vid,
            'rid' => $rid,
            'uid' => $uid,
            'vendor' => $this->vendor
        ];

        return $this->renderTemplate('_vendor/orders/_export_packing_per_sheet', [
            'info' => $info
        ]);
    }


    public function actionExportordercsvsticker($vid, $rid, $filename)
    {

        $filename = str_replace('/', '_', $filename);
        $filename = "web/printpacking/" . $vid . "-" . $filename . ".csv";
        if (!file_exists('web/printpacking')) {
            mkdir('web/printpacking', 0777, true);
        }

        $tempate_id = "57677b2335b07294";
        $api_key = "0f6aMjQzODQ6MjE1MjQ6Z25tQjlaZTNxZnVSV0pjbA=";
        // $data='{"message": "The greatest glory in living lies not in never falling","author": "Nelson Mandela"}';

        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid])
            ->orderby('item_name ASC');

        $rows = [];
        echo '<h2>Print Packing - Sticker List</h2>';
        echo '<button type="button">Print All</button><br>';
        echo '<table border="0" id="tbllist" style="width:100%;border: 1px solid black;border-spacing: 10px;padding: 15px;font-family:arial;">';
        echo '<tr>
            <th style="text-align:center;"></th>
            <th>Order Number</th>
            <th>First Name</th>
            <th>Last Name</th>
            <th>Customer Number</th>
            <th>Shipping Address</th>
            <th>State</th>
            <th>Order Item(s)</th>
            </tr>';

        foreach ($query->all() as $row) {

            $rows[] = [
                'ordernumb' => $row['order_number'],
                'fname' => $row['billing_first_name'],
                'lname' => $row['billing_last_name'],
                'phone' => $row['billing_phone'],
                'address' => $row['billing_address'] . ' ' . $row['billing_city'],
                'state' => $row['billing_state_code'],
                'itemname' => $row['item_name'],
                'note' => $row['customer_note'],
                'metadata' => $row['metadata']
            ];


            echo '<tr>
                    <td style="text-align:center;"><button type="button">Print</button></td>
                    <td>' . $row['order_number'] . '</td>
                    <td>' . $row['billing_first_name'] . '</td> 
                    <td>' . $row['billing_last_name'] . '</td>  
                    <td>' . $row['billing_phone'] . '</td>
                    <td>' . $row['billing_address'] . ' ' . $row['billing_city'] . '</td>
                    <td>' . $row['billing_state_code'] . '</td>
                    <td>' . $row['item_name'] . '</td>
                </tr>';
        }
        echo '</table>';
    }


    public function actionFile($filename)
    {
        $storagePath = Yii::getAlias('@app/files');

        // check filename for allowed chars (do not allow ../ to avoid security issue: downloading arbitrary files)
        if (!preg_match('/^[a-z0-9]+\.[a-z0-9]+$/i', $filename) || !is_file("$storagePath/$filename")) {
            throw new \yii\web\NotFoundHttpException('The file does not exists.');
        }
        return Yii::$app->response->sendFile("$storagePath/$filename", $filename);
    }

    //Check if two addresses are the same (\craft\elements\Address)
    private function isSameAddress($address1, $address2)
    {
        // If either address is null, they cannot be the same
        if ($address1 === null || $address2 === null) {
            return false;
        }

        return ($address1->countryCode == $address2->countryCode)
            && ($address1->administrativeArea == $address2->administrativeArea)
            && ($address1->locality == $address2->locality)
            && ($address1->postalCode == $address2->postalCode)
            && ($address1->addressLine1 == $address2->addressLine1)
            && ($address1->addressLine2 == $address2->addressLine2);
    }

    /**
     * Ensures order addresses are preserved and cloned when orders are completed
     * This is an additional safety measure against address deletion
     * 
     * @param Order $order The order being completed
     * @return bool Whether address preservation was successful
     */
    // private function ensureOrderAddressPreservation($order)
    // {
    //     if (!$order) {
    //         return false;
    //     }

    //     Craft::info(
    //         'Ensuring address preservation for order: ' . $order->number,
    //         'order-address-preservation'
    //     );

    //     $shippingAddress = $order->getShippingAddress();
    //     $billingAddress = $order->getBillingAddress();

    //     $needToSaveOrder = false;

    //     // If we have a shipping address that's not owned by the order, create a clone that is
    //     if ($shippingAddress && $shippingAddress->ownerId != $order->id) {
    //         try {
    //             // Create a duplicate address owned by the order
    //             $newShippingAddress = new Address();
    //             $newShippingAddress->countryCode = $shippingAddress->countryCode;
    //             $newShippingAddress->administrativeArea = $shippingAddress->administrativeArea;
    //             $newShippingAddress->locality = $shippingAddress->locality;
    //             $newShippingAddress->dependentLocality = $shippingAddress->dependentLocality;
    //             $newShippingAddress->postalCode = $shippingAddress->postalCode;
    //             $newShippingAddress->sortingCode = $shippingAddress->sortingCode;
    //             $newShippingAddress->addressLine1 = $shippingAddress->addressLine1;
    //             $newShippingAddress->addressLine2 = $shippingAddress->addressLine2;
    //             $newShippingAddress->organization = $shippingAddress->organization;
    //             $newShippingAddress->organizationTaxId = $shippingAddress->organizationTaxId;
    //             $newShippingAddress->fullName = $shippingAddress->fullName;
    //             $newShippingAddress->firstName = $shippingAddress->firstName;
    //             $newShippingAddress->lastName = $shippingAddress->lastName;
    //             $newShippingAddress->latitude = $shippingAddress->latitude;
    //             $newShippingAddress->longitude = $shippingAddress->longitude;
    //             $newShippingAddress->user_id = $shippingAddress->user_id;
    //             $newShippingAddress->ownerId = $order->id;

    //             // Save the new address and update the order
    //             if (Craft::$app->getElements()->saveElement($newShippingAddress)) {
    //                 $order->setShippingAddress($newShippingAddress);
    //                 $needToSaveOrder = true;

    //                 Craft::info(
    //                     'Created order-owned copy of shipping address for order: ' . $order->number,
    //                     'order-address-preservation'
    //                 );
    //             }
    //         } catch (\Exception $e) {
    //             Craft::error(
    //                 'Failed to create order-owned shipping address: ' . $e->getMessage(),
    //                 'order-address-preservation'
    //             );
    //         }
    //     }

    //     // If we have a billing address that's not owned by the order, create a clone that is
    //     if ($billingAddress && $billingAddress->ownerId != $order->id) {
    //         try {
    //             // Create a duplicate address owned by the order
    //             $newBillingAddress = new Address();
    //             $newBillingAddress->countryCode = $billingAddress->countryCode;
    //             $newBillingAddress->administrativeArea = $billingAddress->administrativeArea;
    //             $newBillingAddress->locality = $billingAddress->locality;
    //             $newBillingAddress->dependentLocality = $billingAddress->dependentLocality;
    //             $newBillingAddress->postalCode = $billingAddress->postalCode;
    //             $newBillingAddress->sortingCode = $billingAddress->sortingCode;
    //             $newBillingAddress->addressLine1 = $billingAddress->addressLine1;
    //             $newBillingAddress->addressLine2 = $billingAddress->addressLine2;
    //             $newBillingAddress->organization = $billingAddress->organization;
    //             $newBillingAddress->organizationTaxId = $billingAddress->organizationTaxId;
    //             $newBillingAddress->fullName = $billingAddress->fullName;
    //             $newBillingAddress->firstName = $billingAddress->firstName;
    //             $newBillingAddress->lastName = $billingAddress->lastName;
    //             $newBillingAddress->latitude = $billingAddress->latitude;
    //             $newBillingAddress->longitude = $billingAddress->longitude;
    //             $newBillingAddress->user_id = $billingAddress->user_id;
    //             $newBillingAddress->ownerId = $order->id;

    //             // Save the new address and update the order
    //             if (Craft::$app->getElements()->saveElement($newBillingAddress)) {
    //                 $order->setBillingAddress($newBillingAddress);
    //                 $needToSaveOrder = true;

    //                 Craft::info(
    //                     'Created order-owned copy of billing address for order: ' . $order->number,
    //                     'order-address-preservation'
    //                 );
    //             }
    //         } catch (\Exception $e) {
    //             Craft::error(
    //                 'Failed to create order-owned billing address: ' . $e->getMessage(),
    //                 'order-address-preservation'
    //             );
    //         }
    //     }

    //     // Save the order if changes were made
    //     if ($needToSaveOrder) {
    //         try {
    //             Craft::$app->getElements()->saveElement($order);
    //             return true;
    //         } catch (\Exception $e) {
    //             Craft::error(
    //                 'Failed to save order with preserved addresses: ' . $e->getMessage(),
    //                 'order-address-preservation'
    //             );
    //             return false;
    //         }
    //     }

    //     return true;
    // }

    //Get the address with the given ID
private function getAddressOrRecreate(int $addressId): ?Address
{
    // 1) Normal way (ElementQuery)
    $address = Address::find()
        ->id($addressId)
        ->siteId('*')
        ->trashed(null)
        ->status(null)
        ->one();

    if ($address) {
        // Load custom fields (phone, user_id) from DB since they're not native Address attributes
        $customFields = Craft::$app->getDb()->createCommand(
            "SELECT phone, user_id FROM {{%addresses}} WHERE id = :id",
            [':id' => $addressId]
        )->queryOne();

        if ($customFields) {
            $address->phone = $customFields['phone'] ?? null;
            $address->user_id = $customFields['user_id'] ?? null;
        }

        return $address;
    }

    // 2) Fallback: raw record (addresses table)
    $record = (new Query())
        ->from('{{%addresses}}')
        ->where(['id' => $addressId])
        ->one();
    if (!$record) {
        return null;
    }


    // // 3) Recreate a VALID Address element (new ID)
    $new = new Address();
    $new->title = $record['title'] ?? 'Recovered Address';
    $new->countryCode = $record['countryCode'];
    $new->administrativeArea = $record['administrativeArea'];
    $new->locality = $record['locality'];
    $new->dependentLocality = $record['dependentLocality'];
    $new->postalCode = $record['postalCode'];
    $new->sortingCode = $record['sortingCode'];
    $new->addressLine1 = $record['addressLine1'];
    $new->addressLine2 = $record['addressLine2'];
    $new->organization = $record['organization'];
    $new->organizationTaxId = $record['organizationTaxId'];
    $new->fullName = $record['fullName'];
    $new->firstName = $record['firstName'];
    $new->lastName = $record['lastName'];
    $new->latitude = $record['latitude'];
    $new->longitude = $record['longitude'];
    $new->phone = $record['phone'] ?? null;
    $new->ownerId = $record['ownerId'] ?? null;
    $new->user_id = $record['user_id'] ?? null; // Copy user_id from original record

    if (!Craft::$app->elements->saveElement($new, false)) {
        Craft::error('Failed to recreate address element from record: '.$addressId, __METHOD__);
        return null;
    }
    // Set original address user_id to null so it doesn't appear in user's list
    Craft::$app->db->createCommand()
        ->update('{{%addresses}}', ['user_id' => null], ['id' => $record['id']])
        ->execute();
        
    // Optional: log mapping old->new for debugging
    Craft::warning("Recreated broken address #{$addressId} as new address #{$new->id}", __METHOD__);

    return $new;
}

private function cloneAddressForOwner(Address $source, int $ownerId, ?int $userId = null): Address
{
    $copy = new Address();
    $copy->title = $source->title;
    $copy->countryCode = $source->countryCode;
    $copy->administrativeArea = $source->administrativeArea;
    $copy->locality = $source->locality;
    $copy->dependentLocality = $source->dependentLocality;
    $copy->postalCode = $source->postalCode;
    $copy->sortingCode = $source->sortingCode;
    $copy->addressLine1 = $source->addressLine1;
    $copy->addressLine2 = $source->addressLine2;
    $copy->organization = $source->organization;
    $copy->organizationTaxId = $source->organizationTaxId;
    $copy->fullName = $source->fullName;
    $copy->firstName = $source->firstName;
    $copy->lastName = $source->lastName;
    $copy->latitude = $source->latitude;
    $copy->longitude = $source->longitude;
    $phone = $source->phone;
    if (!$phone && $source->id) {
        $phone = Craft::$app->getDb()->createCommand(
            "SELECT phone FROM {{%addresses}} WHERE id = :id",
            [':id' => $source->id]
        )->queryScalar();
    }
    $copy->phone = $phone;
    $copy->ownerId = $ownerId;
    $copy->user_id = $userId;

    return $copy;
}

    //Get a business entry by ID
    private function getBusiness($businessId)
    {
        return is_numeric($businessId) ? Entry::find()->section('businesses')->status(null)->id(intval($businessId))->one() : null;
    }

    //Get a product by ID
    private function getProduct($id)
    {
        return Product::find()->status(null)->id($id)->one();
    }

    //Create a new order for the given business ID
    private function createOrder($businessId, $shippingMethodId = null)
    {
        $order = new Order();
        // Make sure we have a user before setting customer
        if ($this->currentUser) {
            $order->setCustomer($this->currentUser);
            // Also explicitly set the email for consistency
            // Deprecated: Use setCustomer() instead
            // $order->setEmail($this->currentUser->email);
        }
        $order->number = Commerce::getInstance()->getCarts()->generateCartNumber();
        $order->setFieldValue('businessId', [$businessId]);
        $order->setFieldValue('orderShippingMethod', [$shippingMethodId]);
        $success = Craft::$app->getElements()->saveElement($order, false);

        // Always register the order with Commerce carts system
        if ($success) {
            Commerce::getInstance()->getCarts()->restorePreviousCartForCurrentUser();
        }

        return $success ? $order : null;
    }

    //Get a order by short order number
    private function getOrder($orderNum)
    {
        if ($orderNum == null) {
            return null;
        }

        $order = Order::find()->status(null)->shortNumber($orderNum)->one();

        // Fix customer association if needed
        if ($order && $this->currentUser) {
            $this->ensureOrderCustomerAssociation($order);
        }

        return $order;
    }
    private function getOrderById($orderId)
    {
        if ($orderId == null) {
            return null;
        }

        // Find order by ID (status(null) includes incomplete orders)
        $order = Order::find()
            ->id($orderId)
            ->status(null)
            ->one();

        // Fix customer association if needed (same as your existing logic)
        if ($order && $this->currentUser) {
            $this->ensureOrderCustomerAssociation($order);
        }

        return $order;
    }
    private function getOpenOrders($businessId)
    {
        return ($businessId == null) ? null : Order::find()->status(null)->businessId($businessId)->isCompleted(false)->all();
    }

    //Get order data array from order object
    private function getOrderData($order)
    {
        $order_data = [
            "orderNumber" => $order->shortNumber,
            "customerId" => $order->customerId,
            "isCompleted" => $order->isCompleted,
            "dateCreated" => $order->dateCreated,
            "dateUpdated" => $order->dateUpdated,
            "dateOrdered" => $order->dateOrdered,
            "datePaid" => $order->datePaid,
            "lineItems" => $order->getLineItems(),
        ];

        return $order_data;
    }

    //Add line item to order
    private function addLineItem($order, $purchaseableId, $options = [], $qty = 1, $note = '')
    {
        $lineItemService = Commerce::getInstance()->getLineItems();
        $newLineItem = $lineItemService->createLineItem($order, $purchaseableId, $options, $qty, $note);
        $order->addLineItem($newLineItem);
        $success = Craft::$app->elements->saveElement($order);
        return ($success && ($newLineItem->id != null)) ? $newLineItem : false;
    }

    //Remove line item from order
    private function removeLineItem($order, $lineItem)
    {
        $order->removeLineItem($lineItem);
        $success = Craft::$app->elements->saveElement($order);
        return $success;
    }

    //Get line item in an order
    private function getLineItem($order, $id)
    {
        $lineItems = $order->getLineItems();
        foreach ($lineItems as $item) {
            if ($item->id == $id) {
                return $item;
            }
        }
        return null;
    }

    //Get order by ID
    public function actionGetOrder()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $order = $this->getOrder($request->getBodyParam('orderNumber'));
        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        return $this->asSuccess("Fetched Order", ["order" => $this->getOrderData($order)]);
    }

    //Delete order
    public function actionDeleteOrder()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $orderNumber = $request->getBodyParam('orderNumber');
        $order = $this->getOrder($orderNumber);
        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        //If the order is already completed then it can't be deleted
        if ($order->isCompleted == true) {
            return $this->asFailure("Order is already completed.");
        }

        $success = Craft::$app->elements->deleteElement($order, false);
        if (!$success) {
            return $this->asFailure("Unable to delete order.");
        }

        return $this->asSuccess("Order deleted", ["order" => $orderNumber]);
    }

    public function actionUpdateOrder()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $order = $this->getOrder($request->getBodyParam('orderNumber'));
        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        return $this->asSuccess("Fetched Order", ["order" => $this->getOrderData($order)]);
    }

    public function actionUpdateLineItem()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $order = $this->getOrder($request->getBodyParam('orderNumber'));
        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        $lineItem = $this->getLineItem($order, $request->getBodyParam('lineItemId'));
        if ($lineItem == null) {
            return $this->asFailure("Invalid line item ID.");
        }

        //Update lineitem data
        $lineItem->qty = (int)$request->getBodyParam('qty', $lineItem->qty);
        $lineItem->note = $request->getBodyParam('note', $lineItem->note);

        $lineItemOptions = $request->getBodyParam('options', $lineItem->getOptions());
        $lineItemOptions = CustomFunctions::array_map_deep($lineItemOptions, fn($op) => Json::decodeIfJson($op, true));
        $lineItem->setOptions($lineItemOptions);

        //Update lineitem in order
        $order->addLineItem($lineItem);

        $success = Craft::$app->elements->saveElement($order);
        if (!$success) {
            return $this->asFailure("Failed to update line item.");
        }

        return $this->asSuccess("Updated Lineitem", ["lineItem" => $lineItem]);
    }
    // public function actionAddLineItem()
    // {
    //     $this->requirePostRequest();
    //     $this->requireLogin();
    //     $request = Craft::$app->getRequest();

    //     // Validate product
    //     $product = $this->getProduct($request->getBodyParam('productId'));
    //     if ($product == null) {
    //         return $this->asFailure("Invalid product ID.");
    //     }
    //     // dd($product->productOwner);
    //     // Get product owner
    //     $productOwnerField = $product->productOwner . "Id"; // Assuming productOwner is a field handle
    //     $productOwner = $product->{$productOwnerField}->one();
    //     if (!$productOwner) {
    //         return $this->asFailure("Product owner not found.");
    //     }

    //     // Get current cart
    //     $cart = Commerce::getInstance()->getCarts()->getCart();
    //     dd($cart);
    //     // If cart exists but has different owner, create new cart
    //     if ($cart) {
    //         // Check if the cart has a customer associated
    //         $cartCustomerId = $cart->customerId ?? null;

    //         // Compare with product owner ID
    //         if ($cartCustomerId && $cartCustomerId != $productOwner->id) {
    //             Commerce::getInstance()->getCarts()->forgetCart();
    //             $cart = Commerce::getInstance()->getCarts()->getCart(); // Create new cart
    //         }
    //     }

    //     // Add line item
    //     $lineItem = $this->addLineItemToOrder($cart, $product, $request);
    //     if ($lineItem === false) {
    //         return $this->asFailure("Failed to add line item.", ['errors' => $cart->getErrors()]);
    //     }

    //     if (!Commerce::getInstance()->getCarts()->saveCart($cart)) {
    //         return $this->asFailure("Failed to save cart.", ['errors' => $cart->getErrors()]);
    //     }

    //     return $this->asSuccess("Added line item", ["lineItem" => $lineItem]);
    // }

    // protected function getOrCreateOrderForProduct($product, $request)
    // {
    //     $productOwner = $product->getFieldValue($product->productOwner->value . "Id")->one();

    //     // Get shipping details from request
    //     $shippingType = $request->getBodyParam('shippingType', null);
    //     $shippingMethodId = $request->getBodyParam('shippingMethodId', null);
    //     $pickupMethodId = $request->getBodyParam('pickupMethodId', null);

    //     // Validate shipping method for delivery orders
    //     if ($shippingType === 'delivery' && !$shippingMethodId) {
    //         return false;
    //     }

    //     // Process shipping address
    //     $shippingAddress = $this->processShippingAddress($request);
    //     if ($shippingAddress === false) {
    //         return false;
    //     }

    //     // Always use the same order for the same product owner and shipping details
    //     // (regardless of whether the product already exists in the order)
    //     $order = $this->findMatchingOrder($productOwner->id, $shippingMethodId, $shippingAddress);

    //     if ($order === null) {
    //         $order = $this->createNewOrder($productOwner->id, $shippingMethodId, $shippingAddress, $shippingType);
    //     }

    //     return $order;
    // }

    // protected function processShippingAddress($request)
    // {
    //     $shippingAddressId = $request->getBodyParam('shippingAddressId', null);
    //     $shippingAddressData = $request->getBodyParam('shippingAddress', null);

    //     // If we have an address ID, try to look it up
    //     if (is_numeric($shippingAddressId)) {
    //         $shippingAddress = $this->getAddress($shippingAddressId);
    //         if (!$shippingAddress) {
    //             return false;
    //         }
    //     } else {
    //         // Fall back to the existing JSON parsing method
    //         if ($shippingAddressData == null) {
    //             return false;
    //         }

    //         // Decode and validate shipping address data
    //         $shippingAddressData = json_decode($shippingAddressData, true);
    //         if (!is_array($shippingAddressData) || 
    //             !isset($shippingAddressData['countryCode']) || 
    //             !isset($shippingAddressData['administrativeArea']) || 
    //             !isset($shippingAddressData['postalCode']) || 
    //             !isset($shippingAddressData['locality']) || 
    //             !isset($shippingAddressData['addressLine1'])) {
    //             return false;
    //         }

    //         $shippingAddress = new Address();
    //         $shippingAddress->countryCode = $shippingAddressData['countryCode'];
    //         $shippingAddress->administrativeArea = $shippingAddressData['administrativeArea'];
    //         $shippingAddress->postalCode = $shippingAddressData['postalCode'];
    //         $shippingAddress->locality = $shippingAddressData['locality'];
    //         $shippingAddress->addressLine1 = $shippingAddressData['addressLine1'];
    //         $shippingAddress->addressLine2 = $shippingAddressData['addressLine2'] ?? '';
    //     }

    //     // Set name fields for the address
    //     if (Craft::$app->getUser()->getIdentity()) {
    //         $currentUser = Craft::$app->getUser()->getIdentity();
    //         $shippingAddress->firstName = $currentUser->firstName ?? '';
    //         $shippingAddress->lastName = $currentUser->lastName ?? '';
    //     }

    //     return $shippingAddress;
    // }

    // protected function findMatchingOrder($productOwnerId, $shippingMethodId, $shippingAddress)
    // {
    //     $openOrders = $this->getOpenOrders($productOwnerId);

    //     foreach ($openOrders as $openOrder) {
    //         $orderShippingMethodId = $openOrder->orderShippingMethod->one()?->id ?? null;

    //         // Check if shipping method matches
    //         if ($orderShippingMethodId != $shippingMethodId) {
    //             continue;
    //         }

    //         // Check if address matches
    //         $orderAddress = $openOrder->getShippingAddress();
    //         if ($orderAddress && $this->isSameAddress($shippingAddress, $orderAddress)) {
    //             return $openOrder;
    //         }
    //     }

    //     return null;
    // }

    // protected function createNewOrder($productOwnerId, $shippingMethodId, $shippingAddress, $shippingType)
    // {
    //     $order = $this->createOrder($productOwnerId, $shippingMethodId);

    //     // Create order-owned duplicate of the address
    //     $orderOwnedAddress = new Address();
    //     $orderOwnedAddress->countryCode = $shippingAddress->countryCode;
    //     $orderOwnedAddress->administrativeArea = $shippingAddress->administrativeArea;
    //     $orderOwnedAddress->locality = $shippingAddress->locality;
    //     $orderOwnedAddress->dependentLocality = $shippingAddress->dependentLocality ?? null;
    //     $orderOwnedAddress->postalCode = $shippingAddress->postalCode;
    //     $orderOwnedAddress->sortingCode = $shippingAddress->sortingCode ?? null;
    //     $orderOwnedAddress->addressLine1 = $shippingAddress->addressLine1;
    //     $orderOwnedAddress->addressLine2 = $shippingAddress->addressLine2 ?? '';
    //     $orderOwnedAddress->organization = $shippingAddress->organization ?? null;
    //     $orderOwnedAddress->organizationTaxId = $shippingAddress->organizationTaxId ?? null;
    //     $orderOwnedAddress->fullName = $shippingAddress->fullName ?? null;
    //     $orderOwnedAddress->firstName = $shippingAddress->firstName;
    //     $orderOwnedAddress->lastName = $shippingAddress->lastName;
    //     $orderOwnedAddress->latitude = $shippingAddress->latitude ?? null;
    //     $orderOwnedAddress->longitude = $shippingAddress->longitude ?? null;
    //     $orderOwnedAddress->title = $shippingAddress->title ?? null;
    //     $orderOwnedAddress->ownerId = $order->id;

    //     // Save the order-owned duplicate address
    //     if (!Craft::$app->getElements()->saveElement($orderOwnedAddress)) {
    //         // Fall back to original behavior if duplication fails
    //         Craft::warning("Failed to create order-owned address, falling back to user address", 'hacmod-payment-debug');
    //         $shippingAddress->ownerId = $order->id;
    //         $order->setShippingAddress($shippingAddress);
    //     } else {
    //         $order->setShippingAddress($orderOwnedAddress);
    //         Craft::info(
    //             'Created order-owned shipping address ID ' . $orderOwnedAddress->id . ' for order ' . $order->number,
    //             'hacmod-payment-debug'
    //         );
    //     }

    //     // Store shipping type in order custom fields if available
    //     if ($shippingType && isset($order->shippingType)) {
    //         $order->shippingType = $shippingType;
    //     }

    //     // Set shipping method
    //     if ($shippingMethodId) {
    //         $order->setFieldValue('orderShippingMethod', [$shippingMethodId]);

    //         if ($shippingType && isset($order->shippingType)) {
    //             $order->shippingType = $shippingType;
    //         }

    //         Craft::$app->getElements()->saveElement($order);
    //     }

    //     return $order;
    // }

    // protected function addLineItemToOrder($order, $product, $request)
    // {
    //     $purchaseableId = $product->defaultVariant->id;

    //     // Get and process line item options
    //     $lineItemOptions = $request->getBodyParam('options', []);
    //     $shippingType = $request->getBodyParam('shippingType', null);
    //     $pickupMethodId = $request->getBodyParam('pickupMethodId', null);

    //     // Add shipping info to options
    //     $lineItemOptions['shippingType'] = $shippingType;
    //     if ($pickupMethodId) {
    //         $lineItemOptions['pickupMethodId'] = $pickupMethodId;
    //     }

    //     // Decode any JSON in options
    //     $lineItemOptions = CustomFunctions::array_map_deep($lineItemOptions, fn ($op) => Json::decodeIfJson($op, true));

    //     // Check if this product already exists in the cart
    //     foreach ($order->getLineItems() as $existingItem) {
    //         if ($existingItem->purchasableId == $purchaseableId && 
    //             $existingItem->getOptions() == $lineItemOptions) {
    //             // Product exists - just update quantity
    //             $existingItem->qty += (int)$request->getBodyParam('qty', 1);
    //             return $existingItem;
    //         }
    //     }

    //     // Product doesn't exist - add new line item
    //     return $this->addLineItem(
    //         $order,
    //         $purchaseableId,
    //         $lineItemOptions,
    //         (int)$request->getBodyParam('qty', 1),
    //         $request->getBodyParam('note', '')
    //     );
    // }
    // public function actionAddToCart()
    // {
    //     $this->requirePostRequest();
    //     $this->requireLogin();
    //     $request = Craft::$app->getRequest();

    //     // Validate product
    //     $product = $this->getProduct($request->getBodyParam('productId'));
    //     if ($product == null) {
    //         return $this->asFailure("Invalid product ID.");
    //     }

    //     // Get product owner (business/vendor)
    //     $productOwner = $product->getFieldValue($product->productOwner->value . "Id")->one();
    //     if (!$productOwner) {
    //         return $this->asFailure("Product owner not found.");
    //     }

    //     // Get current cart
    //     $cart = Commerce::getInstance()->getCarts()->getCart();

    //     // Check if we need to create a new cart
    //     $createNewCart = false;
    //     $lineItems = $cart->getLineItems();

    //     if (!empty($lineItems)) {
    //         $firstLineItem = $lineItems[0] ?? null;
    //         if ($firstLineItem) {
    //             $firstProduct = $firstLineItem->getPurchasable()->getProduct();
    //             $firstProductOwner = $firstProduct->getFieldValue($firstProduct->productOwner->value . "Id")->one();

    //             if ($firstProductOwner && $firstProductOwner->id != $productOwner->id) {
    //                 $createNewCart = true;
    //             }
    //         }
    //     }

    //     // If we need a new cart, create one with the correct owner
    //     if ($createNewCart) {
    //         // Create a completely new cart
    //         Commerce::getInstance()->getCarts()->forgetCart();
    //         $cart = Commerce::getInstance()->getCarts()->getCart();

    //         // Set the order's custom field for owner
    //         $cart->setFieldValue('orderBusiness', [$productOwner->id]);
    //         if (!Craft::$app->getElements()->saveElement($cart)) {
    //             return $this->asFailure("Could not create new cart.");
    //         }
    //     }

    //     // Add line item to cart
    //     $lineItem = $this->addLineItemToCart($cart, $product, $request);
    //     if ($lineItem === false) {
    //         return $this->asFailure("Failed to add item to cart.", ['errors' => $cart->getErrors()]);
    //     }

    //     return $this->asSuccess("Added item to cart", ["lineItem" => $lineItem]);
    // }

    // protected function addLineItemToCart($cart, $product, $request)
    // {
    //     $purchaseableId = $product->defaultVariant->id;

    //     // Get and process line item options
    //     $lineItemOptions = $request->getBodyParam('options', []);
    //     $shippingType = $request->getBodyParam('shippingType', null);
    //     $pickupMethodId = $request->getBodyParam('pickupMethodId', null);

    //     // Add shipping info to options
    //     $lineItemOptions['shippingType'] = $shippingType;
    //     if ($pickupMethodId) {
    //         $lineItemOptions['pickupMethodId'] = $pickupMethodId;
    //     }

    //     // Add product owner to options to ensure validation passes
    //     $productOwner = $product->getFieldValue($product->productOwner->value . "Id")->one();
    //     $lineItemOptions['productOwner'] = $productOwner->id;

    //     // Decode any JSON in options
    //     $lineItemOptions = CustomFunctions::array_map_deep($lineItemOptions, fn ($op) => Json::decodeIfJson($op, true));

    //     // Add the line item
    //     return $this->addLineItem(
    //         $cart,
    //         $purchaseableId,
    //         $lineItemOptions,
    //         (int)$request->getBodyParam('qty', 1),
    //         $request->getBodyParam('note', '')
    //     );
    // }
    // public function actionCheckout()
    // {
    //     $this->requirePostRequest();
    //     $this->requireLogin();
    //     $request = Craft::$app->getRequest();

    //     // Get current cart
    //     $cart = Commerce::getInstance()->getCarts()->getCart();
    //     if (empty($cart->getLineItems())) {
    //         return $this->asFailure("Cannot checkout with an empty cart.");
    //     }

    //     // Get shipping details from request
    //     $shippingType = $request->getBodyParam('shippingType', null);
    //     $shippingMethodId = $request->getBodyParam('shippingMethodId', null);
    //     $pickupMethodId = $request->getBodyParam('pickupMethodId', null);

    //     // Validate shipping method for delivery orders
    //     if ($shippingType === 'delivery' && !$shippingMethodId) {
    //         return $this->asFailure("A shipping method is required for delivery orders.");
    //     }

    //     // Process shipping address
    //     $shippingAddress = $this->processShippingAddress($request);
    //     if ($shippingAddress === false) {
    //         return $this->asFailure("Invalid shipping address.");
    //     }

    //     // Create order from cart
    //     $order = $this->createOrderFromCart($cart, $shippingAddress, $shippingMethodId, $shippingType);

    //     if ($order === false) {
    //         return $this->asFailure("Failed to create order from cart.");
    //     }

    //     // Clear the cart
    //     Commerce::getInstance()->getCarts()->forgetCart();

    //     return $this->asSuccess("Order created successfully", ["orderNumber" => $order->number]);
    // }

    // protected function createOrderFromCart($cart, $shippingAddress, $shippingMethodId, $shippingType)
    // {
    //     // Get the first product's owner to associate with the order
    //     $lineItems = $cart->getLineItems();
    //     $firstProduct = $lineItems[0]->getPurchasable()->getProduct();
    //     $productOwner = $firstProduct->getFieldValue($firstProduct->productOwner->value . "Id")->one();

    //     // Create new order
    //     $order = $this->createOrder($productOwner->id, $shippingMethodId);

    //     // Create order-owned duplicate of the address
    //     $orderOwnedAddress = new Address();
    //     $orderOwnedAddress->countryCode = $shippingAddress->countryCode;
    //     $orderOwnedAddress->administrativeArea = $shippingAddress->administrativeArea;
    //     $orderOwnedAddress->locality = $shippingAddress->locality;
    //     $orderOwnedAddress->dependentLocality = $shippingAddress->dependentLocality ?? null;
    //     $orderOwnedAddress->postalCode = $shippingAddress->postalCode;
    //     $orderOwnedAddress->sortingCode = $shippingAddress->sortingCode ?? null;
    //     $orderOwnedAddress->addressLine1 = $shippingAddress->addressLine1;
    //     $orderOwnedAddress->addressLine2 = $shippingAddress->addressLine2 ?? '';
    //     $orderOwnedAddress->organization = $shippingAddress->organization ?? null;
    //     $orderOwnedAddress->organizationTaxId = $shippingAddress->organizationTaxId ?? null;
    //     $orderOwnedAddress->fullName = $shippingAddress->fullName ?? null;
    //     $orderOwnedAddress->firstName = $shippingAddress->firstName;
    //     $orderOwnedAddress->lastName = $shippingAddress->lastName;
    //     $orderOwnedAddress->latitude = $shippingAddress->latitude ?? null;
    //     $orderOwnedAddress->longitude = $shippingAddress->longitude ?? null;
    //     $orderOwnedAddress->title = $shippingAddress->title ?? null;
    //     $orderOwnedAddress->ownerId = $order->id;

    //     // Save the order-owned duplicate address
    //     if (!Craft::$app->getElements()->saveElement($orderOwnedAddress)) {
    //         // Fall back to original behavior if duplication fails
    //         Craft::warning("Failed to create order-owned address, falling back to user address", 'hacmod-payment-debug');
    //         $shippingAddress->ownerId = $order->id;
    //         $order->setShippingAddress($shippingAddress);
    //     } else {
    //         $order->setShippingAddress($orderOwnedAddress);
    //         Craft::info(
    //             'Created order-owned shipping address ID ' . $orderOwnedAddress->id . ' for order ' . $order->number,
    //             'hacmod-payment-debug'
    //         );
    //     }

    //     // Store shipping type in order custom fields if available
    //     if ($shippingType && isset($order->shippingType)) {
    //         $order->shippingType = $shippingType;
    //     }

    //     // Set shipping method
    //     if ($shippingMethodId) {
    //         $order->setFieldValue('orderShippingMethod', [$shippingMethodId]);

    //         if ($shippingType && isset($order->shippingType)) {
    //             $order->shippingType = $shippingType;
    //         }
    //     }

    //     // Transfer line items from cart to order
    //     foreach ($lineItems as $lineItem) {
    //         $newLineItem = clone $lineItem;
    //         $newLineItem->orderId = $order->id;
    //         $newLineItem->id = null;
    //         $order->addLineItem($newLineItem);
    //     }

    //     // Save the order
    //     if (!Craft::$app->getElements()->saveElement($order)) {
    //         return false;
    //     }

    //     return $order;
    // }
    public function actionGetDeliveryMethods()
    {

        $this->requireAcceptsJson();
        $request = Craft::$app->getRequest();

        $productId = $request->getRequiredBodyParam('productId');
        $suburb = strtolower($request->getRequiredBodyParam('suburb'));
        $postcode = $request->getRequiredBodyParam('postcode');

        $product = Product::find()->id($productId)->one();

        if (!$product) {
            return $this->asJson(['success' => false, 'error' => 'Invalid product']);
        }

        $methods = CustomFunctions::productGetSuburbDeliveryMethods($product, $postcode, $suburb);

        return $this->asJson(['success' => true, 'methods' => $methods]);
    }

    public function actionGetGuestAddress()
    {
        $email = Craft::$app->getRequest()->getParam('email');
        $cart  = Commerce::getInstance()->getCarts()->getCart();
        // Make sure cart email matches

        if ($cart->email !== $email) {
            // no match, bail
            return $this->asJson(['address' => null]);
        }

        // Find the Address element we just saved
        $address = Address::find()
            ->ownerId($cart->id)
            ->orderBy('dateCreated desc')
            ->one();

        if (!$address) {
            return $this->asJson(['address' => null]);
        }
       
        $formatted = trim(implode(', ', array_filter([
            $address->addressLine1,
            $address->addressLine2,
            $address->locality,
            $address->administrativeArea,
            $address->postalCode,
            $address->countryCode,
        ])));

        return $this->asJson([
            'address' => [
                'addressId'         => $address->id,
                'formatted'         => $formatted,
                'addressLine1'      => $address->addressLine1,
                'addressLine2'      => $address->addressLine2,
                'locality'          => $address->locality,
                'administrativeArea' => $address->administrativeArea,
                'postalCode'        => $address->postalCode,
                'countryCode'       => $address->countryCode,
            ]
        ]);
    }
    public function actionSaveGuestAddress(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        // 1) Validate email
        $email = $request->getBodyParam('guestEmail');
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->asFailure("Please enter a valid email address.");
        }

        // 2) Get or create cart, set guest email
        $cart = Commerce::getInstance()->getCarts()->getCart(true);
        $cart->setEmail($email);

        // 3) Decode JSON address payload
        $addr = Json::decodeIfJson($request->getBodyParam('shippingAddress'));
        
        if (!is_array($addr)) {
            return $this->asFailure("Invalid shipping address payload.");
        }
           $accountPassword = trim((string)$request->getBodyParam('accountPassword'));
$wantsAccount = $accountPassword !== '';

$userEl = User::find()->email($email)->status(null)->one();

if ($wantsAccount) {

    // Create user if not exists
    if (!$userEl) {
        $userEl = new User();
        $userEl->email = $email;
        $userEl->username = $email; // safe default
    }

    // Update full name if provided
    if (!empty($addr['fullName'])) {
        $userEl->fullName = $addr['fullName'];
    }

    // Set password (this is what triggers account creation intention)
    $userEl->newPassword = $accountPassword;

    // ✅ Save user (works across Craft versions)
    if (!Craft::$app->getElements()->saveElement($userEl)) {
        return $this->asFailure("Could not create/update user account.", [
            'errors' => $userEl->getErrors(),
        ]);
    }

    // ✅ Send verification/activation email (only if not active)
    try {
        if ($userEl->getStatus() !== User::STATUS_ACTIVE) {
            Craft::$app->getUsers()->sendActivationEmail($userEl);
        }
    } catch (\Throwable $e) {
        Craft::warning("Activation email failed: " . $e->getMessage(), __METHOD__);
        // don't break checkout flow if email fails
    }
}

        // 4) Raw SQL inserts
        $db     = Craft::$app->getDb();
        $now    = Db::prepareDateForDb(new \DateTime());
        $cartId = $cart->id;
        $db->createCommand()->insert('{{%elements}}', [
            'type'        => Address::class,
            'enabled'     => true,
            'archived'    => false,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ])->execute();

        $elementId = (int)$db->getLastInsertID(); // FIXED
        // Get user ID from session, or from newly created user if account was just created
        $userId = Craft::$app->getUser()->getId();
        if (($userId === null || $userId === 0) && isset($userEl) && $userEl->id) {
            $userId = $userEl->id;
        }
        $userId = ($userId === null || $userId === 0) ? null : (int)$userId;

        // 2. Insert Address
        $db->createCommand()->insert('{{%addresses}}', [
            'id'                 => $elementId,
            'user_id'            => $userId,
            'ownerId'            => $cartId,

            'countryCode'        => $addr['countryCode']        ?? '',
            'administrativeArea' => $addr['administrativeArea'] ?? '',
            'locality'           => $addr['locality']           ?? '',
            'dependentLocality'  => $addr['dependentLocality']  ?? null,
            'postalCode'         => $addr['postalCode']         ?? '',
            'sortingCode'        => $addr['sortingCode']        ?? null,
            'addressLine1'       => $addr['addressLine1']       ?? '',
            'addressLine2'       => $addr['addressLine2']       ?? '',
            'organization'       => $addr['organization']       ?? null,
            'organizationTaxId'  => $addr['organizationTaxId']  ?? null,
            'fullName'           => $addr['fullName']           ?? null,
            'firstName'          => $addr['firstName']          ?? null,
            'lastName'           => $addr['lastName']           ?? null,
            'latitude'           => $addr['latitude']           ?? null,
            'longitude'          => $addr['longitude']          ?? null,
            'phone' => $addr['phone'] ?? null,
            'dateCreated'        => $now,
            'dateUpdated'        => $now,
        ])->execute();

        // Grab the new address ID
        $addressId = (int)$elementId;
        // dd($addressId);
        $shippingAddress = $db->createCommand("
            SELECT * FROM {{%addresses}} WHERE id = :id
        ", [
            ':id' => $addressId,
        ])->queryOne();

        $cart->setShippingAddress($shippingAddress);

        Craft::$app->getElements()->saveElement($cart);

        //         if (!Craft::$app->getElements()->saveElement($cart)) {
        //             return $this->asFailure("Could not save the cart with shipping address.", [
        //                 'errors' => $cart->getErrors(),
        //             ]);
        // }
        // 6) Build a formatted string
        $formatted = implode(', ', array_filter([
            $addr['addressLine1']       ?? '',
            $addr['addressLine2']       ?? '',
            $addr['locality']           ?? '',
            $addr['administrativeArea'] ?? '',
            $addr['postalCode']         ?? '',
            $addr['countryCode']        ?? '',
        ], fn($part) => trim((string)$part) !== ''));

        // 7) Return the JSON payload
        return $this->asSuccess("Address saved", [
            'address' => [
                'addressId'          => $addressId,
                'formatted'          => $formatted,
                'addressLine1'       => $addr['addressLine1']       ?? '',
                'addressLine2'       => $addr['addressLine2']       ?? '',
                'locality'           => $addr['locality']           ?? '',
                'administrativeArea' => $addr['administrativeArea'] ?? '',
                'postalCode'         => $addr['postalCode']         ?? '',
                'countryCode'        => $addr['countryCode']        ?? '',
                'fullName'           => $addr['fullName']           ?? '',
                'phone'              => $addr['phone']              ?? '',
            ],
        ]);
    }


    //Add a line item to an order this is core action for adding products to orders
public function actionAddLineItem()
{
    $this->requirePostRequest();
    $request = Craft::$app->getRequest();
    $currentUser = Craft::$app->getUser()->getIdentity();

    // Product lookup
    $productId = $request->getBodyParam('productId');
    $product = $this->getProduct($productId);
    if (!$product) {
        return $this->asFailure("Invalid product ID.");
    }

    // Shipping inputs
    $shippingType = $request->getBodyParam('shippingType'); // 'delivery' or 'pickup'
    $shippingMethodId = $request->getBodyParam('shippingMethodId');
    $pickupMethodId = $request->getBodyParam('pickupMethodId');
    $addressId = $request->getBodyParam('shippingAddressId');
    if (!$shippingType && $pickupMethodId) {
        $shippingType = 'pickup';
    }
    
    // FIX 1: Get shippingAddressJson for both guests and logged-in users
    $shippingAddressJson = $request->getBodyParam('shippingAddressJson');
    $shipDay = $request->getBodyParam('deliveryDay');
    $json = $request->getBodyParam('shippingMethodJson');
    $shippingMethod = $json ? json_decode($json, true) : null;
    $zone = $shippingMethod['_raw']['zone'] ?? [];
    $basePrice = $zone['cost'] ?? ($shippingMethod['price'] ?? null);
    $extraBoxPrice = $zone['additionalItemCost'] ?? null;
    $portion = $request->getBodyParam('options')['portion'] ?? null;
    $shipTimeSlot = $request->getBodyParam('shippingTimeslot');
    $guestEmail = $request->getBodyParam('guestEmail');
    $customerPhone = $request->getBodyParam('customerPhone');

    // FIX 2: Determine address based on user status and shipping type
    $addressRaw = null;
    
    if ($shippingType === 'pickup') {
        // Pickup logic remains the same
        $pickupMethods = CustomFunctions::productGetPickupMethods($product);
        $selectedMethod = null;
        $selectedPickup = null;

        foreach ($pickupMethods as $method) {
            if ($method['id'] == $pickupMethodId) {
                $selectedMethod = $method;
            }

            foreach ($method['pickups'] as $pickup) {
                if ($pickup['id'] == $pickupMethodId) {
                    $selectedMethod = $method;
                    $selectedPickup = $pickup;
                    break 2;
                }
            }
        }

        if ($selectedMethod && !$selectedPickup) {
            $selectedPickup = $selectedMethod['pickups'][0] ?? null;
        }

        if (!$selectedPickup) {
            return $this->asFailure("Invalid pickup location.");
        }

        $addr = $selectedPickup['pickupLocation']['address'];
        $shippingAddress = new Address([
            'title' => 'Pickup: ' . $selectedPickup['pickupLocation']['title'],
            'countryCode' => $addr['countryCode'],
            'administrativeArea' => $addr['administrativeArea'],
            'locality' => $addr['locality'],
            'postalCode' => $addr['postalCode'],
            'addressLine1' => $addr['addressLine1'] ?: 'Pickup Location',
            'addressLine2' => $addr['addressLine2'] ?? '',
            'phone' => $customerPhone,
        ]);
        $shippingAddress->user_id = null; // Pickup location - not a user address

        $lineItemOptions['pickupCost'] = $selectedPickup['cost'];
    } else {
        // FIX 3: Delivery logic - handle both logged-in users and guests
        if (is_numeric($addressId) && $currentUser) {
            // Logged-in user with address ID from dropdown

            $shippingAddress = $this->getAddressOrRecreate($addressId);
            if (!$shippingAddress) {
                return $this->asFailure("Invalid shipping address ID.");
            }

            // Ensure the address belongs to the current user
            if ($shippingAddress->ownerId !== $currentUser->id) {
                return $this->asFailure("This address doesn't belong to your account.");
            }

            // Validate state/territory is present
            if (empty(trim($shippingAddress->administrativeArea ?? ''))) {
                return $this->asFailure("Your state is incorrect. Please try making new address");
            }
        } else if ($shippingAddressJson) {
            // FIX 4: Use shippingAddressJson for both guests and logged-in users
            // (when they're using a newly entered address or the dropdown value contains JSON)
            $addr = json_decode($shippingAddressJson, true);

            if (
                !is_array($addr) ||
                !isset(
                    $addr['countryCode'],
                    $addr['administrativeArea'],
                    $addr['locality'],
                    $addr['postalCode'],
                    $addr['addressLine1']
                )
            ) {
                return $this->asFailure("Shipping address is not properly formatted.");
            }

            // Validate state/territory is present for AU addresses
            if ($addr['countryCode'] === 'AU' && empty(trim($addr['administrativeArea'] ?? ''))) {
                return $this->asFailure("Your state is incorrect. Please try making new address");
            }

            // FIX 5: Check if this is an address ID from dropdown (value format)
            // Also allow guest users to load from saved addressId if available
            $savedAddressId = $addr['addressId'] ?? ($addr['id'] ?? null);
            if (is_numeric($savedAddressId) && $currentUser) {
                // This is actually an address ID from the dropdown

                $shippingAddress = $this->getAddressOrRecreate($savedAddressId);
            
                if (!$shippingAddress) {
                    return $this->asFailure("Invalid shipping address ID.");
                }

                // Never allow non-user-owned addresses (for example old cart/pickup addresses)
                if ((int)$shippingAddress->ownerId !== (int)$currentUser->id || (int)($shippingAddress->user_id ?? 0) !== (int)$currentUser->id) {
                    return $this->asFailure("This address doesn't belong to your account.");
                }
            } else {
                // This is a new address JSON
                $shippingAddress = new Address([
                    'title' => 'Ship to ' . ($addr['locality'] ?? 'Address'),
                    'countryCode' => $addr['countryCode'],
                    'administrativeArea' => $addr['administrativeArea'],
                    'locality' => $addr['locality'],
                    'postalCode' => $addr['postalCode'],
                    'addressLine1' => $addr['addressLine1'],
                    'addressLine2' => $addr['addressLine2'] ?? '',
                    'fullName' => $addr['fullName'] ?? null,
                    'phone' => $addr['phone'] ?? null,
                ]);

                // Set user_id: logged-in user gets their ID, guest gets null
                if ($currentUser) {
                    $shippingAddress->ownerId = $currentUser->id;
                    $shippingAddress->user_id = $currentUser->id;
                } else {
                    $shippingAddress->user_id = null; // Guest checkout
                }
            }
        } else {
            return $this->asFailure("Shipping address is required for delivery.");
        }

        if ($shippingType === 'delivery' && !$shippingMethodId && !$pickupMethodId) {
            return $this->asFailure("A shipping method is required for delivery orders.");
        }

        // Validate phone number is present for all orders
        if (empty($shippingAddress->phone)) {
            return $this->asFailure("A phone number is required for orders.");
        }
    }

    // Calculate shipping cost
    $n = 1;
    if ($product && in_array(($product->type->handle ?? null), ['productBox', 'normalProduct'], true)) {
        $n = (int)($product->numberOfBox ?? 1);
    } elseif ($product && ($product->type->handle ?? null) === 'wholeAnimal') {
        $block = $product->productPortionControl->one();
        if ($block) {
            switch ((int)$portion) {
                case 1:
                    $n = (int)($block->portion1boxes ?? 1);
                    break;
                case 2:
                    $n = (int)($block->portion2boxes ?? 1);
                    break;
                case 4:
                    $n = (int)($block->portion4boxes ?? 1);
                    break;
                case 8:
                    $n = (int)($block->portion8boxes ?? 1);
                    break;
                default:
                    $n = 1;
            }
        }
    }
    
    $shippingCostTotal = (1 * $basePrice) + (($n - 1) * $extraBoxPrice);

    // Cart and user handling
    $cartService = Commerce::getInstance()->getCarts();
    $cart = $cartService->getCart(true);
    // Force default gateway to Stripe (ID 3) when adding to cart
    if ((int)$cart->gatewayId !== 3) {
        $cart->gatewayId = 3;
        Craft::$app->getElements()->saveElement($cart);
    }

    // Handle guest users
    if (!$currentUser) {
        $email = $request->getBodyParam('guestEmail');
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->asFailure("Please enter a valid email address.");
        }
        $cart->setEmail($email);
    }

    // FIX 6: Preserve user addresses and create a cart-owned copy when needed
    $cartShippingAddress = $shippingAddress;

    if ($shippingType === 'delivery' && $currentUser) {
        if ($shippingAddress->id) {
            // Address already belongs to user; do not reassign it to the cart
            if ((int)$shippingAddress->ownerId === (int)$currentUser->id) {
                if ($shippingAddress->user_id === null) {
                    $shippingAddress->user_id = $currentUser->id;
                    Craft::$app->getElements()->saveElement($shippingAddress);
                }
                $cartShippingAddress = $this->cloneAddressForOwner($shippingAddress, $cart->id, null);
                if (!Craft::$app->getElements()->saveElement($cartShippingAddress)) {
                    return $this->asFailure("Could not save cart shipping address.", [
                        'errors' => $cartShippingAddress->getErrors()
                    ]);
                }
                // Manually update phone after clone save (not captured from request body)
                if ($shippingAddress->phone) {
                    Craft::$app->getDb()->createCommand()
                        ->update('{{%addresses}}', ['phone' => $shippingAddress->phone], ['id' => $cartShippingAddress->id])
                        ->execute();
                    $cartShippingAddress->phone = $shippingAddress->phone;
                }
            } else {
                // Address exists but doesn't belong to current user (e.g. previously assigned to a cart,
                // or soft-deleted). Clone it as a new element for this cart to avoid ElementNotFoundException.
                $cartShippingAddress = $this->cloneAddressForOwner($shippingAddress, $cart->id, null);
                if (!Craft::$app->getElements()->saveElement($cartShippingAddress)) {
                    return $this->asFailure("Could not save cart shipping address.", [
                        'errors' => $cartShippingAddress->getErrors()
                    ]);
                }
                if ($shippingAddress->phone) {
                    Craft::$app->getDb()->createCommand()
                        ->update('{{%addresses}}', ['phone' => $shippingAddress->phone], ['id' => $cartShippingAddress->id])
                        ->execute();
                    $cartShippingAddress->phone = $shippingAddress->phone;
                }
            }
        } else {
            // New delivery address: save to user's address book, then clone for cart
            $shippingAddress->ownerId = $currentUser->id;
            $shippingAddress->user_id = $currentUser->id;
            if (!Craft::$app->getElements()->saveElement($shippingAddress)) {
                return $this->asFailure("Could not save user shipping address.", [
                    'errors' => $shippingAddress->getErrors()
                ]);
            }

            $cartShippingAddress = $this->cloneAddressForOwner($shippingAddress, $cart->id, null);

            if (!Craft::$app->getElements()->saveElement($cartShippingAddress)) {
                return $this->asFailure("Could not save cart shipping address.", [
                    'errors' => $cartShippingAddress->getErrors()
                ]);
            }
            // Manually update phone after clone save (not captured from request body)
            if ($shippingAddress->phone) {
                Craft::$app->getDb()->createCommand()
                    ->update('{{%addresses}}', ['phone' => $shippingAddress->phone], ['id' => $cartShippingAddress->id])
                    ->execute();
                $cartShippingAddress->phone = $shippingAddress->phone;
            }
        }
    } else {
        // Guest checkout or pickup: keep address cart-owned and user_id null
        $shippingAddress->ownerId = $cart->id;
        $shippingAddress->user_id = null;
        if (!Craft::$app->getElements()->saveElement($shippingAddress)) {
            return $this->asFailure("Could not save shipping address.", [
                'errors' => $shippingAddress->getErrors()
            ]);
        }
    }
    

    // Apply shipping method & address
    if ($shippingMethodId) {
        $cart->setFieldValue('orderShippingMethod', [$shippingMethodId]);
    }
    $cart->setShippingAddress($cartShippingAddress);
    Craft::$app->getElements()->saveElement($cart);

    // Build line item options
    $lineItemOptions = $request->getBodyParam('options', []);
    $lineItemOptions['shipDay'] = $shipDay;
    $lineItemOptions['shipTimeSlot'] = $shipTimeSlot;
    $lineItemOptions['portion'] = $portion;
    $lineItemOptions['shippingMethod'] = $shippingMethod;
    $lineItemOptions['shippingType'] = $shippingType;
    
    if ($pickupMethodId) {
        $lineItemOptions['pickupMethodId'] = $pickupMethodId;
    }
    
    $lineItemOptions = CustomFunctions::array_map_deep(
        $lineItemOptions,
        function ($v) {
            if (is_string($v) && ($decoded = json_decode($v, true)) !== null) {
                return $decoded;
            }
            return $v;
        }
    );

    // Persist a line-item shipping snapshot so mixed pickup/delivery carts
    // don't rely on a single cart-level shipping address at order-complete time.
    $lineAddressPhone = $shippingAddress->phone ?? null;
    if (!$lineAddressPhone && $shippingAddress->id) {
        $lineAddressPhone = Craft::$app->getDb()->createCommand(
            "SELECT phone FROM {{%addresses}} WHERE id = :id",
            [':id' => (int)$shippingAddress->id]
        )->queryScalar() ?: null;
    }
    $lineItemOptions['shippingAddress'] = [
        'countryCode'        => (string)($shippingAddress->countryCode ?? ''),
        'administrativeArea' => (string)($shippingAddress->administrativeArea ?? ''),
        'postalCode'         => (string)($shippingAddress->postalCode ?? ''),
        'locality'           => (string)($shippingAddress->locality ?? ''),
        'addressLine1'       => (string)($shippingAddress->addressLine1 ?? ''),
        'addressLine2'       => (string)($shippingAddress->addressLine2 ?? ''),
        'firstName'          => (string)($shippingAddress->firstName ?? ''),
        'lastName'           => (string)($shippingAddress->lastName ?? ''),
        'fullName'           => (string)($shippingAddress->fullName ?? ''),
        'phone'              => $lineAddressPhone ? (string)$lineAddressPhone : '',
        'shippingType'       => (string)($shippingType ?? 'delivery'),
    ];

    $productOwnerType = $product->productOwner->value . 'Id';
    $productOwner = $product->getFieldValue($productOwnerType)->one();

    if ($productOwner) {
        $lineItemOptions['business'] = [
            'id' => $productOwner->id,
            'name' => $productOwner->title,
            'contact' => $productOwner->publicContactNumber ?? null,
            'email' => $productOwner->email ?? null,
            'uri' => $productOwner->uri ?? null,
        ];
    }

    // Add line item
    $qty = (int)$request->getBodyParam('qty', 1);
    $note = $request->getBodyParam('note', '');
    $lineItem = $this->addLineItem(
        $cart,
        $product->defaultVariant->id,
        $lineItemOptions,
        $qty,
        $note
    );

    if ($lineItem === false) {
        return $this->asFailure("Failed to add to cart.", [
            'errors' => $cart->getErrors()
        ]);
    }

    // Update line item with shipping details
    Craft::$app->getDb()->createCommand()->update(
        '{{%commerce_lineitems}}',
        [
            'shipDay' => $shipDay ?: null,
            'shipTimeSlot' => $shipTimeSlot ?: null,
            'portion' => $portion ?: null,
            'shippingMethodJson' => is_string($json) ? $json : Json::encode($shippingMethod),
        ],
        ['id' => $lineItem->id]
    )->execute();

    return $this->asSuccess("Added to cart", [
        'lineItem' => $lineItem,
        'cartUrl' => Craft::$app->getSites()->getCurrentSite()->getBaseUrl() . 'shop/cart'
    ]);
}


    //Remove a line item from an order
    public function actionRemoveLineItem()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();
        // dd($request->getBodyParam('orderNumber'));
        $order = $this->getOrderById($request->getBodyParam('orderNumber'));

        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        $lineItem = $this->getLineItem($order, $request->getBodyParam('lineItemId'));
        if ($lineItem == null) {
            return $this->asFailure("Invalid line item ID.");
        }

        $success = $this->removeLineItem($order, $lineItem);
        if ($success === false) {
            return $this->asFailure("Failed to remove line item.");
        }

        return $this->asSuccess("Removed Lineitem", ["lineItem" => $lineItem]);
    }

    public function actionSaveorderruns()
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        $runname = $request->getBodyParam('inputData'); //"runname555"; //$runinfo['runname'];
        $runface =  $request->getBodyParam('faceData'); //"runface6666"; //$runinfo['runface'];
        $abattoirdate = $request->getBodyParam('fields[abattoirDate]'); //$runinfo['abattoirdate'];
        $butcherdate = $request->getBodyParam('fields[butcherDateStart]'); //$runinfo['butcherdate'];
        $deliverydate = $request->getBodyParam('fields[deliveryWindowStart]');  //$runinfo['deliverydate'];
        $token = Commerce::getInstance()->getCarts()->generateCartNumber(); //$runinfo['deliverydate'];

        $command = Craft::$app->db->createCommand()->insert('hc_order_runs', array(
            'runname'    => $runname,
            'facingname'    => $runface,
            'abattoirdate'    => $abattoirdate,
            'butcherdate'    => $butcherdate,
            'deliverydate'    => $deliverydate,
            'run_status'    => "---",
            'token' =>  $token,
            'created_by' => $this->vendor->id,
            'created_at' => date("Y-m-d h:i:s"),  //date("Y-m-d h:i A")
            'updated_at' =>  date("Y-m-d h:i:s")
        ));
        $command->execute();
        //return $this->renderTemplate('_vendor/orders/_order_list'); //

        // return $this->redirectToPostedUrl('_vendor/orders/_order_list');
        return $this->redirect('v/orders/my-run');
    }


    public function actionSavevendorrunslect()
    {
        $runid = $_GET['runid'];
        $data = $_GET['array'];
        $path = $_GET['redirect'];
        $sendEmail = isset($_GET['sendEmail']) && $_GET['sendEmail'] === 'true'; // Check if email should be sent

        $json = json_decode($data, true);

        foreach ($json as $item) {
            $recid = $item['recid'];
            $token = $_GET['token'];

            $commandupdate = Craft::$app->db->createCommand()
                ->update('hc_wc_orderlists', ['runid' => $runid, 'token' => $token], ['id' => $recid])
                ->execute();
            // dd($sendEmail);
            //---Send Mail----------------------
            if ($sendEmail) { // Only send email if checkbox is checked
                $qrygetrun = (new Query())
                    ->select('order_number,product_id,billing_email')
                    ->from('hc_wc_orderlists')
                    ->where(['id' => $recid]);
                $rowsrun = $qrygetrun->all();

                if ($rowsrun) {
                    foreach ($rowsrun as $rowrun) {
                        $orderid = $rowrun['order_number'];
                        $productid = $rowrun['product_id'];
                        $email = $rowrun['billing_email'];;
                    }
                }

                $message = "To be confirmed";
                $this->SendEmailRun($email, $message, $recid);
            }
            //-----------------------------
        }

        $qrygetitem = (new Query())
            ->select('run_status')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsitem = $qrygetitem->all();
        if ($rowsitem) {
            foreach ($rowsitem as $rowitem) {
                $rowrunstatus = $rowitem['run_status'];
                if ($rowrunstatus == '---') {
                    $commandupdate1 = Craft::$app->db->createCommand()
                        ->update('hc_order_runs', ['run_status' => 'New Run'], ['id' => $runid])
                        ->execute();
                }
            }
        }

        if ($path == 'unallocated') {
            return $this->redirect('v/orders/my-run');
        } else {
            return $this->redirect('v/orders/order-message-run?runid=' . $runid . '&token=' . $token);
        }
    }
    public function SendEmailRun($toemail, $message, $recid)
    {
        $rowitemname = '';
        $rowfacename = '';

        $qrygetitem = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $recid]);

        $rowsitem = $qrygetitem->all();
        if ($rowsitem) {
            foreach ($rowsitem as $rowitem) {
                $orderstatus = $rowitem['order_status'];
                $runid = $rowitem['runid'];
                $ordernumber = $rowitem['order_number'];
                $rowitemname = $rowitem['item_name'];
                $firstname = $rowitem['billing_first_name'];
                $lastname = $rowitem['billing_last_name'];
                $shipaddress = $rowitem['shipping_address'];
                $shipcity = $rowitem['shipping_city'];
                $shipstate = $rowitem['shipping_state_code'];
                $shipcountrycode = $rowitem['shipping_country_code'];
                $quantity = $rowitem['quantity'];
                $itemcost = $rowitem['item_cost'];
                $phonenumber = $rowitem['billing_phone'];
                $userEmail = $rowitem['user_email'];
            }
        }

        $qrygetrun = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsrun = $qrygetrun->all();
        if ($rowsrun) {
            foreach ($rowsrun as $rowrun) {
                $rowfacename = $rowrun['facingname'];
                $deliverydate = $rowrun['deliverydate'];
            }
        }

        $orderid            = $ordernumber;
        $toname             = 'CustomerName';
        $toemail            =  $toemail;
        $itemname           = $rowitemname;
        $runname            = $rowfacename;
        $messageSubject     = 'Farmer to Fridge - Status of Order Number: ' . $orderid;
        $runstatus          = $orderstatus;
        $customername       = $firstname . " " . $lastname;
        $customeraddress    = $shipaddress . " " . $shipcity . " " . $shipstate . " " . $shipcountrycode;
        $itemtotal = $itemcost * $quantity;

        $info = [
            'farmname' => $this->vendor->title,
            'ordernumber' => $orderid,
            'itemname' => $itemname,
            'runname' => $runname,
            'runstatus' => $runstatus,
            'message' => $message,
            'toemail' => $toemail,
            'customername' => $customername,
            'deliverydate' => $deliverydate,
            'customeraddress' => $customeraddress,
            'quantity' => $quantity,
            'itemcost' => $itemcost,
            'itemtotal' => $itemtotal,
            'orderstatus' => $orderstatus,
            'phonenumber' => $phonenumber,
            'user_email'     => $userEmail,
        ];

        $view = \Craft::$app->getView();
        if ($view->getTemplateMode() !== $view::TEMPLATE_MODE_SITE) {
            $view->setTemplateMode($view::TEMPLATE_MODE_SITE);
        }

        $mail = Craft::$app
            ->getMailer()
            ->compose()
            ->setTo($toemail, $toname)
            ->setCc('farmersent@halfacow.farm')
            //->setCc('webmixph@gmail.com')
            ->setSubject($messageSubject)
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/order_update', [
                'info' => $info
            ]))
            ->send();
        if (!$mail) {
            $msg = "There was a problem with your submission, please check the form and try again!";
        } else {
            $msg = "Send Successfully to: " . $toemail;
        }
    }

    public function actionViewruns()
    {
        $runid = $_GET['runid'];
        $token = $_GET['token'];
        $path = $_GET['redirect'];

        if ($path == 'unallocated') {
            return $this->redirect('v/orders/my-run');
        } else {
            return $this->redirect('v/orders/order-message-run?runid=' . $runid . '&token=' . $token);
        }
    }

    public function actionRemoverunslect()
    {
        $runid = $_GET['runid'];
        $data = $_GET['array'];
        $returnTo = $_GET['returnto'] ?? '';
        $json = json_decode($data, true);

        foreach ($json as $item) {
            $recid = $item['recid'];
            // $uid = $this->vendor->id;
            $commandupdate = Craft::$app->db->createCommand()
                ->update('hc_wc_orderlists', ['runid' => '0', 'token' => null], ['id' => $recid])
                ->execute();
        }

        $cnt = '';
        $qrygetrun = (new Query())
            ->select('count(id) as total')
            ->from('hc_wc_orderlists')
            ->where(['runid' => $runid]);
        $rowsrun = $qrygetrun->count();
        //$cnt = $rowsrun['total'];
        if ($rowsrun == '0') {
            $commandupdate = Craft::$app->db->createCommand()
                ->update('hc_order_runs', ['run_status' => '---'], ['id' => $runid])
                ->execute();
        }

        // Redirect based on returnTo parameter
        if ($returnTo === 'runlist') {
            return $this->redirect('v/runs/list');
        }

        return $this->redirect('v/orders/my-run');
        //return $this->redirect('v/orders/order-message-run?runid='.$runid.'&token='.$token);

    }

    public function actionArchiveRun()
    {
        $this->requirePostRequest();

        $runId = Craft::$app->request->getBodyParam('runid');
        if (!$runId) {
            return $this->asJson(['ok' => false, 'error' => 'Missing runid']);
        }

        $db = Craft::$app->db;

        $tx = $db->beginTransaction();
        try {
            // Mark run as closed/archived (no emails)
            $db->createCommand()->update('hc_order_runs', [
                'run_status' => 'Closed',

            ], ['id' => $runId])->execute();


            $tx->commit();
            return $this->asJson(['ok' => true]);
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Craft::error($e->getMessage(), __METHOD__);
            return $this->asJson(['ok' => false, 'error' => 'Server error']);
        }
    }

    public function actionMarkRunDelivered()
    {
        $this->requirePostRequest();

        $runId = Craft::$app->request->getBodyParam('runid');
        if (!$runId) {
            return $this->asJson(['ok' => false, 'error' => 'Missing runid']);
        }

        $db = Craft::$app->db;
        $tx = $db->beginTransaction();
        try {
            // Update the run itself
            $db->createCommand()->update('hc_order_runs', [
                'run_status'    => 'Delivered',
                // optional fields if you have them:
                // 'is_closed'     => 0,
                // 'datedelivered' => new Expression('NOW()'),
                // 'deliverydate'  => new Expression('NOW()'),
            ], ['id' => $runId])->execute();

            // Update all orders in the run
            $db->createCommand()->update('hc_wc_orderlists', [
                'order_status' => 'Delivered',
            ], ['runid' => $runId])->execute();

            $tx->commit();
            return $this->asJson(['ok' => true]);
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Craft::error($e->getMessage(), __METHOD__);
            return $this->asJson(['ok' => false, 'error' => 'Server error']);
        }
    }

    public function actionUpdateorderruns()
    {
        $this->requirePostRequest();

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            return $this->asRaw('fail');
        }

        // Input
        $runid               = Craft::$app->request->getBodyParam('rid');
        $runstatus           = Craft::$app->request->getBodyParam('rs');
        $data                = Craft::$app->request->getBodyParam('arr', []);
        $abattoirDate        = Craft::$app->request->getBodyParam('adt');
        $butcherDateStart    = Craft::$app->request->getBodyParam('bdt');
        $deliveryWindowStart = Craft::$app->request->getBodyParam('ddt');

        if (!$runid || !is_array($data) || empty($data)) {
            return $this->asRaw('fail');
        }

        $db = Craft::$app->db;
        $tx = $db->beginTransaction();
        try {
            // Update each selected order row
            foreach ($data as $item) {
                $recid       = $item['id'] ?? null;
                $orderstatus = $item['orderstatus'] ?? null;
                if (!$recid) {
                    continue;
                }

                // Update order list row
                $db->createCommand()
                    ->update('hc_wc_orderlists', [
                        'order_status' => $orderstatus,
                        'runid'        => $runid,
                    ], ['id' => $recid])
                    ->execute();
            }

            // Update the parent run once
            $db->createCommand()
                ->update('hc_order_runs', [
                    'run_status'  => $runstatus,
                    'deliverydate' => $deliveryWindowStart,
                    // if you also store abattoir/butcher at run-level, add them too:
                    // 'abattoirdate' => $abattoirDate,
                    // 'butcherdate'  => $butcherDateStart,
                ], ['id' => $runid])
                ->execute();

            // NO EMAILS HERE — intentionally omitted

            $tx->commit();
            return $this->asRaw('done');
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            Craft::error($e->getMessage(), __METHOD__);
            return $this->asRaw('fail');
        }
    }
    public function actionSendmessageorderruns()
    {
        $request = Craft::$app->getRequest();
        $this->requirePostRequest();

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            return $this->asJson(['ok' => false, 'error' => 'Not logged in']);
        }

        $vendor = $currentUser->vendorId->one();
        if (!$vendor) {
            return $this->asJson(['ok' => false, 'error' => 'Vendor not found']);
        }

        $runid              = $request->getBodyParam('rid');
        $runstatus          = $request->getBodyParam('rs', 'Delivered');
        $message            = (string)$request->getBodyParam('msg', '');
        $data               = (array)$request->getBodyParam('arr', []);
        $abattoirDate       = $request->getBodyParam('adt');
        $butcherDateStart   = $request->getBodyParam('bdt');
        $deliveryWindowStart = $request->getBodyParam('ddt');

        if (!$runid) {
            return $this->asJson(['ok' => false, 'error' => 'Missing run id']);
        }

        // If no specific rows were passed, pull all rows for this run
        if (empty($data)) {
            $data = (new Query())
                ->select(['id', 'order_status'])
                ->from('hc_wc_orderlists')
                ->where(['runid' => $runid])
                ->all();

            // Normalize to match expected shape [{id:..., orderstatus:...}]
            $data = array_map(function ($row) {
                return [
                    'id' => $row['id'],
                    'orderstatus' => $row['order_status'] ?: 'Delivered',
                ];
            }, $data);
        }

        $wc_vendorid    = $vendor->wc_vendor_id;
        $craft_userid   = $vendor->id; // fixed (was incorrectly set)
        $send = 0;
        $failed = 0;

        foreach ($data as $item) {
            $recid       = $item['id'];
            $orderstatus = $item['orderstatus'] ?? $runstatus;

            $rowrun = (new Query())
                ->select(['order_number', 'product_id', 'billing_email'])
                ->from('hc_wc_orderlists')
                ->where(['id' => $recid])
                ->one();

            if (!$rowrun) {
                $failed++;
                continue;
            }

            $orderid   = $rowrun['order_number'];
            $productid = $rowrun['product_id'];
            $email     = $rowrun['billing_email'] ?: '';

            Craft::$app->db->createCommand()->insert('hc_order_message_runs', [
                'runid'         => $runid,
                'vendor_id'     => $wc_vendorid,
                'orderlist_id'  => $recid,
                'order_number'  => $orderid,
                'product_id'    => $productid,
                'token'         => Commerce::getInstance()->getCarts()->generateCartNumber(),
                'run_status'    => $runstatus,
                'order_status'  => $orderstatus,
                'message'       => $message,
                'toemail'       => $email,
                'fromemail'     => '',
                'abattoir_date' => $abattoirDate,
                'butcher_date'  => $butcherDateStart,
                'delivery_date' => $deliveryWindowStart,
                'created_by'    => $craft_userid,
                'date_created'  => date('Y-m-d H:i:s'),
            ])->execute();

            // Update order row
            Craft::$app->db->createCommand()
                ->update('hc_wc_orderlists', ['order_status' => $orderstatus, 'runid' => $runid], ['id' => $recid])
                ->execute();

            // Update run (status + delivery date if provided)
            $updates = ['run_status' => $runstatus];
            if ($deliveryWindowStart) $updates['deliverydate'] = $deliveryWindowStart;

            Craft::$app->db->createCommand()
                ->update('hc_order_runs', $updates, ['id' => $runid])
                ->execute();

            // Send email per-order
            $this->SendEmail($email, $message, $runstatus, $orderid, $recid, $runid, $orderstatus);
            $send++;
        }

        // Notify sender (current user)
        $toemailsender = $currentUser->email; // fixed
        $this->SendEmailTotal($toemailsender, $message, $send, $failed, $runid);

        return $this->asJson(['ok' => true, 'sent' => $send, 'failed' => $failed]);
    }
    public function SendEmail($toemail, $message, $runstatus, $ordernumber, $recid, $runid, $orderstatus)
    {
        $rowitemname = '';
        $rowfacename = '';
        $totalamt   = '0';
        $quantity = '0';

        $qrygetitem = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $recid]);

        $rowsitem = $qrygetitem->all();
        if ($rowsitem) {
            foreach ($rowsitem as $rowitem) {
                $rowitemname = $rowitem['item_name'];
                $firstname = $rowitem['billing_first_name'];
                $lastname = $rowitem['billing_last_name'];
                $shipaddress = $rowitem['shipping_address'];
                $shipcity = $rowitem['shipping_city'];
                $shipstate = $rowitem['shipping_state_code'];
                $shippostcode = $rowitem['shipping_postcode'];
                $shipcountrycode = $rowitem['shipping_country_code'];
                $quantity = $rowitem['quantity'];
                $itemcost = $rowitem['item_cost'];
                $totalamt = $itemcost * $quantity;
            }
        }

        $qrygetrun = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsrun = $qrygetrun->all();
        if ($rowsrun) {
            foreach ($rowsrun as $rowrun) {
                $rowrunname = $rowrun['runname'];
                $rowfacename = $rowrun['facingname'];
                $deliverydate = $rowrun['deliverydate'];
            }
        }


        // $queryqty = (new Query())
        //     ->select('sum(item_cost*quantity) as total, count(order_total_amount) as count')
        //     ->from('hc_wc_orderlists')
        //     ->wehere(['vendor_id' => $this->vendor->wc_vendor_id])
        //     ->andWhere(['runid' => $runid]);

        // $ordersqty = $queryqty->one(); 
        // $orderstotal = $ordersqty['total'];
        // $orderscount = $ordersqty['count'];

        if ($runstatus == 'Delivered') {
            $commands = Craft::$app->db->createCommand()->insert('hc_delivered', array(
                'runname'         => $rowrunname,
                'facingname'     => $rowfacename,
                'order_number'     => $ordernumber,
                'farmbutcher'  => 'ButcherName',
                'archiveddate'  => date("Y-m-d"),
                'totalorders'   => $totalamt,
                'weightqty'    => $quantity,
                'runid'    => $runid,
                'recid'    => $recid,
                'butcherid'   => '0001',
                'created_by'       => $this->vendor->id,
                'created_at'       => date("Y-m-d h:i:s"),
                'delivered_date'       => $deliverydate
            ));
            $commands->execute();

            $commandupdate = Craft::$app->db->createCommand()
                ->update('hc_wc_orderlists', ['order_status' => $runstatus], ['id' => $recid])
                ->execute();
        }

        $orderid            = $ordernumber;
        //$fromname           = 'abelomada';
        //$fromemail          = 'abeltobiaso@gmail.com'; 
        $toname             = 'CustomerName';
        $itemname           = $rowitemname;
        $runname            = $rowfacename;
        $messageSubject     = 'Farmer to Fridge - Order Number: ' . $orderid;
        $runstatus          = $runstatus;
        $customername       = $firstname . " " . $lastname;
        $customeraddress    = $shipaddress . " " . $shipcity . " " . $shippostcode . " " . $shipstate . " " . $shipcountrycode;
        $itemtotal = $itemcost * $quantity;

        $info = [
            'farmname' => $this->vendor->title,
            'ordernumber' => $orderid,
            'itemname' => $itemname,
            'runname' => $runname,
            'runstatus' => $runstatus,
            'message' => $message,
            'toemail' => $toemail,
            'customername' => $customername,
            'deliverydate' => $deliverydate,
            'customeraddress' => $customeraddress,
            'quantity' => $quantity,
            'itemcost' => $itemcost,
            'itemtotal' => $itemtotal,
            'orderstatus' => $orderstatus
        ];

        $view = \Craft::$app->getView();
        if ($view->getTemplateMode() !== $view::TEMPLATE_MODE_SITE) {
            $view->setTemplateMode($view::TEMPLATE_MODE_SITE);
        }

        $mail = Craft::$app
            ->getMailer()
            ->compose()
            //->setFrom($fromemail,$fromname)
            ->setTo($toemail, $toname)
            //->setCc('webmixph@gmail.com')
            ->setCc('farmersent@halfacow.farm')
            ->setSubject($messageSubject)
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/order_message_runs', [
                'info' => $info
            ]))
            //->setTextBody($html)
            ->send();
        if (!$mail) {
            $msg = "There was a problem with your submission, please check the form and try again!";
        } else {
            $msg = "Send Successfully to: " . $toemail;
        }
        // return $this->renderTemplate('_email/mjml', [
        //     'msg' => $msg,'info' => $info
        // ]);
    }


    public function SendEmailTotal($toemail, $message, $send, $failed, $runid)
    {

        $qrygetrun = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsrun = $qrygetrun->all();
        if ($rowsrun) {
            foreach ($rowsrun as $rowrun) {
                $rowrunname = $rowrun['runname'];
                $rowfacename = $rowrun['facingname'];
                $deliverydate = $rowrun['deliverydate'];
            }
        }

        $info = [
            'send' => $send,
            'failed' => $failed,
            'vendorname' => $this->vendor->title,
            'bulkmessage' => 'You have successfully send order message to',
            'runid' => $runid,
            'runname' => $rowrunname
        ];

        $view = \Craft::$app->getView();
        if ($view->getTemplateMode() !== $view::TEMPLATE_MODE_SITE) {
            $view->setTemplateMode($view::TEMPLATE_MODE_SITE);
        }
        $toname = 'sender';
        $messageSubject     = 'Farmer to Fridge - Order Message Status';
        $mail = Craft::$app
            ->getMailer()
            ->compose()
            ->setTo($toemail, $toname)
            ->setCc('farmersent@halfacow.farm')
            //->setCc('webmixph@gmail.com')
            ->setSubject($messageSubject)
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/totalsend', [
                'info' => $info
            ]))
            ->send();
        if (!$mail) {
            $msg = "There was a problem with your submission, please check the form and try again!";
        } else {
            $msg = "Send Successfully to: " . $toemail;
        }
    }



    public function actionGetcustomerorder(): Response
    {
        $this->requirePostRequest();

        $req = Craft::$app->getRequest();
        $rid = (int) $req->post('rid');

        if (!$rid) {
            throw new BadRequestHttpException('Missing rid.');
        }

        $orders = (new Query())
            ->select('*')
            ->from('{{%hc_wc_orderlists}}')
            ->where([
                'id'        => $rid,
                'vendor_id' => $this->vendor->wc_vendor_id, // keep your vendor scoping
            ])
            ->one();

        if (!$orders) {
            return $this->asJson(['error' => 'Order not found']);
        }

        // Helper: pick the first non-empty (after trim) value
        $val = static function (...$candidates): string {
            foreach ($candidates as $c) {
                if ($c === null) {
                    continue;
                }
                $t = trim((string)$c);
                if ($t !== '') {
                    return $t;
                }
            }
            return '';
        };

        $arr = [
            'firstname' => $val($orders['billing_first_name']  ?? null, $orders['shipping_first_name']  ?? null),
            'lastname'  => $val($orders['billing_last_name']   ?? null, $orders['shipping_last_name']   ?? null),
            'email'     => $val($orders['billing_email']       ?? null, $orders['shipping_email']       ?? null),
            'phone'     => $val($orders['billing_phone']       ?? null, $orders['shipping_phone']       ?? null),
            'street'    => $val($orders['billing_address']     ?? null, $orders['shipping_address']     ?? null),
            // keeping your existing key name "suburd" for compatibility
            'suburd'    => $val($orders['billing_city']        ?? null, $orders['shipping_city']        ?? null),
            'postcode'  => $val($orders['billing_postcode']    ?? null, $orders['shipping_postcode']    ?? null),
            'num_box'   => (string)($orders['num_box']         ?? ''),
            'note'      => (string)($orders['customer_note']   ?? ''),
        ];

        return $this->asJson($arr);
    }


    public function actionUpdatecustorder()
    {
        $rid = $_POST['rid'] ?? null;
        $firstname = $_POST['firstname'] ?? '';
        $lastname = $_POST['lastname'] ?? '';
        $email = $_POST['email'] ?? '';
        $phone = $_POST['phone'] ?? '';
        $street = $_POST['street'] ?? '';
        $suburd = $_POST['suburd'] ?? '';
        $postcode = $_POST['postcode'] ?? '';
        $box = $_POST['box'] ?? '';
        $note = $_POST['note'] ?? '';

        if (!$rid) {
            return json_encode([
                'success' => "error",
                'message' => "Missing order ID"
            ]);
        }

        // Update both billing and shipping fields for consistency
        $commandupdaterun = Craft::$app->db->createCommand()
            ->update('hc_wc_orderlists', [
                // Billing fields
                'billing_first_name' => $firstname,
                'billing_last_name' => $lastname,
                'billing_email' => $email,
                'billing_phone' => $phone,
                'billing_address' => $street,
                'billing_city' => $suburd,
                'billing_postcode' => $postcode,
                // Shipping fields
                'shipping_first_name' => $firstname,
                'shipping_last_name' => $lastname,
                'shipping_phone' => $phone,
                'shipping_address' => $street,
                'shipping_city' => $suburd,
                'shipping_postcode' => $postcode,
                // Other fields
                'num_box' => $box,
                'customer_note' => $note
            ], ['id' => $rid])
            ->execute();

        $arr = array(
            'success' => "success",
            'message' => "Successfully Updated - ID# " . $rid
        );
        return json_encode($arr);
    }

    public function actionSaveallcsvdata(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $data = $request->getBodyParam('arr', []);

        // ✅ helper: force "Y-m-d H:i" and default time to 00:00 if missing
        $formatOrderDate = function ($value): ?string {
            $value = trim((string)$value);
            if ($value === '') return null;

            // Date only: "YYYY-MM-DD" -> "YYYY-MM-DD 00:00"
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return $value . ' 00:00';
            }

            // Hour only: "YYYY-MM-DD HH" -> "YYYY-MM-DD HH:00"
            if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}$/', $value)) {
                return $value . ':00';
            }

            // Already correct: "YYYY-MM-DD HH:MM"
            if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}$/', $value)) {
                return $value;
            }

            // Has seconds: "YYYY-MM-DD HH:MM:SS" -> trim seconds
            if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}:\d{2}$/', $value)) {
                return substr($value, 0, 16);
            }

            // Try known formats with time
            $formatsWithTime = [
                'Y-m-d H:i:s', 'Y-m-d H:i',
                'd/m/Y H:i:s', 'd/m/Y H:i',
                'm/d/Y H:i:s', 'm/d/Y H:i',
                'd-m-Y H:i:s', 'd-m-Y H:i',
                'Y-m-d\TH:i:s', 'Y-m-d\TH:i',
            ];

            foreach ($formatsWithTime as $fmt) {
                $dt = \DateTime::createFromFormat($fmt, $value);
                if ($dt instanceof \DateTime) {
                    return $dt->format('Y-m-d H:i');
                }
            }

            // Date-only formats -> force 00:00
            $formatsDateOnly = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y'];
            foreach ($formatsDateOnly as $fmt) {
                $dt = \DateTime::createFromFormat($fmt, $value);
                if ($dt instanceof \DateTime) {
                    return $dt->format('Y-m-d 00:00');
                }
            }

            // Fallback
            $ts = strtotime($value);
            if ($ts !== false) {
                $hasTime = preg_match('/\d{1,2}:\d{2}/', $value) || preg_match('/\s\d{1,2}\b/', $value);
                return $hasTime ? date('Y-m-d H:i', $ts) : date('Y-m-d 00:00', $ts);
            }

            return null;
        };

        $cnt = 0;
        $ext = 0;

        foreach (($data ?? []) as $item) {
            // Safe reads
            $vendorid        = trim((string)($item['vendorid'] ?? ''));
            $productseller   = (string)($item['productseller'] ?? '');
            $numbox          = (string)($item['numbox'] ?? '0');
            $firstname       = (string)($item['firstname'] ?? '');
            $lastname        = (string)($item['lastname'] ?? '');
            $ordernumber     = trim((string)($item['ordernumber'] ?? ''));
            $orderstatus     = (string)($item['orderstatus'] ?? '');
            $orderdateRaw    = (string)($item['orderdate'] ?? '');
            $custnote        = (string)($item['custnote'] ?? '');
            $productid       = trim((string)($item['productid'] ?? ''));
            $itemname        = (string)($item['itemname'] ?? '');
            $quantity        = (string)($item['quantity'] ?? '');
            $itemcost        = trim((string)($item['itemcost'] ?? ''));
            $shippingmethod  = (string)($item['shippingmethod'] ?? '');
            $ordertotal      = (string)($item['ordertotal'] ?? '');
            $billingcompany  = (string)($item['billingcompany'] ?? '');
            $billingaddress  = (string)($item['billingaddress'] ?? '');
            $billingcity     = (string)($item['billingcity'] ?? '');
            $billingstatecode= (string)($item['billingstatecode'] ?? '');
            $billingpostcode = (string)($item['billingpostcode'] ?? '');
            $billingcountry  = (string)($item['billingcountry'] ?? '');
            $billingphone    = (string)($item['billingphone'] ?? '');
            $billingemail    = (string)($item['billingemail'] ?? '');
            $shippingfirstname= (string)($item['shippingfirstname'] ?? '');
            $shippinglastname = (string)($item['shippinglastname'] ?? '');
            $shippingaddress  = (string)($item['shippingaddress'] ?? '');
            $shippingcity     = (string)($item['shippingcity'] ?? '');
            $shippingstatecode= (string)($item['shippingstatecode'] ?? '');
            $shippingpostcode = (string)($item['shippingpostcode'] ?? '');
            $shippingcountry  = (string)($item['shippingcountry'] ?? '');
            $metadata         = (string)($item['metadata'] ?? '');

            // ✅ enforce date format
            $orderdate = $formatOrderDate($orderdateRaw) ?? date('Y-m-d 00:00');

            if ($numbox === '') {
                $numbox = '0';
            }

            // Basic required checks (optional but helps avoid garbage)
            if ($vendorid === '' || $ordernumber === '' || $productid === '') {
                // skip bad rows silently
                continue;
            }

            // Exists check (same as your logic)
            $exists = (new Query())
                ->from('hc_wc_orderlists')
                ->where([
                    'vendor_id'     => $vendorid,
                    'order_number'  => $ordernumber,
                    'product_id'    => $productid,
                    'item_cost'     => $itemcost,
                ])
                ->exists();

            if ($exists) {
                $ext++;
                continue;
            }

            // Insert
            Craft::$app->db->createCommand()->insert('hc_wc_orderlists', [
                'vendor_id'             => $vendorid,
                'product_seller'        => $productseller,
                'num_box'               => $numbox,
                'billing_first_name'    => $firstname,
                'billing_last_name'     => $lastname,
                'order_number'          => $ordernumber,
                'quantity'              => $quantity,
                'order_status'          => $orderstatus,
                'order_date'            => $orderdate,           // ✅ "Y-m-d H:i"
                'customer_note'         => $custnote,
                'product_id'            => $productid,
                'item_name'             => $itemname,
                'item_cost'             => $itemcost,
                'shipping_method_title' => $shippingmethod,
                'order_total_amount'    => $ordertotal,
                'billing_company_name'  => $billingcompany,
                'billing_address'       => $billingaddress,
                'billing_city'          => $billingcity,
                'billing_state_code'    => $billingstatecode,
                'billing_postcode'      => $billingpostcode,
                'billing_country_code'  => $billingcountry,
                'billing_email'         => $billingemail,
                'billing_phone'         => $billingphone,
                'shipping_first_name'   => $shippingfirstname,
                'shipping_last_name'    => $shippinglastname,
                'shipping_address'      => $shippingaddress,
                'shipping_city'         => $shippingcity,
                'shipping_state_code'   => $shippingstatecode,
                'shipping_postcode'     => $shippingpostcode,
                'shipping_country_code' => $shippingcountry,
                'orderversion'          => 'v1',
                'metadata'              => $metadata,
                'dtimport'              => date('Y-m-d H:i'),    // ✅ 24h
            ])->execute();

            $cnt++;
        }

        return $this->asJson([
            'success' => 'done',
            'insert'  => $cnt,
            'exist'   => $ext,
            'message' => "Total Records Inserted: {$cnt}<br>Total Exist: {$ext}",
        ]);
    }


    public function actionUpdatecsvdata(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $data = $request->getBodyParam('arr');


        $cnt = 0;
        $ext = 0;
        foreach ($data as $item) {

            $recid = $item['id'];
            $vendorid = $item['vendorid'];
            // $productseller = $item['productseller'];
            $numbox = $item['numbox'];
            // $firstname = $item['firstname'];
            // $lastname = $item['lastname'];
            $ordernumber = $item['ordernumber'];
            // $orderstatus = $item['orderstatus'];
            // $orderdate = $item['orderdate'];
            // $custnote = $item['custnote'];
            $productid = $item['productid'];
            // $itemname = $item['itemname'];
            // $quantity = $item['quantity'];
            $itemcost = $item['itemcost'];
            // $shippingmethod = $item['shippingmethod'];
            // $ordertotal = $item['ordertotal'];
            // $billingcompany = $item['billingcompany'];
            // $billingaddress = $item['billingaddress'];
            // $billingcity = $item['billingcity'];
            // $billingstatecode = $item['billingstatecode'];
            // $billingpostcode = $item['billingpostcode'];
            // $billingcountry = $item['billingcountry'];
            // $billingphone = $item['billingphone'];
            // $billingemail = $item['billingemail'];
            // $shippingfirstname = $item['shippingfirstname'];
            // $shippinglastname = $item['shippinglastname'];
            // $shippingaddress = $item['shippingaddress'];
            // $shippingcity = $item['shippingcity'];
            // $shippingstatecode = $item['shippingstatecode'];
            // $shippingpostcode = $item['shippingpostcode'];
            // $shippingcountry = $item['shippingcountry'];
            // $num_box = '0';

            $qrygetrun = (new Query())
                ->select('*')
                ->from('hc_wc_orderlists')
                ->where(['vendor_id' => $vendorid])
                ->andwhere(['order_number' => $ordernumber])
                ->andwhere(['product_id' => $productid])
                ->andwhere(['item_cost' => $itemcost]);
            // ->andwhere(['item_name' => $itemname ])

            $rowsrun = $qrygetrun->all();
            if ($rowsrun) {
                foreach ($rowsrun as $rowrun) {
                    $idss = $rowrun['id'];

                    if ($numbox == '') {
                        $numbox = '0';
                    }

                    $commandupdaterun = Craft::$app->db->createCommand()
                        //  ->update('hc_wc_orderlists', ['billing_email' =>$billingemail,'billing_phone' => $billingphone], ['id' => $idss])
                        //  ->update('hc_wc_orderlists', ['num_box' =>'0'])
                        ->update('hc_wc_orderlists', ['num_box' => $numbox], ['id' => $idss])
                        ->execute();
                }

                $ext = $ext + 1;
            } else {
                // $command = Craft::$app->db->createCommand()->insert('hc_wc_orderlists', array(
                //     'vendor_id' => $vendorid,'product_seller' =>$productseller, 'num_box' =>$numbox, 'billing_first_name' => $firstname , 'billing_last_name' => $lastname , 'order_number' => $ordernumber, 'quantity' => $quantity, 'num_box' => $num_box,
                //     'order_status' => $orderstatus, 'order_date' => $orderdate,'customer_note' => $custnote, 'product_id' => $productid, 'item_name' => $itemname, 'item_cost' => $itemcost,
                //     'shipping_method_title' => $shippingmethod, 'order_total_amount' => $ordertotal, 'billing_company_name' => $billingcompany, 'billing_address' => $billingaddress,
                //     'billing_city' => $billingcity, 'billing_state_code' =>  $billingstatecode, 'billing_postcode' =>  $billingpostcode, 'billing_country_code' => $billingcountry,
                //     'billing_email' => $billingemail, 'billing_phone' => $billingphone, 'shipping_first_name' => $shippingfirstname, 'shipping_last_name' => $shippinglastname,
                //     'shipping_address' => $shippingaddress, 'shipping_city' => $shippingcity , 'shipping_state_code' => $shippingstatecode , 'shipping_postcode' => $shippingpostcode, 'shipping_country_code' => $shippingcountry, 
                //     'dtimport'  => date("Y-m-d h:i")
                //  ));
                //  $command->execute();
                // $cnt= $cnt +1;

            }
        }
        $arr = array(
            'success' => "done",
            'insert' => $cnt,
            'exist' => $ext,
            'message' => "Total Records Inserted: " . $cnt . "<br>Total Exist: " . $ext
        );
        return $this->asJson($arr);
    }

    public function actionTicketorder()
    {
        $orderid    = $_POST['orderid'];
        $idrec    = $_POST['idrec'];

        //    return  $orderid;


        $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->where(['order_number' => $orderid])
            ->andWhere(['idrec' => $idrec])
            ->andWhere([
                'or',
                ['isclosed' => 0],
                ['isclosed' => '0'],
                ['isclosed' => null],
            ])
            ->orderBy('id DESC');

        $token = '';
        $msg = '';
        $rowsrun = $query->all();
        if ($rowsrun) {

            foreach ($rowsrun as $rowrun) {
                $token = $rowrun['token'];
                $msg = 'found';
            }
        }
        $arr = array('msg' => $msg, 'token' => $token);
        return json_encode($arr);
    }

    public function actionUpdatecsvdatameta(): Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();
        $data = $request->getBodyParam('arr');

        $cnt = 0;
        $ext = 0;
        foreach ($data as $item) {

            $recid = $item['id'];
            $vendorid = $item['vendorid'];
            $numbox = $item['numbox'];
            $ordernumber = $item['ordernumber'];
            $productid = $item['productid'];
            $itemcost = $item['itemcost'];
            $metadata = $item['metadata'];

            $qrygetrun = (new Query())
                ->select('*')
                ->from('hc_wc_orderlists')
                ->where(['vendor_id' => $vendorid])
                ->andwhere(['order_number' => $ordernumber])
                ->andwhere(['product_id' => $productid])
                ->andwhere(['item_cost' => $itemcost]);

            $rowsrun = $qrygetrun->all();
            if ($rowsrun) {
                foreach ($rowsrun as $rowrun) {
                    $idss = $rowrun['id'];

                    $commandupdaterun = Craft::$app->db->createCommand()
                        ->update('hc_wc_orderlists', ['metadata' => $metadata], ['id' => $idss])
                        ->execute();
                    $cnt = $cnt + 1;
                }

                $ext = $ext + 1;
            }
        }
        $arr = array(
            'success' => "done",
            'insert' => $cnt,
            'exist' => $ext,
            'message' => "Total Records Inserted: " . $cnt . "<br>Total Exist: " . $ext
        );
        return $this->asJson($arr);
    }

    public function actionSendmessageorder()
    {

        $email      = $_POST['email'];
        $msgtype    = $_POST['msgtype'];
        // $subject    = "My"; //$msgtype." - ".$_POST['subject'];
        $message    = $_POST['msg'];
        $idrec      = $_POST['idrec'];
        $toname     = 'CustomerName';

        $wc_vendorid = $this->vendor->wc_vendor_id;
        $craft_vendorid = $this->vendor->wc_vendor_id;
        $craft_userid = $this->vendor->id;
        $wc_vendorname = $this->vendor;


        $this->requirePostRequest();
        $this->requireLogin();

        $runid = "0";

        $qrygetuser = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $idrec]);

        $rowsusr = $qrygetuser->all();
        if ($rowsusr) {
            foreach ($rowsusr as $rowusr) {
                $runid = $rowusr['runid'];
                $custaddress = $rowusr['shipping_address'] . " " . $rowusr['shipping_city'] . " " . $rowusr['shipping_state_code'] . " " . $rowusr['shipping_postcode'] . " " . $rowusr['shipping_country_code'];
                $ordernumber = $rowusr['order_number'];
                $orderstatus = $rowusr['order_status'];
                $orderphone = $rowusr['billing_phone'];
                $orderemail = $rowusr['billing_email'];
                $custname = $rowusr['billing_first_name'] . " " . $rowusr['billing_last_name'];
                $orderdate = $rowusr['order_date'];
                $productname = $rowusr['item_name'];
            }
        }

        $rowrunname = '';
        $rowfacename = '';
        $deliverydate = '';
        $qrygetrun = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsrun = $qrygetrun->all();
        if ($rowsrun) {
            foreach ($rowsrun as $rowrun) {
                $rowrunname = $rowrun['runname'];
                $rowfacename = $rowrun['facingname'];
                $deliverydate = $rowrun['deliverydate'];
            }
        }
        $token = Commerce::getInstance()->getCarts()->generateCartNumber();

        $ticketno = strtoupper(substr(md5(microtime()), 0, 10));

        $ticketid = $this->validateTicket($ordernumber, $orderemail, $message, $msgtype, $orderdate, $productname, $token, $idrec, $ticketno);
        $subject    = "Ticket# " . $ticketno . " | " . $this->vendor->title . " | Ticket Type: " . $msgtype . " | Ticket Status: Opened";

        $command = Craft::$app->db->createCommand()->insert('hc_customer_sendmessage', array(
            'vendor_id'     => $wc_vendorid,
            'vendor_name'  => $wc_vendorname,
            'token'         => $token,
            'order_id'    => $idrec,
            'order_number'    => $ordernumber,
            'order_status'   => $orderstatus,
            'run_name'       => $rowrunname,
            'run_id'       => $runid,
            'email'       => $email,
            'subject' => $subject,
            'msgtype'  => $msgtype,
            'message' => $message,
            'ticketid' => $ticketid,
            'order_number' => $ordernumber,
            'datesend'  => date("Y-m-d h:i:s"),
            'created_by'    => $craft_userid,
            'created_at'  => date("Y-m-d h:i:s")
        ));
        $command->execute();

        $cmdupdateorder = Craft::$app->db->createCommand()
            ->update('hc_wc_orderlists', ['isticket' => '1'], ['id' => $idrec])
            ->execute();

        $info = [
            'order_number' => $ordernumber,
            'vendorname' => $this->vendor->title,
            'message' => $message,
            'runname' => $rowrunname,
            'custname' => $custname,
            'order_status' => $orderstatus,
            'phonenumber' => $orderphone,
            'ticketno' => $ticketno,
            'type' => $msgtype,
            'customeraddress' => $custaddress
        ];

        $mail = Craft::$app
            ->getMailer()
            ->compose()
            ->setTo($email, $toname)
            ->setCc('farmersent@halfacow.farm')
            ->setSubject("Farmer to Fridge - Order Management (" . $subject . ")")
            ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/send_order_message', [
                'info' => $info
            ]))

            ->send();

        $this->response->format = \yii\web\Response::FORMAT_JSON;

        if (!$mail) {
            return [
                'success' => false,
                'message' => 'There was a problem with your submission, please check the form and try again!'
            ];
        } else {
            return [
                'success' => true,
                'message' => 'done',
                'redirect' => Craft::$app->getSites()->currentSite->baseUrl . 'v/farms/' . $wc_vendorid . '/tickets'
            ];
        }
    }

    //Send Ticket
    public function validateTicket($ordernumber, $orderemail, $message, $tickettype, $orderdate, $productname, $token, $idrec, $ticketno)
    {
        $qryget = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->where(['order_number' => $ordernumber])
            ->Andwhere(['tickettype' => $tickettype]);

        $rows = $qryget->all();
        if ($rows) {
            foreach ($rows as $row) {
                $isclosed = $row['isclosed'];
                if ($isclosed == 0) {
                    $command = Craft::$app->db->createCommand()->insert('hc_ticket_message_orders', array(
                        'ticket_id'     => strtoupper($ticketno),
                        'idrec'     => $idrec,
                        'order_number'     => $ordernumber,
                        'vendor_name'     => $this->vendor->title,
                        'user_id'     => '',
                        'username'     => '',
                        'message'     => $message,
                        'custemail'     => $orderemail,
                        'tickettype'     => $tickettype,
                        'orderdate'     => $orderdate,
                        'productname'     => preg_replace('/[^a-zA-Z0-9_ -]/s', ' ', $productname), //strip_tags($productname), 
                        'sender'     => 'vendor',
                        'wc_vendorid'  => $this->vendor->wc_vendor_id,
                        'token'         => $token,
                        'datesend'  => date("Y-m-d h:i:s")
                    ));
                    $command->execute();
                    return $ticketid;
                }
                //else{
                //  $this->createTicket($ordernumber,$orderemail,$message,$tickettype,$orderdate,$productname,$token,$idrec);
                //}
            }
        } else {
            $this->createTicket($ordernumber, $orderemail, $message, $tickettype, $orderdate, $productname, $token, $idrec, $ticketno);
        }


        //    return $this->asSuccess("Ticket Submitted Successfully!", ["order" => $orderNumber]);

    }

    public function createTicket($ordernumber, $orderemail, $message, $tickettype, $orderdate, $productname, $token, $idrec, $ticketno)
    {

        $input = $orderdate;
        $newdate = strtotime($input);
        $orderdate = date('Y-m-d h:i:s', $newdate);

        $command = Craft::$app->db->createCommand()->insert('hc_ticket_message_orders', array(
            'ticket_id'     => strtoupper($ticketno),
            'idrec'     => $idrec,
            'order_number'     => $ordernumber,
            'vendor_name'     => $this->vendor->title,
            'user_id'     => '',
            'username'     => '',
            'message'     => $message,
            'custemail'     => $orderemail,
            'tickettype'     => $tickettype,
            'orderdate'     => $orderdate,
            'productname'     => preg_replace('/[^a-zA-Z0-9_ -]/s', ' ', $productname), //strip_tags($productname), 
            'sender'     => 'vendor',
            'wc_vendorid'  => $this->vendor->wc_vendor_id,
            'token'         => $token,
            'datesend'  => date("Y-m-d h:i:s")
        ));
        $command->execute();
        return $ticketno;
    }

    //Send Ticket
    public function actionSendticket()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $orderNumber = $request->getBodyParam('orderNumber');
        $message     = $request->getBodyParam('message');

        $order = $this->getOrder($orderNumber);
        if ($order == null) {
            return $this->asFailure("Invalid order ID.");
        }

        if ($message == null) {
            return $this->asFailure("Message is Empty!");
        }

        $ordernumber        = $orderNumber;
        $vendorname         = $request->getBodyParam('txtvendor');
        $vendorid           = $request->getBodyParam('vendorid');
        $custemail           = $request->getBodyParam('custemail');

        // $wc_vendorid        = $this->vendor->wc_vendor_id; 

        $ticketid = substr(md5(microtime()), 0, 10);

        $command = Craft::$app->db->createCommand()->insert('hc_ticket_message_orders', array(
            'ticket_id'     => strtoupper($ticketid),
            'order_number'     => $ordernumber,
            'vendor_name'     => $vendorname,
            'user_id'     => $this->currentUser->id,
            'username'     => $this->currentUser,
            'message'     => $message,
            'custemail'     => $custemail,
            'sender'     => 'user',
            'wc_vendorid'  => $vendorid,
            'token'         => Commerce::getInstance()->getCarts()->generateCartNumber(),
            'datesend'  => date("Y-m-d h:i:s")
        ));
        $command->execute();

        return $this->asSuccess("Ticket Submitted Successfully!", ["order" => $orderNumber]);
    }

    //Send Ticket
    public function actionSendticketmsg()
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $request = Craft::$app->getRequest();

        $ticketid   = $request->getBodyParam('ticketid');
        $ordernumber = $request->getBodyParam('ordernumber');
        $message    = $request->getBodyParam('message');
        $vendorname = $request->getBodyParam('vendorname');
        $vendorid   = $request->getBodyParam('vendorid');
        $token      = $request->getBodyParam('token');
        $uname      = $request->getBodyParam('uname');
        $sender     = $request->getBodyParam('sender');
        $isSend     = $request->getBodyParam('isSend');

        $qryget = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->where(['token' => $token]);

        $rows = $qryget->all();
        if ($rows) {
            foreach ($rows as $row) {
                $isclosed = $row['isclosed'];
                $tickettype = $row['tickettype'];
                $orderdate = $row['orderdate'];
                $productname = $row['productname'];
                $idrec = $row['idrec'];
                $custemail  = $row['custemail'];
            }
        }

        $qrygetuser = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $idrec]);

        $rowsusr = $qrygetuser->all();
        if ($rowsusr) {
            foreach ($rowsusr as $rowusr) {
                $runid = $rowusr['runid'];
                $custaddress = $rowusr['shipping_address'] . " " . $rowusr['shipping_city'] . " " . $rowusr['shipping_state_code'] . " " . $rowusr['shipping_postcode'] . " " . $rowusr['shipping_country_code'];
                $ordernumber = $rowusr['order_number'];
                $orderstatus = $rowusr['order_status'];
                $orderphone = $rowusr['billing_phone'];
                $orderemail = $rowusr['billing_email'];
                $custname = $rowusr['billing_first_name'] . " " . $rowusr['billing_last_name'];
                $orderdate = $rowusr['order_date'];
                $productname = $rowusr['item_name'];
            }
        }

        if ($uname == "Send to:" || $uname == null) {
            $arr = array(
                'status' => "fail",
                'message' => "<span style='color:red'>Ticket Order not selected!</span>"
            );
            return json_encode($arr);
        }

        if ($message == null) {
            $arr = array(
                'status' => "fail",
                'message' => "<span style='color:red'>Message is Empty!</span>"
            );
            return json_encode($arr);
        }

        $command = Craft::$app->db->createCommand()->insert('hc_ticket_message_orders', array(
            'user_id'     => $this->currentUser->id,
            'username'    => $this->currentUser,
            'message'     => $message,
            'sender'      => $sender,
            'ticket_id'   => strtoupper($ticketid),
            'order_number' => $ordernumber,
            'vendor_name' => $vendorname,
            'wc_vendorid' => $vendorid,
            'custemail'   => $custemail,
            'tickettype'  => $tickettype,
            'orderdate'   => $orderdate,
            'productname' => preg_replace('/[^a-zA-Z0-9_ -]/s', ' ', $productname),
            'idrec'       => $idrec,
            'token'       => $token,
            'datesend'    => date("Y-m-d h:i:s")
        ));
        $command->execute();

        $subject    = "Ticket# " . $ticketid . " | " . $this->vendor->title . " | Ticket Type: " . $tickettype . " | Ticket Status: Opened";

        $rowrunname = '';
        $rowfacename = '';
        $deliverydate = '';
        $qrygetrun = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['id' => $runid]);

        $rowsrun = $qrygetrun->all();
        if ($rowsrun) {
            foreach ($rowsrun as $rowrun) {
                $rowrunname = $rowrun['runname'];
                $rowfacename = $rowrun['facingname'];
                $deliverydate = $rowrun['deliverydate'];
            }
        }

        $info = [
            'order_number' => $ordernumber,
            'vendorname' => $this->vendor->title,
            'message' => $message,
            'runname' => $rowrunname,
            'custname' => $custname,
            'order_status' => $orderstatus,
            'phonenumber' => $orderphone,
            'ticketno' => $ticketid,
            'type' => $tickettype,
            'customeraddress' => $custaddress
        ];

        if ($isSend == '1') {
            $mail = Craft::$app
                ->getMailer()
                ->compose()
                ->setTo($custemail, $custname)
                ->setCc('farmersent@halfacow.farm')
                ->setSubject("HALFCOW - Order Management (" . $subject . ")")
                ->setHtmlBody(Craft::$app->getView()->renderTemplate('_email/send_order_message', [
                    'info' => $info
                ]))
                ->send();

            if (!$mail) {
                $arr = array(
                    'status' => "fail",
                    'message' => "<span style='color:red'>Message Not Send!</span>"
                );
                return json_encode($arr);
            } else {
                $arr = array(
                    'status' => "done",
                    'message' => "<span style='color:green'>Message Send!</span>"
                );
                return json_encode($arr);
            }
        } else {
            if (!$command) {
                $arr = array(
                    'status' => "fail",
                    'message' => "<span style='color:red'>Message Not Save!</span>"
                );
                return json_encode($arr);
            } else {
                $arr = array(
                    'status' => "done",
                    'message' => "<span style='color:green'>Message was Save!</span>"
                );
                return json_encode($arr);
            }
        }
    }


    public function actionGetmsgticket()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $ticketid =  $request->getBodyParam('ticketid');
        $orderNumber = $request->getBodyParam('ordernumber');

        $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->Where(['ticket_id' => $ticketid])
            ->andWhere(['order_number' => $orderNumber])
            ->orderby('id DESC');
        //  ->groupBy('ticket_id , order_number');

        $msgs = $query->all(); // Execute the query to get orders
        return json_encode($msgs);
    }

    public function actionCloseticket()
    {
        $this->requirePostRequest();
        $this->requireLogin();
        $request = Craft::$app->getRequest();

        $token =  $request->getBodyParam('token');
        $id =  $request->getBodyParam('id');

        $cmdupdateorder = Craft::$app->db->createCommand()
            ->update('hc_wc_orderlists', ['isticket' => '0'], ['id' => $id])
            ->execute();

        $cmdupdateticket = Craft::$app->db->createCommand()
            ->update('hc_ticket_message_orders', ['isclosed' => '1'], ['token' => $token])
            ->execute();

        if ($cmdupdateorder) {
            return  "ok";
        }


        //  $query = (new Query())
        //  ->select('*')
        //  ->from('hc_ticket_message_orders')
        //  ->Where(['ticket_id' => $ticketid])
        //  ->andWhere(['order_number' => $orderNumber])
        //  ->orderby('id DESC');
        //  ->groupBy('ticket_id , order_number');

        // $msgs = $query->all(); // Execute the query to get orders
        // return json_encode($msgs);

    }


    /**
     * Returns shipping methods for a given address and product
     */
    public function actionShippingMethods()
    {
        $request = Craft::$app->getRequest();
        $addressId = $request->getParam('addressId');
        $productId = $request->getParam('productId');

        if (!$addressId || !$productId) {
            return $this->asJson([]);
        }

        // Get the address
        $address = \craft\elements\Address::find()
            ->id($addressId)
            ->one();

        if (!$address) {
            return $this->asJson([]);
        }

        // Get the product
        $product = \craft\commerce\elements\Product::find()
            ->id($productId)
            ->one();

        if (!$product) {
            return $this->asJson([]);
        }

        // Get shipping methods based on address and product
        $shippingMethods = CustomFunctions::productGetSuburbDeliveryMethods(
            $product,
            $address->postalCode,
            $address->locality
        );

        // Format the shipping methods to match what the frontend expects
        $formattedMethods = [];
        foreach ($shippingMethods as $method) {
            // Each zone in the method might represent a different shipping option
            foreach ($method['zones'] as $zone) {
                $name = $method['customerTitle'] ?: $method['title'];
                $displayName = $name;

                if (!empty($zone['cost'])) {
                    // Format with HTML for better display
                    $displayName = '<span class="method-name">' . htmlspecialchars($name) . '</span> <span class="ml-1 text-green-600 method-cost">$' . number_format($zone['cost'], 2) . '</span>';
                }

                $formattedMethods[] = [
                    'id' => $method['id'] . '_' . $zone['zone'], // Unique ID combining method and zone
                    'name' => $displayName, // Use customer-facing title if available with HTML formatting
                    'label' => $displayName, // Add label property for dropdown compatibility
                    'value' => $method['id'] . '_' . $zone['zone'], // Add value property for dropdown compatibility
                    'cost' => $zone['cost'],
                    'daysAvailable' => $zone['daysAvailable'],
                    'methodId' => $method['id'],
                    'zoneId' => $zone['zone']
                ];
            }
        }

        return $this->asJson($formattedMethods);
    }

    /**
     * Ensures that an order's customer is correctly associated with the current user.
     * Call this method for existing orders loaded from the database that might
     * have incorrect customer associations.
     * 
     * @param Order $order The order to check and update
     * @return bool Whether the customer was updated
     */
    private function ensureOrderCustomerAssociation(Order $order)
    {
        // Skip if no current user
        if (!$this->currentUser) {
            return false;
        }

        // If the order's customer has no user ID but email matches current user
        if (
            $order->customer &&
            (!$order->customer->id || $order->customer->id != $this->currentUser->id) &&
            $order->email && $order->email == $this->currentUser->email
        ) {

            // Update the customer to be associated with the current user
            $order->setCustomer($this->currentUser);
            return Craft::$app->getElements()->saveElement($order);
        }

        return false;
    }

    public function actionGroupAddonsUpdate()
    {
        $request = Craft::$app->getRequest();

        // Require login
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new \yii\web\ForbiddenHttpException('Login required');
        }

        // Expect URL like: /v/farms/group-addons/update/<farmId>/<groupId>
        // or at least .../update/ANY/<groupId> (we only need groupId here)
        $segments = $request->getSegments();
        // dd($segments);
        $groupId  =  isset($segments[3]) ? (int)$segments[3] : null;
        if (!$groupId) {
            throw new \yii\web\BadRequestHttpException('Missing groupId.');
        }

        // 1) Load the parent row from `group_addons`
        $groupRow = (new \craft\db\Query())
            ->from('{{%group_addons}}')
            ->where(['id' => $groupId])
            ->one();

        if (!$groupRow) {
            throw new \yii\web\BadRequestHttpException('Group not found.');
        }

        $farmId            = (int)($groupRow['farmId'] ?? 0);
        $selectedProductId = (int)($groupRow['productId'] ?? 0);
        $groupName         = (string)($groupRow['group_name'] ?? '');
        $groupUnit         = (int)($groupRow['group_unit'] ?? 0);
        $selectedPortion8  = (bool)($groupRow['portion_8'] ?? false);
        $selectedPortion4  = (bool)($groupRow['portion_4'] ?? false);
        $selectedPortion2  = (bool)($groupRow['portion_2'] ?? false);
        $selectedPortion1  = (bool)($groupRow['portion_1'] ?? false);

        // 2) Resolve the selected (parent) product
        /** @var \craft\commerce\elements\Product|null $selectedProduct */
        $selectedProduct = $selectedProductId
            ? \craft\commerce\elements\Product::find()->id($selectedProductId)->status(null)->one()
            : null;

        // 3) Load child rows from `addons_products_unit` (productAddonId => unit)
        $selectedAddonUnits = [];        // productAddonId => unit
        $selectedProductAddons = [];     // [{ id, title, sku, price, url, type, subtitle, image, units }, ...]

        $childRows = (new \craft\db\Query())
            ->from('{{%addons_products_unit}}')
            ->where(['groupAddonId' => $groupId])
            ->all();

        foreach ($childRows as $r) {
            $pid  = (int)$r['productAddonId'];
            $unit = (int)$r['unit'];
            if ($pid > 0) {
                $selectedAddonUnits[$pid] = $unit;
            }
        }

        // Fetch full product info for those selected IDs (optional but useful)
        if (!empty($selectedAddonUnits)) {
            /** @var \craft\commerce\elements\Product[] $selectedProducts */
            $selectedProducts = \craft\commerce\elements\Product::find()
                ->id(array_keys($selectedAddonUnits))
                ->status(null)
                ->limit(null)
                ->all();

            foreach ($selectedProducts as $p) {
                $selectedProductAddons[] = [
                    'id'       => $p->id,
                    'title'    => $p->title,
                    'sku'      => $p->defaultSku,
                    'price'    => $p->defaultPrice,
                    'url'      => $p->getUrl(),
                    'type'     => $p->availableAsAddonProduct->label ?? null,
                    'subtitle' => $p->type->handle ?? null,
                    'image'    => $p->image ?? null,
                    'units'    => $selectedAddonUnits[$p->id] ?? 0,
                ];
            }

            $products = \craft\commerce\elements\Product::find()
                ->relatedTo($farmId)
                ->status(null)
                ->all();

            $addonsTypeHandle = 'Addon Only';
            $addonsTypeHandle2  = 'Addon + Normal';
            $addonsproducts = [];
            // dd($products);
            foreach ($products as $product) {
                $avaiableAddonsProduct = $product->availableAsAddonProduct->label ?? null;
                if ($avaiableAddonsProduct == $addonsTypeHandle || $avaiableAddonsProduct == $addonsTypeHandle2) {
                    $addonsproducts[] = [
                        'id'    => $product->id,
                        'title' => $product->title,
                        'sku'   => $product->defaultSku,
                        'price' => $product->defaultPrice,
                        'url'   => $product->getUrl(),
                        'type'   => $product->availableAsAddonProduct->label ?? null,
                        'subtitle' => $product->type->handle,
                        'image' => $product->image
                    ];
                }
            }

            // dd($selectedProduct);
            // 5) Render update view
            return $this->renderTemplate('_vendor/groupaddons/update_group_addons.twig', [
                'farmId'              => $farmId,
                'groupId'             => $groupId,
                'addonsproducts'      => $addonsproducts,
                'selectedProduct'     => $selectedProduct,
                // helpful extras for prefilling the form:
                'groupName'           => $groupName,
                'groupUnit'           => $groupUnit,
                'selectedProductAddons' => $selectedProductAddons,
                'selectedPortion8'    => $selectedPortion8,
                'selectedPortion4'    => $selectedPortion4,
                'selectedPortion2'    => $selectedPortion2,
                'selectedPortion1'    => $selectedPortion1,
                'selectedAddonUnits'  => $selectedAddonUnits,   // { productAddonId: unit, ... }
            ]);
        }
    }

    public function actionGroupAddonsDelete()
    {
        $request = Craft::$app->getRequest();

        // Require login
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        // Expect URL like: /v/farms/group-addons/delete/<groupId>
        // Adjust the index if your route differs.
        $segments = $request->getSegments();
        $groupId  = isset($segments[3]) ? (int)$segments[3] : null;
        if (!$groupId) {
            throw new BadRequestHttpException('Missing groupId.');
        }

        $db = Craft::$app->getDb();
        $tx = $db->beginTransaction();

        try {
            // Load the group to retrieve farmId for redirect
            $groupRow = (new Query())
                ->from('{{%group_addons}}')
                ->where(['id' => $groupId])
                ->one();

            if (!$groupRow) {
                throw new BadRequestHttpException('Group not found.');
            }

            $farmId = (int)($groupRow['farmId'] ?? 0);

            // (Optional) authorization check: ensure current user can manage this farm
            // e.g. compare $currentUser->vendorId/... with $farmId

            // Delete children first
            $db->createCommand()
                ->delete('{{%addons_products_unit}}', ['groupAddonId' => $groupId])
                ->execute();

            // Then delete the parent
            $db->createCommand()
                ->delete('{{%group_addons}}', ['id' => $groupId])
                ->execute();

            $tx->commit();

            $redirectUrl = UrlHelper::url("v/farms/{$farmId}/group-addons");

            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'success'  => true,
                    'redirect' => $redirectUrl,
                    'message'  => 'Group deleted.',
                ]);
            }

            Craft::$app->getSession()->setNotice('Group deleted.');
            return $this->redirect($redirectUrl);
        } catch (\Throwable $e) {
            if ($tx && $tx->isActive) {
                $tx->rollBack();
            }
            Craft::error('Failed to delete group: ' . $e->getMessage(), __METHOD__);

            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'success' => false,
                    'error'   => $e->getMessage(),
                ]);
            }

            Craft::$app->getSession()->setError('Could not delete group.');
            // Try to return to the list if we know farmId, else go back
            if (!empty($farmId)) {
                return $this->redirect(UrlHelper::url("v/farms/{$farmId}/group-addons"));
            }
            return $this->goBack();
        }
    }

    public function actionGroupAddons()
    {
        $request = Craft::$app->getRequest();

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        // Expecting URL like /v/farms/{id}/group-addons
        $segments = $request->getSegments();
        $farmId = isset($segments[2]) ? (int)$segments[2] : null;
        if (!$farmId) {
            return $this->asJson(['success' => false, 'error' => 'Farm id missing'])->setStatusCode(400);
        }

        // Load the farm/vendor entry
        $vendor = Entry::find()
            ->id($farmId)
            ->section('businesses')
            ->status(null)
            ->one();

        if (!$vendor) {
            return $this->asJson(['success' => false, 'error' => 'Farm not found'])->setStatusCode(404);
        }

        // Fetch ALL group_addons for this farm, with product title and count of linked product_addons
        $rows = (new Query())
            ->from(['ga' => '{{%group_addons}}'])
            ->leftJoin(['apu' => '{{%addons_products_unit}}'], '[[apu.groupAddonId]] = [[ga.id]]')
            ->leftJoin(['p' => '{{%commerce_products}}'], '[[p.id]] = [[apu.productAddonId]]')
            ->where(['ga.farmId' => $farmId])
            ->select([
                'ga.*',
                'apu.groupAddonId',
                'apu.productAddonId',
                'apu.unit',

            ])
            ->all();

        // Group the results
        $groupedResults = [];
        foreach ($rows as $row) {
            $groupId = $row['id'];

            if (!isset($groupedResults[$groupId])) {
                $groupedResults[$groupId] = [
                    'id' => $row['id'],
                    'group_name' => $row['group_name'],
                    'farmId' => $row['farmId'],
                    'productId' => $row['productId'], // This is the main product ID
                    'group_unit' => $row['group_unit'],
                    'active' => $row['active'],
                    'portion_8' => $row['portion_8'],
                    'portion_4' => $row['portion_4'],
                    'portion_2' => $row['portion_2'],
                    'portion_1' => $row['portion_1'],
                    'dateCreated' => $row['dateCreated'],
                    'dateUpdated' => $row['dateUpdated'],
                    'uid' => $row['uid'],
                    'add_ons' => []
                ];
            }

            if (isset($row['groupAddonId']) && $row['groupAddonId'] !== null) {
                $groupedResults[$groupId]['add_ons'][] = [
                    'groupAddonId' => $row['groupAddonId'],
                    'productAddonId' => $row['productAddonId'],
                    'unit' => $row['unit'],

                ];
            }
        }

        $result = array_values($groupedResults);

        // Now query each main productId using Product model
        foreach ($result as &$group) {
            $productId = $group['productId']; // This is the main product ID from group_addons

            $selectedProduct = Product::find()
                ->id($productId)
                ->status(null)
                ->one();

            if ($selectedProduct) {
                $group['productTitle'] = $selectedProduct->title;
                // You can add other product fields if needed
                $group['productSlug'] = $selectedProduct->slug;
                $group['subtitle']  = $selectedProduct->type->handle;
            }
        }

        // If you also want to query the addon products (productAddonId) using Product model:
        foreach ($result as &$group) {
            foreach ($group['add_ons'] as &$addon) {
                $productAddonId = $addon['productAddonId'];

                $selectedAddonProduct = Product::find()
                    ->id($productAddonId)
                    ->status(null)
                    ->one();

                if ($selectedAddonProduct) {
                    $addon['productTitle'] = $selectedAddonProduct->title;
                    $addon['productSlug'] = $selectedAddonProduct->slug;
                }
            }
        }


        // URLs used by your Twig table (adjust to your routes as needed)


        return $this->renderTemplate('_vendor/groupaddons/groupaddons_layout.twig', [
            'vendor'       => $vendor,
            'result'  => $result,
            'farmId' => $farmId,
            'page'   => 'group-addons',

        ]);
    }

    public function actionGroupAddonsCreate()
    {
        $request = Craft::$app->getRequest();

        // Auth
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        // URL: /v/farms/{farmId}/group-addons-create/{optionalProductId}
        $segments = $request->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null;   // e.g. 45993
        $extraId  = isset($segments[4]) ? (int)$segments[4] : null;   // e.g. 62354 (product id)

        if (!$farmId) {
            return $this->asJson(['success' => false, 'error' => 'Farm id missing'])->setStatusCode(400);
        }

        // Vendor entry
        $vendor = Entry::find()
            ->id($farmId)
            ->section('businesses')
            ->status(null)
            ->one();

        if (!$vendor) {
            return $this->asJson(['success' => false, 'error' => 'Farm not found'])->setStatusCode(404);
        }


        // IMPORTANT: product type handles have no spaces. If label is "Addons Only", handle is probably "addonsOnly".


        // All addons products related to this vendor
        $products = \craft\commerce\elements\Product::find()
            ->relatedTo($vendor)
            ->status(null)
            ->all();

        $addonsTypeHandle = 'Addon Only';
        $addonsTypeHandle2  = 'Addon + Normal';
        $addonsproducts = [];
        // dd($products);
        foreach ($products as $product) {
            $avaiableAddonsProduct = $product->availableAsAddonProduct->label ?? null;
            if ($avaiableAddonsProduct == $addonsTypeHandle || $avaiableAddonsProduct == $addonsTypeHandle2) {
                $addonsproducts[] = [
                    'id'    => $product->id,
                    'title' => $product->title,
                    'sku'   => $product->defaultSku,
                    'price' => $product->defaultPrice,
                    'url'   => $product->getUrl(),
                    'type'   => $product->availableAsAddonProduct->label ?? null,
                    'subtitle' => $product->type->handle,
                    'image' => $product->image
                ];
            }
        }


        // Optional: specific product from the URL (only if addonsOnly & related to this vendor)
        $selectedProduct = null;
        if ($extraId) {
            $selectedProduct = Product::find()
                ->id($extraId)
                ->status(null)
                ->one();
            // If you want to enforce it must exist, uncomment:
            // if (!$selectedProduct) {
            //     return $this->asJson(['success'=>false,'error'=>'Add-on product not found for this vendor'])->setStatusCode(404);
            // }
        }

        return $this->renderTemplate('_vendor/groupaddons/create_group_addons.twig', [
            'farmId'          => $farmId,
            'addonsproducts'  => $addonsproducts,
            'selectedProduct' => $selectedProduct,
        ]);
    }



    public function actionGroupAddonsSave(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $isAjax  = $request->getAcceptsJson();

        // (Optional) require login
        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new \yii\web\ForbiddenHttpException('Login required');
        }

        // ---- Read & sanitize
        $vendorId          = (int)$request->getBodyParam('vendorId');
        $groupId           = $request->getBodyParam('groupId') !== null ? (int)$request->getBodyParam('groupId') : null;
        $selectedProductId = $request->getBodyParam('selectedProductId') ? (int)$request->getBodyParam('selectedProductId') : null;
        $groupName         = trim((string)$request->getBodyParam('groupName'));
        $groupUnit         = (int)$request->getBodyParam('groupUnit');
        // dd($groupId);
        // Multi-portion: read 4 boolean checkbox params
        $portion8 = (bool)$request->getBodyParam('portion_8');
        $portion4 = (bool)$request->getBodyParam('portion_4');
        $portion2 = (bool)$request->getBodyParam('portion_2');
        $portion1 = (bool)$request->getBodyParam('portion_1');

        // multi-select of product IDs
        $selectedAddonsIds = array_map('intval', (array)$request->getBodyParam('selectedAddons', []));
        // per-row inputs: items[ID][id], items[ID][units]
        $itemsRaw          = (array)$request->getBodyParam('items', []);

        $errors = [];

        // ---- Basic validation
        if (!$vendorId) {
            $errors[] = 'Missing vendorId.';
        }
        if ($groupName === '') {
            $errors[] = 'Group Name is required.';
        }
        if ($groupUnit <= 0) {
            $errors[] = 'Group Unit must be a positive integer.';
        }

        // ---- Load vendor
        $vendor = null;
        if ($vendorId) {
            $vendor = Entry::find()
                ->id($vendorId)
                ->section('businesses')
                ->status(null)
                ->one();
            if (!$vendor) {
                $errors[] = 'Vendor not found.';
            }
        }

        // ---- Optional: verify selected product exists
        $selectedProduct = null;
        if ($selectedProductId) {
            $selectedProduct = Product::find()
                ->id($selectedProductId)
                ->status(null)
                ->one();
            if (!$selectedProduct) {
                $errors[] = 'Selected product not found.';
            }
        }

        // ---- Normalize the selected items + units
        $items = [];
        foreach ($selectedAddonsIds as $pid) {
            $row   = $itemsRaw[$pid] ?? null;
            $units = isset($row['units']) ? (int)$row['units'] : 0;
            if ($pid > 0 && $units > 0) {
                $items[] = ['productId' => $pid, 'units' => $units];
            }
        }

        if (empty($selectedAddonsIds)) {
            $errors[] = 'Please select at least one add-on product.';
        }
        if (empty($items)) {
            $errors[] = 'Please assign units (> 0) to at least one selected add-on.';
        }

        // For wholeAnimal products, at least one portion must be checked
        // (This validation is lightweight; the template only shows checkboxes for wholeAnimal)
        // We don't validate here which product type it is — the template controls visibility

        if (!empty($errors)) {
            if ($isAjax) {
                return $this->asJson(['success' => false, 'errors' => $errors])->setStatusCode(422);
            }
            Craft::$app->getSession()->setError(implode(' ', $errors));
            return $this->redirectToPostedUrl();
        }

        // If updating, make sure the group exists and (optionally) belongs to the same vendor
        $db = Craft::$app->getDb();
        if ($groupId) {
            $existing = (new \craft\db\Query())
                ->from('{{%group_addons}}')
                ->where(['id' => $groupId])
                ->one();

            if (!$existing) {
                $msg = 'Group not found.';
                if ($isAjax) {
                    return $this->asJson(['success' => false, 'errors' => [$msg]])->setStatusCode(404);
                }
                Craft::$app->getSession()->setError($msg);
                return $this->redirectToPostedUrl();
            }

            // Optional vendor check
            if ((int)($existing['farmId'] ?? 0) !== $vendorId) {
                $msg = 'This group does not belong to the specified vendor.';
                if ($isAjax) {
                    return $this->asJson(['success' => false, 'errors' => [$msg]])->setStatusCode(403);
                }
                Craft::$app->getSession()->setError($msg);
                return $this->redirectToPostedUrl();
            }
        }

        // ---- Save (create or update) in a single transaction
        $tx = $db->beginTransaction();

        try {
            $now = Db::prepareDateForDb(new \DateTime());

            if ($groupId) {
                // UPDATE parent
                $db->createCommand()->update('{{%group_addons}}', [
                    'farmId'      => $vendorId,
                    'productId'   => $selectedProductId,
                    'group_name'  => $groupName,
                    'group_unit'  => $groupUnit,
                    'portion_8'   => $portion8,
                    'portion_4'   => $portion4,
                    'portion_2'   => $portion2,
                    'portion_1'   => $portion1,
                    'dateUpdated' => $now,
                ], ['id' => $groupId])->execute();

                // Replace children: delete then insert fresh
                $db->createCommand()->delete('{{%addons_products_unit}}', ['groupAddonId' => $groupId])->execute();
            } else {
                // CREATE parent
                $db->createCommand()->insert('{{%group_addons}}', [
                    'farmId'      => $vendorId,
                    'productId'   => $selectedProductId,
                    'group_name'  => $groupName,
                    'group_unit'  => $groupUnit,
                    'active'      => true,
                    'portion_8'   => $portion8,
                    'portion_4'   => $portion4,
                    'portion_2'   => $portion2,
                    'portion_1'   => $portion1,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid'         => StringHelper::UUID(),
                ])->execute();

                $groupId = (int)$db->getLastInsertID('{{%group_addons}}');
            }

            // INSERT children
            foreach ($items as $it) {
                $db->createCommand()->insert('{{%addons_products_unit}}', [
                    'groupAddonId'   => $groupId,
                    'productAddonId' => (int)$it['productId'],
                    'unit'           => (int)$it['units'],
                    'dateCreated'    => $now,
                    'dateUpdated'    => $now,
                    'uid'            => StringHelper::UUID(),
                ])->execute();
            }

            $tx->commit();

            if ($isAjax) {
                return $this->asJson(['success' => true, 'groupId' => $groupId, 'redirect' => UrlHelper::siteUrl("v/farms/{$vendorId}/group-addons")]);
            }

            return $this->redirect(UrlHelper::siteUrl("v/farms/{$vendorId}/group-addons"));
        } catch (\Throwable $e) {
            $tx->rollBack();
            Craft::error('Failed to save group add-ons: ' . $e->getMessage(), __METHOD__);

            if ($isAjax) {
                return $this->asJson(['success' => false, 'error' => 'Failed to save group add-ons.'])->setStatusCode(500);
            }

            Craft::$app->getSession()->setError('Failed to save group add-ons.');
            return $this->redirectToPostedUrl();
        }
    }
    public function actionFindBeCool()
    {

        $request = Craft::$app->request;

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new \yii\web\ForbiddenHttpException('Login required');
        }

        // id comes from /v/farms/<id>/deliveries
        $segments = Craft::$app->request->getSegments();
        $farmId = isset($segments[2]) ? (int)$segments[2] : null;

        // Load the farm/vendor entry by id (adjust section handle if different)
        $vendor = Entry::find()
            ->id($farmId)
            ->section('businesses')
            ->status(null)
            ->one();

        if (!$vendor) {
            return $this->asJson(['success' => false, 'error' => 'Farm not found'])->setStatusCode(404);
        }

        // Authorization: if the user is linked to a vendor, it must match this farm
        // $usersVendor = $currentUser->vendorId->one() ?? null; // your existing relation
        // if ($usersVendor && (int)$usersVendor->id !== (int)$vendor->id && !$currentUser->admin) {
        //     return $this->asJson(['success'=>false,'error'=>'Unauthorized vendor.'])->setStatusCode(403);
        // }

        // API key from the farm/vendor entry
        $apiKey = $vendor->becoolApiIntegrationKey ?? null; // field handle
        if (empty($apiKey)) {
            return $this->renderTemplate('_vendor/deliveries/no_api_key.twig');
        }

        // ---- the rest is your existing fetching code (unchanged) ----
        $extendDays = (int)$request->getParam('extendDays', 0);
        $daysToShow = 2 + ($extendDays * 3);

        $endDate   = $request->getParam('endDate', date('Y-m-d'));
        $startDate = $request->getParam('startDate', date('Y-m-d', strtotime("-$daysToShow days", strtotime($endDate))));
        if (!strtotime($startDate) || !strtotime($endDate)) {
            return $this->asJson(['success' => false, 'error' => 'Invalid date format']);
        }

        $regionId = (int)$request->getParam('regionId', 1);
        $allDeliveries = [];

        try {
            $client = new \GuzzleHttp\Client(['base_uri' => 'https://api.becoolcouriers.com.au', 'timeout' => 15]);

            $regions = json_decode($client->get('/regions', [
                'headers' => ['Accept' => 'application/json', 'X-Api-Key' => $apiKey],
            ])->getBody(), true);

            $cacheKey = "becool-deliveries-{$farmId}-{$regionId}-{$startDate}-{$endDate}";
            if (!($allDeliveries = Craft::$app->cache->get($cacheKey))) {
                $current = new \DateTime($startDate);
                $end     = new \DateTime($endDate);
                while ($current <= $end) {
                    $d = $current->format('Y-m-d');
                    $resp = $client->get('/deliveries', [
                        'query' => ['region' => $regionId, 'date' => $d],
                        'headers' => ['Accept' => 'application/json', 'X-Api-Key' => $apiKey],
                    ]);
                    $data = json_decode($resp->getBody(), true);
                    if (!empty($data)) {
                        $allDeliveries[$d] = $data;
                    }
                    $current->modify('+1 day');
                }
                Craft::$app->cache->set($cacheKey, $allDeliveries, 3600);
            }
            $allDeliveries = $allDeliveries ?: [];
            krsort($allDeliveries);

            return $this->renderTemplate('_vendor/deliveries/index.twig', [
                'allDeliveries' => $allDeliveries,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'regionId' => $regionId,
                'regions' => $regions,
                'extendDays' => $extendDays,
                'farmId' => $farmId,
                'page'   => 'group-addons',
            ]);
        } catch (\Throwable $e) {
            Craft::error($e->getMessage(), __METHOD__);
            return $this->asJson(['success' => false, 'error' => $e->getMessage()])->setStatusCode(500);
        }
    }

    public function actionPod(): Response
    {
        $request = Craft::$app->request;

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new \yii\web\ForbiddenHttpException('Login required');
        }
        $segments = Craft::$app->request->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null; // e.g. /v/farms/45993/...

        // Fallback: accept ?id=45993 too
        if (!$farmId) {
            $farmId = (int) Craft::$app->request->getParam('id');
        }

        $vendor = Entry::find()
            ->id($farmId)
            ->section('businesses')
            ->status(null)
            ->one();


        if (!$vendor) {
            throw new \Exception('No vendor linked to your account.');
        }

        // Optional: If you want to check vendor ID matches some request param
        $requestedId = Craft::$app->request->getParam('id');
        if ($requestedId && $vendor->id != $requestedId) {
            return $this->asJson(['success' => false, 'error' => 'Unauthorized vendor.']);
        }

        // Pull API key from vendor entry if exists
        $apiKey = $vendor->becoolApiIntegrationKey ?? null;


        if (empty($apiKey)) {
            throw new \Exception('API key not configured');
        }

        $tracking = Craft::$app->request->getRequiredParam('tracking');

        $client = new Client([
            'base_uri' => 'https://api.becoolcouriers.com.au',
            'timeout'  => 30,
        ]);

        try {

            $res = $client->get("/deliveries/{$tracking}/pod", [
                'headers' => [
                    'Accept'    => 'application/pdf',
                    'X-Api-Key' => $apiKey,
                ],
            ]);

            $pdf = $res->getBody()->getContents();
            $filename = "pod-{$tracking}.pdf";

            $response = Craft::$app->getResponse();
            $response->format = Response::FORMAT_RAW;
            $response->headers->set('Content-Type', 'application/pdf');
            $response->headers->set('Content-Disposition', "attachment; filename=\"{$filename}\"");
            $response->content = $pdf;

            return $response;
        } catch (\Throwable $e) {
            return $this->asJson([
                'success' => false,
                'error'   => $e->getMessage(),
            ])->setStatusCode(500);
        }
    }
    private function appSecret(): string
    {
        $key = \Craft::$app->getConfig()->getGeneral()->securityKey; // may be "$SECURITY_KEY"
        $secret = \Craft::parseEnv((string)$key);
        if (!$secret) {
            throw new \RuntimeException('Craft securityKey is not configured.');
        }
        return $secret;
    }
    private function cartSnapshot(): array
    {
        $cart = Commerce::getInstance()->getCarts()->getCart();
        if (!$cart || $cart->isCompleted) {
            return ['ok' => false, 'error' => 'no_active_cart'];
        }

        $items = [];
        foreach ($cart->getLineItems() as $li) {
            $items[] = [
                'purchasableId' => (string)$li->purchasableId,
                'qty'           => (int)$li->qty,
                'unit'          => (string)$li->price,     // or $li->salePrice
                'subtotal'      => (string)$li->subtotal,
            ];
        }
        usort($items, fn($a, $b) => strcmp($a['purchasableId'], $b['purchasableId']));
        $payload = json_encode($items, JSON_UNESCAPED_SLASHES);
        $hash = hash_hmac('sha256', $payload, $this->appSecret());

        // Use Money if you prefer; this mirrors your original cents logic
        $totalCents = (int) round($cart->getTotalPrice() * 100);

        return [
            'ok'         => true,
            'cart'       => $cart,
            'items'      => $items,
            'fingerprint' => $hash,
            'totalCents' => $totalCents,
        ];
    }

    // =======================
    // POST /pay/create
    // =======================
    public function actionCreate(): \yii\web\Response
    {
        $this->requirePostRequest();
        $r = \Craft::$app->getRequest();
        $isJson = stripos((string)$r->getContentType(), 'application/json') !== false;
        $p = $isJson ? (json_decode((string)$r->getRawBody(), true) ?: []) : $r->getBodyParams();

        // Never trust client totals
        $snap = $this->cartSnapshot();
        if (!$snap['ok']) {
            return $this->asJson(['ok' => false, 'error' => 'no_active_cart'])->setStatusCode(400);
        }

        $reference   = (string)($p['reference'] ?? ($snap['cart']->uid ?? ''));
        $description = (string)($p['description'] ?? ("Order {$reference}"));

        if (!$reference) {
            return $this->asJson(['ok' => false, 'error' => 'missing_reference'])->setStatusCode(400);
        }

        // Make clientTransactionId unique per cart state by appending fingerprint
        // This ensures a new Azupay payment is created when cart contents/total change
        $uniqueTransactionId = $reference . '_' . substr($snap['fingerprint'], 0, 8);

        $res = $this->createPayment([
            'amountCents'         => $snap['totalCents'],
            'clientTransactionId' => $uniqueTransactionId,
            'paymentDescription'  => $description,
        ]);


        if (!empty($res['error'])) {
            return $this->asJson(['ok' => false, 'error' => 'create_failed', 'raw' => $res])->setStatusCode(400);
        }

        return $this->asJson(['ok' => true, 'data' => $res]);
    }

    // =======================
    // GET /pay/status?paymentRequestId=...
    // =======================
    public function actionStatus(): Response
    {
        $paymentRequestId = (string)\Craft::$app->getRequest()->getRequiredQueryParam('paymentRequestId');
        $remote = $this->getPayment($paymentRequestId);
        if (isset($remote['error'])) {
            return $this->asJson(['ok' => false, 'error' => 'remote_error', 'raw' => $remote])->setStatusCode(400);
        }

        // Read remote status + (if available) metadata and amount
        $remoteStatus = $remote['PaymentRequestStatus']['status'] ?? $remote['status'] ?? 'WAITING';
        $remotePR     = $remote['PaymentRequest'] ?? [];
        $remoteAmtDec = isset($remotePR['paymentAmount']) ? (float)$remotePR['paymentAmount'] : null;
        $remoteAmtCts = is_numeric($remoteAmtDec) ? (int) round($remoteAmtDec * 100) : null;
        $remoteMeta   = $remotePR['metadata'] ?? [];

        // Live cart snapshot now
        $snap = $this->cartSnapshot();
        if ($snap['ok'] && !in_array($remoteStatus, ['COMPLETE', 'RETURN_COMPLETE'])) {
            $fingerOk = true;
            if (!empty($remoteMeta['fingerprint'])) {
                $fingerOk = hash_equals((string)$remoteMeta['fingerprint'], (string)$snap['fingerprint']);
            }
            $amountOk = true;
            if ($remoteAmtCts !== null) {
                $amountOk = ((int)$remoteAmtCts === (int)$snap['totalCents']);
            }

            if (!$fingerOk || !$amountOk) {
                // Tell the frontend to recreate a fresh PaymentRequest
                return $this->asJson([
                    'ok'     => true,
                    'status' => 'CART_CHANGED',
                    'data'   => $remote,
                ]);
            }
        }

        return $this->asJson(['ok' => true, 'status' => $remoteStatus, 'data' => $remote]);
    }

    // =======================
    // Azupay helpers (unchanged,
    // but with minor improvements)
    // =======================

private function clientGuzzle(bool $useSecret = true): Client
{
    $apiKey = $useSecret ? getenv('AZUPAY_SECRET_KEY') : getenv('AZUPAY_DIST_KEY');
    return new Client([
        'base_uri' => rtrim(getenv('AZUPAY_BASE_URL'), '/') . '/v1/',
        'headers'  => [
            'Authorization' => $apiKey,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
        ],
        'timeout'  => 20,
    ]);
}

private function createPayment(array $payload): array
{
    $clientId            = getenv('AZUPAY_CLIENT_ID');
    $clientTransactionId = $payload['clientTransactionId'] ?? null;
    $paymentDescription  = $payload['paymentDescription']  ?? null;

    if (isset($payload['amountCents'])) {
        $payload['paymentAmount'] = ((int)$payload['amountCents']) / 100;
    }
    $paymentAmount = $payload['paymentAmount'] ?? null;

    // Build the body as an object
    $body = [
        'PaymentRequest' => [
            'clientId'            => (string)$clientId,
            'clientTransactionId' => (string)$clientTransactionId,
            'paymentAmount'       => (float)$paymentAmount,
            'paymentDescription'  => (string)$paymentDescription,
            'paymentNotification' => [
                'paymentNotificationEndpointUrl'                 => getenv('AZUPAY_WEBHOOK_URL'),
                'paymentNotificationAuthorizationHeaderValue'    => getenv('AZUPAY_WEBHOOK_SECRET'),
            ],
        ],
    ];

    if (!empty($payload['metadata']) && is_array($payload['metadata'])) {
        $body['PaymentRequest']['metadata'] = $payload['metadata'];
    }

    try {
        // CRITICAL: Create TWO different JSON strings
        // 1. For HMAC signature (array format)
        $signatureBody = json_encode([$body], JSON_UNESCAPED_SLASHES);
        
        // 2. For actual request (object format)  
        $requestBody = json_encode($body, JSON_UNESCAPED_SLASHES);
        
        // Generate signature using the ARRAY format
        $signature = $this->generateHmacSignature($signatureBody);
        
        // For debugging
        \Craft::info("Signature body (array): " . $signatureBody, __METHOD__);
        \Craft::info("Request body (object): " . $requestBody, __METHOD__);
        \Craft::info("Generated signature: " . $signature, __METHOD__);
        
        // Send the OBJECT format
        $resp = $this->clientGuzzle(true)->post('paymentRequest', [
            'body' => $requestBody,  // Send object format
            'headers' => [
                'x-hmac-signature' => $signature,
            ]
        ]);
        
        return json_decode((string)$resp->getBody(), true) ?? [];
    } catch (GuzzleException $e) {
        $msg  = $e->getMessage();
        $resp = method_exists($e, 'getResponse') ? $e->getResponse() : null;
        $raw  = $resp ? (string)$resp->getBody() : null;
        \Craft::error("Azupay createPayment error: {$msg} | body: {$raw}", __METHOD__);
        return ['error' => 'http_error', 'message' => $msg, 'raw' => $raw];
    }
}


private function getPayment(string $paymentRequestId): array
{
    try {
        // For GET requests, check Azupay docs for correct signature format
        // It might be just the path, or path + timestamp
        $path = "paymentRequest?id=" . rawurlencode($paymentRequestId);
        
        // TEMPORARY: Try without signature first to see error
        $resp = $this->clientGuzzle(true)->get($path);
        
        return json_decode((string)$resp->getBody(), true) ?? [];
    } catch (GuzzleException $e) {
        // If you get HMAC error, you'll need to adjust GET signature
        $msg  = $e->getMessage();
        $resp = method_exists($e, 'getResponse') ? $e->getResponse() : null;
        $raw  = $resp ? (string)$resp->getBody() : null;
        \Craft::error("Azupay getPayment error: {$msg} | body: {$raw}", __METHOD__);
        return ['error' => 'http_error', 'message' => $msg, 'raw' => $raw];
    }
}

/**
 * Generate HMAC signature
 * Adjust according to Azupay documentation for correct algorithm and format
 * Common format: timestamp + "\n" + requestBody/path
 */

private function generateHmacSignature(string $data): string
{
    $hmacKey = getenv('AZUPAY_HMAC_KEY');
    
    if (empty($hmacKey)) {
        throw new \Exception('AZUPAY_HMAC_KEY is not configured');
    }
    
    return hash_hmac('sha256', $data, $hmacKey);
}

    public function actionLineHaulAndDelivery()
    {
        $segments = Craft::$app->request->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null;
        if (!$farmId) {
            $farmId = (int) Craft::$app->request->getParam('id');
        }

        $vendor = Entry::find()->id($farmId)->section('businesses')->status(null)->one();
        if (!$vendor) {
            throw new \Exception('No vendor linked to your account.');
        }

        $requestedId = Craft::$app->request->getParam('id');
        if ($requestedId && $vendor->id != $requestedId) {
            return $this->asJson(['success' => false, 'error' => 'Unauthorized vendor.']);
        }

        $apiKey = $vendor->becoolApiIntegrationKey ?? null;
        if (empty($apiKey)) {
            return $this->renderTemplate('_vendor/deliveries/no_api_key.twig');
        }

        $forceRefresh = (bool) Craft::$app->request->getParam('refresh');

        // NEW: load zones via DB (and optionally refresh from API)
        [$zones, $stats] = $this->getZonesFromDbOrApi($apiKey, [
            'force'   => $forceRefresh,
            'startId' => 1,
            'maxId'   => 155,
            'missCap' => 30,
            'sleepMs' => 200,
        ]);

        // enabled zones (toggle UI)
        $enabledZoneIds = (new Query())
            ->select('zoneId')
            ->from('{{%vendor_zone_settings}}')
            ->where(['farmId' => $vendor->id, 'enabled' => 1])
            ->column();

        // rules rows for this vendor, keyed by zoneId
        $ruleRows = (new Query())
            ->select([
                'id',
                'farmId',
                'zoneId',
                'enableDayChoice',
                'enableTimeslotChoice',
                'disabledDays',
                'lineHaulDelayDays',
                'baseCost',
                'perBoxCost',
                'locationsJson',
                'dateCreated',
                'dateUpdated',
            ])
            ->from('{{%vendor_zone_rules}}')
            ->where(['farmId' => $vendor->id])
            ->all();

        $zoneRulesById = [];
        foreach ($ruleRows as $row) {
            $zid = (int)$row['zoneId'];
            if (isset($row['disabledDays']) && is_string($row['disabledDays'])) {
                $decoded = json_decode($row['disabledDays'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $row['disabledDays'] = $decoded;
                }
            }
            if (isset($row['locationsJson']) && is_string($row['locationsJson'])) {
                $decoded = json_decode($row['locationsJson'], true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $row['locations'] = $decoded;
                }
            }
            $zoneRulesById[$zid] = $row;
        }

        return $this->renderTemplate('_vendor/linehaul/index.twig', [
            'vendor'         => $vendor,
            'zones'          => $zones,
            'stats'          => $stats,
            'farmId'         => $farmId,
            'enabledZoneIds' => $enabledZoneIds,
            'zoneRulesById'  => $zoneRulesById,
            'farmId' => $farmId,
            'page'   => 'line-haul-and-delivery',
        ]);
    }

    /**
     * Core entry: prefer DB; if force or empty, refresh from API then read DB.
     */
    private function getZonesFromDbOrApi(string $apiKey, array $opts = []): array
    {
        $force   = (bool)($opts['force']   ?? false);
        $startId = (int) ($opts['startId'] ?? 1);
        $maxId   = (int) ($opts['maxId']   ?? 155);
        $missCap = (int) ($opts['missCap'] ?? 30);
        $sleepMs = (int) ($opts['sleepMs'] ?? 200);

        $rows = $this->readZonesFromDb();
        if (!$force && count($rows) > 0) {
            return [$this->mapDbRowsToZones($rows), [
                'scanned'      => count($rows),
                'hits'         => count($rows),
                'consecMisses' => 0,
                'durationSec'  => 0,
                'stopReason'   => 'db',
            ]];
        }

        // refresh from API → upsert → read back
        $stats = $this->refreshZonesInDbFromApi($apiKey, [
            'startId' => $startId,
            'maxId' => $maxId,
            'missCap' => $missCap,
            'sleepMs' => $sleepMs,
        ]);
        $rows = $this->readZonesFromDb();

        return [$this->mapDbRowsToZones($rows), $stats + ['stopReason' => 'api_refresh']];
    }

    /** Read all zones from DB ordered by zone_id */
    private function readZonesFromDb(): array
    {
        return (new Query())
            ->from('{{%becool_zones}}')
            ->orderBy(['zone_id' => SORT_ASC])
            ->all();
    }

    /** Map DB rows to the structure your Twig/UI expects (id = external zone_id) */
    private function mapDbRowsToZones(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'           => (int)$r['zone_id'],
                'name'         => (string)$r['name'],
                'region_id'    => $r['region_id'],
                'region_name'  => $r['region_name'],
                'depot_id'     => $r['depot_id'],
                'depot_name'   => $r['depot_name'],
                'depot_code'   => $r['depot_code'],
                'locations'    => $this->safeJsonDecode($r['locations_json']) ?: [],
                'time_windows' => $this->safeJsonDecode($r['time_windows_json']) ?: [],
            ];
        }
        return $out;
    }

    private function safeJsonDecode($val)
    {
        if (is_array($val)) return $val;
        if (!is_string($val) || $val === '') return [];

        // first pass
        $d = json_decode($val, true);
        if (json_last_error() === JSON_ERROR_NONE) return $d;

        // second pass: strip wrapping quotes and try again (handles double-encoded cases)
        if ($val[0] === '"' && substr($val, -1) === '"') {
            $d = json_decode(trim($val, '"'), true);
            if (json_last_error() === JSON_ERROR_NONE) return $d;
        }
        return [];
    }
    /**
     * Pull zones from API and UPSERT into becool_zones.
     * Returns basic stats for UI/debugging.
     */
    private function refreshZonesInDbFromApi(string $apiKey, array $opts): array
    {
        $startId = (int)($opts['startId'] ?? 1);
        $maxId   = (int)($opts['maxId']   ?? 155);
        $missCap = (int)($opts['missCap'] ?? 30);
        $sleepMs = (int)($opts['sleepMs'] ?? 200);

        $client = new Client([
            'base_uri'    => 'https://api.becoolcouriers.com.au/',
            'timeout'     => 20,
            'http_errors' => false,
            'headers'     => [
                'Accept'     => 'application/json',
                'User-Agent' => 'HalfACow/LinehaulFetcher (+craftcms)',
            ],
        ]);

        $db   = Craft::$app->getDb();
        $hits = 0;
        $misses = 0;
        $startTs = microtime(true);

        // optional: mark a window so we can prune rows outside the scan if needed
        $seenIds = [];

        for ($id = $startId; $id <= $maxId; $id++) {
            $res  = $client->get("zones/{$id}", [
                'headers' => ['X-Api-Key' => $apiKey],
                'query'   => ['timewindow' => 1],
            ]);
            $code = $res->getStatusCode();

            if ($code !== 200) {
                $misses++;
                if ($misses >= $missCap) break;
            } else {
                $misses = 0;
                $payload = Json::decode((string)$res->getBody(), true);
                if ($payload && !empty($payload['id'])) {
                    $hits++;
                    $seenIds[] = (int)$payload['id'];

                    $insert = [
                        'zone_id'           => (int)$payload['id'],
                        'name'              => (string)($payload['name'] ?? ''),
                        'region_id'         => $payload['region_id'] ?? null,
                        'region_name'       => $payload['region_name'] ?? null,
                        'depot_id'          => $payload['depot_id'] ?? null,
                        'depot_name'        => $payload['depot_name'] ?? null,
                        'depot_code'        => $payload['depot_code'] ?? null,
                        'locations_json'    => isset($payload['locations']) && is_array($payload['locations'])
                            ? json_encode($payload['locations']) : json_encode([]),
                        'time_windows_json' => isset($payload['time_windows']) && is_array($payload['time_windows'])
                            ? json_encode($payload['time_windows']) : json_encode([]),
                        'dateCreated'       => (new \DateTime())->format('Y-m-d H:i:s'),
                        'dateUpdated'       => (new \DateTime())->format('Y-m-d H:i:s'),

                    ];

                    // on conflict (zone_id) → update
                    $update = $insert;
                    unset($update['zone_id'], $update['dateCreated'], $update['uid']);
                    $update['dateUpdated'] = (new \DateTime())->format('Y-m-d H:i:s');

                    $db->createCommand()->upsert('{{%becool_zones}}', $insert, $update)->execute();
                }
            }

            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        // (Optional) prune rows whose zone_id is within scanned range but not seen this pass
        // Uncomment if you want to keep the DB tightly in sync with the scanned window.
        /*
    if (!empty($seenIds)) {
        $db->createCommand()->delete('{{%becool_zones}}', [
            'and',
            ['between', 'zone_id', $startId, ($startId + max(0, ($id ?? $startId) - $startId))],
            ['not in', 'zone_id', $seenIds],
        ])->execute();
    }
    */

        return [
            'scanned'      => ($id ?? $startId) - $startId + 1,
            'hits'         => $hits,
            'consecMisses' => $misses,
            'durationSec'  => round(microtime(true) - $startTs, 2),
        ];
    }


    public function actionZoneLocations(int $id, int $zoneId)
    {
        // Resolve vendor (farm) + API key
        $segments = Craft::$app->request->getSegments();
        $farmId   = $id ?: (isset($segments[2]) ? (int)$segments[2] : 0);

        $vendor = Entry::find()->id($farmId)->section('businesses')->status(null)->one();
        if (!$vendor) {
            return $this->asJson(['success' => false, 'error' => 'Farm not found'])->setStatusCode(404);
        }

        $apiKey = $vendor->becoolApiIntegrationKey ?? null;
        if (!$apiKey) {
            return $this->renderTemplate('_vendor/deliveries/no_api_key.twig');
        }

        $forceRefresh = (bool) Craft::$app->request->getParam('refresh');

        // --- 1) Try DB first
        $row = $this->readSingleZoneRow($zoneId);

        // --- 2) If forcing, or missing in DB → fetch from API and upsert, then read again
        if ($forceRefresh || !$row) {
            $this->refreshSingleZoneInDbFromApi($apiKey, $zoneId);
            $row = $this->readSingleZoneRow($zoneId);
        }

        // --- 3) If still nothing, render template with null zone
        if (!$row) {
            return $this->renderTemplate('_vendor/linehaul/zone_locations.twig', [
                'vendor'      => $vendor,
                'zone'        => null,
                'farmId'      => $farmId,
                'stats'       => ['hits' => 0, 'scanned' => 1, 'stopReason' => 'not_found'],
                'timeWindows' => [],
                'rules'       => $this->getZoneRules($farmId, $zoneId),
                'csrfToken'   => Craft::$app->getRequest()->getCsrfToken(),
            ]);
        }

        // --- 4) Decode JSON and shape data for Twig
        $row['locations_json']    = $this->safeJsonDecode($row['locations_json']);
        $row['time_windows_json'] = $this->safeJsonDecode($row['time_windows_json']);

        $locations = is_array($row['locations_json'])
            ? $row['locations_json']
            : (Json::decodeIfJson((string)$row['locations_json'], true) ?: []);

        $timeWindows = is_array($row['time_windows_json'])
            ? $row['time_windows_json']
            : (Json::decodeIfJson((string)$row['time_windows_json'], true) ?: []);
        $zone = [
            'id'           => (int)$row['zone_id'],
            'name'         => (string)$row['name'],
            'region_id'    => $row['region_id'],
            'region_name'  => $row['region_name'],
            'depot_id'     => $row['depot_id'],
            'depot_name'   => $row['depot_name'],
            'depot_code'   => $row['depot_code'],
            'locations'    => $locations,
            'time_windows' => $timeWindows,
        ];



        return $this->renderTemplate('_vendor/linehaul/zone_locations.twig', [
            'vendor'      => $vendor,
            'zone'        => $zone,
            'farmId'      => $farmId,
            'stats'       => ['hits' => 1, 'scanned' => 1, 'stopReason' => 'db'],
            'timeWindows' => $timeWindows,
            'rules'       => $this->getZoneRules($farmId, $zoneId),
            'csrfToken'   => Craft::$app->getRequest()->getCsrfToken(),
        ]);
    }

    /**
     * Read one zone row from DB.
     */
    private function readSingleZoneRow(int $zoneId): ?array
    {
        return (new \craft\db\Query())
            ->from('{{%becool_zones}}')
            ->where(['zone_id' => $zoneId])
            ->one() ?: null;
    }

    /**
     * Safe JSON decode helper.
     */

    private function mapDbRowToZone(array $r): array
    {
        return [
            'id'           => (int)$r['zone_id'],
            'name'         => (string)$r['name'],
            'region_id'    => $r['region_id'],
            'region_name'  => $r['region_name'],
            'depot_id'     => $r['depot_id'],
            'depot_name'   => $r['depot_name'],
            'depot_code'   => $r['depot_code'],
            'locations'    => $this->safeJsonDecode($r['locations_json']) ?: [],
            'time_windows' => $this->safeJsonDecode($r['time_windows_json']) ?: [],
        ];
    }



    /**
     * Fetch a single zone from API and UPSERT into becool_zones.
     */
    private function refreshSingleZoneInDbFromApi(string $apiKey, int $zoneId): void
    {
        $client = new Client([
            'base_uri'    => 'https://api.becoolcouriers.com.au/',
            'timeout'     => 20,
            'http_errors' => false,
            'headers'     => [
                'Accept'     => 'application/json',
                'User-Agent' => 'HalfACow/LinehaulFetcher (+craftcms)',
            ],
        ]);

        $res  = $client->get("zones/{$zoneId}", [
            'headers' => ['X-Api-Key' => $apiKey],
            'query'   => ['timewindow' => 1],
        ]);

        if ($res->getStatusCode() !== 200) {
            return; // leave DB as-is if not found/unavailable
        }

        $payload = Json::decode((string)$res->getBody(), true);
        if (!$payload || empty($payload['id'])) {
            return;
        }

        $insert = [
            'zone_id'           => (int)$payload['id'],
            'name'              => (string)($payload['name'] ?? ''),
            'region_id'         => $payload['region_id'] ?? null,
            'region_name'       => $payload['region_name'] ?? null,
            'depot_id'          => $payload['depot_id'] ?? null,
            'depot_name'        => $payload['depot_name'] ?? null,
            'depot_code'        => $payload['depot_code'] ?? null,
            'locations_json'    => isset($payload['locations']) && is_array($payload['locations'])
                ? json_encode($payload['locations']) : json_encode([]),
            'time_windows_json' => isset($payload['time_windows']) && is_array($payload['time_windows'])
                ? json_encode($payload['time_windows']) : json_encode([]),
            'dateCreated'       => (new \DateTime())->format('Y-m-d H:i:s'),
            'dateUpdated'       => (new \DateTime())->format('Y-m-d H:i:s'),
            // 'uid'               => \Ramsey\Uuid\Uuid::uuid4()->toString(),
        ];

        $update = $insert;
        unset($update['zone_id'], $update['dateCreated'], $update['uid']);
        $update['dateUpdated'] = (new \DateTime())->format('Y-m-d H:i:s');

        Craft::$app->getDb()->createCommand()
            ->upsert('{{%becool_zones}}', $insert, $update)
            ->execute();
    }

    /**
     * For each postcode, call:
     *   GET /zones?postcode={pc}&timewindow=1
     * Then find this zoneId in the response and return its time_windows (if any).
     * Returns: [ '4343' => [ {day,time_start,time_end}, ... ], '2176' => [...], ... ]
     */
    // private function getWindowsForPostcodes(string $apiKey, int $zoneId, array $postcodes, array $opts = []): array
    // {
    //     $ttl   = (int)($opts['ttl'] ?? 21600);
    //     $force = (bool)($opts['force'] ?? false);

    //     $cache = Craft::$app->getCache();
    //     $dep   = new TagDependency(['tags' => ["becoolWindows.zone{$zoneId}"]]);

    //     if ($force) {
    //         TagDependency::invalidate($cache, "becoolWindows.zone{$zoneId}");
    //     }

    //     $client = new Client([
    //         'base_uri'    => 'https://api.becoolcouriers.com.au/',
    //         'timeout'     => 20,
    //         'http_errors' => false,
    //         'headers'     => [
    //             'Accept'     => 'application/json',
    //             'User-Agent' => 'HalfACow/ZoneWindows (+craftcms)',
    //         ],
    //     ]);

    //     $out = [];

    //     foreach ($postcodes as $pc) {
    //         $pcKey = "becool.windows.zone{$zoneId}.pc{$pc}";
    //         if (!$force) {
    //             $cached = $cache->get($pcKey);
    //             if ($cached !== false && $cached !== null) {
    //                 $out[$pc] = ($cached === '__MISS__') ? [] : $cached;
    //                 continue;
    //             }
    //         }

    //         // Always request with timewindow=1
    //         $res = $client->get('zones', [
    //             'headers' => [ 'X-Api-Key' => $apiKey ],
    //             'query'   => [ 'postcode' => $pc, 'timewindow' => 1 ],
    //         ]);

    //         $windows = [];
    //         if ($res->getStatusCode() === 200) {
    //             $payload = Json::decode((string)$res->getBody(), true);

    //             // Normalize to array of zones
    //             if ($payload && isset($payload['id'])) $payload = [ $payload ];
    //             if (!is_array($payload)) $payload = [];

    //             // Find THIS zone’s record and extract its time_windows
    //             foreach ($payload as $z) {
    //                 if ((int)($z['id'] ?? 0) === $zoneId) {
    //                     $windows = isset($z['time_windows']) && is_array($z['time_windows'])
    //                         ? $z['time_windows']
    //                         : [];
    //                     break;
    //                 }
    //             }
    //         }

    //         // Cache result (empty array if not found)
    //         $cache->set($pcKey, $windows ?: '__MISS__', $ttl, $dep);
    //         $out[$pc] = $windows;
    //         usleep(120 * 1000); // gentle throttle 120ms between calls
    //     }

    //     return $out;
    // }

    private function getZoneRules(int $farmId, int $zoneId): array
    {

        $row = (new \craft\db\Query())
            ->from('{{%vendor_zone_rules}}')
            ->where(['farmId' => $farmId, 'zoneId' => $zoneId])
            ->one();
        // dd($row);
        return $row ? [
            'enableDayChoice'      => (bool)$row['enableDayChoice'],
            'enableTimeSlotChoice' => (bool)$row['enableTimeslotChoice'],
            'disabledDays'         => $row['disabledDays'] ? Json::decode($row['disabledDays']) : [],
            'lineHaulDelayDays'    => (int)$row['lineHaulDelayDays'],
            'baseCost'             => (string)$row['baseCost'],
            'perBoxCost'           => (string)$row['perBoxCost'],
        ] : [
            'enableDayChoice'      => true,
            'enableTimeSlotChoice' => true,
            'disabledDays'         => [],
            'lineHaulDelayDays'    => 0,
            'baseCost'             => '0.00',
            'perBoxCost'           => '0.00',
        ];
    }


    /** POST /v/farms/{id}/linehaul/zone/{zoneId}/save */
    public function actionZoneSave(int $id, int $zoneId): Response
    {
        $this->requirePostRequest();

        $data = Json::decode(Craft::$app->getRequest()->getRawBody(), true) ?? [];

        $enableDayChoice      = (bool)($data['enableDayChoice'] ?? true);
        $enableTimeSlotChoice = (bool)($data['enableTimeSlotChoice'] ?? true);
        $disabledDays         = array_values(array_filter((array)($data['disabledDays'] ?? [])));
        $lineHaulDelayDays    = max(0, (int)($data['lineHaulDelayDays'] ?? 0));
        $baseCost             = (float)($data['baseCost'] ?? 0);
        $perBoxCost           = (float)($data['perBoxCost'] ?? 0);

        // tiny validation
        if ($lineHaulDelayDays < 0) throw new BadRequestHttpException('Invalid line haul days.');

        $now = Db::prepareDateForDb(new \DateTime());
        Craft::$app->getDb()->createCommand()->upsert(
            '{{%vendor_zone_rules}}',
            [
                'farmId'            => $id,
                'zoneId'            => $zoneId,
                'enableDayChoice'   => $enableDayChoice ? 1 : 0,
                'enableTimeSlotChoice' => $enableTimeSlotChoice ? 1 : 0,
                'disabledDays'      => Json::encode($disabledDays),
                'lineHaulDelayDays' => $lineHaulDelayDays,
                'baseCost'          => $baseCost,
                'perBoxCost'        => $perBoxCost,
                'dateCreated'       => $now,
                'dateUpdated'       => $now,
            ],
            [
                'enableDayChoice'   => $enableDayChoice ? 1 : 0,
                'enableTimeSlotChoice' => $enableTimeSlotChoice ? 1 : 0,
                'disabledDays'      => Json::encode($disabledDays),
                'lineHaulDelayDays' => $lineHaulDelayDays,
                'baseCost'          => $baseCost,
                'perBoxCost'        => $perBoxCost,
                'dateUpdated'       => $now,
            ]
        )->execute();

        return $this->asJson(['success' => true]);
    }

    public function actionTicketCustomer()
    {
        $this->requireLogin();

        $user   = Craft::$app->getUser()->getIdentity();
        $email  = strtolower(trim((string)$user->email));
        $userId = (int)$user->id;

        $req   = Craft::$app->getRequest();
        $idrec = $req->getParam('idrec');

        // ---- Canonical statuses (slugs) ----
        $allowed = [
            'open',
            'closed',
            'resolved',
            'escalated',
            'waiting_on_customer',
            'waiting_on_farmer',
            'waiting_on_butcher',
            'waiting_on_delivery',
            'refunded',
        ];

        // Normalize any incoming value (label/slug/synonym) to a canonical slug
        $normalize = static function ($val) use ($allowed): string {
            $s = strtolower(trim((string)$val));
            $s = preg_replace('/[_\-]+/', ' ', $s);        // underscores/hyphens -> space
            $s = preg_replace('/\s+/', ' ', $s);           // collapse spaces

            // Direct matches
            $direct = [
                'open' => 'open',
                'closed' => 'closed',
                'resolved' => 'resolved',
                'escalated' => 'escalated',
                'refunded' => 'refunded',
                'waiting on customer' => 'waiting_on_customer',
                'waiting on farmer' => 'waiting_on_farmer',
                'waiting on butcher' => 'waiting_on_butcher',
                'waiting on delivery' => 'waiting_on_delivery',
            ];
            if (isset($direct[$s])) {
                return $direct[$s];
            }

            // Common legacy/synonyms -> map sensibly
            $syn = [
                'pending' => 'open',
                'new' => 'open',
                'in progress' => 'open',
                'processing' => 'open',
                'problem' => 'escalated',
                'cancelled' => 'closed',
                'canceled' => 'closed',
                'waiting customer' => 'waiting_on_customer',
                'waiting farmer' => 'waiting_on_farmer',
                'waiting butcher' => 'waiting_on_butcher',
                'waiting delivery' => 'waiting_on_delivery',
            ];
            if (isset($syn[$s])) {
                return $syn[$s];
            }

            // If the raw is already a slug-like string (e.g., waiting_on_customer)
            $slug = str_replace(' ', '_', $s);
            if (in_array($slug, $allowed, true)) {
                return $slug;
            }

            // Fallback: treat as open if unknown, else empty to hide
            return 'open';
        };

        // --- Read & normalize status filter (?status[]=waiting_on_customer, etc.)
        $statusParam = $req->getParam('status');
        $raw = [];
        if (is_array($statusParam)) {
            $raw = $statusParam;
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $raw = preg_split('/[,|]/', $statusParam);
        }
        $raw = array_filter(array_map(static fn($s) => strtolower(trim((string)$s)), $raw));
        $filterStatuses = array_values(array_filter(
            array_map(static function ($s) use ($normalize) {
                return $normalize($s);
            }, $raw),
            static function ($s) use ($allowed) {
                return in_array($s, $allowed, true);
            }
        ));
        $filtering = !empty($filterStatuses);

        // 1) Pull all tickets (any status/site), newest first
        $tickets = \craft\elements\Entry::find()
            ->section('ticket')
            ->status(null)
            ->site('*')
            ->orderBy('postDate DESC')
            ->all();

        // 2) Extract order numbers (field first; fallback parse from title)
        $extractNum = static function (\craft\elements\Entry $t): ?string {
            $num = $t->getFieldValue('orderNumber');
            if (!$num && preg_match('/(\d{3,})/', (string)$t->title, $m)) {
                $num = $m[1];
            }
            $num = is_string($num) ? trim($num) : (string)$num;
            return $num !== '' ? $num : null;
        };

        $numbers = [];
        foreach ($tickets as $t) {
            if ($n = $extractNum($t)) {
                $numbers[] = $n;
            }
        }
        $numbers = array_values(array_unique($numbers));

        if (!$numbers) {
            return $this->renderTemplate('shop/customer/orders/tickets.twig', [
                'tickets'              => [],
                'ordersByNumber'       => [],
                'orderStatusByNumber'  => [],
                'statusCounts'         => [],
                'activeStatuses'       => $filterStatuses,
                'page'                 => 'my-tickets',
                'idrec'                => $idrec,
            ]);
        }

        // 3) Fetch order rows for THIS customer by email (either user_email or billing_email)
        $emailMatches = [
            new \yii\db\Expression('LOWER([[user_email]]) = :email', [':email' => $email]),
            new \yii\db\Expression('LOWER([[billing_email]]) = :email', [':email' => $email]),
        ];

        $rows = (new \craft\db\Query())
            ->select('*')
            ->from('{{%hc_wc_orderlists}}')
            ->andWhere(['in', 'order_number', $numbers])
            ->andWhere(['or', ...$emailMatches])
            ->orderBy(['order_date' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        // 4) Index rows by order_number; capture the FIRST seen normalized ticket_status per order
        $ordersByNumber      = [];
        $orderStatusByNumber = []; // store canonical slug here
        $matchedNumbers      = [];

        foreach ($rows as $r) {
            $key = (string)$r['order_number'];
            $ordersByNumber[$key][] = $r;

            if (!isset($orderStatusByNumber[$key])) {
                $rawStatus = $r['ticket_status'] ?? '';
                $orderStatusByNumber[$key] = $normalize($rawStatus);
            }
            $matchedNumbers[$key] = true;
        }

        // 5) Keep only tickets that have a matching order_number; compute counts by slug
        $matchingTicketsAll = [];
        $ticketStatusById   = []; // slug per ticket
        $statusCounts       = []; // slug => count

        foreach ($tickets as $t) {
            $n = $extractNum($t);
            if ($n && isset($matchedNumbers[$n])) {
                $slug = $orderStatusByNumber[$n] ?? '';
                if ($slug === '') {
                    $slug = 'open'; // safety fallback
                }
                $matchingTicketsAll[] = $t;
                $ticketStatusById[$t->id] = $slug;

                // only count if in allowed (keeps Twig tidy)
                if (in_array($slug, $allowed, true)) {
                    $statusCounts[$slug] = ($statusCounts[$slug] ?? 0) + 1;
                }
            }
        }

        // 6) Apply filter (if any)
        $matchingTickets = $matchingTicketsAll;
        if ($filtering) {
            $matchingTickets = array_values(array_filter(
                $matchingTicketsAll,
                static fn($t) => in_array($ticketStatusById[$t->id] ?? '', $filterStatuses, true)
            ));
        }

        // 7) Render (Twig can accept slug in orderStatusByNumber — it derives label + colors)
        return $this->renderTemplate('shop/customer/orders/tickets.twig', [
            'tickets'              => $matchingTickets,
            'ordersByNumber'       => $ordersByNumber,
            'orderStatusByNumber'  => $orderStatusByNumber, // slug values like "waiting_on_customer"
            'statusCounts'         => $statusCounts,        // slug-indexed counts
            'activeStatuses'       => $filterStatuses,      // selected slugs from query
            'page'                 => 'my-tickets',
            'idrec'                => $idrec,
        ]);
    }


    public function actionSingleTicketCustomer(int $id): \yii\web\Response
    {
        $this->requireLogin();

        $user    = Craft::$app->getUser()->getIdentity();
        $email   = strtolower(trim((string)$user->email));
        $isAdmin = Craft::$app->getUser()->getIsAdmin();

        // 1) Load ticket by ID
        $ticket = Entry::find()
            ->section('ticket')
            ->id($id)
            ->status(null)
            ->site('*')
            ->one();

        if (!$ticket) {
            throw new \yii\web\NotFoundHttpException('Ticket not found.');
        }

        // 2) Extract order number (field, else from title)
        $extractNum = static function (Entry $t): ?string {
            $num = $t->getFieldValue('orderNumber');
            if (!$num && preg_match('/(\d{3,})/', (string)$t->title, $m)) {
                $num = $m[1];
            }
            $num = is_string($num) ? trim($num) : (string)$num;
            return $num !== '' ? $num : null;
        };

        $orderNumber = $extractNum($ticket);
        $orderRows   = [];
        $orderStatus = null;

        // 3) Verify ownership via hc_wc_orderlists (non-admins) + load rows
        if ($orderNumber) {
            $rows = (new Query())
                ->select('*')
                ->from('{{%hc_wc_orderlists}}')
                ->andWhere(['order_number' => (string)$orderNumber])
                ->andWhere([
                    'or',
                    new Expression('LOWER([[user_email]]) = :email',    [':email' => $email]),
                    new Expression('LOWER([[billing_email]]) = :email', [':email' => $email]),
                ])
                ->orderBy(['order_date' => SORT_DESC, 'id' => SORT_DESC])
                ->all();

            if (!$rows && !$isAdmin) {
                // Prevent viewing another customer’s ticket via order association
                throw new \yii\web\NotFoundHttpException('Ticket not found.');
            }

            $orderRows   = $rows;
            $orderStatus = $rows[0]['ticket_status'] ?? null;
        } elseif (!$isAdmin) {
            // If ticket has no order number, block non-admins (tune to your rules)
            throw new \yii\web\NotFoundHttpException('Ticket not found.');
        }

        // 4) -------- Matrix: ticketMessaging -> message blocks (same as farmer) --------
        $messages = [];
        $matrixField = Craft::$app->getFields()->getFieldByHandle('ticketMessaging');

        if ($matrixField) {
            $blocks = MatrixBlock::find()
                ->fieldId($matrixField->id)
                ->ownerId($ticket->id)
                ->siteId($ticket->siteId)
                ->type('message')
                ->orderBy('sortOrder asc')
                ->all();

            $textHandle = 'messageText'; // adjust if your handle differs
            $userHandle = 'userId';      // adjust if your handle differs

            foreach ($blocks as $b) {
                // message text
                $text = (string)($b->getFieldValue($textHandle) ?? '');

                // user field (Users field / element query / numeric)
                $userVal = $b->getFieldValue($userHandle);
                $messageUser = null;
                if ($userVal instanceof \craft\elements\db\ElementQueryInterface) {
                    $messageUser = $userVal->one();
                } elseif ($userVal instanceof \craft\elements\User) {
                    $messageUser = $userVal;
                } elseif (is_numeric($userVal)) {
                    $messageUser = Craft::$app->getUsers()->getUserById((int)$userVal);
                }

                $messages[] = [
                    'id'        => $b->id,
                    'text'      => $text,
                    'created'   => $b->dateCreated, // \DateTime — Twig |date works
                    'updated'   => $b->dateUpdated,
                    'isAdmin'   => (bool)($b->isadmin ?? $b->getFieldValue('isadmin')), // lightswitch on block
                    'userId'    => $messageUser?->id,
                    'userName'  => $messageUser?->friendlyName ?? $messageUser?->username ?? 'Unknown',
                    'userEmail' => $messageUser?->email ?? null,
                ];
            }
        }

        // 5) Render
        return $this->renderTemplate('shop/customer/orders/singleTicket.twig', [
            'ticket'       => $ticket,
            'orderNumber'  => $orderNumber,
            'orderRows'    => $orderRows,
            'orderStatus'  => $orderStatus,
            'messages'     => $messages,               // <— drives your thread UI
            'isAdmin'      => $isAdmin,                 // if you use it in Alpine
            'page'         => 'my-tickets',
        ]);
    }


    public function actionTicketFarmer()
    {
        $req      = Craft::$app->getRequest();
        $segments = $req->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null;

        $idrec = $req->getParam('idrec');

        // ---- Canonical status slugs (mirror CP) ----
        $allowed = [
            'open',
            'closed',
            'resolved',
            'escalated',
            'waiting_on_customer',
            'waiting_on_farmer',
            'waiting_on_butcher',
            'waiting_on_delivery',
            'refunded',
        ];

        // Normalize any incoming value (label/slug/synonym) to a canonical slug
        $normalize = static function ($val) use ($allowed): string {
            $s = strtolower(trim((string)$val));
            $s = preg_replace('/[_\-]+/', ' ', $s);
            $s = preg_replace('/\s+/', ' ', $s);

            // exact labels
            $direct = [
                'open' => 'open',
                'closed' => 'closed',
                'resolved' => 'resolved',
                'escalated' => 'escalated',
                'refunded' => 'refunded',
                'waiting on customer' => 'waiting_on_customer',
                'waiting on farmer' => 'waiting_on_farmer',
                'waiting on butcher' => 'waiting_on_butcher',
                'waiting on delivery' => 'waiting_on_delivery',
            ];
            if (isset($direct[$s])) return $direct[$s];

            // common legacy/synonyms
            $syn = [
                'pending' => 'open',
                'new' => 'open',
                'in progress' => 'open',
                'processing' => 'open',
                'problem' => 'escalated',
                'cancelled' => 'closed',
                'canceled' => 'closed',
                'waiting customer' => 'waiting_on_customer',
                'waiting farmer' => 'waiting_on_farmer',
                'waiting butcher' => 'waiting_on_butcher',
                'waiting delivery' => 'waiting_on_delivery',
            ];
            if (isset($syn[$s])) return $syn[$s];

            // slug-like fallback
            $slug = str_replace(' ', '_', $s);
            if (in_array($slug, $allowed, true)) return $slug;

            // final fallback
            return 'open';
        };

        // ---- Read & normalize status filter (?status=open or ?status=open,resolved or status[]=waiting_on_customer)
        $statusParam = $req->getParam('status');
        $raw = [];
        if (is_array($statusParam)) {
            $raw = $statusParam;
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $raw = preg_split('/[,|]/', $statusParam);
        }
        $raw = array_filter(array_map(static fn($s) => strtolower(trim((string)$s)), $raw));
        $filterStatuses = array_values(array_filter(
            array_map(static function ($s) use ($normalize) {
                return $normalize($s);
            }, $raw),
            static function ($s) use ($allowed) {
                return in_array($s, $allowed, true);
            }
        ));
        $filtering = !empty($filterStatuses);

        // ---- 1) Pull all tickets (any status/site), newest first
        $tickets = \craft\elements\Entry::find()
            ->section('ticket')
            ->status(null)
            ->site('*')
            ->orderBy('postDate DESC')
            ->all();

        // ---- 2) Extract order numbers from tickets (field first, then fallback)
        $extractNum = static function (\craft\elements\Entry $t): ?string {
            $num = $t->getFieldValue('orderNumber');
            if (!$num && preg_match('/(\d{3,})/', (string)$t->title, $m)) $num = $m[1];
            $num = is_string($num) ? trim($num) : (string)$num;
            return $num !== '' ? $num : null;
        };

        $numbers = [];
        foreach ($tickets as $t) {
            if ($n = $extractNum($t)) $numbers[] = $n;
        }
        $numbers = array_values(array_unique($numbers));

        if (!$numbers || !$farmId) {
            return $this->renderTemplate('_vendor/tickets/index.twig', [
                'tickets'               => [],
                'ordersByNumber'        => [],
                'orderStatusByNumber'   => [],
                'statusCounts'          => [],
                'activeStatuses'        => $filterStatuses,
                'farmId'                => $farmId,
                'page'                  => 'group-addons',
            ]);
        }

        // ---- 3) Get hc_wc_orderlists rows where BOTH farm_id and order_number match
        $rows = (new \craft\db\Query())
            ->select('*')
            ->from('{{%hc_wc_orderlists}}')
            ->where(['farm_id' => $farmId])
            ->andWhere(['in', 'order_number', $numbers])
            ->orderBy(['order_date' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        // ---- 4) Index rows by order_number; store FIRST normalized ticket_status per order_number
        $ordersByNumber       = [];
        $matchedNumbers       = [];
        $orderStatusByNumber  = []; // slug

        foreach ($rows as $r) {
            $key = (string)$r['order_number'];
            $ordersByNumber[$key][] = $r;

            if (!isset($orderStatusByNumber[$key])) {
                $orderStatusByNumber[$key] = $normalize($r['ticket_status'] ?? '');
            }
            $matchedNumbers[$key] = true;
        }

        // ---- 5) Keep only tickets whose order_number matched farm_id; compute counts by slug
        $matchingTicketsAll = [];
        $ticketStatusById   = []; // slug per ticket id
        $statusCounts       = []; // slug => count

        foreach ($tickets as $t) {
            $n = $extractNum($t);
            if ($n && isset($matchedNumbers[$n])) {
                $slug = $orderStatusByNumber[$n] ?? 'open';
                $matchingTicketsAll[] = $t;
                $ticketStatusById[$t->id] = $slug;

                if (in_array($slug, $allowed, true)) {
                    $statusCounts[$slug] = ($statusCounts[$slug] ?? 0) + 1;
                }
            }
        }

        // ---- 6) Apply status filter (if any)
        $matchingTickets = $matchingTicketsAll;
        if ($filtering) {
            $matchingTickets = array_values(array_filter(
                $matchingTicketsAll,
                static fn($t) => in_array($ticketStatusById[$t->id] ?? '', $filterStatuses, true)
            ));
        }

        // ---- 7) Render (Twig can map slug -> label/colors)
        return $this->renderTemplate('_vendor/tickets/index.twig', [
            'tickets'               => $matchingTickets,
            'ordersByNumber'        => $ordersByNumber,
            'orderStatusByNumber'   => $orderStatusByNumber, // slugs like "waiting_on_delivery"
            'statusCounts'          => $statusCounts,        // slugs + counts for chips
            'activeStatuses'        => $filterStatuses,      // selected slugs from query
            'farmId'                => $farmId,
            'page'                  => 'group-addons',
        ]);
    }

    public function actionTicketFarmerDetail(): Response
    {
        $req      = Craft::$app->getRequest();
        $segments = $req->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null;

        $ticketId = (int)$req->getRequiredParam('id');

        $ticket = Entry::find()
            ->id($ticketId)
            ->section('ticket')
            ->status(null)
            ->site('*')
            ->one();

        if (!$ticket) {
            Craft::$app->getSession()->setError('Ticket not found.');
            return $this->renderTemplate('_vendor/tickets/detail.twig', [
                'ticket'      => null,
                'orderRows'   => [],
                'orderNumber' => null,
                'messages'    => [],

            ]);
        }

        // Order rows for this ticket
        $orderNumber = self::extractOrderNumber($ticket);
        $orderRows = [];
        if ($orderNumber) {
            $orderRows = (new Query())
                ->select('*')
                ->from('{{%hc_wc_orderlists}}')
                ->where(['order_number' => $orderNumber])
                ->orderBy(['order_date' => SORT_DESC, 'id' => SORT_DESC])
                ->all();
        }

        // -------- Matrix: ticketMessaging -> message blocks --------
        $fields = Craft::$app->getFields();
        $matrixField = $fields->getFieldByHandle('ticketMessaging');

        $messages = [];
        if ($matrixField) {
            $blocks = MatrixBlock::find()
                ->fieldId($matrixField->id)
                ->ownerId($ticket->id)
                ->siteId($ticket->siteId)
                ->type('message')
                ->orderBy('sortOrder asc')
                ->all();

            $textHandle = 'messageText';
            $userHandle = 'userId';

            foreach ($blocks as $b) {
                // Message text
                // dd($b);
                $text = (string)($b->getFieldValue($textHandle) ?? '');

                // User (supports Users field or numeric ID)
                $userVal = $b->getFieldValue($userHandle);
                $user = null;
                if ($userVal instanceof \craft\elements\db\ElementQueryInterface) {
                    $user = $userVal->one();
                } elseif ($userVal instanceof \craft\elements\User) {
                    $user = $userVal;
                } elseif (is_numeric($userVal)) {
                    $user = Craft::$app->getUsers()->getUserById((int)$userVal);
                }

                $messages[] = [
                    'id'        => $b->id,
                    'text'      => $text,
                    'created'   => $b->dateCreated, // \DateTime
                    'updated'   => $b->dateUpdated, // \DateTime
                    'isAdmin'   => $b->isadmin,
                    'userId'    => $user?->id,
                    'userName'  => $user?->friendlyName ?? $user?->username ?? 'Unknown',
                    'userEmail' => $user?->email ?? null,
                ];
            }
        }

        return $this->renderTemplate('_vendor/tickets/detail.twig', [
            'ticket'      => $ticket,
            'orderRows'   => $orderRows,
            'orderNumber' => $orderNumber,
            'messages'    => $messages,
            'farmId' => $farmId,
            'page'   => 'group-addons',
        ]);
    }

    private static function extractOrderNumber(Entry $t): ?string
    {
        // Try custom field first (handle: orderNumber), then fallback to digits in title
        $num = $t->getFieldValue('orderNumber');
        if (!$num && preg_match('/(\d{3,})/', (string)$t->title, $m)) {
            $num = $m[1];
        }
        if ($num === null) return null;
        $num = is_string($num) ? trim($num) : (string)$num;
        return $num !== '' ? $num : null;
    }

    /**
     * Action to view order details for vendors
     * Route: v/orders/order-details/<orderId:\d+>
     * Route: v/farms/<id:\d+>/order-details/<orderId:\d+>
     */
    public function actionOrderDetails(int $orderId): Response
    {
        $req = Craft::$app->getRequest();
        $segments = $req->getSegments();

        // Extract farmId from URL segments if available (for farm-based routes)
        $farmId = null;
        if (isset($segments[1]) && $segments[1] === 'farms' && isset($segments[2])) {
            $farmId = (int)$segments[2];
        }

        // Get vendor information
        $vendor = null;
        $vendorId = null;

        if ($farmId) {
            // Farm-based route
            $vendorId = $farmId;
            $vendor = (object)[
                'wc_vendor_id' => $farmId
            ];
        } elseif (Craft::$app->getUser()->getIdentity()) {
            // User-based route
            $currentUser = Craft::$app->getUser()->getIdentity();
            $vendorId = $currentUser->id;
            $vendor = (object)[
                'wc_vendor_id' => $vendorId
            ];
        }

        // Get all orders for this vendor using CraftController
        $craftController = new \modules\hacmod\controllers\CraftController('craft', Craft::$app);
        $allOrders = [];
        if ($vendorId) {
            $allOrders = $craftController->getAllOrdersperVendor($vendorId);
        }

        // Find the specific order
        $order = null;
        foreach ($allOrders as $custorder) {
            if ((int)($custorder['id'] ?? 0) === $orderId) {
                $order = $custorder;
                break;
            }
        }

        return $this->renderTemplate('_vendor/orders/_order_details.twig', [
            'vendor' => $vendor,
            'order' => $order,
            'orderId' => $orderId,
            'farmId' => $farmId,
        ]);
    }



    public function actionOrderInvoice(string $orderNumber)
    {
        // ---- 1) Fetch WC rows (source of truth for line items) ----
        $orderRows = (new \craft\db\Query())
            ->select('*')
            ->from('{{%hc_wc_orderlists}}')
            ->where(['order_number' => $orderNumber])
            ->orderBy(['id' => SORT_ASC])
            ->all();

        if (!$orderRows) {
            throw new \yii\web\NotFoundHttpException('Order not found.');
        }

        $head  = $orderRows[0];
        $items = [];
        $orderDeliveryType  = '';
        $orderShippingLabel = (string)($head['shipping_method_title'] ?? '');

        // ---- 2) Build items + shipping costs from each row (unchanged) ----
        foreach ($orderRows as $r) {
            $qty     = (float)($r['quantity'] ?? 0);
            $unit    = (float)($r['item_cost'] ?? 0);
            $portion = (int)($r['portion'] ?? 0);
            $product = CustomFunctions::getProductById($r['product_id']);

            $shippingJsonStr = $r['shippingMethodJson'] ?? null;
            $shippingObj = null;
            if (is_string($shippingJsonStr) && $shippingJsonStr !== '') {
                try {
                    $shippingObj = json_decode($shippingJsonStr, false, 512, JSON_THROW_ON_ERROR);
                } catch (\Throwable $e) {
                    $shippingObj = null;
                }
            } elseif (is_array($shippingJsonStr)) {
                $shippingObj = json_decode(json_encode($shippingJsonStr));
            }

            $shippingLabel = $r['shippingMethodJson'] ?? '';
            $basePrice     = 0.0;
            $extraBoxPrice = 0.0;

            if ($shippingObj) {
                if (!empty($shippingObj->label) && is_string($shippingObj->label)) {
                    $shippingLabel = $shippingObj->label;
                }
                if (isset($shippingObj->_raw->zone)) {
                    $zone = $shippingObj->_raw->zone;
                    if (isset($zone->cost))               $basePrice     = (float)$zone->cost;
                    if (isset($zone->additionalItemCost)) $extraBoxPrice = (float)$zone->additionalItemCost;
                }
            }

            $metaStr = (string)($r['metadata'] ?? $r['metadeta'] ?? '');
            if ($orderDeliveryType === '' && $metaStr !== '') {
                foreach (preg_split('/\s*\|\s*/', $metaStr) as $pair) {
                    if ($pair === '') continue;
                    [$k, $v] = array_pad(preg_split('/\s*:\s*/', $pair, 2), 2, null);
                    if ($k && strcasecmp(trim($k), 'Shipping') === 0 && $v) {
                        $orderDeliveryType = trim($v);
                        break;
                    }
                }
            }

            $n = 1;
            if ($product && in_array(($product->type->handle ?? null), ['productBox', 'normalProduct'], true)) {
                $n = (int)($product->numberOfBox ?? 1);
            } elseif ($product && ($product->type->handle ?? null) === 'wholeAnimal') {
                $block = $product->productPortionControl->one();
                if ($block) {
                    switch ($portion) {
                        case 1:
                            $n = (int)($block->portion1boxes ?? 1);
                            break;
                        case 2:
                            $n = (int)($block->portion2boxes ?? 1);
                            break;
                        case 4:
                            $n = (int)($block->portion4boxes ?? 1);
                            break;
                        case 8:
                            $n = (int)($block->portion8boxes ?? 1);
                            break;
                        default:
                            $n = 1;
                    }
                }
            }

            $shippingCostTotal = (1 * $basePrice) + max(0, (($n * $qty) - 1)) * $extraBoxPrice;

            if ($orderShippingLabel === '' && $shippingLabel !== '') {
                $orderShippingLabel = $shippingLabel;
            }

            // $unit is actually the line total (item->total from Commerce)
            // Calculate the real unit price by dividing by quantity
            $lineTotal = (float)$unit;
            $unitPrice = $qty > 0 ? ($lineTotal / $qty) : 0.0;

            $items[] = [
                'name'          => $r['item_name'] ?? '',
                'quantity'      => $qty,
                'unitPrice'     => $unitPrice,
                'lineTotal'     => $lineTotal,
                'product_id'    => $r['product_id'] ?? null,
                'shippingLabel' => $shippingLabel,
                'shippingBoxes' => $n,
                'shippingBase'  => $basePrice,
                'shippingExtra' => $extraBoxPrice,
                'shippingTotal' => $shippingCostTotal,
            ];
        }

        // ---- 3) Base totals from WC (fallbacks) ----
        // Sum lineTotal values (not unitPrice) since each row is a separate line item
        $computedSubtotal = array_reduce($items, fn($c, $i) => $c + (float)$i['lineTotal'], 0.0);
        $computedShip     = array_reduce($items, fn($c, $i) => $c + (float)$i['shippingTotal'], 0.0);
        $paymentFee       = 0.0;                             // will be overridden by Commerce adjustments
        $shippingTotal    = $computedShip;                   // overridden if Commerce has shipping adj

        // NOTE: head['order_total_amount'] is per-vendor total, not full order total (for multi-vendor orders)
        // So we compute grand total from computed subtotal + shipping, don't use head['order_total_amount']
        $grandTotal       = $computedSubtotal + $computedShip;

        // ---- 4) Resolve Commerce order and pull order.adjustments ----
        $commerceOrder =
            CommerceOrder::find()->status(null)->number($orderNumber)->one()
            ?: CommerceOrder::find()->status(null)->reference($orderNumber)->one()
            ?: CommerceOrder::find()->status(null)->shortNumber($orderNumber)->one()
            ?: (!empty($head['orderId']) ? CommerceOrder::find()->status(null)->id((int)$head['orderId'])->one() : null);

        $adjustments = [];
        if ($commerceOrder) {
            $shippingFromAdj = 0.0;
            $paymentFromAdj  = 0.0;

            foreach ($commerceOrder->getOrderAdjustments() as $adj) {
                $type = mb_strtolower((string)$adj->type);
                $name = mb_strtolower((string)$adj->name);

                // Sum shipping
                if ($type === 'shipping') {
                    $shippingFromAdj += (float)$adj->amount;
                }

                // Detect payment/gateway fees
                if (
                    $type === 'payment'
                    || str_contains($name, 'payment')
                    || str_contains($name, 'gateway')
                    || str_contains($name, 'surcharge')
                    || str_contains($name, 'fee')
                ) {
                    $paymentFromAdj += (float)$adj->amount;
                }

                // Pack for Twig
                $adjustments[] = [
                    'type'        => (string)$adj->type,
                    'name'        => (string)$adj->name,
                    'description' => (string)($adj->description ?? ''),
                    'amount'      => (float)$adj->amount,
                ];
            }

            // Prefer Commerce-derived totals when present
            if (abs($shippingFromAdj) > 0.00001) {
                $shippingTotal = $shippingFromAdj;
            }
            if (abs($paymentFromAdj) > 0.00001) {
                $paymentFee = $paymentFromAdj;
            }
            if ($commerceOrder->getTotalPrice() !== null) {
                $grandTotal = (float)$commerceOrder->getTotalPrice();
            }
        }

        // ---- 5) Billing / Shipping blocks (unchanged) ----
        $billing = [
            'firstName' => $head['billing_first_name'] ?? '',
            'lastName'  => $head['billing_last_name'] ?? '',
            'company'   => $head['billing_company_name'] ?? '',
            'address'   => $head['billing_address'] ?? '',
            'city'      => $head['billing_city'] ?? '',
            'state'     => $head['billing_state_code'] ?? '',
            'postcode'  => $head['billing_postcode'] ?? '',
            'country'   => $head['billing_country_code'] ?? '',
            'email'     => $head['billing_email'] ?? $head['user_email'] ?? '',
            'phone'     => $head['billing_phone'] ?? '',
        ];

        $shipping = [
            'firstName'    => $head['shipping_first_name'] ?? '',
            'lastName'     => $head['shipping_last_name'] ?? '',
            'address'      => $head['shipping_address'] ?? '',
            'city'         => $head['shipping_city'] ?? '',
            'state'        => $head['shipping_state_code'] ?? '',
            'postcode'     => $head['shipping_postcode'] ?? '',
            'country'      => $head['shipping_country_code'] ?? '',
            'phone' => $head['shipping_phone'] ?? '',
            'methodTitle'  => $orderShippingLabel,
            'deliveryType' => $orderDeliveryType,
        ];

        // ---- 6) Ownership guard (unchanged) ----
        $currentUser = \Craft::$app->getUser()->getIdentity();
        if ($currentUser) {
            $ownerEmail = mb_strtolower((string)($head['user_email'] ?? ''));
            $isOwner = $ownerEmail && $ownerEmail === mb_strtolower((string)$currentUser->email ?? '');
            if (!$isOwner && !$currentUser->admin) {
                throw new \yii\web\ForbiddenHttpException('Not allowed to view this invoice.');
            }
        }

        // ---- 7) Transactions (your existing query logic) ----
        $commerceOrderIds = [];
        foreach ($orderRows as $r) {
            $val = isset($r['orderId']) ? (int)$r['orderId'] : 0;
            if ($val > 0) $commerceOrderIds[$val] = true;
        }
        $commerceOrderIds = array_keys($commerceOrderIds);

        if (!empty($commerceOrderIds)) {
            $transactions = (new \craft\db\Query())
                ->select([
                    't.id',
                    't.type',
                    't.status',
                    't.amount',
                    't.paymentAmount',
                    't.currency',
                    't.paymentCurrency',
                    't.paymentRate',
                    't.reference',
                    't.code',
                    't.message',
                    't.response',
                    't.gatewayId',
                    't.userId',
                    't.dateCreated',
                    'o.number AS commerceOrderNumber',
                ])
                ->from(['t' => '{{%commerce_transactions}}'])
                ->innerJoin(['o' => '{{%commerce_orders}}'], 'o.id = t.orderId')
                ->where(['t.orderId' => $commerceOrderIds])
                ->orderBy(['t.dateCreated' => SORT_DESC, 't.id' => SORT_DESC])
                ->all();
        } else {
            $transactions = (new \craft\db\Query())
                ->select([
                    't.id',
                    't.type',
                    't.status',
                    't.amount',
                    't.paymentAmount',
                    't.currency',
                    't.paymentCurrency',
                    't.paymentRate',
                    't.reference',
                    't.code',
                    't.message',
                    't.response',
                    't.gatewayId',
                    't.userId',
                    't.dateCreated',
                    'o.number AS commerceOrderNumber',
                ])
                ->from(['t' => '{{%commerce_transactions}}'])
                ->innerJoin(['o' => '{{%commerce_orders}}'], 'o.id = t.orderId')
                ->where(['o.number' => $orderNumber])
                ->orderBy(['t.dateCreated' => SORT_DESC, 't.id' => SORT_DESC])
                ->all();
        }

        foreach ($transactions as &$tx) {
            $tx['responseDecoded'] = null;
            if (!empty($tx['response'])) {
                try {
                    $tx['responseDecoded'] = json_decode($tx['response'], true, 512, JSON_THROW_ON_ERROR);
                } catch (\Throwable $e) { /* ignore */
                }
            }
        }
        unset($tx);

        // ---- 8) Render (now includes Commerce adjustments + derived totals) ----
        $html = \Craft::$app->getView()->renderTemplate('shop/customer/orders/_invoice_wc', [
            'orderNumber'   => $orderNumber,
            'orderDate'     => $head['order_date'] ?? null,
            'status'        => $head['order_status'] ?? null,
            'trackingCode'  => $head['tracking_code'] ?? null,

            'billing'       => $billing,
            'shipping'      => $shipping,
            'customerNote'  => $head['customer_note'] ?? '',

            'vendorId'      => $head['vendor_id'] ?? null,
            'farmId'        => $head['farm_id'] ?? null,

            'items'         => $items,
            'subtotal'      => $computedSubtotal,

            // Prefer Commerce adjustments; fallback from WC already applied above
            'shippingTotal' => $shippingTotal,
            'paymentFee'    => $paymentFee,
            'grandTotal'    => $grandTotal,

            'transactions'  => $transactions,

            // NEW: all order adjustments for display in the invoice
            'adjustments'   => $adjustments,
        ]);
        // dd($adjustments);
        $tmpPath  = \Craft::$app->getPath()->getTempPath() . DIRECTORY_SEPARATOR;
        $filename = 'Invoice-' . $orderNumber . '.pdf';

        $mpdf = new \Mpdf\Mpdf([
            'format'        => 'A4',
            'margin_top'    => 18,
            'margin_bottom' => 18,
            'margin_left'   => 12,
            'margin_right'  => 12,
            'tempDir'       => $tmpPath,
        ]);
        $mpdf->SetTitle('Invoice #' . $orderNumber);
        $mpdf->WriteHTML($html);
        $pdf = $mpdf->Output($filename, \Mpdf\Output\Destination::STRING_RETURN);

        return \Craft::$app->getResponse()->sendContentAsFile(
            $pdf,
            $filename,
            ['mimeType' => 'application/pdf', 'inline' => true]
        );
    }

    public function actionExportcsv(): \yii\web\Response
    {
        $this->requireLogin();

        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();
        $isSuperAdmin = $this->isInvoiceSuperAdmin();
        $allowedFarmIds = $this->getScopedInvoiceFarmIds($isSuperAdmin);

        $farmId          = (int)$req->getParam('farmId');
        $from            = $req->getParam('from'); // YYYY-MM-DD
        $to              = $req->getParam('to');   // YYYY-MM-DD
        $includeProducts = (bool)$req->getParam('product');

        // --- Robust status handling: supports single or multiple values ---
        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }

        // --- Build WHERE ---
        $where  = [];
        $params = [];
        $where[] = 'farm_id IS NOT NULL';
        if (!$isSuperAdmin) {
            if ($farmId && !in_array($farmId, $allowedFarmIds, true)) {
                throw new ForbiddenHttpException('Not allowed to export this farm.');
            }
            if (empty($allowedFarmIds)) {
                $where[] = '1 = 0';
            }
        }

        if ($farmId) {
            $where[] = 'farm_id = :farmId';
            $params[':farmId'] = $farmId;
        } elseif (!$isSuperAdmin && !empty($allowedFarmIds)) {
            $farmPlaceholders = [];
            foreach (array_values($allowedFarmIds) as $i => $id) {
                $key = ":allowedFarm{$i}";
                $farmPlaceholders[] = $key;
                $params[$key] = (int)$id;
            }
            $where[] = 'farm_id IN (' . implode(',', $farmPlaceholders) . ')';
        }

        if (!empty($statuses)) {
            $in = [];
            foreach ($statuses as $i => $s) {
                $key = ":s{$i}";
                $in[] = $key;
                $params[$key] = (string)$s;
            }
            $where[] = 'order_status IN (' . implode(',', $in) . ')';
        }

        if ($from && $to) {
            $where[] = 'DATE(order_date) BETWEEN :from AND :to';
            $params[':from'] = $from;
            $params[':to']   = $to;
        } elseif ($from) {
            $where[] = 'DATE(order_date) >= :from';
            $params[':from'] = $from;
        } elseif ($to) {
            $where[] = 'DATE(order_date) <= :to';
            $params[':to'] = $to;
        }

        if ($includeProducts) {
            $where[] = '(product_id IS NOT NULL AND product_id <> 0) OR (item_name IS NOT NULL AND item_name <> "")';
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // --- Query ---
        $rows = $db->createCommand("
        SELECT
            id,
            farm_id,
            product_seller,
            vendor_id,
            product_id,
            user_email,
            order_number,
            item_name,
            metadata,
            quantity,
            item_cost,
            order_total_amount,
            order_status,
            order_date,
            shipping_method_title,
            shipDay,
            production_date,
            shipTimeSlot,
            shipping_first_name,
            shipping_last_name,
            shipping_city,
            shipping_state_code,
            shipping_postcode,
            billing_first_name,
            billing_last_name,
            billing_city,
            billing_state_code,
            billing_postcode,
            customer_note,
            shipping_note
        FROM hc_wc_orderlists
        {$whereSql}
        ORDER BY order_date DESC, id DESC
    ", $params)->queryAll();

        // ---- Summary figures (per your sheet) ----
        // Only count "completed" as sales. Adjust if your definition expands.
        $completedStatuses = ['Delivered'];
        $refundStatuses    = ['Cancelled', 'Refunded'];

        $totalSales   = 0.0;
        $totalRefunds = 0.0;
        $byStatus     = [];

        foreach ($rows as $r) {
            $status = (string)($r['order_status'] ?? '');
            $amount = (float)$r['order_total_amount'];

            // Per-status totals
            if (!isset($byStatus[$status])) $byStatus[$status] = 0.0;
            $byStatus[$status] += $amount;

            // Completed sales only
            if (in_array($status, $completedStatuses, true)) {
                $totalSales += $amount;
            }

            // Refunds (separate; do not contribute to invoice totals)
            if (in_array($status, $refundStatuses, true)) {
                $totalRefunds += abs($amount);
            }
        }

        // --- CSV ---
        $fp = fopen('php://temp', 'w+');
        // UTF-8 BOM for Excel
        fwrite($fp, "\xEF\xBB\xBF");

        // Summary block (optional but useful)
        fputcsv($fp, ['Summary']);
        fputcsv($fp, ['Filters']);
        fputcsv($fp, ['Farm ID', $farmId ?: 'All']);
        fputcsv($fp, ['From', $from ?: '']);
        fputcsv($fp, ['To', $to ?: '']);
        if (!empty($statuses)) {
            fputcsv($fp, ['Statuses', implode(', ', $statuses)]);
        }
        fputcsv($fp, []);

        fputcsv($fp, ['Total Sales (completed only)', number_format($totalSales, 2, '.', '')]);
        fputcsv($fp, ['Total Refunds (excluded from totals)', number_format($totalRefunds, 2, '.', '')]);

        if (!empty($byStatus)) {
            fputcsv($fp, []);
            fputcsv($fp, ['Totals by Status']);
            foreach ($byStatus as $st => $amt) {
                fputcsv($fp, [$st, number_format($amt, 2, '.', '')]);
            }
        }

        // spacer
        fputcsv($fp, []);
        fputcsv($fp, []);

        // Detail header + rows
        if (!empty($rows)) {
            fputcsv($fp, array_keys($rows[0]));
            foreach ($rows as $r) {
                if ($includeProducts && empty($r['item_name'])) {
                    continue;
                }
                // Resolve portion-aware SKU for whole animals
                $r['sku'] = self::resolveSkuForRow($r);
                // sanitize scalars
                foreach ($r as $k => $v) {
                    if (is_bool($v))        $r[$k] = $v ? '1' : '0';
                    elseif (is_array($v))   $r[$k] = json_encode($v);
                    elseif (is_object($v))  $r[$k] = json_encode($v);
                }
                fputcsv($fp, $r);
            }
        } else {
            fputcsv($fp, ['No records found for the given filters.']);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        $filename = 'invoice-' . date('Y-m-d-His') . '.csv';
        return Craft::$app->getResponse()->sendContentAsFile($csv, $filename, [
            'mimeType' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Export orders with per-item breakdown (not farm-level aggregation)
     * Includes: Date, Order #, Farm Name, Item Name, Item Amount, Item Shipping, Payment Gateway, Payment Fee
     */
    public function actionExportitemcsv(): \yii\web\Response
    {
        $this->requireLogin();

        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();
        $isSuperAdmin = $this->isInvoiceSuperAdmin();
        $allowedFarmIds = $this->getScopedInvoiceFarmIds($isSuperAdmin);

        // Get filter parameters
        $farmId          = (int)$req->getParam('farmId');
        $from            = $req->getParam('from'); // YYYY-MM-DD
        $to              = $req->getParam('to');   // YYYY-MM-DD

        // --- Robust status handling: supports single or multiple values ---
        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }

        // --- Build WHERE ---
        $where  = [];
        $params = [];
        $where[] = 'farm_id IS NOT NULL';
        if (!$isSuperAdmin) {
            if ($farmId && !in_array($farmId, $allowedFarmIds, true)) {
                throw new ForbiddenHttpException('Not allowed to export this farm.');
            }
            if (empty($allowedFarmIds)) {
                $where[] = '1 = 0';
            }
        }

        if ($farmId) {
            $where[] = 'farm_id = :farmId';
            $params[':farmId'] = $farmId;
        } elseif (!$isSuperAdmin && !empty($allowedFarmIds)) {
            $farmPlaceholders = [];
            foreach (array_values($allowedFarmIds) as $i => $id) {
                $key = ":allowedFarm{$i}";
                $farmPlaceholders[] = $key;
                $params[$key] = (int)$id;
            }
            $where[] = 'farm_id IN (' . implode(',', $farmPlaceholders) . ')';
        }

        if (!empty($statuses)) {
            $in = [];
            foreach ($statuses as $i => $s) {
                $key = ":s{$i}";
                $in[] = $key;
                $params[$key] = (string)$s;
            }
            $where[] = 'order_status IN (' . implode(',', $in) . ')';
        }

        if ($from && $to) {
            $where[] = 'DATE(order_date) BETWEEN :from AND :to';
            $params[':from'] = $from;
            $params[':to']   = $to;
        } elseif ($from) {
            $where[] = 'DATE(order_date) >= :from';
            $params[':from'] = $from;
        } elseif ($to) {
            $where[] = 'DATE(order_date) <= :to';
            $params[':to'] = $to;
        }

        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // --- Query: Get all line items with per-item breakdown ---
        $rows = $db->createCommand("
        SELECT
            order_date,
            order_number,
            product_seller as farm_name,
            item_name,
            item_cost as item_amount,
            shipping_cost as item_shipping,
            payment_fee_amount as item_payment_fee,
            order_status,
            vendor_id,
            farm_id,
            orderId
        FROM hc_wc_orderlists
        {$whereSql}
        ORDER BY order_date DESC, order_number DESC, id ASC
    ", $params)->queryAll();

        // --- Get payment gateway info from Commerce transactions or orders ---
        // Build a map of orderId => payment gateway
        $gatewayMap = [];
        if (!empty($rows)) {
            $orderIds = array_filter(array_column($rows, 'orderId'), fn($v) => $v > 0);
            if (!empty($orderIds)) {
                $orderIds = array_unique($orderIds);

                // Build named parameters for the IN clause
                $inParams = [];
                $inPlaceholders = [];
                foreach ($orderIds as $idx => $id) {
                    $key = ":orderId{$idx}";
                    $inPlaceholders[] = $key;
                    $inParams[$key] = (int)$id;
                }
                $inClause = implode(',', $inPlaceholders);

                // Try to get gateway from transactions first (prefer successful purchases)
                // Fall back to ANY transaction or gateway on the order if available
                $gateways = $db->createCommand("
                SELECT DISTINCT
                    t.orderId,
                    g.handle as gateway_handle,
                    g.name as gateway_name,
                    t.status,
                    t.type
                FROM {{%commerce_transactions}} t
                LEFT JOIN {{%commerce_gateways}} g ON g.id = t.gatewayId
                WHERE t.orderId IN ({$inClause})
                ORDER BY
                    CASE
                        WHEN t.status = 'success' AND t.type = 'purchase' THEN 0
                        WHEN t.status = 'success' THEN 1
                        ELSE 2
                    END,
                    t.dateCreated DESC
            ")->bindValues($inParams)->queryAll();

                // Map each order to its best gateway (prefer successful purchase, then any success, then any gateway)
                foreach ($gateways as $g) {
                    if (!isset($gatewayMap[$g['orderId']])) {
                        $gatewayName = $g['gateway_name'] ?? $g['gateway_handle'];
                        if ($gatewayName) {
                            $gatewayMap[$g['orderId']] = $gatewayName;
                        }
                    }
                }

                // Also try to get gateway directly from commerce_orders if not found in transactions
                if (count($gatewayMap) < count($orderIds)) {
                    $missingIds = array_diff($orderIds, array_keys($gatewayMap));
                    if (!empty($missingIds)) {
                        $missingParams = [];
                        $missingPlaceholders = [];
                        foreach ($missingIds as $idx => $id) {
                            $key = ":missingId{$idx}";
                            $missingPlaceholders[] = $key;
                            $missingParams[$key] = (int)$id;
                        }
                        $missingClause = implode(',', $missingPlaceholders);

                        $orderGateways = $db->createCommand("
                        SELECT
                            o.id as orderId,
                            g.name as gateway_name,
                            g.handle as gateway_handle
                        FROM {{%commerce_orders}} o
                        LEFT JOIN {{%commerce_gateways}} g ON g.id = o.gatewayId
                        WHERE o.id IN ({$missingClause})
                    ")->bindValues($missingParams)->queryAll();

                        foreach ($orderGateways as $g) {
                            if (!isset($gatewayMap[$g['orderId']])) {
                                $gatewayName = $g['gateway_name'] ?? $g['gateway_handle'];
                                if ($gatewayName) {
                                    $gatewayMap[$g['orderId']] = $gatewayName;
                                }
                            }
                        }
                    }
                }
            }
        }

        // --- CSV ---
        $fp = fopen('php://temp', 'w+');
        // UTF-8 BOM for Excel
        fwrite($fp, "\xEF\xBB\xBF");

        // Summary block
        fputcsv($fp, ['Item-Level Export']);
        fputcsv($fp, ['Filters']);
        fputcsv($fp, ['Farm ID', $farmId ?: 'All']);
        fputcsv($fp, ['From', $from ?: '']);
        fputcsv($fp, ['To', $to ?: '']);
        if (!empty($statuses)) {
            fputcsv($fp, ['Statuses', implode(', ', $statuses)]);
        }
        fputcsv($fp, []);

        // Column headers
        fputcsv($fp, [
            'Date',
            'Order Number',
            'Farm Name',
            'Item Name',
            'Item Amount',
            'Item Shipping',
            'Payment Gateway',
            'Item Payment Fee',
        ]);

        // Detail rows
        if (!empty($rows)) {
            foreach ($rows as $r) {
                $orderId = (int)($r['orderId'] ?? 0);
                $gateway = $orderId > 0 ? ($gatewayMap[$orderId] ?? 'Unknown') : 'Unknown';

                fputcsv($fp, [
                    $r['order_date'] ?? '',
                    $r['order_number'] ?? '',
                    $r['farm_name'] ?? '',
                    $r['item_name'] ?? '',
                    number_format((float)($r['item_amount'] ?? 0), 2, '.', ''),
                    number_format((float)($r['item_shipping'] ?? 0), 2, '.', ''),
                    $gateway,
                    number_format((float)($r['item_payment_fee'] ?? 0), 2, '.', ''),
                ]);
            }
        } else {
            fputcsv($fp, ['No records found for the given filters.']);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        $filename = 'item-export-' . date('Y-m-d-His') . '.csv';
        return Craft::$app->getResponse()->sendContentAsFile($csv, $filename, [
            'mimeType' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function actionInvoiceindex(): \yii\web\Response
    {
        $this->requireLogin();

        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();
        $pathInfo = trim((string)$req->getPathInfo(), '/');
        $isSuperAdmin = $this->isInvoiceSuperAdmin();
        $canManageAdminSections = $this->canManageInvoiceAdminSections();

        // Same guard behavior as shop-page-management for the adminv2 entrypoint.
        if ($pathInfo === 'adminv2/invoice-management') {
            $this->requireInvoiceSuperAdmin();
            $isSuperAdmin = true;
        }

        $month = (int)($req->getParam('month') ?: date('n'));
        $year  = (int)($req->getParam('year') ?: date('Y'));
        $month = max(1, min(12, $month));
        $year  = max(2000, min(2100, $year));

        $fromDate = sprintf('%04d-%02d-01', $year, $month);
        $toDate   = date('Y-m-t', strtotime($fromDate));

        $farmId = (int)$req->getParam('farmId');
        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }

        $allowedFarmIds = array_values(array_unique(array_map('intval', $this->getScopedInvoiceFarmIds($isSuperAdmin))));
        if (!$isSuperAdmin && $farmId && !in_array($farmId, $allowedFarmIds, true)) {
            $farmId = 0;
        }
        $allowedFarmLookup = !empty($allowedFarmIds) ? array_fill_keys($allowedFarmIds, true) : [];

        $where = ['and'];
        if (!$isSuperAdmin) {
            if (empty($allowedFarmIds)) {
                $where[] = new Expression('0=1');
            } else {
                $where[] = ['in', 'o.farm_id', $allowedFarmIds];
            }
            $where[] = ['is not', 'o.farm_id', null];
        }
        $where[] = ['>=', 'o.order_date', $fromDate];
        $where[] = ['<=', 'o.order_date', $toDate . ' 23:59:59'];
        if (!empty($statuses)) {
            $where[] = ['in', 'o.order_status', $statuses];
        }

        $orderTable = $db->schema->getTableSchema('{{%hc_wc_orderlists}}', true);
        $orderCols = $orderTable ? $orderTable->columns : [];
        $hasOrderIdCol = isset($orderCols['orderId']);
        $hasOrderTotalCol = isset($orderCols['order_total_amount']);
        $hasShippingCol = isset($orderCols['shipping_cost']);
        $hasPaymentFeeCol = isset($orderCols['payment_fee_amount']);

        $rows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->select([
                'o.id',
                'o.order_number',
                'o.order_date',
                'o.order_status',
                'o.vendor_id',
                'o.farm_id',
                'o.product_seller',
                'o.item_name',
                'o.item_cost',
                'o.quantity',
                'o.product_id',
                $hasOrderIdCol ? 'o.orderId' : 'NULL AS orderId',
                $hasOrderTotalCol ? 'o.order_total_amount' : '0 AS order_total_amount',
                $hasShippingCol ? 'o.shipping_cost' : '0 AS shipping_cost',
                $hasPaymentFeeCol ? 'o.payment_fee_amount' : '0 AS payment_fee_amount',
            ])
            ->where($where)
            ->orderBy(['o.farm_id' => SORT_ASC, 'o.order_date' => SORT_ASC, 'o.id' => SORT_ASC])
            ->all($db);

        // Strict sync with Craft totals: keep only HC rows that map to Craft line items.
        $rows = $this->monthlySalesKeepRowsMatchedToCraftLineItems($rows, $db);

        $farmIds = array_values(array_unique(array_filter(array_map(
            static fn($r) => (int)($r['farm_id'] ?? 0),
            $rows
        ))));
        $farmTitleMap = [];
        if (!empty($farmIds)) {
            $farmEntries = Entry::find()
                ->section('businesses')
                ->type('farm')
                ->status(null)
                ->id($farmIds)
                ->all();
            foreach ($farmEntries as $farm) {
                $farmTitleMap[(int)$farm->id] = (string)$farm->title;
            }
        }

        $farmsForFilter = [];
        if ($isSuperAdmin) {
            $farmsForFilter = Entry::find()
                ->section('businesses')
                ->type('farm')
                ->status(null)
                ->orderBy('title ASC')
                ->all();
        } elseif (!empty($allowedFarmIds)) {
            $farmsForFilter = Entry::find()
                ->section('businesses')
                ->type('farm')
                ->status(null)
                ->id($allowedFarmIds)
                ->orderBy('title ASC')
                ->all();
        }

        $orderIds = array_values(array_unique(array_filter(array_map(
            static fn($v) => (int)$v,
            array_column($rows, 'orderId')
        ))));

        $craftReferenceByOrderId = [];
        $craftStatusByOrderId = [];
        $craftItemSubtotalByOrderId = [];
        $craftShippingTotalByOrderId = [];
        if (!empty($orderIds)) {
            $commerceOrderTable = $db->schema->getTableSchema('{{%commerce_orders}}', true);
            $commerceStatusTable = $db->schema->getTableSchema('{{%commerce_orderstatuses}}', true);

            if ($commerceOrderTable) {
                $orderSchemaCols = $commerceOrderTable->columns;
                $orderSelect = ['id'];
                if (isset($orderSchemaCols['shortNumber'])) {
                    $orderSelect[] = 'shortNumber';
                }
                if (isset($orderSchemaCols['number'])) {
                    $orderSelect[] = 'number';
                }
                if (isset($orderSchemaCols['reference'])) {
                    $orderSelect[] = 'reference';
                }
                if (isset($orderSchemaCols['orderStatusId'])) {
                    $orderSelect[] = 'orderStatusId';
                }
                if (isset($orderSchemaCols['itemSubtotal'])) {
                    $orderSelect[] = 'itemSubtotal';
                }
                if (isset($orderSchemaCols['totalShippingCost'])) {
                    $orderSelect[] = 'totalShippingCost';
                }

                $commerceRows = (new \craft\db\Query())
                    ->from('{{%commerce_orders}}')
                    ->select($orderSelect)
                    ->where(['in', 'id', $orderIds])
                    ->all($db);

                $statusNameById = [];
                if ($commerceStatusTable) {
                    $statusCols = $commerceStatusTable->columns;
                    $statusSelect = ['id'];
                    $statusNameCol = null;
                    if (isset($statusCols['name'])) {
                        $statusSelect[] = 'name';
                        $statusNameCol = 'name';
                    } elseif (isset($statusCols['handle'])) {
                        $statusSelect[] = 'handle';
                        $statusNameCol = 'handle';
                    }

                    if ($statusNameCol !== null) {
                        $statusRows = (new \craft\db\Query())
                            ->from('{{%commerce_orderstatuses}}')
                            ->select($statusSelect)
                            ->all($db);

                        foreach ($statusRows as $sr) {
                            $statusNameById[(int)$sr['id']] = (string)($sr[$statusNameCol] ?? '');
                        }
                    }
                }

                foreach ($commerceRows as $co) {
                    $id = (int)$co['id'];
                    $craftReferenceByOrderId[$id] = (string)($co['reference'] ?? '');
                    $craftItemSubtotalByOrderId[$id] = $this->monthlySalesToFloat($co['itemSubtotal'] ?? 0);
                    $craftShippingTotalByOrderId[$id] = $this->monthlySalesToFloat($co['totalShippingCost'] ?? 0);

                    $statusId = (int)($co['orderStatusId'] ?? 0);
                    if ($statusId > 0 && isset($statusNameById[$statusId])) {
                        $craftStatusByOrderId[$id] = $statusNameById[$statusId];
                    }
                }
            }
        }

        $feeByOrderId = [];
        $paymentFeeTable = $db->schema->getTableSchema('{{%payment_fee_transactions}}', true);
        if ($paymentFeeTable && !empty($orderIds)) {
            $feeRows = (new \craft\db\Query())
                ->from('{{%payment_fee_transactions}}')
                ->select([
                    'orderId',
                    'feeAmount' => new Expression('SUM(COALESCE(feeAmount,0))'),
                    'percentage' => new Expression('MAX(COALESCE(percentage,0))'),
                ])
                ->where(['in', 'orderId', $orderIds])
                ->groupBy(['orderId'])
                ->all($db);

            foreach ($feeRows as $fr) {
                $feeByOrderId[(int)$fr['orderId']] = [
                    'feeAmount' => (float)($fr['feeAmount'] ?? 0),
                    'percentage' => (float)($fr['percentage'] ?? 0),
                ];
            }
        }

        $discountByOrderId = [];
        $orderAdjustmentTable = $db->schema->getTableSchema('{{%commerce_orderadjustments}}', true);
        if (
            $orderAdjustmentTable &&
            !empty($orderIds) &&
            isset($orderAdjustmentTable->columns['orderId']) &&
            isset($orderAdjustmentTable->columns['type']) &&
            isset($orderAdjustmentTable->columns['amount'])
        ) {
            $discountRows = (new \craft\db\Query())
                ->from('{{%commerce_orderadjustments}}')
                ->select([
                    'orderId',
                    'discountAmount' => new Expression('SUM(COALESCE(amount,0))'),
                ])
                ->where(['in', 'orderId', $orderIds])
                ->andWhere(new Expression("LOWER(type) = 'discount'"))
                ->groupBy(['orderId'])
                ->all($db);

            foreach ($discountRows as $dr) {
                $discountByOrderId[(int)$dr['orderId']] = (float)($dr['discountAmount'] ?? 0.0);
            }
        }

        $variantIds = array_values(array_unique(array_filter(array_map(
            static fn($v) => (int)$v,
            array_column($rows, 'product_id')
        ))));
        $farmByVariantId = $this->monthlySalesResolveFarmIdsForVariants($variantIds);

        $filteredRows = [];
        foreach ($rows as $r) {
            $rowFarmId = (int)($r['farm_id'] ?? 0);
            $variantId = (int)($r['product_id'] ?? 0);
            $resolvedFarmId = $rowFarmId;
            if ($variantId > 0 && isset($farmByVariantId[$variantId]) && $farmByVariantId[$variantId] > 0) {
                $resolvedFarmId = (int)$farmByVariantId[$variantId];
            }

            if (!$isSuperAdmin && !isset($allowedFarmLookup[$resolvedFarmId])) {
                continue;
            }
            if ($farmId > 0 && $resolvedFarmId !== $farmId) {
                continue;
            }

            $r['_resolvedFarmId'] = $resolvedFarmId;
            $filteredRows[] = $r;
        }
        $rows = $filteredRows;

        $resolvedFarmIds = array_values(array_unique(array_filter(array_map(
            static fn($r) => (int)($r['_resolvedFarmId'] ?? 0),
            $rows
        ))));
        if (!empty($resolvedFarmIds)) {
            $farmEntries = Entry::find()
                ->section('businesses')
                ->type('farm')
                ->status(null)
                ->id($resolvedFarmIds)
                ->all();
            foreach ($farmEntries as $farm) {
                $farmTitleMap[(int)$farm->id] = (string)$farm->title;
            }
        }

        $orderIds = array_values(array_unique(array_filter(array_map(
            static fn($v) => (int)$v,
            array_column($rows, 'orderId')
        ))));
        $orderShippingByFarm = $this->monthlySalesShippingByFarmForOrders($orderIds);
        $orderDiscountByFarm = $this->monthlySalesDiscountByFarmForOrders($orderIds);

        $vendorCache = [];
        $farmRateCache = [];
        $preparedItems = [];
        $orderGroups = [];
        $allocateByWeight = static function (float $amount, array $weights): array {
            $count = count($weights);
            if ($count === 0) {
                return [];
            }
            $sumWeights = array_sum($weights);
            if ($sumWeights <= 0) {
                $weights = array_fill(0, $count, 1.0);
                $sumWeights = (float)$count;
            }
            $parts = [];
            $running = 0.0;
            for ($i = 0; $i < $count; $i++) {
                if ($i === $count - 1) {
                    $part = round($amount - $running, 2);
                } else {
                    $part = round($amount * ((float)$weights[$i] / $sumWeights), 2);
                    $running += $part;
                }
                $parts[] = $part;
            }
            return $parts;
        };

        foreach ($rows as $r) {
            $fId = (int)($r['_resolvedFarmId'] ?? 0);
            if ($fId <= 0) {
                continue;
            }

            $vendorId = (int)($r['vendor_id'] ?? 0);
            if (!isset($vendorCache[$vendorId])) {
                $vendorCache[$vendorId] = Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();
                if (!$vendorCache[$vendorId] && $vendorId > 0) {
                    $vendorCache[$vendorId] = Entry::find()
                        ->section('vendors')
                        ->wc_vendor_id($vendorId)
                        ->status(null)
                        ->one();
                }
            }
            $vendor = $vendorCache[$vendorId] ?? null;

            $qty = $this->monthlySalesToFloat($r['quantity'] ?? 0);
            if ($qty <= 0) {
                $qty = 1.0;
            }
            // item_cost is already a line-level amount in hc_wc_orderlists.
            $lineSale = $this->monthlySalesToFloat($r['item_cost'] ?? 0);
            $lineShipping = $this->monthlySalesToFloat($r['shipping_cost'] ?? 0);
            $lineGross = $lineSale + $lineShipping;
            $orderId = (int)($r['orderId'] ?? 0);
            $orderNumber = (string)($r['order_number'] ?? '');
            $orderKey = $orderId > 0 ? ('id:' . $orderId) : ('num:' . $orderNumber);
            $explicitFee = $this->monthlySalesToFloat($r['payment_fee_amount'] ?? 0);

            $commissionRate = $this->resolveCommissionRateForFarm($fId, $vendor, $farmRateCache);
            $farmName = $farmTitleMap[$fId] ?? ('Farm #' . $fId);

            $preparedItems[] = [
                'orderKey' => $orderKey,
                'orderId' => $orderId,
                'orderNumber' => $orderNumber,
                'dateRaw' => (string)($r['order_date'] ?? ''),
                'farmId' => $fId,
                'farmName' => $farmName,
                'productSeller' => (string)($r['product_seller'] ?? ''),
                'itemName' => (string)($r['item_name'] ?? ''),
                'quantity' => $qty,
                'totalSale' => $lineSale,
                'rawShipping' => $lineShipping,
                'totalShipping' => $lineShipping,
                'discount' => 0.0,
                'lineGross' => $lineGross,
                'explicitCreditFee' => $explicitFee,
                'orderTotalAmount' => $this->monthlySalesToFloat($r['order_total_amount'] ?? 0),
                'orderStatus' => (string)($r['order_status'] ?? ''),
                'craftOrderNumber' => $orderId > 0 ? (string)($craftReferenceByOrderId[$orderId] ?? '') : '',
                'craftOrderStatus' => $orderId > 0 ? (string)($craftStatusByOrderId[$orderId] ?? '') : '',
                'commissionRate' => $commissionRate,
            ];
            $orderGroups[$orderKey][] = count($preparedItems) - 1;
        }

        foreach ($orderGroups as $orderKey => $indices) {
            if (empty($indices)) {
                continue;
            }

            $first = $preparedItems[$indices[0]];
            $orderId = (int)($first['orderId'] ?? 0);
            $orderShippingTotal = $orderId > 0 ? (float)($craftShippingTotalByOrderId[$orderId] ?? 0.0) : 0.0;
            $orderItemSubtotal = $orderId > 0 ? (float)($craftItemSubtotalByOrderId[$orderId] ?? 0.0) : 0.0;

            $farmItemIndexes = [];
            foreach ($indices as $idx) {
                $farmItemIndexes[(int)$preparedItems[$idx]['farmId']][] = $idx;
            }
            $orderFarmCount = max(1, count($farmItemIndexes));
            $orderVisibleSaleBase = 0.0;
            foreach ($indices as $idx) {
                $orderVisibleSaleBase += (float)($preparedItems[$idx]['totalSale'] ?? 0.0);
            }
            $orderDiscountTotal = $orderId > 0 ? (float)($discountByOrderId[$orderId] ?? 0.0) : 0.0;
            $mappedDiscountsForOrder = ($orderId > 0 && isset($orderDiscountByFarm[$orderId]))
                ? $orderDiscountByFarm[$orderId]
                : [];
            $mappedDiscountTotal = !empty($mappedDiscountsForOrder)
                ? (float)array_sum($mappedDiscountsForOrder)
                : 0.0;
            $remainingDiscountForFallback = $orderDiscountTotal - $mappedDiscountTotal;
            $unmappedFarmCount = 0;
            $unmappedSaleBase = 0.0;
            if (abs($remainingDiscountForFallback) > 0.00001) {
                foreach ($farmItemIndexes as $farmIdForMap => $farmIndicesForMap) {
                    if (isset($mappedDiscountsForOrder[$farmIdForMap])) {
                        continue;
                    }
                    $unmappedFarmCount++;
                    foreach ($farmIndicesForMap as $idx) {
                        $unmappedSaleBase += (float)($preparedItems[$idx]['totalSale'] ?? 0.0);
                    }
                }
            }

            foreach ($farmItemIndexes as $resolvedFarmId => $farmIndices) {
                $farmShippingTotal = 0.0;
                $rawFarmShipping = 0.0;
                foreach ($farmIndices as $idx) {
                    $rawFarmShipping += (float)($preparedItems[$idx]['rawShipping'] ?? 0.0);
                }

                $farmSaleBase = 0.0;
                foreach ($farmIndices as $idx) {
                    $farmSaleBase += (float)($preparedItems[$idx]['totalSale'] ?? 0.0);
                }

                if ($orderId > 0 && isset($orderShippingByFarm[$orderId][$resolvedFarmId])) {
                    $farmShippingTotal = (float)$orderShippingByFarm[$orderId][$resolvedFarmId];
                } elseif ($rawFarmShipping > 0) {
                    $farmShippingTotal = $rawFarmShipping;
                } elseif ($orderShippingTotal > 0) {
                    $denominator = $orderItemSubtotal > 0 ? $orderItemSubtotal : $orderVisibleSaleBase;
                    if ($denominator > 0) {
                        $farmShippingTotal = $orderShippingTotal * ($farmSaleBase / $denominator);
                    } else {
                        $farmShippingTotal = $orderShippingTotal / $orderFarmCount;
                    }
                } else {
                    $farmShippingTotal = 0.0;
                }

                $farmItemCount = max(1, count($farmIndices));
                $farmDiscountTotal = 0.0;
                if ($orderId > 0 && isset($orderDiscountByFarm[$orderId][$resolvedFarmId])) {
                    $farmDiscountTotal = (float)$orderDiscountByFarm[$orderId][$resolvedFarmId];
                } elseif (abs($remainingDiscountForFallback) > 0.00001) {
                    if ($unmappedSaleBase > 0) {
                        $farmDiscountTotal = $remainingDiscountForFallback * ($farmSaleBase / $unmappedSaleBase);
                    } else {
                        $farmDiscountTotal = $remainingDiscountForFallback / max(1, $unmappedFarmCount);
                    }
                }

                $discountWeights = [];
                foreach ($farmIndices as $idx) {
                    $discountWeights[] = max(0.0, (float)($preparedItems[$idx]['totalSale'] ?? 0.0));
                }
                $discountParts = $allocateByWeight($farmDiscountTotal, $discountWeights);
                foreach ($farmIndices as $i => $idx) {
                    $itemSale = (float)($preparedItems[$idx]['totalSale'] ?? 0.0);
                    $allocatedShipping = 0.0;
                    if ($farmShippingTotal > 0) {
                        if ($farmSaleBase > 0) {
                            $allocatedShipping = $farmShippingTotal * ($itemSale / $farmSaleBase);
                        } else {
                            $allocatedShipping = $farmShippingTotal / $farmItemCount;
                        }
                    }

                    $discount = (float)($discountParts[$i] ?? 0.0);
                    $preparedItems[$idx]['totalShipping'] = $allocatedShipping;
                    $preparedItems[$idx]['discount'] = $discount;
                    $preparedItems[$idx]['lineGross'] = $itemSale + $allocatedShipping + $discount;
                }
            }

            $orderGross = 0.0;
            foreach ($indices as $idx) {
                $orderGross += (float)($preparedItems[$idx]['lineGross'] ?? 0.0);
            }

            $orderFeeTotal = 0.0;
            if ($orderId > 0) {
                $feeInfo = $feeByOrderId[$orderId] ?? ['feeAmount' => 0.0, 'percentage' => 0.0];
                if ((float)$feeInfo['feeAmount'] > 0) {
                    $orderFeeTotal = (float)$feeInfo['feeAmount'];
                } elseif ((float)$feeInfo['percentage'] > 0) {
                    $orderFeeTotal = $orderGross * ((float)$feeInfo['percentage'] / 100.0);
                }
            }

            if ($orderFeeTotal <= 0) {
                foreach ($indices as $idx) {
                    $orderFeeTotal += (float)($preparedItems[$idx]['explicitCreditFee'] ?? 0.0);
                }
            }

            $orderItemCount = max(1, count($indices));
            foreach ($indices as $idx) {
                $explicitCreditFee = (float)($preparedItems[$idx]['explicitCreditFee'] ?? 0.0);
                $creditFee = $explicitCreditFee;

                if ($orderFeeTotal > 0) {
                    if ($orderGross > 0) {
                        $creditFee = $orderFeeTotal * (((float)$preparedItems[$idx]['lineGross']) / $orderGross);
                    } else {
                        $creditFee = $orderFeeTotal / $orderItemCount;
                    }
                }

                $preparedItems[$idx]['totalCreditFee'] = $creditFee;
            }
        }

        $commissionByItemIndex = [];
        foreach ($orderGroups as $indices) {
            if (empty($indices)) {
                continue;
            }

            $farmItemIndexes = [];
            foreach ($indices as $idx) {
                $farmItemIndexes[(int)$preparedItems[$idx]['farmId']][] = $idx;
            }

            foreach ($farmItemIndexes as $farmIndices) {
                if (empty($farmIndices)) {
                    continue;
                }

                $commissionRate = (float)($preparedItems[$farmIndices[0]]['commissionRate'] ?? 0.0);
                $commissionBase = 0.0;
                $weights = [];
                foreach ($farmIndices as $idx) {
                    $volume = max(0.0, (float)($preparedItems[$idx]['lineGross'] ?? 0.0) + (float)($preparedItems[$idx]['totalCreditFee'] ?? 0.0));
                    $commissionBase += $volume;
                    $weights[] = $volume;
                }

                $commissionTotal = $commissionBase * ($commissionRate / 100.0);
                $parts = $allocateByWeight($commissionTotal, $weights);
                foreach ($farmIndices as $i => $idx) {
                    $commissionByItemIndex[$idx] = (float)($parts[$i] ?? 0.0);
                }
            }
        }

        $farmSummaries = [];
        foreach ($preparedItems as $idx => $item) {
            $isRefunded = $this->monthlySalesIsRefundStatus($item['orderStatus']) ||
                $this->monthlySalesIsRefundStatus($item['craftOrderStatus']);

            $totalRefunded = $isRefunded ? $item['lineGross'] : 0.0;
            $commission = (float)($commissionByItemIndex[$idx] ?? 0.0);
            $dueToFarmer = $isRefunded ? 0.0 : max(0.0, $item['lineGross'] - $item['totalCreditFee'] - $commission);

            $preparedItems[$idx]['totalRefunded'] = $totalRefunded;
            $preparedItems[$idx]['commission'] = $commission;
            $preparedItems[$idx]['dueToFarmer'] = $dueToFarmer;
            $preparedItems[$idx]['totalPaid'] = 0.0;

            $fId = (int)$item['farmId'];
            if (!isset($farmSummaries[$fId])) {
                $farmSummaries[$fId] = [
                    'farmId' => $fId,
                    'farmName' => $item['farmName'],
                    'items' => 0,
                    'quantity' => 0.0,
                    'totalSale' => 0.0,
                    'totalShipping' => 0.0,
                    'totalDiscount' => 0.0,
                    'totalCreditFee' => 0.0,
                    'totalRefunded' => 0.0,
                    'commission' => 0.0,
                    'dueToFarmer' => 0.0,
                    'totalPaid' => 0.0,
                    'balance' => 0.0,
                ];
            }

            $farmSummaries[$fId]['items']++;
            $farmSummaries[$fId]['quantity'] += $item['quantity'];
            $farmSummaries[$fId]['totalSale'] += $item['totalSale'];
            $farmSummaries[$fId]['totalShipping'] += $item['totalShipping'];
            $farmSummaries[$fId]['totalDiscount'] += (float)($item['discount'] ?? 0.0);
            $farmSummaries[$fId]['totalCreditFee'] += $item['totalCreditFee'];
            $farmSummaries[$fId]['totalRefunded'] += $totalRefunded;
            $farmSummaries[$fId]['commission'] += $commission;
            $farmSummaries[$fId]['dueToFarmer'] += $dueToFarmer;
        }

        $paidByFarm = [];
        $paidQuery = (new \craft\db\Query())
            ->from('{{%payment_details}}')
            ->select([
                'farm_id',
                'totalPaid' => new Expression('COALESCE(SUM(amount),0)'),
            ])
            ->where(['between', 'date', $fromDate, $toDate]);

        if ($farmId) {
            $paidQuery->andWhere(['farm_id' => $farmId]);
        } elseif (!$isSuperAdmin) {
            if (empty($allowedFarmIds)) {
                $paidQuery->andWhere(new Expression('0=1'));
            } else {
                $paidQuery->andWhere(['in', 'farm_id', $allowedFarmIds]);
            }
        }

        $paidRows = $paidQuery->groupBy(['farm_id'])->all($db);
        foreach ($paidRows as $pr) {
            $paidByFarm[(int)$pr['farm_id']] = (float)($pr['totalPaid'] ?? 0.0);
        }

        foreach ($preparedItems as $idx => $item) {
            $fId = (int)$item['farmId'];
            $farmDue = (float)($farmSummaries[$fId]['dueToFarmer'] ?? 0.0);
            $farmPaid = (float)($paidByFarm[$fId] ?? 0.0);
            $allocatedPaid = 0.0;
            if ($farmPaid > 0 && $farmDue > 0 && $item['dueToFarmer'] > 0) {
                $allocatedPaid = $farmPaid * ($item['dueToFarmer'] / $farmDue);
            }
            $preparedItems[$idx]['totalPaid'] = $allocatedPaid;
        }

        foreach ($farmSummaries as $fId => $summary) {
            $summaryPaid = (float)($paidByFarm[$fId] ?? 0.0);
            $farmSummaries[$fId]['totalPaid'] = $summaryPaid;
            $farmSummaries[$fId]['balance'] = $summary['dueToFarmer'] - $summaryPaid;
        }

        usort($preparedItems, static function (array $a, array $b): int {
            if ($a['farmName'] !== $b['farmName']) {
                return strcmp($a['farmName'], $b['farmName']);
            }
            if ($a['dateRaw'] !== $b['dateRaw']) {
                return strcmp($a['dateRaw'], $b['dateRaw']);
            }
            return strcmp($a['orderNumber'], $b['orderNumber']);
        });

        uasort($farmSummaries, static fn(array $a, array $b): int => strcmp($a['farmName'], $b['farmName']));

        $grandTotals = [
            'sales' => 0.0,
            'shipping' => 0.0,
            'discount' => 0.0,
            'creditFee' => 0.0,
            'gatewayFee' => 0.0,
            'refunded' => 0.0,
            'commission' => 0.0,
            'due' => 0.0,
            'netDue' => 0.0,
            'paid' => 0.0,
        ];

        foreach ($farmSummaries as $summary) {
            $grandTotals['sales'] += $summary['totalSale'];
            $grandTotals['shipping'] += $summary['totalShipping'];
            $grandTotals['discount'] += (float)($summary['totalDiscount'] ?? 0.0);
            $grandTotals['creditFee'] += $summary['totalCreditFee'];
            $grandTotals['gatewayFee'] += $summary['totalCreditFee'];
            $grandTotals['refunded'] += $summary['totalRefunded'];
            $grandTotals['commission'] += $summary['commission'];
            $grandTotals['due'] += $summary['dueToFarmer'];
            $grandTotals['netDue'] += $summary['dueToFarmer'];
            $grandTotals['paid'] += $summary['totalPaid'];
        }

        $export = (string)$req->getParam('export');
        if ($export === 'xlsx') {
            return $this->_exportMonthlySalesXlsx($preparedItems, array_values($farmSummaries), $grandTotals, $month, $year);
        }
        if ($export === 'csv') {
            return $this->_exportMonthlySalesCsv($preparedItems, array_values($farmSummaries), $grandTotals, $month, $year);
        }

        $groupedRows = [];
        foreach ($preparedItems as $item) {
            $fId = (int)$item['farmId'];
            if (!isset($groupedRows[$fId])) {
                $groupedRows[$fId] = [];
            }

            try {
                $dt = new \DateTime((string)($item['dateRaw'] ?? ''));
                $dateStr = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $dateStr = (string)($item['dateRaw'] ?? '');
            }

            $groupedRows[$fId][] = [
                'date' => $dateStr,
                'orderNumber' => (string)$item['orderNumber'],
                'craftOrderNum' => (string)$item['craftOrderNumber'],
                'farmName' => (string)$item['farmName'],
                'productSeller' => (string)$item['productSeller'],
                'itemName' => (string)$item['itemName'],
                'quantity' => $this->monthlySalesFormatQuantity((float)$item['quantity']),
                'totalSale' => number_format((float)$item['totalSale'], 2),
                'totalShipping' => number_format((float)$item['totalShipping'], 2),
                'totalDiscount' => number_format((float)($item['discount'] ?? 0.0), 2),
                'totalCreditFee' => number_format((float)$item['totalCreditFee'], 2),
                'totalRefunded' => number_format((float)$item['totalRefunded'], 2),
                'totalPaid' => number_format((float)$item['totalPaid'], 2),
                'commission' => number_format((float)$item['commission'], 2),
                'dueToFarmer' => number_format((float)$item['dueToFarmer'], 2),
                'status' => strtoupper((string)$item['orderStatus']),
            ];
        }

        $tableRows = [];
        foreach ($groupedRows as $fId => $items) {
            $tableRows[] = [
                'isGroupHeader' => true,
                'orderNumber' => $farmTitleMap[$fId] ?? ('Farm #' . $fId),
            ];
            foreach ($items as $item) {
                $tableRows[] = $item;
            }
            $summary = $farmSummaries[$fId] ?? null;
            $sub = [
                'sales' => (float)($summary['totalSale'] ?? 0.0),
                'shipping' => (float)($summary['totalShipping'] ?? 0.0),
                'discount' => (float)($summary['totalDiscount'] ?? 0.0),
                'creditFee' => (float)($summary['totalCreditFee'] ?? 0.0),
                'refunded' => (float)($summary['totalRefunded'] ?? 0.0),
                'paid' => (float)($summary['totalPaid'] ?? 0.0),
                'commission' => (float)($summary['commission'] ?? 0.0),
                'due' => (float)($summary['dueToFarmer'] ?? 0.0),
            ];
            $tableRows[] = [
                'isSubtotal' => true,
                'date' => '',
                'orderNumber' => 'Subtotal',
                'craftOrderNum' => '',
                'farmName' => '',
                'productSeller' => '',
                'itemName' => '',
                'quantity' => '',
                'totalSale' => number_format($sub['sales'], 2),
                'totalShipping' => number_format($sub['shipping'], 2),
                'totalDiscount' => number_format($sub['discount'], 2),
                'totalCreditFee' => number_format($sub['creditFee'], 2),
                'totalRefunded' => number_format($sub['refunded'], 2),
                'totalPaid' => number_format($sub['paid'], 2),
                'commission' => number_format($sub['commission'], 2),
                'dueToFarmer' => number_format($sub['due'], 2),
                'status' => '',
            ];
        }

        $tableHeaders = [
            ['handle' => 'date', 'label' => 'Date', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'orderNumber', 'label' => 'F2F Order #', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'craftOrderNum', 'label' => 'Craft Reference ID', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'farmName', 'label' => 'Farm', 'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'productSeller', 'label' => 'Seller', 'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'itemName', 'label' => 'Item', 'sortable' => false, 'width' => 'md:w-40'],
            ['handle' => 'quantity', 'label' => 'Qty', 'sortable' => false, 'width' => 'md:w-16'],
            ['handle' => 'totalSale', 'label' => 'Sale', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalShipping', 'label' => 'Shipping', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalDiscount', 'label' => 'Discount', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalCreditFee', 'label' => 'Credit Fee', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalRefunded', 'label' => 'Refunded', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalPaid', 'label' => 'Paid', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'commission', 'label' => 'Commission', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'dueToFarmer', 'label' => 'Due', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'status', 'label' => 'Status', 'sortable' => false, 'width' => 'md:w-24'],
        ];

        $invoiceTemplate = $pathInfo === 'adminv2/invoice-management'
            ? 'custom-fee/invoice-management'
            : '_vendor/invoice/index';

        return $this->renderTemplate($invoiceTemplate, [
            'invoiceSuperAdmin' => $isSuperAdmin,
            'canManageAdminSections' => $canManageAdminSections,
            '_table_headers' => $tableHeaders,
            '_table_rows' => $tableRows,
            'grandTotals' => $grandTotals,
            'farms' => $farmsForFilter,
            'month' => $month,
            'year' => $year,
            'monthName' => date('F', mktime(0, 0, 0, $month, 1, $year)),
        ]);
    }

    public function actionStatedashboard(): \yii\web\Response
    {
        $this->requireLogin();
        $this->requireInvoiceSuperAdmin();
        $canManageAdminSections = $this->canManageInvoiceAdminSections();

        $req = Craft::$app->getRequest();
        $db = Craft::$app->getDb();

        $month = (int)($req->getParam('month') ?: date('n'));
        $year = (int)($req->getParam('year') ?: date('Y'));
        $month = max(1, min(12, $month));
        $year = max(2000, min(2100, $year));

        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, static fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }

        $fromDate = sprintf('%04d-%02d-01', $year, $month);
        $toDate = date('Y-m-t', strtotime($fromDate));

        $where = ['and'];
        $where[] = ['>=', 'order_date', $fromDate];
        $where[] = ['<=', 'order_date', $toDate . ' 23:59:59'];
        if (!empty($statuses)) {
            $where[] = ['in', 'order_status', $statuses];
        }

        $rows = (new \craft\db\Query())
            ->from('{{%hc_wc_orderlists}}')
            ->select([
                'order_number',
                'order_status',
                'shipping_state_code',
                'billing_state_code',
                'item_cost',
                'quantity',
                'shipping_cost',
                'payment_fee_amount',
            ])
            ->where($where)
            ->all($db);

        $byState = [];
        $allOrders = [];

        foreach ($rows as $row) {
            $state = $this->normalizeAustralianStateName((string)($row['shipping_state_code'] ?? ''));
            if ($state === 'Unknown') {
                $state = $this->normalizeAustralianStateName((string)($row['billing_state_code'] ?? ''));
            }

            $qty = $this->monthlySalesToFloat($row['quantity'] ?? 0);
            if ($qty <= 0) {
                $qty = 1.0;
            }
            $unitSale = $this->monthlySalesToFloat($row['item_cost'] ?? 0);
            $lineSale = $qty > 0 ? ($unitSale * $qty) : $unitSale;
            $lineShipping = $this->monthlySalesToFloat($row['shipping_cost'] ?? 0);
            $lineCreditFee = $this->monthlySalesToFloat($row['payment_fee_amount'] ?? 0);

            if (!isset($byState[$state])) {
                $byState[$state] = [
                    'state' => $state,
                    'sales' => 0.0,
                    'shipping' => 0.0,
                    'creditFee' => 0.0,
                    'rows' => 0,
                    'orderMap' => [],
                ];
            }

            $orderNumber = trim((string)($row['order_number'] ?? ''));
            if ($orderNumber !== '') {
                $byState[$state]['orderMap'][$orderNumber] = true;
                $allOrders[$orderNumber] = true;
            }

            $byState[$state]['sales'] += $lineSale;
            $byState[$state]['shipping'] += $lineShipping;
            $byState[$state]['creditFee'] += $lineCreditFee;
            $byState[$state]['rows']++;
        }

        $stateRows = [];
        $grandTotals = [
            'sales' => 0.0,
            'shipping' => 0.0,
            'creditFee' => 0.0,
            'rows' => 0,
            'orders' => count($allOrders),
        ];

        foreach ($byState as $state => $data) {
            $orderCount = count($data['orderMap']);
            unset($data['orderMap']);
            $data['orders'] = $orderCount;
            $stateRows[] = $data;

            $grandTotals['sales'] += (float)$data['sales'];
            $grandTotals['shipping'] += (float)$data['shipping'];
            $grandTotals['creditFee'] += (float)$data['creditFee'];
            $grandTotals['rows'] += (int)$data['rows'];
        }

        usort($stateRows, static function (array $a, array $b): int {
            return $b['sales'] <=> $a['sales'];
        });

        $chartMax = 0.0;
        foreach ($stateRows as $row) {
            $chartMax = max($chartMax, (float)$row['sales']);
        }

        $statusOptions = [
            'Processing',
            'Pending Payment',
            'At Farm',
            'At Butcher',
            'Ready for Courier',
            'Ready for Customer Pickup',
            'Collected by Courier',
            'Out for Delivery',
            'Delayed',
            'Refunded',
            'Delivered',
            'Cancelled',
        ];

        return $this->renderTemplate('custom-fee/dashboard', [
            'month' => $month,
            'year' => $year,
            'monthName' => date('F', mktime(0, 0, 0, $month, 1, $year)),
            'statuses' => $statuses,
            'statusOptions' => $statusOptions,
            'stateRows' => $stateRows,
            'chartMax' => $chartMax,
            'grandTotals' => $grandTotals,
            'canManageAdminSections' => $canManageAdminSections,
        ]);
    }

    public function actionApitools(): \yii\web\Response
    {
        $this->requireLogin();
        $this->requireInvoiceSuperAdmin();
        $this->requireInvoiceAdminManager();

        $req = Craft::$app->getRequest();
        $db = Craft::$app->getDb();
        $f2fReferenceId = trim((string)$req->getParam('f2fReferenceId', ''));

        $searchPerformed = $f2fReferenceId !== '';
        $searchError = null;
        $commerceOrderData = null;
        $hcRows = [];
        $hcSummary = null;

        if ($searchPerformed) {
            $normalizedReference = trim((string)preg_replace('/^F2F[\s:#-]*/i', '', $f2fReferenceId));
            $searchCandidates = array_values(array_unique(array_filter([
                $f2fReferenceId,
                $normalizedReference,
                mb_strtolower($normalizedReference),
                mb_strtoupper($normalizedReference),
            ], static fn($value) => $value !== '')));

            $order = null;
            foreach ($searchCandidates as $candidate) {
                $order = CommerceOrder::find()->status(null)->reference($candidate)->one()
                    ?: CommerceOrder::find()->status(null)->shortNumber($candidate)->one()
                    ?: CommerceOrder::find()->status(null)->number($candidate)->one();
                if ($order) {
                    break;
                }
            }

            if (!$order) {
                foreach ($searchCandidates as $candidate) {
                    if (!ctype_digit($candidate)) {
                        continue;
                    }
                    $order = CommerceOrder::find()->status(null)->id((int)$candidate)->one();
                    if ($order) {
                        break;
                    }
                }
            }

            if (!$order) {
                $searchError = 'No Commerce order found for the provided F2F reference ID.';
            } else {
                $orderStatus = '';
                try {
                    $statusModel = $order->getOrderStatus();
                    if ($statusModel) {
                        $orderStatus = (string)($statusModel->name ?? $statusModel->handle ?? '');
                    }
                } catch (\Throwable $e) {
                    $orderStatus = '';
                }

                $commerceOrderData = [
                    'id' => (int)($order->id ?? 0),
                    'reference' => (string)($order->reference ?? ''),
                    'shortNumber' => (string)($order->shortNumber ?? ''),
                    'number' => (string)($order->number ?? ''),
                    'email' => (string)($order->email ?? ''),
                    'dateOrdered' => $order->dateOrdered ? $order->dateOrdered->format('Y-m-d H:i:s') : '',
                    'status' => $orderStatus,
                    'isCompleted' => (bool)($order->isCompleted ?? false),
                    'paidStatus' => (string)$order->getPaidStatus(),
                    'itemSubtotal' => (float)($order->itemSubtotal ?? 0),
                    'totalShippingCost' => (float)($order->totalShippingCost ?? 0),
                    'totalPrice' => (float)($order->totalPrice ?? 0),
                ];

                $orderIdAsInt = (int)$commerceOrderData['id'];
                $hcRows = (new \craft\db\Query())
                    ->from('{{%hc_wc_orderlists}}')
                    ->select([
                        'id',
                        'orderId',
                        'order_number',
                        'order_date',
                        'order_status',
                        'product_seller',
                        'item_name',
                        'quantity',
                        'item_cost',
                        'shipping_cost',
                        'discount_amount',
                        'payment_fee_amount',
                        'farm_id',
                        'vendor_id',
                    ])
                    ->where(new Expression('CAST([[orderId]] AS UNSIGNED) = :orderId', [':orderId' => $orderIdAsInt]))
                    ->orderBy(['id' => SORT_ASC])
                    ->limit(300)
                    ->all($db);

                $rowCount = count($hcRows);
                $orderNumbers = [];
                $itemTotal = 0.0;
                $shippingTotal = 0.0;
                $discountTotal = 0.0;
                $paymentFeeTotal = 0.0;

                foreach ($hcRows as $row) {
                    $orderNumber = trim((string)($row['order_number'] ?? ''));
                    if ($orderNumber !== '') {
                        $orderNumbers[$orderNumber] = true;
                    }
                    $itemTotal += $this->monthlySalesToFloat($row['item_cost'] ?? 0);
                    $shippingTotal += $this->monthlySalesToFloat($row['shipping_cost'] ?? 0);
                    $discountTotal += $this->monthlySalesToFloat($row['discount_amount'] ?? 0);
                    $paymentFeeTotal += $this->monthlySalesToFloat($row['payment_fee_amount'] ?? 0);
                }

                $hcSummary = [
                    'rowCount' => $rowCount,
                    'uniqueOrderNumbers' => count($orderNumbers),
                    'itemTotal' => $itemTotal,
                    'shippingTotal' => $shippingTotal,
                    'discountTotal' => $discountTotal,
                    'paymentFeeTotal' => $paymentFeeTotal,
                ];
            }
        }

        return $this->renderTemplate('custom-fee/api-tools', [
            'canManageAdminSections' => true,
            'f2fReferenceId' => $f2fReferenceId,
            'searchPerformed' => $searchPerformed,
            'searchError' => $searchError,
            'commerceOrderData' => $commerceOrderData,
            'hcSummary' => $hcSummary,
            'hcRows' => $hcRows,
        ]);
    }

    private function normalizeAustralianStateName(string $rawState): string
    {
        $rawState = trim($rawState);
        if ($rawState === '') {
            return 'Unknown';
        }

        $normalized = mb_strtoupper($rawState);
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        $key = preg_replace('/[^A-Z]/', '', $normalized ?? '');
        if ($key === '') {
            return 'Unknown';
        }

        $canonicalByKey = [
            'NEWSOUTHWALES' => 'New South Wales',
            'VICTORIA' => 'Victoria',
            'QUEENSLAND' => 'Queensland',
            'SOUTHAUSTRALIA' => 'South Australia',
            'WESTERNAUSTRALIA' => 'Western Australia',
            'TASMANIA' => 'Tasmania',
            'NORTHERNTERRITORY' => 'Northern Territory',
            'AUSTRALIANCAPITALTERRITORY' => 'Australian Capital Territory',
        ];

        $aliases = [
            'NSW' => 'NEWSOUTHWALES',
            'NWS' => 'NEWSOUTHWALES',
            'NEWSOUTHWALE' => 'NEWSOUTHWALES',
            'NEWSTHWALES' => 'NEWSOUTHWALES',
            'NEWSOUTWALES' => 'NEWSOUTHWALES',
            'STATEOFNEWSOUTHWALES' => 'NEWSOUTHWALES',

            'VIC' => 'VICTORIA',
            'VICT' => 'VICTORIA',
            'VICTORIAA' => 'VICTORIA',
            'VICTROIA' => 'VICTORIA',
            'STATEOFVICTORIA' => 'VICTORIA',

            'QLD' => 'QUEENSLAND',
            'QUEENSLNAD' => 'QUEENSLAND',
            'QUEENSLNAD' => 'QUEENSLAND',
            'QUEENSLANDD' => 'QUEENSLAND',
            'QUENSLAND' => 'QUEENSLAND',
            'STATEOFQUEENSLAND' => 'QUEENSLAND',

            'SA' => 'SOUTHAUSTRALIA',
            'SOUTHAUST' => 'SOUTHAUSTRALIA',
            'SOUTHAUSTRALIAA' => 'SOUTHAUSTRALIA',
            'STATEOFSOUTHAUSTRALIA' => 'SOUTHAUSTRALIA',

            'WA' => 'WESTERNAUSTRALIA',
            'WESTERNAUST' => 'WESTERNAUSTRALIA',
            'WESTERNAUSTRALIAA' => 'WESTERNAUSTRALIA',
            'WESTERNAUSTRILA' => 'WESTERNAUSTRALIA',
            'STATEOFWESTERNAUSTRALIA' => 'WESTERNAUSTRALIA',

            'TAS' => 'TASMANIA',
            'TASSIE' => 'TASMANIA',
            'STATEOFTASMANIA' => 'TASMANIA',

            'NT' => 'NORTHERNTERRITORY',
            'NTHNTERRITORY' => 'NORTHERNTERRITORY',
            'NORTHERNTERRITORYY' => 'NORTHERNTERRITORY',
            'STATEOFNORTHERNTERRITORY' => 'NORTHERNTERRITORY',

            'ACT' => 'AUSTRALIANCAPITALTERRITORY',
            'AUSTRALIANCAPITALTERRITORYY' => 'AUSTRALIANCAPITALTERRITORY',
            'AUSTRALIANCAPITOLTERRITORY' => 'AUSTRALIANCAPITALTERRITORY',
            'STATEOFAUSTRALIANCAPITALTERRITORY' => 'AUSTRALIANCAPITALTERRITORY',
        ];

        if (isset($canonicalByKey[$key])) {
            return $canonicalByKey[$key];
        }

        if (isset($aliases[$key])) {
            $canonicalKey = $aliases[$key];
            return $canonicalByKey[$canonicalKey] ?? 'Unknown';
        }

        // Fuzzy match to absorb mild typos but avoid false positives.
        $bestKey = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($canonicalByKey as $candidateKey => $_label) {
            $distance = levenshtein($key, $candidateKey);
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $bestKey = $candidateKey;
            }
        }

        if ($bestKey === null) {
            return 'Unknown';
        }

        $len = strlen($key);
        $maxDistance = $len <= 4 ? 1 : ($len <= 8 ? 2 : 3);
        if ($bestDistance <= $maxDistance) {
            return $canonicalByKey[$bestKey];
        }

        return 'Unknown';
    }

    public function actionCompleteorder(): \yii\web\Response
    {
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();

        $vendor_id = (int)$req->getParam('vendorId');
        if (empty($vendor_id) && isset($this->vendor)) {
            $vendor_id = (int)(!empty($this->vendor->wc_vendor_id) ? $this->vendor->wc_vendor_id : $this->vendor->id);
        }

        // Farms for dropdown (match monthly sales controller)
        $farms = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?: -1)
            ->status(null)
            ->select(['id', 'title'])
            ->orderBy('id ASC')
            ->all();

        $businessId = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?: -1)
            ->status(null)
            ->orderBy('title ASC')
            ->ids();

        $farmId = $req->getParam('farmId');
        $farmId = ($farmId === null || $farmId === '') ? null : (int)$farmId;

        // Validate farmId belongs to this vendor's farms
        if ($farmId && !in_array($farmId, $businessId)) {
            $farmId = null;
        }

        $from   = $req->getParam('from');
        $to     = $req->getParam('to');

        // Add status filter (Delivered or Refunded)
        $statusParam     = $req->getParam('status');
        $allowedStatuses = ['Delivered', 'Refunded'];
        $status          = (is_string($statusParam) && in_array($statusParam, $allowedStatuses, true)) ? $statusParam : null;

        // ✅ read page + perPage from GET/route/body
        $page    = max(1, (int)$req->getParam('page', 1));
        $perPage = (int)$req->getParam('perPage', 25);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        $value  = array_values($businessId);
        // Build WHERE clause
        $where = ['and'];
        $statusesForQuery = $status ? [$status] : ['Delivered', 'Refunded'];
        $where[] = ['in', 'o.order_status', $statusesForQuery];
        if ($farmId) {
            $where[] = ['o.farm_id' => $farmId];
        } elseif ($businessId) {
            $where[] = ['in', 'o.farm_id', $value];
        }
        if ($from) $where[] = ['>=', 'o.order_date', $from];
        if ($to)   $where[] = ['<=', 'o.order_date', $to];
        $where[] = ['!=', 'o.user_email', ''];
        $rows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
            ->select([
                'o.orderId',
                'o.order_number',
                'o.order_date',
                'o.order_status',
                'o.order_total_amount',
                'o.vendor_id',
                'o.farm_id',
                'p.percentage',
                'p.feeAmount',
            ])
            ->where($where)
            ->orderBy(['o.order_date' => SORT_DESC])
            ->offset($offset)
            ->limit($perPage)
            ->all($db);

        $totalCount = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->where($where)
            ->count('*', $db);

        $pageCount = (int)ceil(($totalCount ?: 0) / $perPage);

        $tableRows = [];
        $vendorCache = [];
        $farmRateCache = [];

        foreach ($rows as $r) {
            $orderTotal = (float)$r['order_total_amount'];
            $vendorId   = (int)$r['vendor_id'];

            // Cache vendor entry
            if (!isset($vendorCache[$vendorId])) {
                $vendorCache[$vendorId] = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();
                if (!$vendorCache[$vendorId]) {
                    $vendorCache[$vendorId] = \craft\elements\Entry::find()
                        ->section('vendors')
                        ->wc_vendor_id($vendorId)
                        ->status(null)
                        ->one();
                }
            }

            $vendor = $vendorCache[$vendorId];
            $farmRowId = (int)($r['farm_id'] ?? 0);

            $defaultPlatformCost = $this->resolveCommissionRateForFarm($farmRowId, $vendor, $farmRateCache);

            // Payment gateway fee
            $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
            $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;
            $pgFee = $storedFee > 0
                ? $storedFee
                : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

            // Platform fee
            $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0));

            // ✅ Due to farmer = orderTotal − platformFee − paymentGatewayFee
            $due = $orderTotal - $platformFee - $pgFee;

            try {
                $dt = new \DateTime($r['order_date'] ?? 'now');
                $completedDate = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $completedDate = (string)$r['order_date'];
            }

            $tableRows[] = [
                'orderNumber'        => (string)$r['order_number'],
                'completedDate'      => $completedDate,
                'status'             => strtoupper((string)$r['order_status']),
                'orderTotal'         => number_format($orderTotal, 2),
                'paymentGatewayFee'  => number_format($pgFee, 2),
                'platformFee'        => number_format($platformFee, 2),
                'dueToFarmer'        => number_format($due, 2),
            ];
        }

        $tableHeaders = [
            ['handle' => 'orderNumber',       'label' => 'Order Number',        'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'completedDate',     'label' => 'Completed Date',      'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'status',            'label' => 'Status',              'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'orderTotal',        'label' => 'Order Total',         'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'paymentGatewayFee', 'label' => 'Payment Gateway Fee', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'platformFee',       'label' => 'Platform Fee',        'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'dueToFarmer',       'label' => 'Due To Farmer',       'sortable' => false, 'width' => 'md:w-24'],
        ];

          return $this->renderTemplate('_vendor/orders/_complete_order.twig', [
            '_table_headers' => $tableHeaders,
            '_table_rows'    => $tableRows,
            'sortBy'         => 'desc',
            'orderBy'        => 'completedDate',
          
            'farmId'           => $farmId,
            'vendorId'         => $vendor_id,
            'currentPage'      => $page,
            'perPage'          => $perPage,
            'totalCount'       => (int)$totalCount,
            'pageCount'        => $pageCount,
            'status'           => $status,
        ]);
    }

    // public function actionSummarytotals(): \yii\web\Response
    // {
    //     $req = Craft::$app->getRequest();
    //     $db  = Craft::$app->getDb();

    //     $vendor_id = $req->getParam('vendorId');

    //     $farms = \craft\elements\Entry::find()
    //         ->section('businesses')
    //         ->vendorId($vendor_id ?? -1)
    //         ->status(null)
    //         ->select(['id', 'title'])
    //         ->orderBy('id ASC')
    //         ->all();

    //     $businessId = \craft\elements\Entry::find()
    //         ->section('businesses')
    //         ->vendorId($vendor_id ?? -1)
    //         ->status(null)
    //         ->orderBy('title ASC')
    //         ->ids();

    //     $farmId = (int)$req->getParam('farmId');
    //     $from   = $req->getParam('from');
    //     $to     = $req->getParam('to');

    //     // Status filter (Delivered / Refunded)
    //     $statusParam     = $req->getParam('status');
    //     $allowedStatuses = ['Delivered', 'Refunded'];
    //     $status          = (is_string($statusParam) && in_array($statusParam, $allowedStatuses, true))
    //         ? $statusParam
    //         : null;

    //     // Pagination
    //     $page    = max(1, (int)$req->getParam('page', 1));
    //     $perPage = (int)$req->getParam('perPage', 25);
    //     $perPage = max(1, min(100, $perPage));
    //     $offset  = ($page - 1) * $perPage;

    //     $value  = array_values($businessId);

    //     // WHERE clause
    //     $where = ['and'];
    //     $statusesForQuery = $status ? [$status] : ['Delivered', 'Refunded'];
    //     $where[] = ['in', 'o.order_status', $statusesForQuery];

    //     if ($businessId && !$farmId) {
    //         $where[] = ['in', 'o.farm_id', $value];
    //     } else {
    //         if ($farmId) {
    //             $where = ['and', $where, ['o.farm_id' => $farmId]];
    //         }
    //     }

    //     if ($from) {
    //         $where = ['and', $where, ['>=', 'o.order_date', $from]];
    //     }
    //     if ($to) {
    //         $where = ['and', $where, ['<=', 'o.order_date', $to]];
    //     }

    //     // Paged rows
    //     $rows = (new \craft\db\Query())
    //         ->from(['o' => '{{%hc_wc_orderlists}}'])
    //         ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
    //         ->select([
    //             'o.orderId',
    //             'o.order_number',
    //             'o.order_date',
    //             'o.order_status',
    //             'o.order_total_amount',
    //             'o.vendor_id',
    //             'p.percentage',
    //             'p.feeAmount',
    //         ])
    //         ->where($where)
    //         ->orderBy(['o.order_date' => SORT_DESC])
    //         ->offset($offset)
    //         ->limit($perPage)
    //         ->all($db);

    //     // Total count (for pagination)
    //     $totalCount = (new \craft\db\Query())
    //         ->from(['o' => '{{%hc_wc_orderlists}}'])
    //         ->where($where)
    //         ->count('*', $db);

    //     $pageCount = (int)ceil(($totalCount ?: 0) / $perPage);

    //     // Totals over *all* filtered rows (NOT paginated)
    //     $tableRows   = [];
    //     $vendorCache = [];
    //     $sumOrder    = 0.0;
    //     $sumPG       = 0.0;
    //     $sumPlatform = 0.0;
    //     $sumDue      = 0.0;

    //     $allRows = (new \craft\db\Query())
    //         ->from(['o' => '{{%hc_wc_orderlists}}'])
    //         ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
    //         ->select([
    //             'o.orderId',
    //             'o.order_number',
    //             'o.order_date',
    //             'o.order_status',
    //             'o.order_total_amount',
    //             'o.vendor_id',
    //             'p.percentage',
    //             'p.feeAmount',
    //         ])
    //         ->where($where)
    //         ->orderBy(['o.order_date' => SORT_DESC])
    //         ->all($db);

    //     foreach ($allRows as $r) {
    //         $orderTotal = (float)$r['order_total_amount'];
    //         $vendorId   = (int)$r['vendor_id'];

    //         if (!isset($vendorCache[$vendorId])) {
    //             $vendorCache[$vendorId] = \craft\elements\Entry::find()
    //                 ->section('vendors')
    //                 ->id($vendorId)
    //                 ->status(null)
    //                 ->one();
    //         }

    //         $vendor = $vendorCache[$vendorId];

    //         $defaultPlatformCost = $vendor && $vendor->defaultPlatformCost
    //             ? (float)$vendor->defaultPlatformCost
    //             : 6.0;

    //         $platformFeePerTransaction = $vendor && $vendor->platformFeePerTransaction
    //             ? (float)$vendor->platformFeePerTransaction
    //             : 0.0;

    //         $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
    //         $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;

    //         $pgFee = $storedFee > 0
    //             ? $storedFee
    //             : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

    //         $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0)) + $platformFeePerTransaction;

    //         $due = $orderTotal - $platformFee - $pgFee;

    //         $sumOrder    += $orderTotal;
    //         $sumPG       += $pgFee;
    //         $sumPlatform += $platformFee;
    //         $sumDue      += $due;
    //     }

    //     // Build table rows for current page
    //     foreach ($rows as $r) {
    //         $orderTotal = (float)$r['order_total_amount'];
    //         $vendorId   = (int)$r['vendor_id'];

    //         if (!isset($vendorCache[$vendorId])) {
    //             $vendorCache[$vendorId] = \craft\elements\Entry::find()
    //                 ->section('vendors')
    //                 ->id($vendorId)
    //                 ->status(null)
    //                 ->one();
    //         }

    //         $vendor = $vendorCache[$vendorId];

    //         $defaultPlatformCost = $vendor && $vendor->defaultPlatformCost
    //             ? (float)$vendor->defaultPlatformCost
    //             : 6.0;

    //         $platformFeePerTransaction = $vendor && $vendor->platformFeePerTransaction
    //             ? (float)$vendor->platformFeePerTransaction
    //             : 0.0;

    //         $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
    //         $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;

    //         $pgFee = $storedFee > 0
    //             ? $storedFee
    //             : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

    //         $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0)) + $platformFeePerTransaction;

    //         $due = $orderTotal - $platformFee - $pgFee;

    //         try {
    //             $dt = new \DateTime($r['order_date'] ?? 'now');
    //             $completedDate = $dt->format('d/m/Y');
    //         } catch (\Throwable $e) {
    //             $completedDate = (string)$r['order_date'];
    //         }

    //         $tableRows[] = [
    //             'orderNumber'        => (string)$r['order_number'],
    //             'completedDate'      => $completedDate,
    //             'status'             => strtoupper((string)$r['order_status']),
    //             'orderTotal'         => number_format($orderTotal, 2),
    //             'paymentGatewayFee'  => number_format($pgFee, 2),
    //             'platformFee'        => number_format($platformFee, 2),
    //             'dueToFarmer'        => number_format($due, 2),
    //         ];
    //     }

    //     $tableHeaders = [
    //         ['handle' => 'completedDate',     'label' => 'Date',      'sortable' => false, 'width' => 'md:w-32'],
    //         ['handle' => 'orderTotal',        'label' => 'Order Total',         'sortable' => false, 'width' => 'md:w-24'],
    //         ['handle' => 'paymentGatewayFee', 'label' => 'Payment Gateway Fee', 'sortable' => false, 'width' => 'md:w-24'],
    //         ['handle' => 'platformFee',       'label' => 'Platform Fee',        'sortable' => false, 'width' => 'md:w-24'],
    //         ['handle' => 'dueToFarmer',       'label' => 'Due To Farmer',       'sortable' => false, 'width' => 'md:w-24'],
    //     ];

    //     return $this->renderTemplate('_vendor/orders/_summary_totals.twig', [
    //         '_table_headers'      => $tableHeaders,
    //         '_table_rows'         => $tableRows,
    //         'sortBy'              => 'desc',
    //         'orderBy'             => 'completedDate',
    //         'farms'               => $farms,
    //         'farmId'              => $farmId,
    //         'vendorId'            => $req->getParam('vendorId'),
    //         'currentPage'         => $page,
    //         'perPage'             => $perPage,
    //         'totalCount'          => (int)$totalCount,
    //         'pageCount'           => $pageCount,
    //         'status'              => $status,
    //         'totalOrderSum'       => number_format($sumOrder, 2),
    //         'totalPGFeeSum'       => number_format($sumPG, 2),
    //         'totalPlatformSum'    => number_format($sumPlatform, 2),
    //         'totalDueSum'         => number_format($sumDue, 2),
    //     ]);
    // }

     public function actionSummarytotals(): \yii\web\Response
    {
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();

        $vendor_id = $req->getParam('vendorId');

        $farms = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?? -1)
            ->status(null)
            ->select(['id', 'title'])
            ->orderBy('id ASC')
            ->all();

        $businessId = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?? -1)
            ->status(null)
            ->orderBy('title ASC')
            ->ids();

        $farmId = (int)$req->getParam('farmId');
        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }
        $from   = $req->getParam('from');
        $to     = $req->getParam('to');
        if (!$from || !$to) {
            $now = new \DateTime('now');
            $from = $from ?: (clone $now)->modify('first day of this month')->format('Y-m-d');
            $to   = $to   ?: (clone $now)->modify('last day of this month')->format('Y-m-d');
        }

        // Status filter (Delivered / Refunded)
        $statusParam     = $req->getParam('status');
        $allowedStatuses = ['Delivered', 'Refunded'];
        $status          = (is_string($statusParam) && in_array($statusParam, $allowedStatuses, true))
            ? $statusParam
            : null;

        // Pagination
        $page    = max(1, (int)$req->getParam('page', 1));
        $perPage = (int)$req->getParam('perPage', 25);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        $value  = array_values($businessId);

        // WHERE clause
        $where = ['and'];
        $statusesForQuery = $status ? [$status] : ['Delivered', 'Refunded'];
        $where[] = ['in', 'o.order_status', $statusesForQuery];

        if ($businessId && !$farmId) {
            $where[] = ['in', 'o.farm_id', $value];
        } else {
            if ($farmId) {
                $where = ['and', $where, ['o.farm_id' => $farmId]];
            }
        }

        if ($from) {
            $where = ['and', $where, ['>=', 'o.order_date', $from]];
        }
        if ($to) {
            $where = ['and', $where, ['<=', 'o.order_date', $to]];
        }
        $where[] = ['!=', 'o.user_email', ''];
        // Paged rows
        $rows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
            ->select([
                'o.orderId',
                'o.order_number',
                'o.order_date',
                'o.order_status',
                'o.order_total_amount',
                'o.vendor_id',
                'o.farm_id',
                'p.percentage',
                'p.feeAmount',
            ])
            ->where($where)
            ->orderBy(['o.order_date' => SORT_DESC])
            ->offset($offset)
            ->limit($perPage)
            ->all($db);

        // Total count (for pagination)
        $totalCount = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->where($where)
            ->count('*', $db);

        $pageCount = (int)ceil(($totalCount ?: 0) / $perPage);

        // Totals over *all* filtered rows (NOT paginated)
        $tableRows   = [];
        $vendorCache = [];
        $sumOrder    = 0.0;
        $sumPG       = 0.0;
        $sumPlatform = 0.0;
        $sumDue      = 0.0;
        $farmRateCache = [];

        $allRows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
            ->select([
                'o.orderId',
                'o.order_number',
                'o.order_date',
                'o.order_status',
                'o.order_total_amount',
                'o.vendor_id',
                'o.farm_id',
                'p.percentage',
                'p.feeAmount',
            ])
            ->where($where)
            ->orderBy(['o.order_date' => SORT_DESC])
            ->all($db);

        foreach ($allRows as $r) {
            $orderTotal = (float)$r['order_total_amount'];
            $vendorId   = (int)$r['vendor_id'];

            if (!isset($vendorCache[$vendorId])) {
                $vendorCache[$vendorId] = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();
                if (!$vendorCache[$vendorId]) {
                    $vendorCache[$vendorId] = \craft\elements\Entry::find()
                        ->section('vendors')
                        ->wc_vendor_id($vendorId)
                        ->status(null)
                        ->one();
                }
            }

            $vendor = $vendorCache[$vendorId];
            $farmRowId = (int)($r['farm_id'] ?? 0);
            $defaultPlatformCost = $this->resolveCommissionRateForFarm($farmRowId, $vendor, $farmRateCache);

            $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
            $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;

            $pgFee = $storedFee > 0
                ? $storedFee
                : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

            $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0));

            $due = $orderTotal - $platformFee - $pgFee;

            $sumOrder    += $orderTotal;
            $sumPG       += $pgFee;
            $sumPlatform += $platformFee;
            $sumDue      += $due;
        }

        // Paid to Farmer sum for date range and farm(s)
        $paidQuery = (new \craft\db\Query())
            ->from(['pd' => '{{%payment_details}}'])
            ->select(['sum' => 'COALESCE(SUM(pd.amount),0)']);
        if ($farmId) {
            $paidQuery->where(['pd.farm_id' => $farmId]);
        } elseif ($businessId) {
            $paidQuery->where(['in', 'pd.farm_id', $value]);
        }
        if ($from) { $paidQuery->andWhere(['>=', 'pd.date', $from]); }
        if ($to)   { $paidQuery->andWhere(['<=', 'pd.date', $to]); }
        $paidToFarmerSum = (float)($paidQuery->scalar($db) ?: 0.0);

        // Build table rows for current page
        foreach ($rows as $r) {
            $orderTotal = (float)$r['order_total_amount'];
            $vendorId   = (int)$r['vendor_id'];

            if (!isset($vendorCache[$vendorId])) {
                $vendorCache[$vendorId] = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();
                if (!$vendorCache[$vendorId]) {
                    $vendorCache[$vendorId] = \craft\elements\Entry::find()
                        ->section('vendors')
                        ->wc_vendor_id($vendorId)
                        ->status(null)
                        ->one();
                }
            }

            $vendor = $vendorCache[$vendorId];
            $farmRowId = (int)($r['farm_id'] ?? 0);
            $defaultPlatformCost = $this->resolveCommissionRateForFarm($farmRowId, $vendor, $farmRateCache);

            $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
            $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;

            $pgFee = $storedFee > 0
                ? $storedFee
                : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

            $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0));

            $due = $orderTotal - $platformFee - $pgFee;

            try {
                $dt = new \DateTime($r['order_date'] ?? 'now');
                $completedDate = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $completedDate = (string)$r['order_date'];
            }

            $tableRows[] = [
                'orderNumber'        => (string)$r['order_number'],
                'completedDate'      => $completedDate,
                'status'             => strtoupper((string)$r['order_status']),
                'orderTotal'         => number_format($orderTotal, 2),
                'paymentGatewayFee'  => number_format($pgFee, 2),
                'platformFee'        => number_format($platformFee, 2),
                'dueToFarmer'        => number_format($due, 2),
                'paidToFarmer'       => '',
                'balance'            => number_format($due - $paidToFarmerSum, 2),
            ];
        }

        $tableHeaders = [
            ['handle' => 'completedDate',     'label' => 'Date',                  'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'orderTotal',        'label' => 'Order Total',           'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'paymentGatewayFee', 'label' => 'Payment Gateway Fee',   'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'platformFee',       'label' => 'Platform Fee',          'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'dueToFarmer',       'label' => 'Due To Farmer',         'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'paidToFarmer',      'label' => 'Paid to Farmer',        'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'balance',           'label' => 'Balance',               'sortable' => false, 'width' => 'md:w-24'],
        ];

        return $this->renderTemplate('_vendor/orders/_summary_totals.twig', [
            '_table_headers'      => $tableHeaders,
            '_table_rows'         => $tableRows,
            'sortBy'              => 'desc',
            'orderBy'             => 'completedDate',
            'farms'               => $farms,
            'farmId'              => $farmId,
            'vendorId'            => $req->getParam('vendorId'),
            'currentPage'         => $page,
            'perPage'             => $perPage,
            'totalCount'          => (int)$totalCount,
            'pageCount'           => $pageCount,
            'status'              => $status,
            'totalOrderSum'       => number_format($sumOrder, 2),
            'totalPGFeeSum'       => number_format($sumPG, 2),
            'totalPlatformSum'    => number_format($sumPlatform, 2),
            'totalDueSum'         => number_format($sumDue, 2),
            'paidToFarmerSum'     => number_format($paidToFarmerSum, 2),
            'balanceSum'          => number_format(max(0.0, $sumDue - $paidToFarmerSum), 2),
        ]);
    }
    
    public function actionPaymentschedules(): \yii\web\Response
    {
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();

        $vendor_id = $req->getParam('vendorId');

        // Farms (businesses) for filter dropdown
        $farms = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?? -1)
            ->status(null)
            ->select(['id', 'title'])
            ->orderBy('id ASC')
            ->all();

        $businessId = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?? -1)
            ->status(null)
            ->orderBy('title ASC')
            ->ids();

        $farmId = (int)$req->getParam('farmId');
        $from   = $req->getParam('from');
        $to     = $req->getParam('to');

        // Status filter (Delivered or Refunded)
        $statusParam     = $req->getParam('status');
        $allowedStatuses = ['Delivered', 'Refunded'];
        $status          = (is_string($statusParam) && in_array($statusParam, $allowedStatuses, true))
            ? $statusParam
            : null;

        // Pagination (now applied on weeks, not individual orders)
        $page    = max(1, (int)$req->getParam('page', 1));
        $perPage = (int)$req->getParam('perPage', 25);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        $value  = array_values($businessId);

        // Build WHERE clause
        $where = ['and'];
        $statusesForQuery = $status ? [$status] : ['Delivered', 'Refunded'];
        $where[] = ['in', 'o.order_status', $statusesForQuery];

        if ($businessId && !$farmId) {
            $where[] = ['in', 'o.farm_id', $value];
        } else {
            if ($farmId) {
                $where = ['and', $where, ['o.farm_id' => $farmId]];
            }
        }

        if ($from) {
            $where = ['and', $where, ['>=', 'o.order_date', $from]];
        }
        if ($to) {
            $where = ['and', $where, ['<=', 'o.order_date', $to]];
        }
        $where[] = ['!=', 'o.user_email', ''];

        // We need ALL rows to aggregate by week, so NO offset/limit here
        $rows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->leftJoin('{{%payment_fee_transactions}} p', 'p.orderId = o.orderId')
            ->select([
                'o.orderId',
                'o.order_number',
                'o.order_date',
                'o.order_status',
                'o.order_total_amount',
                'o.vendor_id',
                'o.farm_id',
                'p.percentage',
                'p.feeAmount',
            ])
            ->where($where)
            ->orderBy(['o.order_date' => SORT_DESC])
            ->all($db);

        $vendorCache = [];
        $farmRateCache = [];
        $weeks = [];

        foreach ($rows as $r) {
            $orderTotal = (float)$r['order_total_amount'];
            $vendorId   = (int)$r['vendor_id'];

            // Cache vendor entry
            if (!isset($vendorCache[$vendorId])) {
                $vendorCache[$vendorId] = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();
                if (!$vendorCache[$vendorId]) {
                    $vendorCache[$vendorId] = \craft\elements\Entry::find()
                        ->section('vendors')
                        ->wc_vendor_id($vendorId)
                        ->status(null)
                        ->one();
                }
            }

            $vendor = $vendorCache[$vendorId];
            $farmRowId = (int)($r['farm_id'] ?? 0);
            $defaultPlatformCost = $this->resolveCommissionRateForFarm($farmRowId, $vendor, $farmRateCache);

            // Payment gateway fee
            $percent   = isset($r['percentage']) ? (float)$r['percentage'] : 0.0;
            $storedFee = isset($r['feeAmount']) ? (float)$r['feeAmount'] : 0.0;

            $pgFee = $storedFee > 0
                ? $storedFee
                : ($percent > 0 ? ($orderTotal * ($percent / 100.0)) : 0.0);

            // Platform fee
            $platformFee = ($orderTotal * ($defaultPlatformCost / 100.0));

            // Due to farmer
            $due = $orderTotal - $platformFee - $pgFee;

            // ---------- WEEK GROUPING ----------
            try {
                $dt = new \DateTime($r['order_date'] ?? 'now');
            } catch (\Throwable $e) {
                // invalid date → skip
                continue;
            }

            /**
             * Define week boundaries.
             * This uses Monday–Sunday weeks.
             * If you want a different start day, change 'monday this week'.
             */
            $weekStart = (clone $dt)->modify('monday this week')->setTime(0, 0, 0);
            $weekEnd   = (clone $weekStart)->modify('+6 days')->setTime(23, 59, 59);

            // Use weekStart date as key
            $weekKey = $weekStart->format('Y-m-d');

            if (!isset($weeks[$weekKey])) {
                $weeks[$weekKey] = [
                    'weekStart'         => $weekStart,
                    'weekEnd'           => $weekEnd,
                    'orderTotal'        => 0.0,
                    'totalRefunds'      => 0.0,
                    'paymentGatewayFee' => 0.0,
                    'platformFee'       => 0.0,
                    'totalDue'          => 0.0,
                    'orderIds'          => [],
                ];
            }

            // Sum amounts into that week
            $weeks[$weekKey]['orderTotal']        += $orderTotal;
            $weeks[$weekKey]['paymentGatewayFee'] += $pgFee;
            $weeks[$weekKey]['platformFee']       += $platformFee;
            $weeks[$weekKey]['totalDue']          += $due;
            if (strtolower($r['order_status']) === 'refunded') {
                $weeks[$weekKey]['totalRefunds'] += $orderTotal;
            }
            $weeks[$weekKey]['orderIds'][] = (int)$r['orderId'];
        }

        // If no rows, render empty table
        if (empty($weeks)) {
            $tableHeaders = [
                ['handle' => 'weekRange',            'label' => 'Week',                    'sortable' => false, 'width' => 'md:w-40'],
                ['handle' => 'paymentDateEstimated', 'label' => 'Payment Date estimated',  'sortable' => false, 'width' => 'md:w-40'],
                ['handle' => 'orderTotal',           'label' => 'Order Total',             'sortable' => false, 'width' => 'md:w-24'],
                ['handle' => 'paymentGatewayFee',    'label' => 'Payment Gateway Fee',     'sortable' => false, 'width' => 'md:w-24'],
                ['handle' => 'platformFee',          'label' => 'Platform Fee',            'sortable' => false, 'width' => 'md:w-24'],
                ['handle' => 'totalDue',          'label' => 'Due To Farmer',           'sortable' => false, 'width' => 'md:w-24'],
            ];

            return $this->renderTemplate('_vendor/orders/_payment_schedules.twig', [
                '_table_headers' => $tableHeaders,
                '_table_rows'    => [],
                'sortBy'         => 'desc',
                'orderBy'        => 'serial',
                'farms'          => $farms,
                'farmId'         => $farmId,
                'vendorId'       => $req->getParam('vendorId'),
                'currentPage'    => $page,
                'perPage'        => $perPage,
                'totalCount'     => 0,
                'pageCount'      => 0,
                'status'         => $status,
            ]);
        }

        // Sort weeks by start date DESC (latest week first)
        usort($weeks, function ($a, $b) {
            /** @var \DateTime $aStart */
            /** @var \DateTime $bStart */
            $aStart = $a['weekStart'];
            $bStart = $b['weekStart'];
            return $bStart->getTimestamp() <=> $aStart->getTimestamp();
        });

        $totalWeeks = count($weeks);
        $pageCount  = (int)ceil($totalWeeks / $perPage);

        // Build running totals map (cumulative due minus payments up to week end)
        $weeksAsc = $weeks;
        usort($weeksAsc, function ($a, $b) {
            return $a['weekStart']->getTimestamp() <=> $b['weekStart']->getTimestamp();
        });
        $runningTotals = [];
        $cumulativeDue = 0.0;
        foreach ($weeksAsc as $w) {
            $cumulativeDue += (float)$w['totalDue'];
            $paymentsQ = (new \craft\db\Query())
                ->from(['pd' => '{{%payment_details}}'])
                ->leftJoin(['p' => '{{%payments}}'], 'p.id = pd.payment_id')
                ->where(['<=', 'pd.date', $w['weekEnd']->format('Y-m-d')]);
            if ($farmId) {
                $paymentsQ->andWhere(['pd.farm_id' => $farmId]);
            } elseif (!empty($value)) {
                $paymentsQ->andWhere(['in', 'pd.farm_id', $value]);
            }
            $paidToDate = (float)($paymentsQ->sum('pd.amount') ?? 0.0);
            $runningTotals[$w['weekStart']->format('Y-m-d')] = $cumulativeDue - $paidToDate;
        }

        if (strtolower((string)$req->getParam('export')) === 'csv') {
            $fp = fopen('php://temp', 'w+');
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, ['S/N', 'Week', 'Payment Date estimated', 'Total Sales', 'Total Refunds', 'Total CC fees', 'Total Platform fees', 'Payment (By F2F)', 'Due To Farmer']);
            $serialCsv = $totalWeeks;
            foreach ($weeks as $week) {
                $weekStart = $week['weekStart'];
                $weekEnd   = $week['weekEnd'];
                $weekRange = $weekStart->format('d/m/Y') . ' - ' . $weekEnd->format('d/m/Y');
                $paymentStart = (clone $weekEnd)->modify('+1 day');
                $paymentEnd   = (clone $weekEnd)->modify('+7 days');
                $paymentRange = $paymentStart->format('d/m/Y') . ' - ' . $paymentEnd->format('d/m/Y');

                $orderIds = $week['orderIds'] ?? [];
                $paidByF2F = 0.0;

                if (!empty($weekRange)) {
                    $q = (new \craft\db\Query())
                        ->from(['pd' => '{{%payment_details}}'])
                        ->leftJoin(['p' => '{{%payments}}'], 'p.id = pd.payment_id')
                        // ->where(['in', 'pd.order_id', $orderIds]);
                        ->where(['p.completed_week_end_date' => $weekRange]);
                    if ($farmId) {
                        $q->andWhere(['pd.farm_id' => $farmId]);
                    }
                    $paidByF2F = (float)($q->sum('pd.amount') ?? 0.0);
                }

                fputcsv($fp, [
                    $serialCsv--,
                    $weekRange,
                    $paymentRange,
                    number_format($week['orderTotal'], 2, '.', ''),
                    number_format($week['totalRefunds'], 2, '.', ''),
                    number_format($week['paymentGatewayFee'], 2, '.', ''),
                    number_format($week['platformFee'], 2, '.', ''),
                    number_format($paidByF2F, 2, '.', ''),
                    number_format($week['totalDue'], 2, '.', ''),
                ]);
            }
            rewind($fp);
            $csv = stream_get_contents($fp);
            fclose($fp);
            $filename = 'payment-schedules-' . date('Y-m-d-His') . '.csv';
            return Craft::$app->getResponse()->sendContentAsFile($csv, $filename, [
                'mimeType' => 'text/csv; charset=UTF-8',
            ]);
        }

        $pagedWeeks = array_slice($weeks, $offset, $perPage);

        $tableRows = [];
        $serial = $totalWeeks - $offset;
        foreach ($pagedWeeks as $week) {
            /** @var \DateTime $weekStart */
            /** @var \DateTime $weekEnd */
            $weekStart = $week['weekStart'];
            $weekEnd   = $week['weekEnd'];

            // Completed week range
            $weekRange = $weekStart->format('d/m/Y') . ' - ' . $weekEnd->format('d/m/Y');

            // Payment Date estimated: NEXT WEEK (1–7 days after week end)
            $paymentStart = (clone $weekEnd)->modify('+1 day');
            $paymentEnd   = (clone $weekEnd)->modify('+7 days');

            // If instead you want 7–14 days after, use:
            // $paymentStart = (clone $weekEnd)->modify('+7 days');
            // $paymentEnd   = (clone $weekEnd)->modify('+14 days');

            $paymentRange = $paymentStart->format('d/m/Y') . ' - ' . $paymentEnd->format('d/m/Y');

            $orderIds = $week['orderIds'] ?? [];
            $paidByF2F = 0.0;
            if (!empty($weekRange)) {
                $q = (new \craft\db\Query())
                    ->from(['pd' => '{{%payment_details}}'])
                    ->leftJoin(['p' => '{{%payments}}'], 'p.id = pd.payment_id')
                    ->where(['p.completed_week_end_date' => $weekRange]);;
                // ->where(['in', 'pd.order_id', $orderIds]);
                if ($farmId) {
                    $q->andWhere(['pd.farm_id' => $farmId]);
                }
                $paidByF2F = (float)($q->sum('pd.amount') ?? 0.0);
            }

            $netDueCalc = $week['orderTotal'] - $week['totalRefunds'] - $week['paymentGatewayFee'] - $week['platformFee'];

            $tableRows[] = [
                'serial'               => $serial--,
                'serialSort'           => sprintf('%09d', $serial + 1),
                'weekRange'            => $weekRange,
                'paymentDateEstimated' => $paymentRange,
                'orderTotal'           => number_format($week['orderTotal'], 2),
                'totalRefunds'         => number_format($week['totalRefunds'], 2),
                'paymentGatewayFee'    => number_format($week['paymentGatewayFee'], 2),
                'platformFee'          => number_format($week['platformFee'], 2),
                'totalDue'             => number_format(
                    $week['orderTotal']
                        - $week['totalRefunds']
                        - $week['paymentGatewayFee']
                        - $week['platformFee'],
                    2
                ),
                'paidByF2F'            => number_format($paidByF2F, 2),
                'running_Total'        => number_format($week['totalDue'] - $paidByF2F, 2),
                'actions'              => (function () use ($req, $weekStart, $weekEnd, $orderIds, $farmId, $netDueCalc, $paidByF2F) {
                    $primaryOrderId = $orderIds[0] ?? 0;
                    $csrfName  = Craft::$app->getConfig()->getGeneral()->csrfTokenName;
                    $csrfToken = $req->getCsrfToken();
                    $saveUrl   = \craft\helpers\UrlHelper::actionUrl('hacmod/orders/save-week-payment');
                    $modalId   = 'weekPaymentModal-' . $weekEnd->format('Ymd');
                    $viewUrl   = \craft\helpers\UrlHelper::actionUrl('hacmod/orders/week-payments', [
                        'vendorId' => $req->getParam('vendorId'),
                        'farmId'   => $farmId,
                        'weekStart' => $weekStart->format('Y-m-d'),
                        'weekEnd'  => $weekEnd->format('Y-m-d'),
                    ]);
                    if (!$farmId) {
                        return '<span class="text-slate-400">Select a farm to add payment</span>';
                    }
                    return '<div class="flex gap-2 items-center">'
                        .   '<a href="' . $viewUrl . '" class="px-2 py-1 text-xs text-white bg-blue-600 rounded">View Payments</a>'
                        .   '<button type="button" class="px-2 py-1 text-xs text-white bg-green-600 rounded" onclick="open_modal(\'' . $modalId . '\')">Add Payment</button>'
                        . '</div>'
                        . '<div id="' . $modalId . '" x-cloak x-data="modal" x-bind:class="is_open ? \'\' : \'hidden\'" class="flex overflow-hidden fixed top-0 right-0 left-0 justify-center items-center w-full h-full max-h-full bg-gray-900 bg-opacity-50 modal md:inset-0">'
                        .   '<div class="overflow-hidden relative w-full max-w-lg max-h-full bg-white rounded-lg shadow">'
                        .     '<form method="post" action="' . $saveUrl . '" class="p-4 space-y-3">'
                        .       '<input type="hidden" name="' . $csrfName . '" value="' . $csrfToken . '">'
                        // .       '<input type="hidden" name="completed_week_end_date" value="'.$weekEnd->format('Y-m-d').'">'
                        // .       '<input type="hidden" name="completed_week_end_date" value="'.$weekEnd->format('Y-m-d').'">'
                        .       '<input type="hidden" name="completed_week_end_date" value="' . $weekStart->format('d/m/Y') . ' - ' . $weekEnd->format('d/m/Y') . '">'
                        // .       '<input type="hidden" name="order_id" value="'.$primaryOrderId.'">'
                        .       '<input type="hidden" name="farm_id" value="' . $farmId . '">'
                        .       '<label class="block text-xs">Date</label><input type="date" name="date" class="px-2 py-1 w-full rounded border">'
                        .       '<label class="block text-xs">Amount</label><input type="number" step="0.01" min="0" max="' . number_format(max(0.0, $netDueCalc - $paidByF2F), 2, '.', '') . '" name="amount" class="px-2 py-1 w-full rounded border">'
                        .       '<label class="block text-xs">Note</label><textarea name="note" class="px-2 py-1 w-full rounded border"></textarea>'
                        .       '<div class="flex gap-2 pt-2"><button type="submit" class="px-3 py-2 text-white bg-green-600 rounded">Save</button><button type="button" class="px-3 py-2 bg-gray-300 rounded" onclick="close_modal(\'' . $modalId . '\')">Cancel</button></div>'
                        .     '</form>'
                        .   '</div>'
                        . '</div>';
                })(),
            ];
        }

        // Headers (include new column)
        $tableHeaders = [
            ['handle' => 'serial', 'label' => 'S/N', 'sortable' => false, 'width' => 'md:w-12'],
            ['handle' => 'weekRange',            'label' => 'Week',                    'sortable' => false, 'width' => 'md:w-40'],
            ['handle' => 'paymentDateEstimated', 'label' => 'Payment Date estimated',  'sortable' => false, 'width' => 'md:w-40'],
            ['handle' => 'orderTotal',           'label' => 'Total Sales',             'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalRefunds',         'label' => 'Total Refunds',           'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'paymentGatewayFee',    'label' => 'Total CC fees',           'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'platformFee',          'label' => 'Total Platform fees',     'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalDue',             'label' => 'Total Due',               'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'paidByF2F',            'label' => 'Payment (By F2F)',        'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'running_Total',        'label' => 'Running total',           'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'actions',              'label' => 'Actions',                 'sortable' => false, 'width' => 'md:w-32', 'isHtml' => true],
        ];

        return $this->renderTemplate('_vendor/orders/_payment_schedules.twig', [
            '_table_headers' => $tableHeaders,
            '_table_rows'    => $tableRows,
            'sortBy'         => 'asc',
            'orderBy'        => 'serialSort',
            'farms'          => $farms,
            'farmId'         => $farmId,
            'vendorId'       => $req->getParam('vendorId'),
            'currentPage'    => $page,
            'perPage'        => $perPage,
            'totalCount'     => $totalWeeks,
            'pageCount'      => $pageCount,
            'status'         => $status,
        ]);
    }

    // ─── Monthly Sales Summary ───────────────────────────────────────
    public function actionMonthlysales(): \yii\web\Response
    {
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();

        $requestedVendorId = (int)$req->getParam('vendorId');
        $resolvedVendor = null;

        if ($requestedVendorId > 0) {
            $resolvedVendor = \craft\elements\Entry::find()
                ->section('vendors')
                ->status(null)
                ->id($requestedVendorId)
                ->one();

            if (!$resolvedVendor) {
                $resolvedVendor = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->status(null)
                    ->wc_vendor_id($requestedVendorId)
                    ->one();
            }
        }

        if (!$resolvedVendor && $this->vendor) {
            if (is_object($this->vendor) && isset($this->vendor->id)) {
                $resolvedVendor = $this->vendor;
            } elseif (is_array($this->vendor) && !empty($this->vendor['id'])) {
                $resolvedVendor = \craft\elements\Entry::find()
                    ->section('vendors')
                    ->status(null)
                    ->id((int)$this->vendor['id'])
                    ->one();
            }
        }

        $vendorEntryId = $resolvedVendor ? (int)$resolvedVendor->id : 0;
        $vendorWcId    = $resolvedVendor ? (int)($resolvedVendor->wc_vendor_id ?? 0) : 0;
        $vendor_id     = $vendorWcId ?: $vendorEntryId;

        $vendorOrderIds = array_values(array_unique(array_filter([
            $vendorWcId,
            $vendorEntryId,
        ])));

        $farms = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendorEntryId ?: -1)
            ->status(null)
            ->select(['id', 'title'])
            ->orderBy('id ASC')
            ->all();

        $businessId = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendorEntryId ?: -1)
            ->status(null)
            ->orderBy('title ASC')
            ->ids();

        $farmId = (int)$req->getParam('farmId');
        if ($farmId && !in_array($farmId, $businessId, true)) {
            $farmId = 0;
        }

        $statusParam = $req->getParam('status');
        $statuses = [];
        if (is_array($statusParam)) {
            $statuses = array_values(array_filter($statusParam, fn($v) => $v !== ''));
        } elseif (is_string($statusParam) && $statusParam !== '') {
            $statuses = [$statusParam];
        }

        $month = (int)($req->getParam('month') ?: date('n'));
        $year  = (int)($req->getParam('year') ?: date('Y'));
        $month = max(1, min(12, $month));
        $year  = max(2000, min(2100, $year));

        $from   = sprintf('%04d-%02d-01', $year, $month);
        $toDate = date('Y-m-t', strtotime($from));
        $value  = array_values($businessId);

        $statusOptions = [
            'Pending Payment',
            'At Farm',
            'At Butcher',
            'Ready for Courier',
            'Ready for Customer Pickup',
            'Collected by Courier',
            'Out for Delivery',
            'Delayed',
            'Refunded',
            'Delivered',
            'Cancelled',
        ];

        $where = ['and'];
        if (!empty($vendorOrderIds)) {
            $where[] = ['in', 'o.vendor_id', $vendorOrderIds];
        } else {
            $where[] = new Expression('0=1');
        }
        if ($farmId) {
            $where[] = ['o.farm_id' => $farmId];
        } elseif ($businessId) {
            $where[] = ['in', 'o.farm_id', $value];
        }
        $where[] = ['or', ['!=', 'o.user_email', ''], ['!=', 'o.billing_email', '']];
        $where[] = ['>=', 'o.order_date', $from];
        $where[] = ['<=', 'o.order_date', $toDate . ' 23:59:59'];
        if (!empty($statuses)) {
            $where[] = ['in', 'o.order_status', $statuses];
        }

        $orderListTable = $db->schema->getTableSchema('{{%hc_wc_orderlists}}', true);
        $orderListCols = $orderListTable ? $orderListTable->columns : [];
        $hasOrderIdCol = isset($orderListCols['orderId']);
        $hasShippingCol = isset($orderListCols['shipping_cost']);
        $hasPaymentFeeCol = isset($orderListCols['payment_fee_amount']);

        $select = [
            'o.id',
            'o.order_number',
            'o.order_date',
            'o.order_status',
            'o.order_total_amount',
            'o.vendor_id',
            'o.farm_id',
            'o.product_seller',
            'o.item_name',
            'o.item_cost',
            'o.quantity',
            $hasOrderIdCol ? 'o.orderId' : 'NULL AS orderId',
            $hasShippingCol ? 'o.shipping_cost' : '0 AS shipping_cost',
            $hasPaymentFeeCol ? 'o.payment_fee_amount' : '0 AS payment_fee_amount',
        ];

        $lineRows = (new \craft\db\Query())
            ->from(['o' => '{{%hc_wc_orderlists}}'])
            ->select($select)
            ->where($where)
            ->orderBy(['o.farm_id' => SORT_ASC, 'o.order_date' => SORT_ASC, 'o.id' => SORT_ASC])
            ->all($db);

        // Strict sync with Craft totals: keep only HC rows that map to Craft line items.
        $lineRows = $this->monthlySalesKeepRowsMatchedToCraftLineItems($lineRows, $db);

        $orderIds = array_values(array_unique(array_filter(array_map(
            static fn($v) => (int)$v,
            array_column($lineRows, 'orderId')
        ))));

        $craftOrderNumByOrderId = [];
        $craftStatusByOrderId = [];
        if (!empty($orderIds)) {
            $commerceOrderTable = $db->schema->getTableSchema('{{%commerce_orders}}', true);
            $commerceStatusTable = $db->schema->getTableSchema('{{%commerce_orderstatuses}}', true);

            if ($commerceOrderTable) {
                $orderCols = $commerceOrderTable->columns;
                $orderSelect = ['id'];
                if (isset($orderCols['shortNumber'])) {
                    $orderSelect[] = 'shortNumber';
                }
                if (isset($orderCols['number'])) {
                    $orderSelect[] = 'number';
                }
                if (isset($orderCols['reference'])) {
                    $orderSelect[] = 'reference';
                }
                if (isset($orderCols['orderStatusId'])) {
                    $orderSelect[] = 'orderStatusId';
                }

                $commerceRows = (new \craft\db\Query())
                    ->from('{{%commerce_orders}}')
                    ->select($orderSelect)
                    ->where(['in', 'id', $orderIds])
                    ->all($db);

                $statusNameById = [];
                if ($commerceStatusTable) {
                    $statusCols = $commerceStatusTable->columns;
                    $statusSelect = ['id'];
                    $statusNameCol = null;
                    if (isset($statusCols['name'])) {
                        $statusSelect[] = 'name';
                        $statusNameCol = 'name';
                    } elseif (isset($statusCols['handle'])) {
                        $statusSelect[] = 'handle';
                        $statusNameCol = 'handle';
                    }
                    if ($statusNameCol !== null) {
                        $statusRows = (new \craft\db\Query())
                            ->from('{{%commerce_orderstatuses}}')
                            ->select($statusSelect)
                            ->all($db);
                        foreach ($statusRows as $sr) {
                            $statusNameById[(int)$sr['id']] = (string)($sr[$statusNameCol] ?? '');
                        }
                    }
                }

                foreach ($commerceRows as $co) {
                    $id = (int)$co['id'];
                    $craftNum = (string)($co['shortNumber'] ?? $co['number'] ?? $co['reference'] ?? '');
                    $craftOrderNumByOrderId[$id] = $craftNum;

                    $statusId = (int)($co['orderStatusId'] ?? 0);
                    if ($statusId > 0 && isset($statusNameById[$statusId])) {
                        $craftStatusByOrderId[$id] = $statusNameById[$statusId];
                    }
                }
            }
        }

        $feeByOrderId = [];
        $paymentFeeTable = $db->schema->getTableSchema('{{%payment_fee_transactions}}', true);
        if ($paymentFeeTable && !empty($orderIds)) {
            $feeRows = (new \craft\db\Query())
                ->from('{{%payment_fee_transactions}}')
                ->select([
                    'orderId',
                    'feeAmount' => new Expression('MAX(COALESCE(feeAmount,0))'),
                    'percentage' => new Expression('MAX(COALESCE(percentage,0))'),
                ])
                ->where(['in', 'orderId', $orderIds])
                ->groupBy(['orderId'])
                ->all($db);

            foreach ($feeRows as $fr) {
                $feeByOrderId[(int)$fr['orderId']] = [
                    'feeAmount' => (float)($fr['feeAmount'] ?? 0),
                    'percentage' => (float)($fr['percentage'] ?? 0),
                ];
            }
        }

        $farmTitleMap = [];
        foreach ($farms as $f) {
            $farmTitleMap[(int)$f->id] = (string)$f->title;
        }

        $preparedItems = [];
        $orderBuckets = [];
        $allocateByWeight = static function (float $amount, array $weights): array {
            $count = count($weights);
            if ($count === 0) {
                return [];
            }
            $sumWeights = array_sum($weights);
            if ($sumWeights <= 0) {
                $weights = array_fill(0, $count, 1.0);
                $sumWeights = (float)$count;
            }
            $parts = [];
            $running = 0.0;
            for ($i = 0; $i < $count; $i++) {
                if ($i === $count - 1) {
                    $part = round($amount - $running, 2);
                } else {
                    $part = round($amount * ((float)$weights[$i] / $sumWeights), 2);
                    $running += $part;
                }
                $parts[] = $part;
            }
            return $parts;
        };

        foreach ($lineRows as $r) {
            $fId = (int)($r['farm_id'] ?? 0);
            if ($fId <= 0) {
                continue;
            }

            $qty = $this->monthlySalesToFloat($r['quantity'] ?? 0);
            if ($qty <= 0) {
                $qty = 1.0;
            }
            // item_cost in hc_wc_orderlists is already line-level, so do not multiply by qty.
            $lineSale = $this->monthlySalesToFloat($r['item_cost'] ?? 0);
            $lineShipping = $this->monthlySalesToFloat($r['shipping_cost'] ?? 0);
            $lineGross = $lineSale + $lineShipping;

            $orderId = (int)($r['orderId'] ?? 0);
            $orderNumber = (string)($r['order_number'] ?? '');
            $orderKey = $orderId > 0 ? ('id:' . $orderId) : ('num:' . $orderNumber);

            if (!isset($orderBuckets[$orderKey])) {
                $orderBuckets[$orderKey] = [
                    'gross' => 0.0,
                    'sales' => 0.0,
                    'lineCount' => 0,
                    'orderTotal' => 0.0,
                    'hasExplicitFee' => false,
                    'farmId' => $fId,
                    'itemIndexes' => [],
                ];
            }

            $explicitFee = $this->monthlySalesToFloat($r['payment_fee_amount'] ?? 0);
            $orderBuckets[$orderKey]['gross'] += $lineGross;
            $orderBuckets[$orderKey]['sales'] += $lineSale;
            $orderBuckets[$orderKey]['lineCount']++;
            $orderBuckets[$orderKey]['orderTotal'] = max(
                $orderBuckets[$orderKey]['orderTotal'],
                $this->monthlySalesToFloat($r['order_total_amount'] ?? 0)
            );
            if ($explicitFee > 0) {
                $orderBuckets[$orderKey]['hasExplicitFee'] = true;
            }

            $preparedItems[] = [
                'orderKey' => $orderKey,
                'orderId' => $orderId,
                'orderNumber' => $orderNumber,
                'dateRaw' => (string)($r['order_date'] ?? ''),
                'farmId' => $fId,
                'farmName' => $farmTitleMap[$fId] ?? ('Farm #' . $fId),
                'productSeller' => (string)($r['product_seller'] ?? ''),
                'itemName' => (string)($r['item_name'] ?? ''),
                'quantity' => $qty,
                'totalSale' => $lineSale,
                'totalShipping' => $lineShipping,
                'lineGross' => $lineGross,
                'explicitCreditFee' => $explicitFee,
                'orderStatus' => (string)($r['order_status'] ?? ''),
                'craftOrderNumber' => $orderId > 0 ? (string)($craftOrderNumByOrderId[$orderId] ?? '') : '',
                'craftOrderStatus' => $orderId > 0 ? (string)($craftStatusByOrderId[$orderId] ?? '') : '',
            ];
            $orderBuckets[$orderKey]['itemIndexes'][] = count($preparedItems) - 1;
        }

        $farmRateCache = [];
        $farmSummaries = [];
        $commissionByItemIndex = [];

        foreach ($orderBuckets as $bucket) {
            $itemIndexes = $bucket['itemIndexes'] ?? [];
            if (empty($itemIndexes)) {
                continue;
            }

            $farmForRate = (int)($bucket['farmId'] ?? 0);
            $commissionRate = $this->resolveCommissionRateForFarm($farmForRate, $resolvedVendor, $farmRateCache);

            // Order-level commission base prefers stored order total; fallback is item gross sum.
            $orderBase = $this->monthlySalesToFloat($bucket['orderTotal'] ?? 0);
            if ($orderBase <= 0) {
                $orderBase = $this->monthlySalesToFloat($bucket['gross'] ?? 0);
            }
            $commissionTotal = $orderBase * ($commissionRate / 100.0);

            $weights = [];
            foreach ($itemIndexes as $idx) {
                $weights[] = max(0.0, $this->monthlySalesToFloat($preparedItems[$idx]['lineGross'] ?? 0));
            }
            $parts = $allocateByWeight($commissionTotal, $weights);
            foreach ($itemIndexes as $i => $idx) {
                $commissionByItemIndex[$idx] = (float)($parts[$i] ?? 0.0);
            }
        }

        foreach ($preparedItems as $idx => $item) {
            $bucket = $orderBuckets[$item['orderKey']] ?? ['gross' => 0.0, 'lineCount' => 1, 'orderTotal' => 0.0, 'hasExplicitFee' => false];
            $creditFee = (float)$item['explicitCreditFee'];

            if ($creditFee <= 0 && !$bucket['hasExplicitFee'] && $item['orderId'] > 0) {
                $orderFee = 0.0;
                $feeInfo = $feeByOrderId[$item['orderId']] ?? ['feeAmount' => 0.0, 'percentage' => 0.0];
                if ((float)$feeInfo['feeAmount'] > 0) {
                    $orderFee = (float)$feeInfo['feeAmount'];
                } elseif ((float)$feeInfo['percentage'] > 0) {
                    $base = $bucket['orderTotal'] > 0 ? $bucket['orderTotal'] : $bucket['gross'];
                    $orderFee = $base * ((float)$feeInfo['percentage'] / 100.0);
                }

                if ($orderFee > 0) {
                    if ($bucket['gross'] > 0) {
                        $creditFee = $orderFee * ($item['lineGross'] / $bucket['gross']);
                    } else {
                        $creditFee = $orderFee / max(1, (int)$bucket['lineCount']);
                    }
                }
            }

            $isRefunded = $this->monthlySalesIsRefundStatus($item['orderStatus']) ||
                $this->monthlySalesIsRefundStatus($item['craftOrderStatus']);

            $totalRefunded = $isRefunded ? $item['lineGross'] : 0.0;
            $commission = (float)($commissionByItemIndex[$idx] ?? 0.0);
            $dueToFarmer = $isRefunded ? 0.0 : max(0.0, $item['lineGross'] - $creditFee - $commission);

            $preparedItems[$idx]['totalCreditFee'] = $creditFee;
            $preparedItems[$idx]['totalRefunded'] = $totalRefunded;
            $preparedItems[$idx]['commission'] = $commission;
            $preparedItems[$idx]['dueToFarmer'] = $dueToFarmer;
            $preparedItems[$idx]['totalPaid'] = 0.0;

            $fId = (int)$item['farmId'];
            if (!isset($farmSummaries[$fId])) {
                $farmSummaries[$fId] = [
                    'farmId' => $fId,
                    'farmName' => $item['farmName'],
                    'items' => 0,
                    'quantity' => 0.0,
                    'totalSale' => 0.0,
                    'totalShipping' => 0.0,
                    'totalCreditFee' => 0.0,
                    'totalRefunded' => 0.0,
                    'commission' => 0.0,
                    'dueToFarmer' => 0.0,
                    'totalPaid' => 0.0,
                    'balance' => 0.0,
                ];
            }

            $farmSummaries[$fId]['items']++;
            $farmSummaries[$fId]['quantity'] += $item['quantity'];
            $farmSummaries[$fId]['totalSale'] += $item['totalSale'];
            $farmSummaries[$fId]['totalShipping'] += $item['totalShipping'];
            $farmSummaries[$fId]['totalCreditFee'] += $creditFee;
            $farmSummaries[$fId]['totalRefunded'] += $totalRefunded;
            $farmSummaries[$fId]['commission'] += $commission;
            $farmSummaries[$fId]['dueToFarmer'] += $dueToFarmer;
        }

        $paidByFarm = [];
        $paidQuery = (new \craft\db\Query())
            ->from('{{%payment_details}}')
            ->select([
                'farm_id',
                'totalPaid' => new Expression('COALESCE(SUM(amount),0)'),
            ])
            ->where(['between', 'date', $from, $toDate]);

        if ($farmId) {
            $paidQuery->andWhere(['farm_id' => $farmId]);
        } elseif (!empty($value)) {
            $paidQuery->andWhere(['in', 'farm_id', $value]);
        }
        $paidRows = $paidQuery->groupBy(['farm_id'])->all($db);
        foreach ($paidRows as $pr) {
            $paidByFarm[(int)$pr['farm_id']] = (float)($pr['totalPaid'] ?? 0.0);
        }

        foreach ($preparedItems as $idx => $item) {
            $fId = (int)$item['farmId'];
            $farmDue = (float)($farmSummaries[$fId]['dueToFarmer'] ?? 0.0);
            $farmPaid = (float)($paidByFarm[$fId] ?? 0.0);
            $allocatedPaid = 0.0;
            if ($farmPaid > 0 && $farmDue > 0 && $item['dueToFarmer'] > 0) {
                $allocatedPaid = $farmPaid * ($item['dueToFarmer'] / $farmDue);
            }
            $preparedItems[$idx]['totalPaid'] = $allocatedPaid;
        }

        foreach ($farmSummaries as $fId => $summary) {
            $summaryPaid = (float)($paidByFarm[$fId] ?? 0.0);
            $farmSummaries[$fId]['totalPaid'] = $summaryPaid;
            $farmSummaries[$fId]['balance'] = $summary['dueToFarmer'] - $summaryPaid;
        }

        usort($preparedItems, static function (array $a, array $b): int {
            if ($a['farmName'] !== $b['farmName']) {
                return strcmp($a['farmName'], $b['farmName']);
            }
            if ($a['dateRaw'] !== $b['dateRaw']) {
                return strcmp($a['dateRaw'], $b['dateRaw']);
            }
            return strcmp($a['orderNumber'], $b['orderNumber']);
        });

        uasort($farmSummaries, static fn(array $a, array $b): int => strcmp($a['farmName'], $b['farmName']));

        $grandTotals = [
            'sales' => 0.0,
            'shipping' => 0.0,
            'creditFee' => 0.0,
            'gatewayFee' => 0.0,
            'refunded' => 0.0,
            'commission' => 0.0,
            'due' => 0.0,
            'netDue' => 0.0,
            'paid' => 0.0,
        ];

        foreach ($farmSummaries as $summary) {
            $grandTotals['sales'] += $summary['totalSale'];
            $grandTotals['shipping'] += $summary['totalShipping'];
            $grandTotals['creditFee'] += $summary['totalCreditFee'];
            $grandTotals['gatewayFee'] += $summary['totalCreditFee'];
            $grandTotals['refunded'] += $summary['totalRefunded'];
            $grandTotals['commission'] += $summary['commission'];
            $grandTotals['due'] += $summary['dueToFarmer'];
            $grandTotals['netDue'] += $summary['dueToFarmer'];
            $grandTotals['paid'] += $summary['totalPaid'];
        }

        $export = (string)$req->getParam('export');
        if ($export === 'xlsx') {
            return $this->_exportMonthlySalesXlsx($preparedItems, array_values($farmSummaries), $grandTotals, $month, $year);
        }
        if ($export === 'csv') {
            return $this->_exportMonthlySalesCsv($preparedItems, array_values($farmSummaries), $grandTotals, $month, $year);
        }

        $tableRows = [];
        foreach ($preparedItems as $item) {
            try {
                $dt = new \DateTime($item['dateRaw'] ?: 'now');
                $dateStr = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $dateStr = (string)$item['dateRaw'];
            }

            $tableRows[] = [
                'date' => $dateStr,
                'orderNumber' => $item['orderNumber'],
                'craftOrderNum' => $item['craftOrderNumber'],
                'farmName' => $item['farmName'],
                'productSeller' => $item['productSeller'],
                'itemName' => $item['itemName'],
                'quantity' => $this->monthlySalesFormatQuantity($item['quantity']),
                'totalSale' => number_format($item['totalSale'], 2),
                'totalShipping' => number_format($item['totalShipping'], 2),
                'totalCreditFee' => number_format($item['totalCreditFee'], 2),
                'totalRefunded' => number_format($item['totalRefunded'], 2),
                'totalPaid' => number_format($item['totalPaid'], 2),
                'commission' => number_format($item['commission'], 2),
                'dueToFarmer' => number_format($item['dueToFarmer'], 2),
                'status' => strtoupper((string)$item['orderStatus']),
                'craftStatus' => (string)$item['craftOrderStatus'],
            ];
        }

        $tableHeaders = [
            ['handle' => 'date', 'label' => 'Date', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'orderNumber', 'label' => 'F2F Order #', 'sortable' => false, 'width' => 'md:w-28'],
            ['handle' => 'craftOrderNum', 'label' => 'Craft Order #', 'sortable' => false, 'width' => 'md:w-28'],
            ['handle' => 'farmName', 'label' => 'Farm', 'sortable' => false, 'width' => 'md:w-36'],
            ['handle' => 'productSeller', 'label' => 'Product Seller', 'sortable' => false, 'width' => 'md:w-32'],
            ['handle' => 'itemName', 'label' => 'Item Name', 'sortable' => false, 'width' => 'md:w-40'],
            ['handle' => 'quantity', 'label' => 'Item Qty', 'sortable' => false, 'width' => 'md:w-20'],
            ['handle' => 'totalSale', 'label' => 'Total Sale', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalShipping', 'label' => 'Total Shipping', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalCreditFee', 'label' => 'Total Credit Fee', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalRefunded', 'label' => 'Total Refunded', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'totalPaid', 'label' => 'Total Paid', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'commission', 'label' => 'Commission', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'dueToFarmer', 'label' => 'Due To Farmer', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'status', 'label' => 'Order Status', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'craftStatus', 'label' => 'Craft Order Status', 'sortable' => false, 'width' => 'md:w-28'],
        ];

        $monthName = date('F', mktime(0, 0, 0, $month, 1, $year));

        return $this->renderTemplate('_vendor/orders/_monthly_sales.twig', [
            '_table_headers' => $tableHeaders,
            '_table_rows' => $tableRows,
            'sortBy' => 'asc',
            'orderBy' => 'date',
            'farms' => $farms,
            'farmId' => $farmId,
            'vendorId' => $vendor_id,
            'month' => $month,
            'year' => $year,
            'monthName' => $monthName,
            'grandTotals' => $grandTotals,
            'farmSummaries' => array_values($farmSummaries),
            'statuses' => $statuses,
            'statusOptions' => $statusOptions,
        ]);
    }

    private function monthlySalesToFloat(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float)$value;
        }
        $str = preg_replace('/[^\d\.\-]/', '', (string)$value);
        return is_numeric($str) ? (float)$str : 0.0;
    }

    /**
     * Keep HC rows only when a matching Craft line item exists for the same
     * order and line amount. This avoids HC-only mirror drift inflating sales.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function monthlySalesKeepRowsMatchedToCraftLineItems(array $rows, \craft\db\Connection $db): array
    {
        if (empty($rows)) {
            return $rows;
        }

        $orderIds = array_values(array_unique(array_filter(array_map(
            static fn($v) => (int)$v,
            array_column($rows, 'orderId')
        ))));
        if (empty($orderIds)) {
            return [];
        }

        $lineItems = (new \craft\db\Query())
            ->from('{{%commerce_lineitems}}')
            ->select(['orderId', 'subtotal'])
            ->where(['in', 'orderId', $orderIds])
            ->all($db);

        $availableByKey = [];
        foreach ($lineItems as $li) {
            $orderId = (int)($li['orderId'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }
            $amount = $this->monthlySalesToFloat($li['subtotal'] ?? 0);
            $key = $orderId . '|' . number_format($amount, 4, '.', '');
            $availableByKey[$key] = (int)($availableByKey[$key] ?? 0) + 1;
        }

        $kept = [];
        foreach ($rows as $row) {
            $orderId = (int)($row['orderId'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }
            $amount = $this->monthlySalesToFloat($row['item_cost'] ?? 0);
            $key = $orderId . '|' . number_format($amount, 4, '.', '');
            $remaining = (int)($availableByKey[$key] ?? 0);
            if ($remaining <= 0) {
                continue;
            }

            $availableByKey[$key] = $remaining - 1;
            $kept[] = $row;
        }

        return $kept;
    }

    private function monthlySalesFormatQuantity(float $value): string
    {
        if (abs($value - round($value)) < 0.00001) {
            return (string)(int)round($value);
        }
        return number_format($value, 2, '.', '');
    }

    private function monthlySalesIsRefundStatus(?string $status): bool
    {
        $s = strtolower(trim((string)$status));
        if ($s === '') {
            return false;
        }
        return str_contains($s, 'refund') || str_contains($s, 'cancel');
    }

    /**
     * Resolve farm IDs from line-item variant IDs so reports are item-level correct
     * even when legacy hc_wc_orderlists farm_id was assigned incorrectly.
     *
     * @return array<int,int> variantId => farmId
     */
    private function monthlySalesResolveFarmIdsForVariants(array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_filter(array_map('intval', $variantIds))));
        if (empty($variantIds)) {
            return [];
        }

        $map = [];
        $variants = Variant::find()
            ->id($variantIds)
            ->status(null)
            ->all();

        foreach ($variants as $variant) {
            $variantId = (int)($variant->id ?? 0);
            if ($variantId <= 0) {
                continue;
            }

            $farmId = 0;
            $product = $variant->getProduct();
            if ($product) {
                $ownerHandle = '';
                try {
                    $ownerRaw = $product->productOwner ?? null;
                    if (is_string($ownerRaw)) {
                        $ownerHandle = trim($ownerRaw);
                    } elseif (is_object($ownerRaw) && isset($ownerRaw->value)) {
                        $ownerHandle = trim((string)$ownerRaw->value);
                    } elseif (is_object($ownerRaw) && method_exists($ownerRaw, '__toString')) {
                        $ownerHandle = trim((string)$ownerRaw);
                    }
                } catch (\Throwable $e) {
                    $ownerHandle = '';
                }

                if ($ownerHandle !== '') {
                    $dynamicField = $ownerHandle . 'Id';
                    try {
                        if (isset($product->$dynamicField)) {
                            $relation = $product->$dynamicField;
                            if ($relation instanceof \craft\elements\db\ElementQueryInterface) {
                                $entry = $relation->status(null)->one();
                                if ($entry) {
                                    $farmId = (int)($entry->id ?? 0);
                                }
                            } elseif (is_object($relation) && isset($relation->id)) {
                                $farmId = (int)$relation->id;
                            }
                        }
                    } catch (\Throwable $e) {
                        // Fallback to direct farmId field below.
                    }
                }

                if ($farmId <= 0) {
                    try {
                        if (isset($product->farmId)) {
                            $farmRel = $product->farmId;
                            if ($farmRel instanceof \craft\elements\db\ElementQueryInterface) {
                                $farm = $farmRel->status(null)->one();
                                if ($farm) {
                                    $farmId = (int)($farm->id ?? 0);
                                }
                            } elseif (is_object($farmRel) && isset($farmRel->id)) {
                                $farmId = (int)$farmRel->id;
                            } elseif (is_numeric($farmRel)) {
                                $farmId = (int)$farmRel;
                            }
                        }
                    } catch (\Throwable $e) {
                        // Ignore and keep unresolved.
                    }
                }
            }

            if ($farmId > 0) {
                $map[$variantId] = $farmId;
            }
        }

        return $map;
    }

    /**
     * Returns shipping totals keyed by orderId and farmId using Commerce shipping breakdown snapshots.
     *
     * @return array<int,array<int,float>> [orderId => [farmId => shippingTotal]]
     */
    private function monthlySalesShippingByFarmForOrders(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (empty($orderIds)) {
            return [];
        }

        $result = [];
        $orders = CommerceOrder::find()
            ->id($orderIds)
            ->status(null)
            ->all();

        foreach ($orders as $order) {
            $orderId = (int)($order->id ?? 0);
            if ($orderId <= 0) {
                continue;
            }

            if (!isset($result[$orderId])) {
                $result[$orderId] = [];
            }

            $adjustments = $order->getAdjustments();
            foreach ($adjustments as $adj) {
                if ((string)($adj->type ?? '') !== 'shipping') {
                    continue;
                }

                $snapshot = is_array($adj->sourceSnapshot ?? null) ? $adj->sourceSnapshot : [];
                $breakdown = $snapshot['breakdown'] ?? [];
                if (!is_array($breakdown)) {
                    continue;
                }

                foreach ($breakdown as $line) {
                    $farmId = (int)($line['farmId'] ?? 0);
                    if ($farmId <= 0) {
                        continue;
                    }

                    $lineTotal = $this->monthlySalesToFloat($line['lineTotal'] ?? ($line['amount'] ?? 0));
                    $result[$orderId][$farmId] = ($result[$orderId][$farmId] ?? 0.0) + $lineTotal;
                }
            }
        }

        return $result;
    }

    /**
     * Returns discount totals keyed by orderId and farmId.
     *
     * Uses adjustment snapshot breakdown when available. If breakdown is absent,
     * distributes remaining order discount by farm line-item subtotal share.
     *
     * @return array<int,array<int,float>> [orderId => [farmId => discountTotal]]
     */
    private function monthlySalesDiscountByFarmForOrders(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (empty($orderIds)) {
            return [];
        }

        $db = Craft::$app->getDb();
        $adjustmentTable = $db->schema->getTableSchema('{{%commerce_orderadjustments}}', true);
        if (
            !$adjustmentTable ||
            !isset($adjustmentTable->columns['orderId']) ||
            !isset($adjustmentTable->columns['type']) ||
            !isset($adjustmentTable->columns['amount'])
        ) {
            return [];
        }

        $discountRows = (new \craft\db\Query())
            ->from('{{%commerce_orderadjustments}}')
            ->select([
                'orderId',
                'discountAmount' => new Expression('SUM(COALESCE(amount,0))'),
            ])
            ->where(['in', 'orderId', $orderIds])
            ->andWhere(new Expression("LOWER(type) = 'discount'"))
            ->groupBy(['orderId'])
            ->all($db);

        $orderDiscountTotals = [];
        foreach ($discountRows as $dr) {
            $orderId = (int)($dr['orderId'] ?? 0);
            if ($orderId <= 0) {
                continue;
            }
            $amount = (float)($dr['discountAmount'] ?? 0.0);
            if (abs($amount) <= 0.00001) {
                continue;
            }
            $orderDiscountTotals[$orderId] = $amount;
        }
        if (empty($orderDiscountTotals)) {
            return [];
        }

        $result = [];

        // Prefer using adjustment snapshots where the shipping/discount plugin included farm breakdown.
        $orders = CommerceOrder::find()
            ->id(array_keys($orderDiscountTotals))
            ->status(null)
            ->all();

        foreach ($orders as $order) {
            $orderId = (int)($order->id ?? 0);
            if ($orderId <= 0) {
                continue;
            }

            foreach ($order->getAdjustments() as $adj) {
                if (mb_strtolower((string)($adj->type ?? '')) !== 'discount') {
                    continue;
                }

                $snapshot = is_array($adj->sourceSnapshot ?? null) ? $adj->sourceSnapshot : [];
                $breakdown = $snapshot['breakdown'] ?? [];
                if (!is_array($breakdown)) {
                    continue;
                }

                foreach ($breakdown as $line) {
                    $farmId = (int)($line['farmId'] ?? 0);
                    if ($farmId <= 0) {
                        continue;
                    }
                    $lineTotal = $this->monthlySalesToFloat($line['lineTotal'] ?? ($line['amount'] ?? 0));
                    if (abs($lineTotal) <= 0.00001) {
                        continue;
                    }
                    $result[$orderId][$farmId] = ($result[$orderId][$farmId] ?? 0.0) + $lineTotal;
                }
            }
        }

        // Fallback allocation by farm subtotal share using Commerce line items.
        $lineItems = (new \craft\db\Query())
            ->from('{{%commerce_lineitems}}')
            ->select(['orderId', 'purchasableId', 'subtotal'])
            ->where(['in', 'orderId', array_keys($orderDiscountTotals)])
            ->all($db);

        $variantIds = [];
        foreach ($lineItems as $li) {
            $variantId = (int)($li['purchasableId'] ?? 0);
            if ($variantId > 0) {
                $variantIds[] = $variantId;
            }
        }
        $farmByVariantId = $this->monthlySalesResolveFarmIdsForVariants($variantIds);

        $farmSubtotalByOrder = [];
        foreach ($lineItems as $li) {
            $orderId = (int)($li['orderId'] ?? 0);
            $variantId = (int)($li['purchasableId'] ?? 0);
            if ($orderId <= 0 || $variantId <= 0) {
                continue;
            }
            $farmId = (int)($farmByVariantId[$variantId] ?? 0);
            if ($farmId <= 0) {
                continue;
            }
            $subtotal = $this->monthlySalesToFloat($li['subtotal'] ?? 0);
            $farmSubtotalByOrder[$orderId][$farmId] = ($farmSubtotalByOrder[$orderId][$farmId] ?? 0.0) + $subtotal;
        }

        $allocateByWeight = static function (float $amount, array $weights): array {
            $count = count($weights);
            if ($count === 0) {
                return [];
            }
            $sumWeights = array_sum($weights);
            if ($sumWeights <= 0) {
                $weights = array_fill(0, $count, 1.0);
                $sumWeights = (float)$count;
            }

            $parts = [];
            $running = 0.0;
            for ($i = 0; $i < $count; $i++) {
                if ($i === $count - 1) {
                    $part = $amount - $running;
                } else {
                    $part = $amount * ((float)$weights[$i] / $sumWeights);
                    $running += $part;
                }
                $parts[] = $part;
            }
            return $parts;
        };

        foreach ($orderDiscountTotals as $orderId => $discountTotal) {
            $snapshotAllocated = array_sum($result[$orderId] ?? []);
            $remaining = $discountTotal - $snapshotAllocated;
            if (abs($remaining) <= 0.00001) {
                continue;
            }

            $farmSubtotals = $farmSubtotalByOrder[$orderId] ?? [];
            $farmIds = array_keys($farmSubtotals);

            if (empty($farmIds)) {
                $farmIds = array_keys($result[$orderId] ?? []);
                if (empty($farmIds)) {
                    continue;
                }
                $weights = array_fill(0, count($farmIds), 1.0);
            } else {
                $weights = [];
                foreach ($farmIds as $farmId) {
                    $weights[] = max(0.0, (float)($farmSubtotals[$farmId] ?? 0.0));
                }
            }

            $parts = $allocateByWeight($remaining, $weights);
            foreach ($farmIds as $i => $farmId) {
                $result[$orderId][$farmId] = ($result[$orderId][$farmId] ?? 0.0) + (float)($parts[$i] ?? 0.0);
            }
        }

        return $result;
    }

    private function resolveCommissionRateForFarm(int $farmId, ?Entry $vendor, array &$farmRateCache): float
    {
        if ($farmId > 0 && array_key_exists($farmId, $farmRateCache)) {
            return (float)$farmRateCache[$farmId];
        }

        $rate = null;

        if ($farmId > 0) {
            $farm = Entry::find()
                ->section('businesses')
                ->id($farmId)
                ->status(null)
                ->one();

            if ($farm) {
                $rate = $this->extractCommissionRateFromElement($farm);
            }
        }

        if (($rate === null || $rate <= 0) && $vendor) {
            $rate = $this->extractCommissionRateFromElement($vendor);
        }

        if ($rate === null || $rate <= 0) {
            $rate = self::DEFAULT_PLATFORM_COST;
        }

        if ($farmId > 0) {
            $farmRateCache[$farmId] = (float)$rate;
        }

        return (float)$rate;
    }

    private function extractCommissionRateFromElement(mixed $element): ?float
    {
        if (!$element || !method_exists($element, 'getFieldValue')) {
            return null;
        }

        $allowedHandles = null;
        if (method_exists($element, 'getFieldLayout')) {
            $layout = $element->getFieldLayout();
            if ($layout && method_exists($layout, 'getCustomFields')) {
                $allowedHandles = [];
                foreach ($layout->getCustomFields() as $field) {
                    $allowedHandles[$field->handle] = true;
                }
            }
        }

        static $handles = ['comissionRate', 'commissionRate', 'defaultPlatformCost'];
        foreach ($handles as $handle) {
            $field = Craft::$app->getFields()->getFieldByHandle($handle);
            if (!$field) {
                continue;
            }

            if (is_array($allowedHandles) && !isset($allowedHandles[$handle])) {
                continue;
            }

            try {
                $raw = $element->getFieldValue($handle);
            } catch (\craft\errors\InvalidFieldException $e) {
                continue;
            }

            if ($raw === null || $raw === '') {
                continue;
            }

            $val = (float)$raw;
            if ($val > 0) {
                return $val;
            }
        }

        return null;
    }

    /**
     * Export Monthly Sales as .xlsx
     */
    private function _exportMonthlySalesXlsx(
        array $items,
        array $farmSummaries,
        array $grandTotals,
        int $month,
        int $year
    ): \yii\web\Response {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $monthName = date('F', mktime(0, 0, 0, $month, 1, $year));

        $itemsSheet = $spreadsheet->getActiveSheet();
        $itemsSheet->setTitle('Items');
        $itemsSheet->setCellValue('A1', "Monthly Sales Items - {$monthName} {$year}");
        $itemsSheet->mergeCells('A1:Q1');
        $itemsSheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $itemHeaders = [
            'Date', 'F2F Order #', 'Craft Order #', 'Farm', 'Product Seller', 'Item Name', 'Item Qty',
            'Total Sale', 'Total Shipping', 'Total Discount', 'Total Credit Fee', 'Total Refunded', 'Total Paid',
            'Commission', 'Due To Farmer', 'Order Status', 'Craft Order Status'
        ];
        $col = 'A';
        foreach ($itemHeaders as $header) {
            $itemsSheet->setCellValue($col . '3', $header);
            $col++;
        }
        $itemsSheet->getStyle('A3:Q3')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $itemsSheet->getStyle('A3:Q3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('166534');

        $row = 4;
        foreach ($items as $item) {
            try {
                $dt = new \DateTime((string)($item['dateRaw'] ?? ''));
                $dateStr = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $dateStr = (string)($item['dateRaw'] ?? '');
            }

            $itemsSheet->setCellValue('A' . $row, $dateStr);
            $itemsSheet->setCellValue('B' . $row, (string)($item['orderNumber'] ?? ''));
            $itemsSheet->setCellValue('C' . $row, (string)($item['craftOrderNumber'] ?? ''));
            $itemsSheet->setCellValue('D' . $row, (string)($item['farmName'] ?? ''));
            $itemsSheet->setCellValue('E' . $row, (string)($item['productSeller'] ?? ''));
            $itemsSheet->setCellValue('F' . $row, (string)($item['itemName'] ?? ''));
            $itemsSheet->setCellValue('G' . $row, (float)($item['quantity'] ?? 0));
            $itemsSheet->setCellValue('H' . $row, (float)($item['totalSale'] ?? 0));
            $itemsSheet->setCellValue('I' . $row, (float)($item['totalShipping'] ?? 0));
            $itemsSheet->setCellValue('J' . $row, (float)($item['discount'] ?? 0));
            $itemsSheet->setCellValue('K' . $row, (float)($item['totalCreditFee'] ?? 0));
            $itemsSheet->setCellValue('L' . $row, (float)($item['totalRefunded'] ?? 0));
            $itemsSheet->setCellValue('M' . $row, (float)($item['totalPaid'] ?? 0));
            $itemsSheet->setCellValue('N' . $row, (float)($item['commission'] ?? 0));
            $itemsSheet->setCellValue('O' . $row, (float)($item['dueToFarmer'] ?? 0));
            $itemsSheet->setCellValue('P' . $row, strtoupper((string)($item['orderStatus'] ?? '')));
            $itemsSheet->setCellValue('Q' . $row, (string)($item['craftOrderStatus'] ?? ''));
            $row++;
        }

        $lastItemRow = max(4, $row - 1);
        foreach (['H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'] as $moneyCol) {
            $itemsSheet->getStyle($moneyCol . '4:' . $moneyCol . $lastItemRow)
                ->getNumberFormat()
                ->setFormatCode('$#,##0.00');
        }
        $itemsSheet->getStyle('G4:G' . $lastItemRow)
            ->getNumberFormat()
            ->setFormatCode('#,##0.00');
        foreach (range('A', 'Q') as $c) {
            $itemsSheet->getColumnDimension($c)->setAutoSize(true);
        }
        $itemsSheet->freezePane('A4');

        $summarySheet = $spreadsheet->createSheet();
        $summarySheet->setTitle('Farm Summary');
        $summarySheet->setCellValue('A1', "Farm Summary - {$monthName} {$year}");
        $summarySheet->mergeCells('A1:L1');
        $summarySheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $summaryHeaders = [
            'Farm', 'Items', 'Item Qty', 'Total Sale', 'Total Shipping', 'Total Discount',
            'Total Credit Fee', 'Total Refunded', 'Total Paid',
            'Commission', 'Due To Farmer', 'Balance'
        ];
        $col = 'A';
        foreach ($summaryHeaders as $header) {
            $summarySheet->setCellValue($col . '3', $header);
            $col++;
        }
        $summarySheet->getStyle('A3:L3')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $summarySheet->getStyle('A3:L3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('166534');

        $row = 4;
        foreach ($farmSummaries as $summary) {
            $summarySheet->setCellValue('A' . $row, (string)($summary['farmName'] ?? ''));
            $summarySheet->setCellValue('B' . $row, (int)($summary['items'] ?? 0));
            $summarySheet->setCellValue('C' . $row, (float)($summary['quantity'] ?? 0));
            $summarySheet->setCellValue('D' . $row, (float)($summary['totalSale'] ?? 0));
            $summarySheet->setCellValue('E' . $row, (float)($summary['totalShipping'] ?? 0));
            $summarySheet->setCellValue('F' . $row, (float)($summary['totalDiscount'] ?? 0));
            $summarySheet->setCellValue('G' . $row, (float)($summary['totalCreditFee'] ?? 0));
            $summarySheet->setCellValue('H' . $row, (float)($summary['totalRefunded'] ?? 0));
            $summarySheet->setCellValue('I' . $row, (float)($summary['totalPaid'] ?? 0));
            $summarySheet->setCellValue('J' . $row, (float)($summary['commission'] ?? 0));
            $summarySheet->setCellValue('K' . $row, (float)($summary['dueToFarmer'] ?? 0));
            $summarySheet->setCellValue('L' . $row, (float)($summary['balance'] ?? 0));
            $row++;
        }

        $summarySheet->setCellValue('A' . $row, 'GRAND TOTAL');
        $summarySheet->setCellValue('D' . $row, (float)($grandTotals['sales'] ?? 0));
        $summarySheet->setCellValue('E' . $row, (float)($grandTotals['shipping'] ?? 0));
        $summarySheet->setCellValue('F' . $row, (float)($grandTotals['discount'] ?? 0));
        $summarySheet->setCellValue('G' . $row, (float)($grandTotals['creditFee'] ?? 0));
        $summarySheet->setCellValue('H' . $row, (float)($grandTotals['refunded'] ?? 0));
        $summarySheet->setCellValue('I' . $row, (float)($grandTotals['paid'] ?? 0));
        $summarySheet->setCellValue('J' . $row, (float)($grandTotals['commission'] ?? 0));
        $summarySheet->setCellValue('K' . $row, (float)($grandTotals['due'] ?? 0));
        $summarySheet->setCellValue('L' . $row, (float)(($grandTotals['due'] ?? 0) - ($grandTotals['paid'] ?? 0)));
        $summarySheet->getStyle('A' . $row . ':L' . $row)->getFont()->setBold(true);

        $lastSummaryRow = max(4, $row);
        foreach (['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L'] as $moneyCol) {
            $summarySheet->getStyle($moneyCol . '4:' . $moneyCol . $lastSummaryRow)
                ->getNumberFormat()
                ->setFormatCode('$#,##0.00');
        }
        $summarySheet->getStyle('C4:C' . $lastSummaryRow)
            ->getNumberFormat()
            ->setFormatCode('#,##0.00');
        foreach (range('A', 'L') as $c) {
            $summarySheet->getColumnDimension($c)->setAutoSize(true);
        }
        $summarySheet->freezePane('A4');

        $spreadsheet->setActiveSheetIndex(0);

        $fileName = "Monthly_Sales_{$monthName}_{$year}.xlsx";
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        ob_start();
        $writer->save('php://output');
        $content = ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        $response = Craft::$app->getResponse();
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        $response->headers->set('Cache-Control', 'max-age=0');
        $response->content = $content;
        $response->format = \yii\web\Response::FORMAT_RAW;

        return $response;
    }

    /**
     * Export Monthly Sales as CSV fallback
     */
    private function _exportMonthlySalesCsv(
        array $items,
        array $farmSummaries,
        array $grandTotals,
        int $month,
        int $year
    ): \yii\web\Response {
        $monthName = date('F', mktime(0, 0, 0, $month, 1, $year));
        $fileName = "Monthly_Sales_{$monthName}_{$year}.csv";

        $file = fopen('php://temp', 'r+');
        fputcsv($file, ['Monthly Sales Items - ' . $monthName . ' ' . $year]);
        fputcsv($file, []);
        fputcsv($file, [
            'Date', 'F2F Order #', 'Craft Order #', 'Farm', 'Product Seller', 'Item Name', 'Item Qty',
            'Total Sale', 'Total Shipping', 'Total Discount', 'Total Credit Fee', 'Total Refunded', 'Total Paid',
            'Commission', 'Due To Farmer', 'Order Status', 'Craft Order Status'
        ]);

        foreach ($items as $item) {
            try {
                $dt = new \DateTime((string)($item['dateRaw'] ?? ''));
                $dateStr = $dt->format('d/m/Y');
            } catch (\Throwable $e) {
                $dateStr = (string)($item['dateRaw'] ?? '');
            }

            fputcsv($file, [
                $dateStr,
                (string)($item['orderNumber'] ?? ''),
                (string)($item['craftOrderNumber'] ?? ''),
                (string)($item['farmName'] ?? ''),
                (string)($item['productSeller'] ?? ''),
                (string)($item['itemName'] ?? ''),
                $this->monthlySalesFormatQuantity((float)($item['quantity'] ?? 0)),
                number_format((float)($item['totalSale'] ?? 0), 2, '.', ''),
                number_format((float)($item['totalShipping'] ?? 0), 2, '.', ''),
                number_format((float)($item['discount'] ?? 0), 2, '.', ''),
                number_format((float)($item['totalCreditFee'] ?? 0), 2, '.', ''),
                number_format((float)($item['totalRefunded'] ?? 0), 2, '.', ''),
                number_format((float)($item['totalPaid'] ?? 0), 2, '.', ''),
                number_format((float)($item['commission'] ?? 0), 2, '.', ''),
                number_format((float)($item['dueToFarmer'] ?? 0), 2, '.', ''),
                strtoupper((string)($item['orderStatus'] ?? '')),
                (string)($item['craftOrderStatus'] ?? ''),
            ]);
        }

        fputcsv($file, []);
        fputcsv($file, []);
        fputcsv($file, ['Farm Summary']);
        fputcsv($file, [
            'Farm', 'Items', 'Item Qty', 'Total Sale', 'Total Shipping', 'Total Discount',
            'Total Credit Fee', 'Total Refunded', 'Total Paid',
            'Commission', 'Due To Farmer', 'Balance'
        ]);

        foreach ($farmSummaries as $summary) {
            fputcsv($file, [
                (string)($summary['farmName'] ?? ''),
                (int)($summary['items'] ?? 0),
                $this->monthlySalesFormatQuantity((float)($summary['quantity'] ?? 0)),
                number_format((float)($summary['totalSale'] ?? 0), 2, '.', ''),
                number_format((float)($summary['totalShipping'] ?? 0), 2, '.', ''),
                number_format((float)($summary['totalDiscount'] ?? 0), 2, '.', ''),
                number_format((float)($summary['totalCreditFee'] ?? 0), 2, '.', ''),
                number_format((float)($summary['totalRefunded'] ?? 0), 2, '.', ''),
                number_format((float)($summary['totalPaid'] ?? 0), 2, '.', ''),
                number_format((float)($summary['commission'] ?? 0), 2, '.', ''),
                number_format((float)($summary['dueToFarmer'] ?? 0), 2, '.', ''),
                number_format((float)($summary['balance'] ?? 0), 2, '.', ''),
            ]);
        }

        fputcsv($file, [
            'GRAND TOTAL', '', '',
            number_format((float)($grandTotals['sales'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['shipping'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['discount'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['creditFee'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['refunded'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['paid'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['commission'] ?? 0), 2, '.', ''),
            number_format((float)($grandTotals['due'] ?? 0), 2, '.', ''),
            number_format((float)(($grandTotals['due'] ?? 0) - ($grandTotals['paid'] ?? 0)), 2, '.', ''),
        ]);

        rewind($file);
        $content = stream_get_contents($file);
        fclose($file);

        $response = Craft::$app->getResponse();
        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        $response->content = $content;
        $response->format = \yii\web\Response::FORMAT_RAW;

        return $response;
    }

    public function actionWeekPayments(): \yii\web\Response
    {
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();
        $vendor_id = $req->getParam('vendorId');
        $farmId = (int)$req->getParam('farmId');
        $weekStart = $req->getParam('weekStart');
        $weekEnd   = $req->getParam('weekEnd');

        // Convert to d/m/Y format if they come in Y-m-d
        if ($weekStart && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStart)) {
            $weekStart = date('d/m/Y', strtotime($weekStart));
        }
        if ($weekEnd && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekEnd)) {
            $weekEnd = date('d/m/Y', strtotime($weekEnd));
        }

        $farms = \craft\elements\Entry::find()
            ->section('businesses')
            ->vendorId($vendor_id ?? -1)
            ->status(null)
            ->select(['id', 'title'])
            ->orderBy('id ASC')
            ->all();

        $q = (new \craft\db\Query())
            ->from(['pd' => '{{%payment_details}}'])
            ->leftJoin(['p' => '{{%payments}}'], 'p.id = pd.payment_id')
            ->select(['pd.id', 'pd.farm_id', 'pd.date', 'pd.amount', 'pd.note', 'p.completed_week_end_date'])
            ->where(['pd.farm_id' => $farmId]);
        if ($weekEnd) {
            $start_data_and_end_date = $weekStart . ' - ' . $weekEnd;
            $q->andWhere(['p.completed_week_end_date' => $start_data_and_end_date]);
        } elseif ($weekStart && $weekEnd) {
            $q->andWhere(['between', 'pd.date', $weekStart, $weekEnd]);
        }
        $rows = $q->orderBy(['pd.date' => SORT_DESC])->all($db);

        $tableHeaders = [
            ['handle' => 'serial',  'label' => 'S/N',     'sortable' => false, 'width' => 'md:w-12'],
            // ['handle' => 'week',    'label' => 'Week',    'sortable' => false, 'width' => 'md:w-40'],
            ['handle' => 'date',    'label' => 'Date',    'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'amount',  'label' => 'Amount',  'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'orderId', 'label' => 'Order ID', 'sortable' => false, 'width' => 'md:w-24'],
            ['handle' => 'note',    'label' => 'Note',    'sortable' => false, 'width' => 'md:w-40'],
        ];

        $tableRows = [];
        $serial = count($rows);
        foreach ($rows as $r) {
            $weekStr = ($weekStart && $weekEnd)
                ? (date('d/m/Y', strtotime($weekStart)) . ' - ' . date('d/m/Y', strtotime($weekEnd)))
                : ($r['completed_week_end_date'] ? (date('d/m/Y', strtotime($r['completed_week_end_date'] . ' -6 days')) . ' - ' . date('d/m/Y', strtotime($r['completed_week_end_date']))) : '');
            $tableRows[] = [
                'serial'      => $serial--,
                'serialSort'  => sprintf('%09d', $serial + 1),
                'week'        => $weekStr,
                'date'        => ($r['date'] ? date('d/m/Y', strtotime($r['date'])) : ''),
                'amount'      => number_format((float)($r['amount'] ?? 0.0), 2),
                'orderId'     => (string)($r['order_id'] ?? ''),
                'note'        => (string)($r['note'] ?? ''),
            ];
        }

        return $this->renderTemplate('_vendor/orders/_payment_schedules.twig', [
            '_table_headers' => $tableHeaders,
            '_table_rows'    => $tableRows,
            'sortBy'         => 'asc',
            'orderBy'        => 'serialSort',
            'farms'          => $farms,
            'farmId'         => $farmId,
            'vendorId'       => $vendor_id,
            'currentPage'    => 1,
            'perPage'        => 50,
            'totalCount'     => count($tableRows),
            'pageCount'      => 1,
            'status'         => null,
            'showTotals'     => false,
        ]);
    }

    public function actionSaveWeekPayment(): \yii\web\Response
    {
        $this->requirePostRequest();
        $req = Craft::$app->getRequest();
        $db  = Craft::$app->getDb();

        // $orderId = (int)$req->getBodyParam('order_id');
        $farmId  = (int)$req->getBodyParam('farm_id');
        $weekEnd = (string)$req->getBodyParam('completed_week_end_date');
        $date    = (string)$req->getBodyParam('date');
        $amount  = (float)$req->getBodyParam('amount');
        $note    = (string)$req->getBodyParam('note');

        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->insert('{{%payments}}', [

                'completed_week_end_date' => $weekEnd,
            ])->execute();
            $paymentId = (int)Craft::$app->getDb()->getLastInsertID();

            $db->createCommand()->insert('{{%payment_details}}', [
                // 'order_id' => $orderId,
                'payment_id' => $paymentId,
                'farm_id'    => $farmId ?: null,
                'date'       => $date ?: null,
                'amount'     => $amount,
                'note'       => $note ?: null,
            ])->execute();

            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            return $this->asJson(['success' => false, 'error' => $e->getMessage()]);
        }

        if ($req->getAcceptsJson()) {
            return $this->asJson(['success' => true, 'paymentId' => $paymentId]);
        }

        return $this->redirect($req->getReferrer() ?: Craft::$app->getUrlManager()->getSiteUrl('v/payment-schedules'));
    }




    /**
     * Server-side processing for DataTables
     * Handles ajax requests for order list table
     */
    public function actionGetOrdersData()
    {
        $this->requireAcceptsJson();

        $request = Craft::$app->request;

        // DataTables parameters
        $draw = $request->getParam('draw', 1);
        $start = (int) $request->getParam('start', 0);
        $length = (int) $request->getParam('length', 30);
        $searchValue = $request->getParam('search')['value'] ?? '';
        $orderColumnIndex = $request->getParam('order')[0]['column'] ?? 0;
        $orderDir = $request->getParam('order')[0]['dir'] ?? 'asc';

        // Match monthly-sales behavior: accept vendorId param, fallback to logged-in vendor
        $vendorId = (int)$request->getParam('vendorId');
        if (empty($vendorId) && $this->vendor) {
            if (is_object($this->vendor)) {
                $vendorId = (int)(!empty($this->vendor->wc_vendor_id) ? $this->vendor->wc_vendor_id : $this->vendor->id);
            } elseif (is_array($this->vendor)) {
                $vendorId = (int)(!empty($this->vendor['wc_vendor_id']) ? $this->vendor['wc_vendor_id'] : ($this->vendor['id'] ?? 0));
            }
        }

        if (!$vendorId) {
            return $this->asJson([
                'draw' => $draw,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Vendor ID not found'
            ]);
        }

        // Column mapping for ordering
        $columns = [
            0 => 'id',
            2 => 'billing_first_name',
            3 => 'order_number',
            4 => 'item_name',
            5 => 'order_date',
            6 => 'item_cost',
            7 => 'quantity',
            8 => 'total_amount',
            9 => 'shipping_method',
            10 => 'billing_address',
            11 => 'billing_city',
            12 => 'billing_state_code',
            13 => 'billing_postcode',
            14 => 'customer_note',
            15 => 'order_status',
        ];

        $orderColumn = $columns[$orderColumnIndex] ?? 'order_date';

        // Optional farm filter
        $farmId = (int)$request->getParam('farmId');

        // Base query
        $query = (new \yii\db\Query())
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vendorId]);

        if ($farmId) {
            $query->andWhere(['farm_id' => $farmId]);
        }

        // Apply search filter
        if (!empty($searchValue)) {
            $query->andWhere([
                'or',
                ['like', 'billing_first_name', $searchValue],
                ['like', 'billing_last_name', $searchValue],
                ['like', 'order_number', $searchValue],
                ['like', 'item_name', $searchValue],
                ['like', 'billing_email', $searchValue],
                ['like', 'billing_address', $searchValue],
                ['like', 'billing_city', $searchValue],
                ['like', 'billing_postcode', $searchValue],
                ['like', 'customer_note', $searchValue],
                ['like', 'order_status', $searchValue],
            ]);
        }

        // Get total count (before pagination)
        $recordsFiltered = $query->count();

        // Get total records (without search filter, but with farm filter if set)
        $totalQuery = (new \yii\db\Query())
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vendorId]);
        if ($farmId) {
            $totalQuery->andWhere(['farm_id' => $farmId]);
        }
        $recordsTotal = $totalQuery->count();

        // Apply ordering
        $query->orderBy([$orderColumn => $orderDir === 'asc' ? SORT_ASC : SORT_DESC]);

        // Apply pagination
        $query->limit($length)->offset($start);

        // Execute query
        $orders = $query->all();

        // Format data for DataTables
        $data = [];
        foreach ($orders as $order) {
            $amt = floatval($order['item_cost'] ?? 0);
            $qty = floatval($order['quantity'] ?? 0);
            $totalAmt = $amt * $qty;

            // Truncate product name and notes for display
            $itemName = $order['item_name'] ?? '';
            $productShort = mb_strlen($itemName) > 30 ? mb_substr($itemName, 0, 30) . '...' : $itemName;

            $customerNote = $order['customer_note'] ?? '';
            $notesShort = mb_strlen($customerNote) > 30 ? mb_substr($customerNote, 0, 30) . '...' : $customerNote;

            // Build row data
            $rowData = [
                'DT_RowData' => [
                    'href' => UrlHelper::siteUrl('v/orders/order-details/' . $order['id']),
                    'ticket_status' => strtolower($order['ticket_status'] ?? ''),
                    'isticket' => $order['isticket'] ?? '0',
                ],
                'DT_RowClass' => (strtolower($order['ticket_status'] ?? '') == 'open') ? 'ticket-open' : '',
                'checkbox' => '<input type="checkbox" onclick="event.stopPropagation(); uncheckall(\'' . $vendorId . '\');" class="checkbox' . $vendorId . '"/>',
                'actions' => $this->renderActionButtons($order),
                'name' => '<a href="' . UrlHelper::siteUrl('v/orders/order-details/' . $order['id']) . '">'
                    . htmlspecialchars(($order['billing_first_name'] ?? '') . ' ' . ($order['billing_last_name'] ?? ''))
                    . '</a>',
                'order_number' => htmlspecialchars($order['order_number'] ?? ''),
                'product' => '<span class="product-short">' . htmlspecialchars($productShort) . '</span>'
                    . '<span class="product-full" style="display:none;">' . htmlspecialchars($itemName) . '</span>',
                'order_date' => $order['order_date'] ? date('d M Y', strtotime($order['order_date'])) : '',
                'price' => '$' . number_format($amt, 2),
                'quantity' => htmlspecialchars($order['quantity'] ?? ''),
                'total_amount' => '$' . number_format($totalAmt, 2),
                'shipping' => '---',
                'address' => htmlspecialchars($order['billing_address'] ?? $order['shipping_address'] ?? ''),
                'city' => htmlspecialchars($order['billing_city'] ?? $order['shipping_city'] ?? ''),
                'state' => htmlspecialchars($order['billing_state_code'] ?? $order['shipping_state_code'] ?? ''),
                'postcode' => htmlspecialchars($order['billing_postcode'] ?? $order['shipping_postcode'] ?? ''),
                'notes' => '<span class="notes-short">' . htmlspecialchars($notesShort) . '</span>'
                    . '<span class="notes-full" style="display:none;">' . htmlspecialchars($customerNote) . '</span>',
                'order_status' => htmlspecialchars($order['order_status'] ?? ''),
                'product_id' => $order['product_id'] ?? '',
                'email' => $order['billing_email'] ?? '',
                'rec_id' => $order['id'] ?? '',
                'run_name' => htmlspecialchars($order['order_status'] ?? ''),
            ];

            $data[] = $rowData;
        }

        return $this->asJson([
            'draw' => (int) $draw,
            'recordsTotal' => (int) $recordsTotal,
            'recordsFiltered' => (int) $recordsFiltered,
            'data' => $data
        ]);
    }

    /**
     * Helper method to render action buttons for each row
     */
    private function renderActionButtons($order): string
    {
        $isTicket = ($order['isticket'] ?? '0') == '1';

        if ($isTicket) {
            return '<svg height="24px" id="sendmessage" onclick="chkexistticket(\''
                . htmlspecialchars($order['order_number'] ?? '') . '\',\''
                . htmlspecialchars($order['id'] ?? '') . '\');" style="enable-background:new 0 0 512 512;cursor:pointer;" version="1.1" viewBox="0 0 512 512" width="24px" xml:space="preserve" xmlns="http://www.w3.org/2000/svg"><g><path d="M67,148.7c11,5.8,163.8,89.1,169.5,92.1c5.7,3,11.5,4.4,20.5,4.4c9,0,14.8-1.4,20.5-4.4c5.7-3,158.5-86.3,169.5-92.1c4.1-2.1,11-5.9,12.5-10.2c2.6-7.6-0.2-10.5-11.3-10.5H257H65.8c-11.1,0-13.9,3-11.3,10.5C56,142.9,62.9,146.6,67,148.7z"/><path d="M455.7,153.2c-8.2,4.2-81.8,56.6-130.5,88.1l82.2,92.5c2,2,2.9,4.4,1.8,5.6c-1.2,1.1-3.8,0.5-5.9-1.4l-98.6-83.2c-14.9,9.6-25.4,16.2-27.2,17.2c-7.7,3.9-13.1,4.4-20.5,4.4c-7.4,0-12.8-0.5-20.5-4.4c-1.9-1-12.3-7.6-27.2-17.2l-98.6,83.2c-2,2-4.7,2.6-5.9,1.4c-1.2-1.1-0.3-3.6,1.7-5.6l82.1-92.5c-48.7-31.5-123.1-83.9-131.3-88.1c-8.8-4.5-9.3,0.8-9.3,4.9c0,4.1,0,205,0,205c0,9.3,13.7,20.9,23.5,20.9H257h185.5c9.8,0,21.5-11.7,21.5-20.9c0,0,0-201,0-205C464,153.9,464.6,148.7,455.7,153.2z"/></g></svg>';
        } else {
            return '<svg height="24px" id="sendmessage" onclick="sendmessage(\''
                . htmlspecialchars($order['id'] ?? '') . '\',\''
                . htmlspecialchars($order['billing_email'] ?? '') . '\',\''
                . htmlspecialchars($order['order_number'] ?? '') . '\',\''
                . htmlspecialchars($order['billing_first_name'] ?? '') . '\',\''
                . htmlspecialchars($order['billing_last_name'] ?? '') . '\',\''
                . htmlspecialchars($order['order_date'] ?? '') . '\',\''
                . htmlspecialchars($order['order_status'] ?? '') . '\');" style="enable-background:new 0 0 512 512;cursor:pointer;" version="1.1" viewBox="0 0 512 512" width="24px" xml:space="preserve" xmlns="http://www.w3.org/2000/svg"><g><path d="M67,148.7c11,5.8,163.8,89.1,169.5,92.1c5.7,3,11.5,4.4,20.5,4.4c9,0,14.8-1.4,20.5-4.4c5.7-3,158.5-86.3,169.5-92.1c4.1-2.1,11-5.9,12.5-10.2c2.6-7.6-0.2-10.5-11.3-10.5H257H65.8c-11.1,0-13.9,3-11.3,10.5C56,142.9,62.9,146.6,67,148.7z"/><path d="M455.7,153.2c-8.2,4.2-81.8,56.6-130.5,88.1l82.2,92.5c2,2,2.9,4.4,1.8,5.6c-1.2,1.1-3.8,0.5-5.9-1.4l-98.6-83.2c-14.9,9.6-25.4,16.2-27.2,17.2c-7.7,3.9-13.1,4.4-20.5,4.4c-7.4,0-12.8-0.5-20.5-4.4c-1.9-1-12.3-7.6-27.2-17.2l-98.6,83.2c-2,2-4.7,2.6-5.9,1.4c-1.2-1.1-0.3-3.6,1.7-5.6l82.1-92.5c-48.7-31.5-123.1-83.9-131.3-88.1c-8.8-4.5-9.3,0.8-9.3,4.9c0,4.1,0,205,0,205c0,9.3,13.7,20.9,23.5,20.9H257h185.5c9.8,0,21.5-11.7,21.5-20.9c0,0,0-201,0-205C464,153.9,464.6,148.7,455.7,153.2z"/></g></svg>';
        }
    }



    public function actionPaypalCallback(): Response
    {
        Craft::info('[PayPal] Callback hit', __METHOD__);

        try {
            // Keep it simple; if you still want these, uncomment:
            // $this->requirePostRequest();
            // $this->requireAcceptsJson();

            $req = Craft::$app->getRequest();
            $raw = (string)$req->getRawBody();
            Craft::info('[PayPal] Raw body: ' . (mb_strlen($raw) > 4000 ? (mb_substr($raw, 0, 4000) . '…[truncated]') : $raw), __METHOD__);

            $data = Json::decode($raw) ?? [];
            Craft::info('[PayPal] Parsed JSON: ' . Json::encode($data), __METHOD__);

            $cartNumber    = $data['cartNumber'] ?? null;
            $paypalOrderId = $data['orderID']    ?? null;

            if (!$cartNumber) {
                return $this->asJson(['ok' => false, 'error' => 'Missing cartNumber'])->setStatusCode(400);
            }

            /** @var Order|null $order */
            $order = Order::find()->number($cartNumber)->one();
            if (!$order) {
                return $this->asJson(['ok' => false, 'error' => 'Order not found'])->setStatusCode(404);
            }
            if ($order->isCompleted || $order->getPaidStatus() === Order::PAID_STATUS_PAID) {
                Craft::info("[PayPal] Order {$order->id} already completed/paid; skipping", __METHOD__);
                return $this->asJson([
                    'ok'         => true,
                    'completed'  => true,
                    'orderId'    => $order->id,
                    'paidStatus' => $order->getPaidStatus(),
                    'totalPaid'  => $order->getTotalPaid(),
                    'totalPrice' => $order->getTotalPrice(),
                ]);
            }

            // Ensure a gateway id (fallback to a PayPal gateway if missing)
            if (!$order->gatewayId) {
                foreach (Commerce::getInstance()->getGateways()->getAllGateways() as $g) {
                    if ($g->handle === 'paypalCheckout' || stripos($g->handle, 'paypal') !== false) {
                        $order->gatewayId = (int)$g->id;
                        break;
                    }
                }
            }

            // Amounts & currency (no FX here; keep 1:1 for simplicity)
            $orderTotal      = (float)$order->getTotalPrice();
            $orderCurrency   = $order->currency;
            $paymentCurrency = $order->paymentCurrency ?: $orderCurrency;

            // Build a reference we can de-duplicate on
            $reference = (string)($paypalOrderId ?: ('paypal-' . $order->number));

            // Idempotency: if a tx with this reference already exists for this order, skip creating another
            $exists = (new Query())
                ->from('{{%commerce_transactions}}')
                ->where(['orderId' => $order->id, 'reference' => $reference])
                ->exists();

            if (!$exists) {
                $tx = new Transaction();
                $tx->orderId         = (int)$order->id;
                $tx->gatewayId       = (int)($order->gatewayId ?? 0);
                $tx->type            = TransactionRecord::TYPE_PURCHASE;      // counts toward totalPaid
                $tx->status          = TransactionRecord::STATUS_SUCCESS;     // must be success
                $tx->amount          = $orderTotal;                            // base currency amount
                $tx->paymentAmount   = $orderTotal;                            // assuming rate 1.0
                $tx->currency        = $orderCurrency;
                $tx->paymentCurrency = $paymentCurrency;
                $tx->paymentRate     = 1.0;
                $tx->reference       = $reference;
                $tx->message         = 'PayPal (simple purchase)';

                if (!Commerce::getInstance()->getTransactions()->saveTransaction($tx)) {
                    Craft::error('[PayPal] saveTransaction failed: ' . Json::encode($tx->getErrors()), __METHOD__);
                    return $this->asJson(['ok' => false, 'error' => 'Failed to save transaction'])->setStatusCode(500);
                }
                Craft::info("[PayPal] Transaction saved id={$tx->id}", __METHOD__);
            } else {
                Craft::info("[PayPal] Transaction with reference {$reference} already exists; skipping create", __METHOD__);
            }

            // VERY IMPORTANT:
            // Recompute paid fields & complete the order the Commerce way.
            // This will set datePaid/paidStatus and mark complete when fully paid.
            $order->setTransactions(null);         // clear cached transactions
            $order->updateOrderPaidInformation();  // persists order inside

            Craft::info("[PayPal] Order {$order->id} paidStatus={$order->getPaidStatus()} isCompleted=" . (int)$order->isCompleted, __METHOD__);

            return $this->asJson([
                'ok'         => true,
                'completed'  => (bool)$order->isCompleted,
                'orderId'    => $order->id,
                'paidStatus' => $order->getPaidStatus(),
                'totalPaid'  => $order->getTotalPaid(),
                'totalPrice' => $order->getTotalPrice(),
            ]);
        } catch (\Throwable $e) {
            Craft::error('[PayPal] Exception: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), __METHOD__);
            return $this->asJson([
                'ok' => false,
                'error' => 'Server error',
                'exception' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ])->setStatusCode(500);
        }
    }
    public function actionCoupons(): Response
    {
        $this->requireLogin();

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        // URL pattern: /v/farms/<farmId>/coupons
        // segments = ['v','farms','123','coupons']
        $segments = Craft::$app->request->getSegments();
        $farmId   = isset($segments[2]) ? (int)$segments[2] : null;

        if (!$farmId) {
            throw new NotFoundHttpException('Farm not found.');
        }

        // Base coupon query
        $query = (new Query())
            ->select([
                'id',
                'farmId',
                'code',
                'description',
                'discountType',
                'discountAmount',
                'maxRedemptions',
                'perUserLimit',
                'validFrom',
                'validTo',
                'isActive',
                'dateCreated',
            ])
            ->from('{{%coupon}}')
            ->where(['farmId' => $farmId])
            ->orderBy(['dateCreated' => SORT_DESC]);

        $coupons = $query->all();

        return $this->renderTemplate('_vendor/coupon/index.twig', [
            'page'    => 'coupons',
            'farmId'  => $farmId,
            'coupons' => $coupons,
        ]);
    }
    public function actionSaveCoupon(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $request = Craft::$app->getRequest();
        $currentUser = Craft::$app->getUser()->getIdentity();

        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        $farmId   = (int)$request->getBodyParam('farmId');
        $couponId = (int)$request->getBodyParam('couponId');

        if (!$farmId) {
            throw new BadRequestHttpException('Missing farmId.');
        }

        $code           = trim((string)$request->getBodyParam('code'));
        $description    = (string)$request->getBodyParam('description');
        $discountType   = $request->getBodyParam('discountType', 'percent');
        $discountAmount = (float)$request->getBodyParam('discountAmount', 0);

        $maxRedemptions = $request->getBodyParam('maxRedemptions');
        $perUserLimit   = $request->getBodyParam('perUserLimit');
        $validFrom      = $request->getBodyParam('validFrom');
        $validTo        = $request->getBodyParam('validTo');
        $isActive       = (bool)$request->getBodyParam('isActive', false);

        if ($code === '') {
            Craft::$app->getSession()->setError('Coupon code is required.');
            $suffix = $couponId ? "/{$couponId}/edit" : '/new';
            return $this->redirect("v/farms/{$farmId}/coupons{$suffix}");
        }

        $maxRedemptions = ($maxRedemptions !== '' && $maxRedemptions !== null)
            ? (int)$maxRedemptions
            : null;

        $perUserLimit = ($perUserLimit !== '' && $perUserLimit !== null)
            ? (int)$perUserLimit
            : null;

        $validFromDt = $validFrom ? ($validFrom . ' 00:00:00') : null;
        $validToDt   = $validTo   ? ($validTo   . ' 23:59:59') : null;

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();

        try {
            if ($couponId) {
                // UPDATE existing
                $db->createCommand()
                    ->update('{{%coupon}}', [
                        'code'           => $code,
                        'description'    => $description,
                        'discountType'   => $discountType,
                        'discountAmount' => $discountAmount,
                        'maxRedemptions' => $maxRedemptions,
                        'perUserLimit'   => $perUserLimit,
                        'validFrom'      => $validFromDt,
                        'validTo'        => $validToDt,
                        'isActive'       => $isActive ? 1 : 0,
                        'dateUpdated'    => new Expression('NOW()'),
                    ], [
                        'id'     => $couponId,
                        'farmId' => $farmId,
                    ])
                    ->execute();

                Craft::$app->getSession()->setNotice('Coupon updated successfully.');
            } else {
                // INSERT new
                $db->createCommand()
                    ->insert('{{%coupon}}', [
                        'farmId'         => $farmId,
                        'code'           => $code,
                        'description'    => $description,
                        'discountType'   => $discountType,
                        'discountAmount' => $discountAmount,
                        'maxRedemptions' => $maxRedemptions,
                        'perUserLimit'   => $perUserLimit,
                        'validFrom'      => $validFromDt,
                        'validTo'        => $validToDt,
                        'isActive'       => $isActive ? 1 : 0,
                        'dateCreated'    => new Expression('NOW()'),
                        'dateUpdated'    => new Expression('NOW()'),
                        'uid'            => Craft::$app->getSecurity()->generateRandomString(36),
                    ])
                    ->execute();

                Craft::$app->getSession()->setNotice('Coupon created successfully.');
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Craft::error('Failed to save coupon: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getSession()->setError('Failed to save coupon.');
            $suffix = $couponId ? "/{$couponId}/edit" : '/new';
            return $this->redirect("v/farms/{$farmId}/coupons{$suffix}");
        }

        return $this->redirect("v/farms/{$farmId}/coupons");
    }

    public function actionEditCoupon(int $farmId, int $couponId): Response
    {
        $this->requireLogin();

        $currentUser = Craft::$app->getUser()->getIdentity();
        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        $coupon = (new Query())
            ->from('{{%coupon}}')
            ->where(['id' => $couponId, 'farmId' => $farmId])
            ->one();

        if (!$coupon) {
            throw new NotFoundHttpException('Coupon not found.');
        }

        return $this->renderTemplate('_vendor/coupon/create', [
            'page'   => 'coupons',
            'farmId' => $farmId,
            'coupon' => $coupon,
        ]);
    }
    public function actionDeleteCoupon(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();

        $request = Craft::$app->getRequest();
        $currentUser = Craft::$app->getUser()->getIdentity();

        if (!$currentUser) {
            throw new ForbiddenHttpException('Login required');
        }

        $farmId   = (int)$request->getBodyParam('farmId');
        $couponId = (int)$request->getBodyParam('couponId');

        if (!$farmId || !$couponId) {
            throw new BadRequestHttpException('Missing farmId or couponId.');
        }

        try {
            Craft::$app->getDb()->createCommand()
                ->delete('{{%coupon}}', [
                    'id'     => $couponId,
                    'farmId' => $farmId,
                ])
                ->execute();

            Craft::$app->getSession()->setNotice('Coupon deleted.');
        } catch (\Throwable $e) {
            Craft::error('Failed to delete coupon: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getSession()->setError('Failed to delete coupon.');
        }

        return $this->redirect("v/farms/{$farmId}/coupons");
    }
    public function actionCouponsApply(): ?Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $code    = trim((string)$request->getBodyParam('code'));

        $cart = Commerce::getInstance()->getCarts()->getCart();
        if (!$cart) {
            Craft::$app->getSession()->setError('No active cart found.');
            return $this->redirectToPostedUrl();
        }

        // Remove coupon if empty code
        if ($code === '') {
            $cart->setFieldValue('customCouponCode', null);

            if (!Craft::$app->getElements()->saveElement($cart)) {
                Craft::$app->getSession()->setError('Could not remove coupon.');
            } else {
                Craft::$app->getSession()->setNotice('Coupon removed.');
            }

            return $this->redirectToPostedUrl();
        }

        // Validate against your custom table
        $row = (new Query())
            ->from('{{%coupon}}')
            ->where([
                'code'     => $code,
                'isActive' => 1,
            ])
            ->one();

        if (!$row) {
            Craft::$app->getSession()->setError('Coupon is not valid.');
            return $this->redirectToPostedUrl();
        }

        // TODO: add date / limit checks if you want:
        //   $row['validFrom'], $row['validTo'], $row['maxRedemptions'], etc.

        // Save to custom order field
        $cart->setFieldValue('customCouponCode', $code);

        if (!Craft::$app->getElements()->saveElement($cart)) {
            Craft::$app->getSession()->setError('Could not apply coupon.');
            return $this->redirectToPostedUrl();
        }
           if ($cart->hasErrors('customCouponCode')) {
        return $this->asModelFailure(
            $cart,
            \Craft::t('site', 'Unable to apply this coupon.'),
            'cart' // route param name Twig will use
        );
    }

        Craft::$app->getSession()->setNotice('Coupon applied.');
        return $this->redirectToPostedUrl();
    }

    /**
     * Get unallocated orders as JSON for DataTables server-side processing
     */
    public function actionGetUnallocatedOrdersAsJson()
    {
        $this->requirePostRequest();
        Craft::$app->response->format = \yii\web\Response::FORMAT_JSON;

        // Debug: Log vendor information
        if (!$this->vendor) {
            \Craft::error('Vendor is null in actionGetUnallocatedOrdersAsJson', __METHOD__);
            return [
                'draw' => 0,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Vendor not found - vendor object is null'
            ];
        }

        // Try multiple ways to get vendor ID
        $vendorId = null;
        if (is_object($this->vendor)) {
            $vendorId = $this->vendor->wc_vendor_id ?? $this->vendor->id ?? null;
        } elseif (is_array($this->vendor)) {
            $vendorId = $this->vendor['wc_vendor_id'] ?? $this->vendor['id'] ?? null;
        }

        if (!$vendorId) {
            \Craft::error('Vendor ID not found. Vendor type: ' . gettype($this->vendor) . ', Vendor data: ' . print_r($this->vendor, true), __METHOD__);
            return [
                'draw' => 0,
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'error' => 'Vendor not found - wc_vendor_id missing (check logs)'
            ];
        }

        $request = Craft::$app->getRequest();
        $draw = $request->post('draw');
        $start = $request->post('start', 0);
        $length = $request->post('length', 10);
        $searchValue = $request->post('search')['value'] ?? '';
        $orderColumnIndex = $request->post('order')[0]['column'] ?? 0;
        $orderColumnDir = $request->post('order')[0]['dir'] ?? 'desc';
        $columns = $request->post('columns');
        $orderColumnName = $columns[$orderColumnIndex]['data'] ?? 'order_date';

        // Validate column name to prevent SQL injection
        $allowedColumns = ['id', 'order_date', 'order_number', 'billing_first_name', 'billing_last_name',
                          'item_name', 'tracking_code', 'order_status', 'ticket_status', 'billing_city',
                          'billing_postcode', 'customer_note', 'item_cost', 'quantity', 'order_total_amount'];
        if (!in_array($orderColumnName, $allowedColumns)) {
            $orderColumnName = 'order_date';
        }

        // Base query
        $query = (new \yii\db\Query())
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', 'Cancelled'])
            ->andWhere(['!=', 'order_status', 'Delivered'])
            ->andWhere(['!=', 'order_status', 'Closed'])
            ->andWhere(['vendor_id' => $vendorId, 'runid' => '0'])
            ->andWhere(['archive' => '0']);

        // Total records before filtering
        $totalRecords = $query->count();

        // Add search filtering
        if (!empty($searchValue)) {
            $query->andWhere([
                'or',
                ['like', 'billing_first_name', $searchValue],
                ['like', 'billing_last_name', $searchValue],
                ['like', 'order_number', $searchValue],
                ['like', 'item_name', $searchValue],
                ['like', 'tracking_code', $searchValue],
            ]);
        }

        // Total records after filtering
        $filteredRecords = $query->count();

        // Add sorting
        $query->orderBy([$orderColumnName => ($orderColumnDir === 'asc' ? SORT_ASC : SORT_DESC)]);

        // Add pagination (-1 means all records)
        if ($length != -1) {
            $query->offset($start)->limit($length);
        }

        $orders = $query->all();

        $data = [];
        foreach ($orders as $order) {
            $itemCost = (float)($order['item_cost'] ?? 0);
            $shipCost = (float)($order['shipping_cost'] ?? 0);
            $discount = (float)($order['discount_amount'] ?? 0);
            $fee      = (float)($order['payment_fee_amount'] ?? 0);

            // For old orders without shipping breakdown (shipping_cost = 0), use stored order_total_amount
            // For new orders with shipping split, recalculate from components
            if ($shipCost > 0 || $discount > 0 || $fee > 0) {
                $lineTotal = $itemCost + $shipCost - $discount + $fee;
                $order['order_total_amount'] = number_format($lineTotal, 2, '.', '');
            }
            // else: keep the original order_total_amount from database

            $order['DT_RowId'] = 'row_' . $order['id'];
            // Add row class for ticket status
            if (isset($order['isticket']) && $order['isticket'] == '1') {
                $order['DT_RowClass'] = 'clickable-row';
                $order['DT_RowStyle'] = 'background: #b3ebce;';
            } else {
                $order['DT_RowClass'] = 'clickable-row';
            }
            $data[] = $order;
        }

        return [
            'draw' => (int)$draw,
            'recordsTotal' => (int)$totalRecords,
            'recordsFiltered' => (int)$filteredRecords,
            'data' => $data,
        ];
    }

    /**
     * Get orders for a specific run as JSON (for AJAX loading in run list expandable rows)
     */
    public function actionGetRunOrdersAsJson()
    {
        $this->requirePostRequest();
        Craft::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $vendorId = $this->vendor->wc_vendor_id ?? ($this->vendor['wc_vendor_id'] ?? null);

        if (!$this->vendor || !$vendorId) {
            return [
                'data' => [],
                'error' => 'Vendor not found'
            ];
        }

        $request = Craft::$app->getRequest();
        $runId = $request->post('runid');

        if (!$runId) {
            return [
                'data' => [],
                'error' => 'Run ID not provided'
            ];
        }

        // Query orders for this run
        $orders = (new \yii\db\Query())
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vendorId, 'runid' => $runId])
            ->andWhere(['!=', 'order_status', 'Cancelled'])
            ->orderBy(['order_date' => SORT_DESC])
            ->all();

        $data = [];
        foreach ($orders as $order) {
            $itemCost = (float)($order['item_cost'] ?? 0);
            $shipCost = (float)($order['shipping_cost'] ?? 0);
            $discount = (float)($order['discount_amount'] ?? 0);
            $fee      = (float)($order['payment_fee_amount'] ?? 0);

            // For old orders without shipping breakdown (shipping_cost = 0), use stored order_total_amount
            // For new orders with shipping split, recalculate from components
            if ($shipCost > 0 || $discount > 0 || $fee > 0) {
                $orderTotal = number_format($itemCost + $shipCost - $discount + $fee, 2, '.', '');
            } else {
                $orderTotal = $order['order_total_amount'] ?? '0';
            }

            $data[] = [
                'id' => $order['id'],
                'order_number' => $order['order_number'],
                'order_date' => $order['order_date'] ? date('M d, Y', strtotime($order['order_date'])) : '',
                'billing_first_name' => $order['billing_first_name'] ?? '',
                'billing_last_name' => $order['billing_last_name'] ?? '',
                'billing_email' => $order['billing_email'] ?? '',
                'billing_address' => $order['billing_address'] ?? '',
                'billing_city' => $order['billing_city'] ?? '',
                'billing_state_code' => $order['billing_state_code'] ?? '',
                'billing_postcode' => $order['billing_postcode'] ?? '',
                'shipping_address' => $order['shipping_address'] ?? '',
                'shipping_city' => $order['shipping_city'] ?? '',
                'shipping_state_code' => $order['shipping_state_code'] ?? '',
                'shipping_postcode' => $order['shipping_postcode'] ?? '',
                'item_name' => $order['item_name'] ?? '',
                'item_cost' => $order['item_cost'] ?? '0',
                'quantity' => $order['quantity'] ?? '',
                'order_total_amount' => $orderTotal,
                'order_status' => $order['order_status'] ?? '',
                'customer_note' => $order['customer_note'] ?? '',
                'isticket' => $order['isticket'] ?? '0',
            ];
        }

        return [
            'data' => $data,
            'count' => count($data),
        ];
    }

    /**
     * Search order runs and orders within runs
     * Searches by: run name, order number, customer name, email, phone, address, product name
     */
    public function actionSearchOrderRuns()
    {
        $this->requirePostRequest();
        Craft::$app->response->format = \yii\web\Response::FORMAT_JSON;

        // Get vendor ID - same way as other working functions
        if (!$this->vendor) {
            return [
                'success' => false,
                'runs' => [],
                'error' => 'Vendor not found'
            ];
        }

        // Get vendor entry ID (hc_order_runs.created_by uses vendor entry id)
        $vendorEntryId = null;
        if (is_object($this->vendor) && isset($this->vendor->id)) {
            $vendorEntryId = (int)$this->vendor->id;
        } elseif (is_array($this->vendor) && isset($this->vendor['id'])) {
            $vendorEntryId = (int)$this->vendor['id'];
        }

        if (!$vendorEntryId) {
            return [
                'success' => false,
                'runs' => [],
                'error' => 'Vendor ID not found'
            ];
        }

        $request = Craft::$app->getRequest();
        $searchTerm = trim($request->post('search', ''));

        if (strlen($searchTerm) < 2) {
            return [
                'success' => false,
                'runs' => [],
                'error' => 'Search term must be at least 2 characters'
            ];
        }

        // Escape search term for SQL LIKE
        $searchLike = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $searchTerm) . '%';

        // Use raw SQL for more reliable results (similar to getOrderRuns function)
        // First, get all run IDs for this vendor
        $vendorRunIdsSql = "SELECT id FROM hc_order_runs WHERE created_by = :vendorId";

        $vendorRunIds = Craft::$app->db->createCommand($vendorRunIdsSql)
            ->bindValue(':vendorId', $vendorEntryId)
            ->queryColumn();

        if (empty($vendorRunIds)) {
            return [
                'success' => true,
                'runs' => [],
                'searchTerm' => $searchTerm,
                'totalRuns' => 0,
            ];
        }

        $vendorRunIdsList = implode(',', array_map('intval', $vendorRunIds));

        // Find run IDs that have orders matching the search term (only within vendor's runs)
        $runsWithMatchingOrdersSql = "
            SELECT DISTINCT runid
            FROM hc_wc_orderlists
            WHERE runid IN ({$vendorRunIdsList})
            AND (
                order_number LIKE :search
                OR billing_first_name LIKE :search
                OR billing_last_name LIKE :search
                OR billing_email LIKE :search
                OR billing_phone LIKE :search
                OR billing_address LIKE :search
                OR billing_city LIKE :search
                OR billing_postcode LIKE :search
                OR shipping_address LIKE :search
                OR shipping_city LIKE :search
                OR shipping_postcode LIKE :search
                OR item_name LIKE :search
                OR customer_note LIKE :search
            )
        ";

        $runsWithMatchingOrders = Craft::$app->db->createCommand($runsWithMatchingOrdersSql)
            ->bindValue(':search', $searchLike)
            ->queryColumn();

        // Build run IDs list for SQL
        $runIdsList = !empty($runsWithMatchingOrders) ? implode(',', array_map('intval', $runsWithMatchingOrders)) : '0';

        // Get runs that match by name OR have matching orders
        $runsSql = "
            SELECT id, runname, facingname, run_status, deliverydate, created_at
            FROM hc_order_runs
            WHERE created_by = :vendorId
            AND (run_status IS NULL OR run_status = '' OR run_status NOT IN ('Delivered', 'Closed'))
            AND (
                runname LIKE :search
                OR facingname LIKE :search
                OR id IN ({$runIdsList})
            )
            ORDER BY id DESC
        ";

        $runs = Craft::$app->db->createCommand($runsSql)
            ->bindValues([':vendorId' => $vendorEntryId, ':search' => $searchLike])
            ->queryAll();

        // Get order counts and details for each run
        $results = [];
        foreach ($runs as $run) {
            $runId = $run['id'];
          

            // Check if run matched by name (not by orders)
            $runMatchedByName = (
                stripos($run['runname'] ?? '', $searchTerm) !== false ||
                stripos($run['facingname'] ?? '', $searchTerm) !== false
            );

            // Get total orders and quantity in run using raw SQL
            $countSql = "SELECT COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as qty
                         FROM hc_wc_orderlists
                         WHERE runid = :runid AND order_status != 'Cancelled'";
            $countResult = Craft::$app->db->createCommand($countSql)
                ->bindValue(':runid', $runId)
                ->queryOne();
            $totalOrders = $countResult['cnt'] ?? 0;
            $totalQty = $countResult['qty'] ?? 0;

            // Get last send date
            $lastSendSql = "SELECT date_created FROM hc_order_message_runs
                           WHERE runid = :runid ORDER BY id DESC LIMIT 1";
            $lastSend = Craft::$app->db->createCommand($lastSendSql)
                ->bindValue(':runid', $runId)
                ->queryScalar();

            // Get orders in this run
            // If run matched by name, get ALL orders; otherwise get only matching orders
            if ($runMatchedByName) {
                // Get all orders in this run
                $ordersSql = "SELECT * FROM hc_wc_orderlists
                             WHERE runid = :runid AND order_status != 'Cancelled'
                             ORDER BY order_date DESC";
                $matchingOrders = Craft::$app->db->createCommand($ordersSql)
                    ->bindValue(':runid', $runId)
                    ->queryAll();
            } else {
                // Get only orders matching the search term
                $ordersSql = "SELECT * FROM hc_wc_orderlists
                             WHERE runid = :runid
                             AND order_status != 'Cancelled'
                             AND (
                                 order_number LIKE :search
                                 OR billing_first_name LIKE :search
                                 OR billing_last_name LIKE :search
                                 OR billing_email LIKE :search
                                 OR billing_phone LIKE :search
                                 OR billing_address LIKE :search
                                 OR billing_city LIKE :search
                                 OR billing_postcode LIKE :search
                                 OR shipping_address LIKE :search
                                 OR shipping_city LIKE :search
                                 OR shipping_postcode LIKE :search
                                 OR item_name LIKE :search
                                 OR customer_note LIKE :search
                             )
                             ORDER BY order_date DESC";
                $matchingOrders = Craft::$app->db->createCommand($ordersSql)
                    ->bindValues([':runid' => $runId, ':search' => $searchLike])
                    ->queryAll();
            }

            $ordersData = [];
            foreach ($matchingOrders as $order) {
                $ordersData[] = [
                    'id' => $order['id'],
                    'order_number' => $order['order_number'],
                    'order_date' => $order['order_date'] ? date('M d, Y', strtotime($order['order_date'])) : '',
                    'billing_first_name' => $order['billing_first_name'] ?? '',
                    'billing_last_name' => $order['billing_last_name'] ?? '',
                    'billing_email' => $order['billing_email'] ?? '',
                    'billing_address' => $order['billing_address'] ?? '',
                    'billing_city' => $order['billing_city'] ?? '',
                    'billing_state_code' => $order['billing_state_code'] ?? '',
                    'billing_postcode' => $order['billing_postcode'] ?? '',
                    'shipping_address' => $order['shipping_address'] ?? '',
                    'shipping_city' => $order['shipping_city'] ?? '',
                    'shipping_state_code' => $order['shipping_state_code'] ?? '',
                    'shipping_postcode' => $order['shipping_postcode'] ?? '',
                    'item_name' => $order['item_name'] ?? '',
                    'quantity' => $order['quantity'] ?? '',
                    'order_total_amount' => $order['order_total_amount'] ?? '0',
                    'order_status' => $order['order_status'] ?? '',
                    'customer_note' => $order['customer_note'] ?? '',
                ];
            }

            $results[] = [
                'id' => $run['id'],
                'runname' => $run['runname'],
                'facingname' => $run['facingname'],
                'run_status' => $run['run_status'],
                'totorders' => $totalOrders,
                'totqty' => $totalQty,
                'dtsend' => $lastSend,
                'matchingOrders' => $ordersData,
                'matchingOrdersCount' => count($ordersData),
            ];
        }

        return [
            'success' => true,
            'runs' => $results,
            'searchTerm' => $searchTerm,
            'totalRuns' => count($results),
        ];
    }

}
