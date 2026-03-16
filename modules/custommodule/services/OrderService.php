<?php

namespace modules\custommodule\services;

use Craft;
use GuzzleHttp\Client;
use craft\base\Component;

class OrderService extends Component
{
    private $apiUrl = 'https://halfacow.farm/wp-json/wc/v3/';
    private $consumerKey = 'ck_4bdd8a436c205129c26ff907efe966e16a25462d';
    private $consumerSecret = 'cs_d335712c5f4f4d6a02ecab114b245bf90ef7b56c';

    // Function to fetch all orders from WooCommerce
    private function getAllOrdersFromWooCommerce()
    {
        $client = new Client([
            'auth' => [$this->consumerKey, $this->consumerSecret]
        ]);

        try {
            $response = $client->get($this->apiUrl . 'orders', [
                'query' => ['per_page' => 100] // Adjust the number of orders fetched if necessary
            ]);

            $orders = json_decode($response->getBody(), true);

            Craft::info('WooCommerce Orders Response: ' . print_r($orders, true), 'custommodule');

            if (empty($orders)) {
                Craft::warning('No orders found.', 'custommodule');
                return [];
            }

            return $orders;
        } catch (\Exception $e) {
            Craft::error('Error fetching orders from WooCommerce: ' . $e->getMessage(), 'custommodule');
            return [];
        }
    }

    // Function to filter orders by store ID and format the result
    public function getOrders($storeId = null)
    {
        $orders = $this->getAllOrdersFromWooCommerce();

        if ($storeId === null) {
            return $orders;
        }

        $filteredOrders = [];

        foreach ($orders as $order) {
            if (!isset($order['line_items'])) {
                Craft::warning('No line_items found for order ' . $order['id'], 'custommodule');
                continue;
            }

            $storeFound = false;
            foreach ($order['line_items'] as $item) {
                foreach ($item['meta_data'] as $meta) {
                    if ($meta['key'] === '_vendor_id' && $meta['value'] == $storeId) {
                        Craft::info('Order matched for store ID ' . $storeId . ': ' . print_r($order, true), 'custommodule');
                        $storeFound = true;
                        break 2; // Exit both foreach loops
                    }
                }
            }

            if ($storeFound) {
                $formattedDate = date('Y-m-d g:i A', strtotime($order['date_created']));

                $filteredOrders[] = [
                    'customer_name' => $order['billing']['first_name'] . ' ' . $order['billing']['last_name'],
                    'product' => array_map(function ($item) {
                        return $item['name'];
                    }, $order['line_items']),
                    'order_placed' => $formattedDate,
                    'price' => $order['total'],
                    'weight_quantity' => array_map(function ($item) {
                        return $item['quantity'];
                    }, $order['line_items']),
                    'address' => $order['billing']['address_1'] . ', ' . $order['billing']['city'] . ', ' . $order['billing']['postcode'] . ', ' . $order['billing']['country'],
                    'order_number' => $order['id'],
                    'customer_notes' => $order['customer_note'],
                ];
            }
        }

        return $filteredOrders;
    }

    // Function to get orders for a specific vendor
    public function getOrdersForVendor($vendorId)
    {
        $orders = $this->getAllOrdersFromWooCommerce();

        $vendorOrders = array_filter($orders, function ($order) use ($vendorId) {
            foreach ($order['line_items'] as $item) {
                foreach ($item['meta_data'] as $meta) {
                    if ($meta['key'] === '_vendor_id' && $meta['value'] == $vendorId) {
                        return true;
                    }
                }
            }
            return false;
        });

        return $vendorOrders;
    }
}
