<?php
namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use craft\commerce\elements\Order;
use craft\commerce\stripe\gateways\Gateway;
use yii\web\Response;

class StripeController extends Controller
{
    /**
     * @var array|bool Whether to allow anonymous access to this controller's actions
     */
    public $allowAnonymous = ['create-payment-intent']; // Array of action IDs that can be accessed anonymously
    
    /**
     * Creates a Stripe PaymentIntent
     * @return Response
     */
    public function actionCreatePaymentIntent(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        
        $request = Craft::$app->getRequest();
        $orderNumber = $request->getRequiredBodyParam('orderNumber');
        $paymentMethodId = $request->getRequiredBodyParam('paymentMethodId');
        
        $order = Order::find()->number($orderNumber)->one();
        
        if (!$order) {
            return $this->asJson(['error' => 'Order not found']);
        }
        
        $gateway = $order->getGateway();
        
        if (!$gateway instanceof Gateway) {
            return $this->asJson(['error' => 'Invalid Stripe gateway']);
        }
        
        try {
            $stripe = $gateway->getStripeClient();
            $intent = $stripe->paymentIntents->create([
                'amount' => (int)($order->getTotalPrice() * 100),
                'currency' => strtolower($order->paymentCurrency ?? $order->currency),
                'payment_method' => $paymentMethodId,
                'confirmation_method' => 'manual',
                'confirm' => false,
                'metadata' => [
                    'orderNumber' => $order->number,
                    'craftCommerceId' => $order->id
                ]
            ]);
            
            return $this->asJson([
                'clientSecret' => $intent->client_secret,
                'paymentIntentId' => $intent->id
            ]);
        } catch (\Exception $e) {
            Craft::error('Stripe PaymentIntent creation failed: ' . $e->getMessage(), __METHOD__);
            return $this->asJson(['error' => 'Payment processing error']);
        }
    }
}