<?php

namespace modules\hacmod\controllers;
// namespace craft\helpers;

use Craft;
use Yii;
use GuzzleHttp\Client;
use craft\base\Component;
use craft\elements\Entry;
use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Variant;
// use Stringy\Stringy as BaseStringy;
use yii\db\Query;



class CraftController extends Component
{
    // private $apiUrl = 'https://halfacow.farm/';
    // // private $apiUrl = 'https://halfacow.farm/wp-json/wc/v3/';
    // private $consumerKey = 'ck_4bdd8a436c205129c26ff907efe966e16a25462d';
    // private $consumerSecret = 'cs_d335712c5f4f4d6a02ecab114b245bf90ef7b56c';

    private $currentUser;
    private $vendor;
    
    public function init(): void
    {
        parent::init();
        $this->currentUser = Craft::$app->getUser()->getIdentity();
        $this->vendor = $this->currentUser->vendorId->one();
        // dd($this->vendor);
    }

    // public function actionSendEmail()
    // {
    //     $view               = Craft::$app->getView();
    //     $name              = 'abelomada';
    //     $email              = 'abel@omadaone.com'; //'nathaniel@omadaone.com';
    //     $subject            = 'My Email Subject2'; //$view->renderString($messageSubject, $variables, View::TEMPLATE_MODE_SITE);
    //     $html               = 'My Message'; //$view->renderTemplate($template,$variables , View::TEMPLATE_MODE_SITE);
    
    //     $mail = Craft::$app
    //         ->getMailer()
    //         ->compose()
    //         // ->setFrom('');
    //         ->setTo($email,$name)
    //         // ->setReplyTo('')
    //         ->setSubject($subject)
    //         ->setHtmlBody($html)
    //         // ->setTextBody($content)
    //         ->send();
    //     if(!$mail){
    //         return "There was a problem with your submission, please check the form and try again!"; 
    //     } else {
    //         return "Send Successfully!";
    //     }
    // }

    public function actionCreateRun($runinfo)
    {
        $runname = $runinfo['runname'];
        $runface = $runinfo['runface'];
        $abattoirdate = $runinfo['abattoirdate'];
        $butcherdate = $runinfo['butcherdate'];
        $deliverydate = $runinfo['deliverydate'];
        $token = Commerce::getInstance()->getCarts()->generateCartNumber(); //$runinfo['deliverydate'];
       
        $command = Craft::$app->db->createCommand()->insert('hc_order_runs', array(
            'runname'    => $runname,
            'facingname'    => $runface,
            'abattoirdate'    => $abattoirdate,
            'butcherdate'    => $butcherdate,
            'deliverydate'    => $deliverydate,
            'token' =>  $token, 
            'created_by' => $this->vendor->id
        ));
        $command->execute();

        return "Created Run Successfully";
    }

