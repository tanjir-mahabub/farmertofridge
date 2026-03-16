<?php

namespace hacmod\controllers;

use Craft;
use craft\web\Controller;

class DeliveriesController extends Controller
{
    // Controller actions will go here
    protected array|int|bool $allowAnonymous = true;

  public function actionFindBeCool()
    {
    $this->requireAcceptsJson();

        $startDate = '2025-05-07';
        $endDate = date('Y-m-d'); 

        $regionId = 1;
        $allDeliveries = [];

        $apiKey = "j68vwob7ADCS'nta8dye2R86m-EdgkG,_Ol4qYm-Umm34a"; // replace with env var if needed

        try {
            $client = new Client([
                'base_uri' => 'https://api.becoolcouriers.com.au',
                'timeout'  => 15,
            ]);

            $currentDate = new \DateTime($startDate);
            $end = new \DateTime($endDate);

            while ($currentDate <= $end) {
                $formattedDate = $currentDate->format('Y-m-d');

                $response = $client->request('GET', "/deliveries", [
                    'query' => [
                        'region' => $regionId,
                        'date'   => $formattedDate,
                    ],
                    'headers' => [
                        'Accept'     => 'application/json',
                        'X-Api-Key'  => $apiKey,
                    ]
                ]);

               $data = json_decode($response->getBody(), true);

            if (!empty($data)) {
                $allDeliveries[$formattedDate] = $data;
            }

            $currentDate->modify('+1 day');
        }


      return $this->renderTemplate('_vendor/deliveries/index.twig', [
              'allDeliveries' => $allDeliveries, 
            ]);

        } catch (\Throwable $e) {
            Craft::error($e->getMessage(), __METHOD__);
            return $this->asJson([
                'success' => false,
                'error' => $e->getMessage(),
            ]);
        }
    }
}