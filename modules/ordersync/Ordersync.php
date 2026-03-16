<?php

namespace modules\ordersync;

use Craft;
use craft\elements\Entry;
use craft\helpers\App;
use yii\base\Module;
use GuzzleHttp\Client;

class Ordersync extends Module
{
    public function init()
    {
        parent::init();
        Craft::info('Order Sync module loaded', __METHOD__);
        $this->syncOrders();
    }

    public function syncOrders()
    {
        // WooCommerce API credentials
        $consumerKey = App::env('WOOCOMMERCE_CONSUMER_KEY');
        $consumerSecret = App::env('WOOCOMMERCE_CONSUMER_SECRET');
        $apiUrl = 'https://dev.farmertofridge.com.au/wp-json/wc/v3/orders';

        // Create a new Guzzle HTTP client
        $client = new Client();
        $response = $client->request('GET', $apiUrl, [
            'auth' => [$consumerKey, $consumerSecret]
        ]);

        $orderData = json_decode($response->getBody(), true);

        foreach ($orderData as $order) {
            // Create a new entry
            $entry = new Entry();
            $entry->sectionId = 1; // Replace with the actual section ID for "Orders"
            $entry->typeId = 1; // Replace with the actual entry type ID
            $entry->title = 'Order #' . $order['id'];
            $entry->setFieldValue('orderId', $order['id']);
            $entry->setFieldValue('customerName', $order['billing']['first_name'] . ' ' . $order['billing']['last_name']);
            $entry->setFieldValue('orderTotal', $order['total']);
            $entry->setFieldValue('butcherDate', $order['meta_data']['butcher_date']); // Example for custom meta fields
            $entry->setFieldValue('deliveryDate', $order['meta_data']['delivery_date']); // Example for custom meta fields
            $entry->setFieldValue('customerNotes', $order['customer_note']);

            // Save the entry
            if (!Craft::$app->elements->saveElement($entry)) {
                Craft::error('Failed to save order entry: ' . json_encode($entry->getErrors()), __METHOD__);
            }
        }
    }
}