    public function getOrderRunsall($vendorId)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['created_by' => $vendorId])
            ->andWhere(['not in', 'run_status', ['Delivered', 'Closed']])
            ->orderBy('id DESC');
           
        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }

    public function getOrderRuns($vendorId)
    {
       // $query = Craft::$app->db->createCommand("select *,(select count(*) from hc_wc_orderlists where runid=t1.id ) as totorders from hc_order_runs t1 where created_by='".$vendorId."' and run_status != 'Delivered' order by totorders, id desc")->queryAll();

        $query = Craft::$app->db->createCommand("
            SELECT *, 
                (SELECT COUNT(*) 
                    FROM hc_wc_orderlists 
                    WHERE runid = t1.id) AS totorders
            FROM hc_order_runs t1
            WHERE created_by = :vendorId 
            AND run_status != 'Delivered'
            ORDER BY id DESC
        ")->bindValues([':vendorId' => $vendorId])->queryAll();
        return $query;

    }

    public function getMyOrderRuns($vendorId,$RunId)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_order_runs')
            ->where(['created_by' => $vendorId])
            ->andwhere(['id' => $RunId]);
           
        $orders = $query->one(); // Execute the query to get orders
        return $orders;
    }

    
           
    public function getAllBusinsess()
    {
    //get list of available businesses to connect with
        $businesses = Entry::find()->section('businesses')
        ->status(null)
        ->id(['not', $business->id])
        ->type(['not', $business->type->handle])
        ->orderBy('title ASC')
        ->all();
        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }

  
    public function getOrderRunslistall($vendorId)
    {
        $query = Craft::$app->db->createCommand("SELECT id,runname,run_status ,(select count(*) from hc_wc_orderlists as t2 where runid = t1.id ) as totorders,(select COALESCE(sum(quantity),0) from hc_wc_orderlists as t2 where runid = t1.id ) as totqty,(SELECT date_created FROM hc_order_message_runs where runid=t1.id order by id desc limit 1) as dtsend FROM hc_order_runs as t1 where t1.created_by='".$vendorId."' order by id desc")->queryAll();
        return $query;
    }

    public function getAllCustomerOrders($vendorId)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';
        $str3 = 'Closed';
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', $str1])
            ->andwhere(['!=', 'order_status', $str2])
            ->andwhere(['!=', 'order_status', $str3])
            ->andWhere(['vendor_id' => $vendorId,'runid' => '0'])
            ->andWhere(['archive' => '0'])
            // ->andWhere(['between', 'order_date', "2024-01-01 00:00", "2050-12-31 00:00" ])
            ->orderby('order_date DESC');

        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }
    

    public function getAllOrdersperVendor($vendorId)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            // ->where(['!=', 'order_status', $str1])
            // ->andwhere(['!=', 'order_status', $str2])
            // ->andWhere(['vendor_id' => $vendorId,'runid' => '0'])
            // ->andWhere(['vendor_id' => $vendorId])
            ->andWhere(['vendor_id' => $vendorId])
            ->andWhere(['archive' => '0'])
            // ->andWhere(['between', 'order_date', "2024-01-01 00:00", "2050-12-31 00:00" ])
            ->orderby('order_date DESC');

        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }

    public function getOrderById($orderId, $vendorId)
    {
        return (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $orderId])
            ->andWhere(['vendor_id' => $vendorId])
            ->andWhere(['archive' => '0'])
            ->one();
    }

    public function getAllVendorCustomerOrders()
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_number', 'undefined'])
            ->andWhere(['archive' => '0'])
            ->orderby('YEAR(order_date) DESC, MONTH(order_date) DESC, DAY(order_date) DESC');
            // ->limit('50');
        $orders = $query->all();
        return $orders;

        // $query = Craft::$app->db->createCommand("SELECT * ,(case when isnull(item_cost, '') = '' then '0' else item_cost end) as total_cost, (case when isnull(quantity, '') = '' then '0' else quantity end) as aquantity from hc_wc_orderlists  order by order_date desc")->queryAll();
        // return $query;
    }

    public function getAllCustomers()
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_number', 'undefined'])
            ->andWhere(['archive' => '0'])
            ->orderby('order_date DESC')
            // ->limit('50');
            ->groupBy('billing_email');
        $orders = $query->all();
        return $orders;
    }

    public function getAllVendors()
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_number', 'undefined'])
            ->andWhere(['archive' => '0'])
            ->orderby('order_date DESC NULLS FIRST')
            // ->limit('50');
            ->groupBy('vendor_id');
        $orders = $query->all();
        return $orders;
    }

    public function getAllSendMessageperVendor($vendorId)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_customer_sendmessage')
            ->andWhere(['vendor_id' => $vendorId])
            ->orderby('id DESC');
        $orders = $query->all(); 
        return $orders;
    }

    public function getCustomerOrders($vendorId,$recid)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id'=> $recid])
            ->andWhere(['vendor_id' => $vendorId])
            ->andWhere(['archive' => '0'])
            ->orderby('order_date DESC');

        $orders = $query->one(); // Execute the query to get orders
        return $orders;
    }
    public function getAllCustomerOrdersRun($vendorId,$runid)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';
        // $query = (new Query())
        //     ->select('*')
        //     ->from('hc_wc_orderlists')
        //     ->where(['!=', 'order_status', $str1])
        //     ->andwhere(['!=', 'order_status', $str2])
        //     ->andWhere(['vendor_id' => $vendorId])
        //     ->andWhere(['runid' => $runid])
        //     ->andWhere(['archive' => '0'])
        //     ->orderby('order_date DESC');

        // $orders = $query->all(); // Execute the query to get orders
        // return $orders;

        $orders = Craft::$app->db->createCommand("
            SELECT * 
            FROM hc_wc_orderlists
            WHERE order_status != :status1 
            AND order_status != :status2 
            AND order_status != :status3
            AND vendor_id = :vendorId 
            AND runid = :runid 
            AND archive = '0'
            ORDER BY order_date DESC
        ")->bindValues([
            ':status1' => $str1,
            ':status2' => $str2,
            ':status3' => $str3,
            ':vendorId' => $vendorId,
            ':runid' => $runid,
        ])->queryAll();

        return $orders;

    }

    public function getTotalCustomerOrdersRun($vendorId)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';
        $query = (new Query())
            ->select('sum(item_cost + shipping_cost - discount_amount + payment_fee_amount) as total, count(order_total_amount) as count')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', $str1])
            ->andwhere(['!=', 'order_status', $str2])
            ->andwhere(['!=', 'order_status', $str3])
            ->andWhere(['archive' => '0'])
            ->andWhere(['vendor_id' => $vendorId,'runid' => '0']);
        $orders = $query->one(); // Execute the query to get orders
        return $orders;
    }

    public function getSummaryCustomerOrdersRun($vendorId,$runId)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';
       // $vendorId =
       if ($runId=='all') {
        $runId='0';
       }
        $query = (new Query())
            ->select('item_name, count(id) as total_item, sum(quantity) as sum_qty')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', $str1])
            ->andwhere(['!=', 'order_status', $str2])
            ->andwhere(['!=', 'order_status', $str3])
            ->andWhere(['vendor_id' => $vendorId,'runid' => $runId])
            ->andWhere(['archive' => '0'])
            ->groupBy('item_name')
            ->orderby('order_date DESC');
            
        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }

    public function getWholeAnimalPortionTotals($vendorId, $runId = 'all')
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $str3 = 'Closed';

        if ($runId === 'all') {
            $runId = '0';
        }

        $rows = (new Query())
            ->select(['item_name', 'metadata', 'quantity'])
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', $str1])
            ->andWhere(['!=', 'order_status', $str2])
            ->andWhere(['!=', 'order_status', $str3])
            ->andWhere(['vendor_id' => $vendorId, 'runid' => $runId])
            ->andWhere(['archive' => '0'])
            ->all();

        $portionTotals = [
            '8' => 0.0, // 1/8
            '4' => 0.0, // 1/4
            '2' => 0.0, // 1/2
            '1' => 0.0, // whole
        ];

        $itemNames = [];
        $lineCount = 0;
        $qtyTotal = 0.0;

        foreach ($rows as $row) {
            $itemName = (string)($row['item_name'] ?? '');
            $metadata = (string)($row['metadata'] ?? '');
            $portionKey = $this->detectWholeAnimalPortionKey($metadata, $itemName);

            if ($portionKey === null) {
                continue;
            }

            $qty = $this->parseNumericQuantity($row['quantity'] ?? null);
            $portionTotals[$portionKey] += $qty;
            $lineCount++;
            $qtyTotal += $qty;

            if ($itemName !== '') {
                $itemNames[$itemName] = true;
            }
        }

        $portionDisplay = [
            '8' => $this->formatWholeAnimalNumber($portionTotals['8']),
            '4' => $this->formatWholeAnimalNumber($portionTotals['4']),
            '2' => $this->formatWholeAnimalNumber($portionTotals['2']),
            '1' => $this->formatWholeAnimalNumber($portionTotals['1']),
        ];

        return [
            'count' => $lineCount,
            'sumQty' => $qtyTotal,
            'portions' => $portionTotals,
            'portionDisplay' => $portionDisplay,
            'formatted' => '1/8: ' . $portionDisplay['8'] .
                ' | 1/4: ' . $portionDisplay['4'] .
                ' | 1/2: ' . $portionDisplay['2'] .
                ' | Whole: ' . $portionDisplay['1'],
            'itemNames' => array_keys($itemNames),
        ];
    }

    private function detectWholeAnimalPortionKey(string $metadata, string $itemName): ?string
    {
        $meta = strtolower($metadata);
        $name = strtolower($itemName);

        // Prefer metadata when available (most reliable signal for whole-animal choices).
        if ($meta !== '') {
            if (preg_match('/packed\s*for\s*eighth|\b1\s*\/\s*8\b|\beighth\b|\b8th\b/', $meta)) {
                return '8';
            }
            if (preg_match('/packed\s*for\s*quarter|\b1\s*\/\s*4\b|\bquarter\b|\bqtr\b/', $meta)) {
                return '4';
            }
            if (preg_match('/packed\s*for\s*half|\b1\s*\/\s*2\b|\bhalf\b/', $meta)) {
                return '2';
            }
            if (preg_match('/packed\s*for\s*whole|\bwhole\b/', $meta)) {
                return '1';
            }
        }

        // Fallback to item name only when it looks like a whole-animal/share product.
        $hasWholeAnimalContext = (bool)preg_match('/\b(whole\s*animal|share|portion)\b/', $name);
        if (!$hasWholeAnimalContext) {
            return null;
        }

        if (preg_match('/\b1\s*\/\s*8\b|\beighth\b|\b8th\b/', $name)) {
            return '8';
        }
        if (preg_match('/\b1\s*\/\s*4\b|\bquarter\b|\bqtr\b/', $name)) {
            return '4';
        }
        if (preg_match('/\b1\s*\/\s*2\b|\bhalf\b/', $name)) {
            return '2';
        }
        if (preg_match('/\bwhole\b/', $name)) {
            return '1';
        }

        return null;
    }

    private function parseNumericQuantity($quantity): float
    {
        if (is_numeric($quantity)) {
            return (float)$quantity;
        }

        if (is_string($quantity)) {
            $decoded = json_decode($quantity, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                if (is_numeric($decoded)) {
                    return (float)$decoded;
                }

                if (is_array($decoded)) {
                    $sum = 0.0;
                    $found = false;
                    foreach ($decoded as $value) {
                        if (is_numeric($value)) {
                            $sum += (float)$value;
                            $found = true;
                        }
                    }
                    if ($found) {
                        return $sum;
                    }
                }
            }

            if (preg_match('/-?\d+(?:\.\d+)?/', $quantity, $match)) {
                return (float)$match[0];
            }
        }

        return 1.0;
    }

    private function formatWholeAnimalNumber(float $value): string
    {
        if (abs($value - round($value)) < 0.00001) {
            return (string)((int)round($value));
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    public function getTotalRunCustomerOrdersRun($vendorId,$runid)
    {
        $str1 = 'Cancelled';
        $str2 = 'Delivered';
        $query = (new Query())
            ->select('sum(item_cost + shipping_cost - discount_amount + payment_fee_amount) as total, count(order_total_amount) as count')
            ->from('hc_wc_orderlists')
            ->where(['!=', 'order_status', $str1])
            ->andwhere(['!=', 'order_status', $str2])
            ->andWhere(['vendor_id' => $vendorId])
            ->andWhere(['runid' => $runid])
            ->andWhere(['archive' => '0'])
            ->orderby('order_date DESC');

        $orders = $query->one(); // Execute the query to get orders
        return $orders;
    }

    public function getVendorCustomerOrders($uid,$runId,$tokenId)
    {
        $query = (new Query())
            ->select('product_seller, billing_first_name,tracking_code, billing_last_name, item_name, order_date, item_cost, quantity, order_total_amount, billing_address, order_number, billing_email, customer_note, custorder.id, custorder.product_id, custorder.order_status, shipping_address, addonsStatus, ticket_status', )
            ->from('hc_wc_orderlists custorder')
            //->innerJoin('hc_oderlists_orderrun_vendor vendorder', 'vendorder.recid = custorder.id')
            // ->where(['vendorder.token' => $tokenId])
            // ->where(['token' => $tokenId])
            ->where(['vendor_id' => $uid])
            ->andwhere(['runid' => $runId])
            ->andWhere(['archive' => '0'])
            ->orderby('order_date ASC');
           // ->groupby(['custorder.product_id','order_number'])
           // ->orderby('custorder.order_number ASC');
        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }
    
    public function getVendorMessages($uid,$runid)
    {
        $query = (new Query())
            ->select('message,date_created,run_status,order_status,order_number')
            ->from('hc_order_message_runs')
            ->where(['created_by' => $uid])
            ->andwhere(['runid' => $runid])
            ->orderby('id DESC');
        $orders = $query->all();
        return $orders;
    }

    public function makeHash($string)
    {
        $hashed = md5($string);
        return $hashed;
    }
    
    public function getAllCustomerOrdersDelivered($vendorId)
    {
        // $str1 = 'Cancelled';
        // $str2 = 'Delivered';
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            // ->where(['!=', 'order_status', $str1])
            // ->andwhere(['!=', 'order_status', $str2])
            ->andWhere(['vendor_id' => $vendorId,'runid' => '0'])
            ->andWhere(['archive' => '0'])
            ->orderby('billing_last_name ASC');;

        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }

    public function getDelivered($vendorId)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_delivered')
            ->where(['created_by' => $vendorId])
            ->orderBy('id DESC');
           
        $orders = $query->all(); // Execute the query to get orders
        return $orders;
    }
    
    public function getDeliveredProducts($vendorId)
    {
        // Get all delivered products with order details
        $query = (new Query())
            ->select([
                'o.*',
                'd.runname',
                'd.facingname',
                'd.archiveddate',
                'd.delivered_date',
                'd.runid as delivery_runid'
            ])
            ->from('hc_wc_orderlists o')
            ->leftJoin('hc_delivered d', 'd.recid = o.id')
            ->where(['o.vendor_id' => $vendorId])
            ->andWhere(['o.order_status' => 'Delivered'])
            ->orderBy('d.delivered_date DESC, o.id DESC');
           
        $products = $query->all();
        return $products;
    }
    
    public function getDeliveryDetails($orderId)
    {
        // Get single delivery with all details
        $query = (new Query())
            ->select([
                'o.*',
                'd.runname',
                'd.facingname',
                'd.archiveddate',
                'd.delivered_date',
                'd.runid as delivery_runid',
                'd.totalorders',
                'd.weightqty'
            ])
            ->from('hc_wc_orderlists o')
            ->leftJoin('hc_delivered d', 'd.recid = o.id')
            ->where(['o.id' => $orderId])
            ->one();
           
        return $query;
    }



    

    public function getAllCustomerOrdersCSVPacking($vendorId,$runid)
    {
        $vid = base64_decode($vendorId);
        $rid = base64_decode($runid);   
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid])
            ->andWhere(['archive' => '0'])
            ->orderby('item_name ASC');

        $orders = $query->all();
        if (!$orders) {
            return $orders;
        }

        $variantIds = [];
        foreach ($orders as $row) {
            $variantId = (int)($row['product_id'] ?? 0);
            if ($variantId > 0) {
                $variantIds[$variantId] = true;
            }
        }

        if (!$variantIds) {
            return $orders;
        }

        $variants = Variant::find()
            ->id(array_keys($variantIds))
            ->status(null)
            ->all();

        $variantById = [];
        foreach ($variants as $variant) {
            $variantById[$variant->id] = $variant;
        }

        $portionMap = [
            'whole' => '1',
            'half' => '2',
            'quarter' => '4',
            'eighth' => '8',
            '1' => '1',
            '2' => '2',
            '4' => '4',
            '8' => '8',
            '1/2' => '2',
            '1/4' => '4',
            '1/8' => '8',
        ];

        foreach ($orders as &$row) {
            $sku = '';
            $variantId = (int)($row['product_id'] ?? 0);
            $variant = $variantById[$variantId] ?? null;
            $product = $variant ? $variant->getProduct() : null;

            if ($product) {
                $typeHandle = $product->type->handle ?? '';
                if ($typeHandle === 'wholeAnimal') {
                    $metadata = strtolower(trim((string)($row['metadata'] ?? $row['metadeta'] ?? '')));
                    $portionKey = null;

                    if ($metadata !== '' && preg_match('/packing options:\\s*packed for\\s*([^|]+)/', $metadata, $m)) {
                        $raw = trim($m[1]);
                        if (preg_match('/\\b(1\\/8|1\\/4|1\\/2|whole|half|quarter|eighth|8|4|2|1)\\b/', $raw, $m2)) {
                            $portionKey = $portionMap[$m2[1]] ?? null;
                        } else {
                            $portionKey = $portionMap[$raw] ?? (ctype_digit($raw) ? $raw : null);
                        }
                    }

                    if (!$portionKey && $metadata !== '' && preg_match('/packed for\\s*([^|]+)/', $metadata, $m)) {
                        $raw = trim($m[1]);
                        if (preg_match('/\\b(1\\/8|1\\/4|1\\/2|whole|half|quarter|eighth|8|4|2|1)\\b/', $raw, $m2)) {
                            $portionKey = $portionMap[$m2[1]] ?? null;
                        } else {
                            $portionKey = $portionMap[$raw] ?? (ctype_digit($raw) ? $raw : null);
                        }
                    }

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
                            $sku = is_string($fieldValue) ? $fieldValue : (string)($fieldValue ?? '');
                        }
                    }
                } else {
                    $sku = $product->sku ?? '';
                }
            }

            $row['sku'] = $sku;
        }
        unset($row);

        return $orders;
    }

    public function getPrintPackingperSheet($vendorId,$runid,$uid)
    {
        $vid = base64_decode($vendorId);
        $rid = base64_decode($runid);  
        $uid = base64_decode($uid);  
        $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->where(['id' => $uid])
            ->andWhere(['vendor_id' => $vid])
            ->andWhere(['runid' => $rid])
            ->andWhere(['archive' => '0'])
            ->orderby('item_name ASC');

        $orders = $query->all(); 
        dd($orders);
        return $orders;
    }

    public function getAllCustTicket($userid)
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->Where(['user_id' => $userid])
            ->orderby('id DESC')
            ->groupBy('ticket_id , order_number');

        $orders = $query->all(); 
        return $orders;
    }

    public function getAllVendorTicket($vendorid)
    {
    
        $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->Where(['wc_vendorid' => $vendorid])
            // ->orderby('ticket_id  ASC')
            ->groupBy('ticket_id , order_number,tickettype')
            ->orderby('datesend  ASC');
            // ->groupBy('ticket_id , order_number, datesend');

        $orders = $query->all(); 

        return $orders;
    } 

    public function getAllTicketsMessages()
    {
        $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->groupBy('ticket_id , order_number,tickettype')
            ->orderby('datesend  ASC');
            // ->groupBy('ticket_id , order_number, datesend');

        $orders = $query->all(); 
        return $orders;
    } 

    public function getTicketCount($token)
    {
        $query = (new Query())
            ->select('count(*) as total')
            ->from('hc_ticket_message_orders')
            ->Where(['token' => $token]);

        $total = $query->all(); 
        return $total;
    } 
    public function getTicketLastMsg($token)
    {
        $query = (new Query())
            ->select('datesend')
            ->from('hc_ticket_message_orders')
            ->Where(['token' => $token])
            ->orderby('datesend desc');

        $total = $query->one(); 
        return $total;
    } 
    

    public function getTicket($token)
    {
        $query = (new Query())
        ->select('*')
        ->from('hc_ticket_message_orders')
        ->Where(['token' => $token]);

        $tickets = $query->all(); 
        return $tickets;
    }
    public function getTicketMessage($ticketid,$orderNumber)
    {
            $query = (new Query())
            ->select('*')
            ->from('hc_ticket_message_orders')
            ->Where(['ticket_id' => $ticketid])
            ->andWhere(['order_number' => $orderNumber])
            ->orderby('id DESC');

        $tickets = $query->all(); 
        return $tickets;
    } 

    public function getTicketOrder($id)
    {
            $query = (new Query())
            ->select('*')
            ->from('hc_wc_orderlists')
            ->Where(['id' => $id])
            ->andWhere(['archive' => '0']);

        $order = $query->all(); 
        return $order;
    } 
    

 public function getAllV2Orders($vendorid = null)
    {
        $query = (new Query())
            ->select('*')
            ->from('commerce_orders')
            ->orderBy('dateOrdered DESC');

        if (!empty($vendorid)) {
            // Add where condition only if vendorid is set and not empty
            $query->where(['customerId' => $vendorid]);
        }

        $orders = $query->all();
        return $orders;
    }

 public function getOrderStatuses($id = 0)
    {
        $query = (new Query())
            ->select('*')
            ->from('commerce_orderstatuses')
            ->Where(['id' => $id]);
           $orderStatus = $query->one(); 
        return $orderStatus;
    }


    public function actionGetOrderWithLineItems($orderId)
    {

          $results = (new Query())
        ->select([
            'o.id AS order_id',
            'o.total',
            'o.totalQty',
            'li.id AS lineitem_id',
            'li.orderId',
            'li.description'
        ])
        ->from(['o' => '{{%commerce_orders}}']) // handles prefix
        ->innerJoin(['li' => '{{%commerce_lineitems}}'], 'li.orderId = o.id')
        ->where(['o.id' => $orderId])
        ->all();

        return $results;
    }


    
    public function getProductInfo($id = 0)
    {
        // $query = (new Query())
        //     ->select('*')
        //     ->from('commerce_orderstatuses')
        //     ->Where(['id' => $id]);
        //    $orderStatus = $query->one(); 
        // return $orderStatus;

        return $id;
    }

    public function actionGetUnallocatedOrdersAsJson()
    {
        $this->requirePostRequest();
        Craft::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $vendorId = $this->vendor->wc_vendor_id;

        $request = Craft::$app->getRequest();
        $draw = $request->post('draw');
        $start = $request->post('start', 0);
        $length = $request->post('length', 10);
        $searchValue = $request->post('search')['value'] ?? '';
        $orderColumnIndex = $request->post('order')[0]['column'] ?? 0;
        $orderColumnDir = $request->post('order')[0]['dir'] ?? 'desc';
        $columns = $request->post('columns');
        $orderColumnName = $columns[$orderColumnIndex]['data'] ?? 'order_date';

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

        // Add pagination
        $query->offset($start)->limit($length);

        $orders = $query->all();
        
        $data = [];
        foreach ($orders as $order) {
            // You might need to format data for the frontend here
            $order['DT_RowId'] = 'row_' . $order['id'];
            $data[] = $order;
        }

        return [
            'draw' => (int)$draw,
            'recordsTotal' => (int)$totalRecords,
            'recordsFiltered' => (int)$filteredRecords,
            'data' => $data,
        ];
    }




    
    // public function actionSendEmail1()
    // {
   
    //     $this->requirePostRequest();

    //     $request = Craft::$app->getRequest();

    //     // Form data
    //     $submission = New \stdClass();
    //     $submission->appointmentDate = "July 3 2024";//$request->getBodyParam('appointmentDate');     
    //     $submission->appointmentTime = "12:00PM";//$request->getBodyParam('appointmentTime');     
    //     $submission->fromName = "Abel";//$request->getBodyParam('fromName');
    //     $submission->fromTel = "0911122222";//$request->getBodyParam('fromTel');   
    //     $submission->fromEmail = "abel@omadaone.com";//$request->getBodyParam('fromEmail');        
    //     $submission->contactChoice = "";//$request->getBodyParam('contactChoice');     
    //     $submission->subject = Craft::t('site','Schedule an appointment');


    //     // -- Get the system admin email --
    //     // 
    //     $settings = Craft::$app->projectConfig->get('email');
    //     // debug:
    //     // \var_dump($settings);
    //     // exit;

    //     // Using a default Mailer from CraftCMS (PHP based)
    //     $mail = Craft::$app->getMailer();

    //     // https://docs.craftcms.com/api/v3/craft-mail-message.html
    //     // Message class represents an email message.
    //     $message = new Message();     
        
    //     // Recipients
    //     $message->setFrom([$settings['fromEmail'] => $settings['fromName']]);  // Add a recipient, Name is optional
    //     $message->setTo([
    //         $settings['fromEmail'] => $settings['fromName'], 
    //         $submission->fromEmail => $submission->fromName
    //     ]);
    //     $message->setReplyTo([$submission->fromEmail => $submission->fromName]);
    //     // $message->setCc([$submission->fromEmail => $submission->fromName]);
    //     // $message->setBcc([$settings['fromEmail'] => $settings['fromName']]);        

    //     // Content        
    //     $message->setSubject($submission->subject);   
    //     $content = 'hello'; 
    //     // $content = '
    //     //     <ul>
    //     //         <li><b>'. Craft::t('site','Appointment date') . ': </b>' . $submission->appointmentDate .'</li>
    //     //         <li><b>'. Craft::t('site','Appointment time') . ': </b>' . $submission->appointmentTime .'</li>
    //     //         <li><b>'. Craft::t('site','Name') . ': </b>' . $submission->fromName .'</li>
    //     //         <li><b>'. Craft::t('site','Phone number') . ': </b>' . $submission->fromTel .'</li>
    //     //         <li><b>'. Craft::t('site','E-mail address') . ': </b>' . $submission->fromEmail .'</li>
    //     //         <li><b>'. Craft::t('site','Preferred contact method') . ': </b>' . $submission->contactChoice .'</li>
    //     //     </ul>
    //     //     <p>'.$settings['fromName'].'</p>
    //     // ';           
    //     $message->setHtmlBody($content);        
    //     $message->setTextBody($content); 
    

    //     // Sending an email:
    //     // https://www.yiiframework.com/doc/api/2.0/yii-mail-basemailer#send()-detail
    //     // 
    //     // Flash message:
    //     // https://www.yiiframework.com/doc/guide/2.0/en/runtime-sessions-cookies#flash-data
    //     if(!$mail->send($message)) {
    //         // Fail
    //         if ($request->getAcceptsJson()) {
    //             return $this->asJson([
    //                 'errors' => Craft::t('site', 'There was a problem with your submission, please check the form and try again!')
    //             ]);
    //         }

    //         // ----- Custom error message will show in Flash message in CraftCMS ----- //
    //         // Craft::$app->getSession()->setError(Craft::t('contact-form', 'There was a problem with your submission, please check the form and try again!'));
    //         // /** @var UrlManager $urlManager */
    //         // $urlManager = Craft::$app->getUrlManager();
    //         // $urlManager->setRouteParams([
    //         //     'variables' => ['message' => $submission],
    //         // ]);
    //         // ----------------------------------------------------------------------- //

    //         return null;
    //     }

    //     // Success
    //     if ($request->getAcceptsJson()) {
    //         return $this->asJson([
    //             'success' => true
    //         ]);
    //     }
        
    //     // ----- Custom message will show in Flash message in CraftCMS ----- //
    //     // Craft::$app->getSession()->setNotice('Success Sent!');
    //     // ----------------------------------------------------------------------- //

    //     // Note: since we use the appointment form in the modal and submit the form via ajax. we don't need to redirect
    //     // return $this->redirectToPostedUrl($submission);

    // }    


    
    // private function getAllVendorsWooCommerce()
    // {
    //     $client = new Client([
    //         'auth' => [$this->consumerKey, $this->consumerSecret]
    //     ]);

    //     // Fetch orders from WooCommerce API
    //     // $response = $client->get($this->apiUrl . '/wp-json/wcfmmp/v1/store-vendors', [
    //         $response = $client->get($this->apiUrl . 'orders', [
    //         'query' => ['per_page' => 100] // Increase the number of fetched orders if needed
    //     ]);

    //     $orders = json_decode($response->getBody(), true);

    //     Craft::info('WooCommerce Orders Response: ' . print_r($orders, true), 'custommodule');

    //     if (empty($orders)) {
    //         Craft::warning('No orders found.', 'custommodule');
    //         return [];
    //     }else{
    //         $filteredOrders = [];
    //         foreach ($orders as $order) {
    //             $filteredOrders[] = [
    //                 'customer_name' => $order['billing']['first_name'] . ' ' . $order['billing']['last_name'],
    //                 'product' => array_map(function ($item) {
    //                     return $item['name'];
    //                 }, $order['line_items']),
    //                 'order_placed' => $formattedDate,
    //                 'price' => $order['total'],
    //                 'weight_quantity' => array_map(function ($item) {
    //                     return $item['quantity'];
    //                 }, $order['line_items']),
    //                 'address' => $order['billing']['address_1'] . ', ' . $order['billing']['city'] . ', ' . $order['billing']['postcode'] . ', ' . $order['billing']['country'],
    //                 'order_number' => $order['id'],
    //                 'customer_notes' => $order['customer_note'],
    //             ];
    //         }
    //     }

    //     return $filteredOrders;
    // }


    // public function getOrders($storeId = null)
    // {
    //     $orders = $this->getAllOrdersFromWooCommerce();

    //     if ($storeId === null) {
    //         return $orders;
    //     }

    //     // $filteredOrders = [];

    //     // foreach ($orders as $order) {
    //     //     // Check if the 'line_items' key exists in the order
    //     //     if (!array_key_exists('line_items', $order)) {
    //     //         Craft::warning('No line_items found for order ' . $order['id'], 'custommodule');
    //     //         continue;
    //     //     }

    //     //     $storeFound = false;
    //     //     foreach ($order['line_items'] as $item) {
    //     //         foreach ($item['meta_data'] as $meta) {
    //     //             if ($meta['key'] === '_vendor_id' && $meta['value'] == $storeId) {
    //     //                 Craft::info('Order matched for store ID ' . $storeId . ': ' . print_r($order, true), 'custommodule');
    //     //                 $storeFound = true;
    //     //                 break 2; // Exit both foreach loops
    //     //             }
    //     //         }
    //     //     }

    //     //     if ($storeFound) {
    //     //         $formattedDate = date('Y-m-d g:i A', strtotime($order['date_created']));

    //     //         $filteredOrders[] = [
    //     //             'customer_name' => $order['billing']['first_name'] . ' ' . $order['billing']['last_name'],
    //     //             'product' => array_map(function ($item) {
    //     //                 return $item['name'];
    //     //             }, $order['line_items']),
    //     //             'order_placed' => $formattedDate,
    //     //             'price' => $order['total'],
    //     //             'weight_quantity' => array_map(function ($item) {
    //     //                 return $item['quantity'];
    //     //             }, $order['line_items']),
    //     //             'address' => $order['billing']['address_1'] . ', ' . $order['billing']['city'] . ', ' . $order['billing']['postcode'] . ', ' . $order['billing']['country'],
    //     //             'order_number' => $order['id'],
    //     //             'customer_notes' => $order['customer_note'],
    //     //         ];
    //     //     }
    //     // }

    //     // return $filteredOrders;

    //     // var_dump(filteredOrders);
    //     echo "Test";
    // }


    // public function getOrdersForVendor($vendorId)
    // {
    //     $orders = $this->getAllOrdersFromWooCommerce();
    
    //     $vendorOrders = array_filter($orders, function ($order) use ($vendorId) {
    //         foreach ($order['line_items'] as $item) {
    //             foreach ($item['meta_data'] as $meta) {
    //                 if ($meta['key'] === '_vendor_id' && $meta['value'] == $vendorId) {
    //                     return true;
    //                 }
    //             }
    //         }
    //         return false;
    //     });
    
    //     return $vendorOrders;
    // }
    
    
}
