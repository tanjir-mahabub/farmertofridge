<?php
namespace modules\custommodule\console\controllers;

use Craft;
use yii\console\Controller;
use yii\console\ExitCode;
use modules\custommodule\jobs\AbandonedCartBrevo;

class BrevoController extends Controller
{
    /**
     * Hours to check for abandoned carts (default: 2 hours)
     */
    public int $hours = 2;

    /**
     * Run abandoned cart Brevo automation
     * 
     * Usage:
     * php craft custommodule/brevo/abandoned-cart
     * php craft custommodule/brevo/abandoned-cart --hours=4
     */
    public function actionAbandonedCart(): int
    {
        $this->stdout("Starting Abandoned Cart Brevo Automation...\n");
        $this->stdout("Checking for carts abandoned more than {$this->hours} hours ago\n");

        try {
            $jobId = Craft::$app->queue->push(new AbandonedCartBrevo([
                'message' => 'Console command run',
                'hours' => $this->hours,
            ]));

            $this->stdout("✅ Job queued successfully with ID: {$jobId}\n", \yii\helpers\Console::FG_GREEN);
            $this->stdout("Job will process abandoned carts and send cart_updated events to Brevo\n");
            
            return ExitCode::OK;
            
        } catch (\Throwable $e) {
            $this->stderr("❌ Error: " . $e->getMessage() . "\n", \yii\helpers\Console::FG_RED);
            return ExitCode::SOFTWARE;
        }
    }

    /**
     * Start the recurring abandoned cart automation (runs twice daily)
     * 
     * Usage:
     * php craft custommodule/brevo/start-recurring
     */
    public function actionStartRecurring(): int
    {
        $this->stdout("Starting recurring Abandoned Cart Brevo automation (twice daily)...\n");

        try {
            $jobId = Craft::$app->queue->push(new AbandonedCartBrevo([
                'message' => 'Recurring automation started',
                'hours' => $this->hours,
            ]));

            $this->stdout("✅ Recurring automation started with Job ID: {$jobId}\n", \yii\helpers\Console::FG_GREEN);
            $this->stdout("Job will run every 12 hours and process abandoned carts\n");
            $this->stdout("Next run will be scheduled automatically after completion\n");
            
            return ExitCode::OK;
            
        } catch (\Throwable $e) {
            $this->stderr("❌ Error: " . $e->getMessage() . "\n", \yii\helpers\Console::FG_RED);
            return ExitCode::SOFTWARE;
        }
    }

    /**
     * Test Brevo connection and find some sample abandoned carts
     */
    public function actionTest(): int
    {
        $this->stdout("Testing abandoned cart detection...\n");

        try {
            // Test finding abandoned carts without processing them
            $cutoffTime = new \DateTime();
            $cutoffTime->sub(new \DateInterval("PT{$this->hours}H"));

            $abandonedCarts = \craft\commerce\elements\Order::find()
                ->isCompleted(false)
                ->hasLineItems(true)
                ->dateUpdated('< ' . \craft\helpers\Db::prepareDateForDb($cutoffTime))
                ->andWhere(['not', ['email' => null]])
                ->andWhere(['not', ['email' => '']])
                ->limit(10);

            $count = $abandonedCarts->count();
            $this->stdout("Found {$count} abandoned carts older than {$this->hours} hours\n");

            if ($count > 0) {
                $this->stdout("\nSample abandoned carts:\n", \yii\helpers\Console::FG_YELLOW);
                foreach ($abandonedCarts->all() as $cart) {
                    $hoursAgo = round((time() - $cart->dateUpdated->getTimestamp()) / 3600, 1);
                    $this->stdout("- Cart #{$cart->number} | {$cart->email} | {$hoursAgo}h ago | {$cart->currency} {$cart->totalPrice}\n");
                }
            }

            return ExitCode::OK;
            
        } catch (\Throwable $e) {
            $this->stderr("❌ Error: " . $e->getMessage() . "\n", \yii\helpers\Console::FG_RED);
            return ExitCode::SOFTWARE;
        }
    }

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['hours']);
    }
}
