<?php
namespace modules\custommodule\jobs;

use Craft;
use craft\commerce\elements\Order;
use craft\helpers\Json;
use craft\queue\BaseJob;
use craft\db\Query;
use craft\helpers\Db;
use modules\brevo\Module as BrevoModule;

class AbandonedCartBrevo extends BaseJob
{
    public string $message = 'Abandoned Cart Brevo Automation';
    public int $hours = 2; // Default: carts abandoned for 2+ hours

    public function execute($queue): void
    {
        Craft::info("Abandoned Cart Brevo job started: {$this->message} (checking carts older than {$this->hours} hours)", __METHOD__);

        $mutexKey = 'brevo:abandoned_carts:sync';
        $mutex = Craft::$app->getMutex();

        // Prevent multiple instances
        if (!$mutex->acquire($mutexKey, 0)) {
            Craft::info('Abandoned Cart Brevo: previous run still in progress, skipping.', __METHOD__);
            return;
        }

        try {
            // Find abandoned carts
            $abandonedCarts = $this->findAbandonedCarts();
            Craft::info("Found {$abandonedCarts->count()} abandoned carts to process", __METHOD__);

            $processed = 0;
            $success = 0;

            foreach ($abandonedCarts->all() as $cart) {
                try {
                    $this->processAbandonedCart($cart);
                    $success++;
                } catch (\Throwable $e) {
                    Craft::error("Failed to process cart {$cart->id}: " . $e->getMessage(), __METHOD__);
                }
                $processed++;
            }

            Craft::info("Processed {$processed} carts, {$success} successful Brevo events sent", __METHOD__);

        } catch (\Throwable $e) {
            Craft::error('Abandoned Cart Brevo error: ' . $e->getMessage(), __METHOD__);
        } finally {
            $mutex->release($mutexKey);
        }

        // Note: Automatic scheduling removed to prevent infinite loops
        // Use cron job or Task Scheduler for recurring execution
        Craft::info("Abandoned Cart Brevo job finished.", __METHOD__);
    }

    /**
     * Find abandoned carts (not completed, with items, older than X hours)
     */
    private function findAbandonedCarts()
    {
        $cutoffTime = new \DateTime();
        $cutoffTime->sub(new \DateInterval("PT{$this->hours}H"));

        return Order::find()
            ->isCompleted(false)
            ->hasLineItems(true)
            ->dateUpdated('< ' . Db::prepareDateForDb($cutoffTime))
            ->andWhere(['not', ['email' => null]]) // Must have email
            ->andWhere(['not', ['email' => '']]) // Email cannot be empty
            ->limit(100); // Process max 100 carts per run
    }

    /**
     * Process individual abandoned cart - send cart_updated event to Brevo
     */
    private function processAbandonedCart(Order $cart): void
    {
        // Skip if already processed recently
        if ($this->wasRecentlyProcessed($cart)) {
            return;
        }

        $email = $cart->email;
        if (!$email) {
            Craft::warning("Cart {$cart->id} has no email address, skipping", __METHOD__);
            return;
        }

        // Prepare cart data
        $cartItems = [];
        $cartTotal = 0;

        foreach ($cart->lineItems as $lineItem) {
            $itemTotal = $lineItem->salePrice * $lineItem->qty;
            $cartTotal += $itemTotal;

            $cartItems[] = [
                'id' => $lineItem->id,
                'name' => $lineItem->description ?? 'Unknown Product',
                'price' => $lineItem->salePrice,
                'quantity' => $lineItem->qty,
                'total' => $itemTotal,
                'sku' => $lineItem->purchasable->sku ?? ($lineItem->snapshot['sku'] ?? ''),
            ];
        }

        // Prepare event data for Brevo
        $eventData = [
            'cartId' => $cart->id,
            'cartNumber' => $cart->number,
            'total' => $cartTotal,
            'currency' => $cart->currency,
            'itemCount' => count($cartItems),
            'items' => $cartItems,
            'dateCreated' => $cart->dateCreated->format('Y-m-d H:i:s'),
            'dateUpdated' => $cart->dateUpdated->format('Y-m-d H:i:s'),
            'hoursAbandoned' => $this->getHoursAbandoned($cart),
            'timestamp' => (new \DateTime())->format('c'),
        ];

        // Get customer info
        $customer = $cart->getCustomer();
        $firstName = '';
        $lastName = '';

        if ($customer) {
            $firstName = $customer->firstName ?? '';
            $lastName = $customer->lastName ?? '';
        }

        // Send cart_updated event to Brevo
        $success = BrevoModule::trackEvent($email, 'cart_updated', $eventData);

        if ($success) {
            // Mark as processed
            $this->markAsProcessed($cart);
            Craft::info("Successfully sent cart_updated event to Brevo for cart {$cart->id} (email: {$email})", __METHOD__);
        } else {
            Craft::error("Failed to send cart_updated event to Brevo for cart {$cart->id} (email: {$email})", __METHOD__);
        }
    }

    /**
     * Check if cart was recently processed for Brevo events
     */
    private function wasRecentlyProcessed(Order $cart): bool
    {
        $key = "brevo_cart_processed_{$cart->id}";
        $processed = Craft::$app->cache->get($key);
        return $processed !== false;
    }

    /**
     * Mark cart as processed (cache for 24 hours to avoid duplicate events)
     */
    private function markAsProcessed(Order $cart): void
    {
        $key = "brevo_cart_processed_{$cart->id}";
        Craft::$app->cache->set($key, true, 86400); // 24 hours
    }

    /**
     * Calculate hours since cart was last updated
     */
    private function getHoursAbandoned(Order $cart): float
    {
        $now = new \DateTime();
        $lastUpdate = $cart->dateUpdated;
        $diff = $now->getTimestamp() - $lastUpdate->getTimestamp();
        return round($diff / 3600, 2); // Hours with 2 decimal places
    }

    protected function defaultDescription(): string
    {
        return 'Abandoned Cart Brevo Automation';
    }
}
