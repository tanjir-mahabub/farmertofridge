<?php

namespace modules\custommodule\services;
// namespace craft\helpers;

use Craft;
use GuzzleHttp\Client;
use craft\base\Component;
use craft\elements\Entry;
use craft\commerce\Plugin as Commerce;
// use Stringy\Stringy as BaseStringy;


class CraftService extends Component
{
    private $apiUrl = 'https://halfacow.farm/wp-json/wc/v3/';
    // private $apiUrl = 'https://halfacow.farm/wp-json/wc/v3/';
    private $consumerKey = 'ck_4bdd8a436c205129c26ff907efe966e16a25462d';
    private $consumerSecret = 'cs_d335712c5f4f4d6a02ecab114b245bf90ef7b56c';

    private $currentUser;
    private $vendor;
    
    public function init(): void
    {
        parent::init();
        $this->currentUser = Craft::$app->getUser()->getIdentity();
        $this->vendor = $this->currentUser->vendorId->one();
    }
    private function getAllOrdersFromWooCommerce()
    {
        $client = new Client([
            'auth' => [$this->consumerKey, $this->consumerSecret]
        ]);

        // Fetch orders from WooCommerce API
        $response = $client->get($this->apiUrl . 'orders', [
            'query' => ['per_page' => 100] // Increase the number of fetched orders if needed
        ]);

        $orders = json_decode($response->getBody(), true);

        Craft::info('WooCommerce Orders Response: ' . print_r($orders, true), 'custommodule');

        if (empty($orders)) {
            Craft::warning('No orders found.', 'custommodule');
            return [];
        }

        return $orders;
    }

    private function getAllVendorsFromWooCommerce()
    {
        $client = new Client([
            'auth' => [$this->consumerKey, $this->consumerSecret]
        ]);

        // Fetch orders from WooCommerce API
        // $response = $client->get($this->apiUrl . 'wc-api/v3/orders', [
        $response = $client->get($this->apiUrl . '/wc-api/v3/products', [
        // $response = $client->get($this->apiUrl . 'wc-api/v3/customers', [

            // 'query' => ['per_page' => 1] // Increase the number of fetched orders if needed
        ]);

        $orders = json_decode($response->getBody(), true);

        Craft::info('WooCommerce Orders Response: ' . print_r($orders, true), 'custommodule');

        if (empty($orders)) {
            Craft::warning('No orders found.', 'custommodule');
            return [];
        }

        return $orders;
    }

    public function Testme($storeId = null)
    {
            $orders = $this->getAllVendorsFromWooCommerce();
    
            if ($storeId === null) {
                return $orders;
            }

        return $orders;
    }

    public function actionSendEmail()
    {
        $view               = Craft::$app->getView();
        $name              = 'abelomada';
        $email              = 'abel@omadaone.com'; //'nathaniel@omadaone.com';
        $subject            = 'My Email Subject'; //$view->renderString($messageSubject, $variables, View::TEMPLATE_MODE_SITE);
        $html               = 'My Message'; //$view->renderTemplate($template,$variables , View::TEMPLATE_MODE_SITE);
    
        $mail = Craft::$app
            ->getMailer()
            ->compose()
            // ->setFrom('');
            ->setTo($email,$name)
            // ->setReplyTo('')
            ->setSubject($subject)
            ->setHtmlBody($html)
            // ->setTextBody($content)
            ->send();
        if(!$mail){
            return "There was a problem with your submission, please check the form and try again!"; 
        } else {
            return "Send Successfully!";
        }
       

    }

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
