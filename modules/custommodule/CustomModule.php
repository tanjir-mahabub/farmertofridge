<?php
namespace modules\custommodule;

use Craft;
use craft\elements\Entry;
use yii\base\Event;
use craft\events\ModelEvent;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use yii\base\Module;
use modules\custommodule\services\OrderService;
use modules\custommodule\services\CraftService;
class CustomModule extends Module
{
    // Static property to hold the instance of this class
    public static $instance;

    // Constructor
    public function __construct($id, $parent = null, $config = [])
    {
        parent::__construct($id, $parent, $config);

        // Set the instance of this class to the static property
        self::$instance = $this;

        // Set the custom module's controller namespace
        $this->controllerNamespace = __NAMESPACE__ . '\\controllers';
        
        // Register console controllers only for console requests
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerMap = [
                'brevo' => [
                    'class' => 'modules\\custommodule\\console\\controllers\\BrevoController',
                ],
                'import' => [
                    'class' => 'modules\\custommodule\\console\\controllers\\ImportController',
                ],
            ];
        }
    }

    // Initialize the module
public function init()
{
    parent::init();

    // capture the module if you need to call $this inside the closure
    $module = $this;

    Event::on(Entry::class, Entry::EVENT_AFTER_SAVE, function (ModelEvent $e) use ($module) {
        /** @var Entry $entry */
        $entry = $e->sender;

        // Only the Businesses section
        if (!$entry->section || $entry->section->handle !== 'businesses') {
            return;
        }

        // Optional: only a specific entry type (e.g., Farm)
        // if ($entry->type && $entry->type->handle !== 'farm') { return; }

        // Skip drafts/revisions
        if ($entry->getIsDraft() || $entry->getIsRevision()) {
            return;
        }

        // Guard: only proceed if the field is on this entry's field layout
        $layout = $entry->getFieldLayout();
        if (!$layout || !$layout->getFieldByHandle('becoolApiIntegrationKey')) {
            // Field not on this entry type → nothing to do
            return;
        }

        // Read the API key safely
        $apiKey = trim((string)($entry->getFieldValue('becoolApiIntegrationKey') ?? ''));
        if ($apiKey === '') {
            return; // nothing to do
        }

        // Build webhook receiver URL (ensure you import UrlHelper)
        $webhookReceiverUrl = UrlHelper::actionUrl(
            'custommodule/api/handle-delivery-webhook',
            [],
            'https'
        );

        // Determine userId (saving user preferred; fallback to author)
        $userId = (int)(Craft::$app->getUser()->getId() ?: $entry->authorId ?: 0);
        if (!$userId) {
            Craft::warning('BeCool: no user context when saving entry '.$entry->id, __METHOD__);
            return;
        }
        Craft::$app->setComponents([
            'orderService' => OrderService::class,
        ]);

        // Register services
        Craft::$app->set('orderService', 'modules\custommodule\services\OrderService');

        $farmerId = (int)$entry->id;

        // Call your module method
        $result = $module->ensureBeCoolWebhook($userId, $farmerId, $apiKey, $webhookReceiverUrl);

        if (empty($result['success'])) {
            Craft::warning('BeCool ensureWebhook failed: '.json_encode($result), __METHOD__);
        } else {
            Craft::info('BeCool ensureWebhook ok for farmerId '.$farmerId, __METHOD__);
        }
    });
}

private function ensureBeCoolWebhook(int $userId, int $farmerId, string $apiKey, string $url, ?array $types = null): array
{
    Craft::info("BeCool: ensureBeCoolWebhook called for farmerId={$farmerId}, userId={$userId}, url={$url}", __METHOD__);

    $ALL_TYPES = [
        'delivery_completed',
        'delivery_created',
        'delivery_deleted',
        'delivery_exception',
        'delivery_redirected',
        'delivery_rescheduled',
        'delivery_scheduled',
        'out_for_delivery',
    ];
    $types = (is_array($types) && $types) ? $types : $ALL_TYPES;

    Craft::info("BeCool: event types=".json_encode($types), __METHOD__);

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        Craft::warning("BeCool: invalid webhook URL: {$url}", __METHOD__);
        return ['success' => false, 'error' => 'Invalid webhook URL.'];
    }

    $client = new \GuzzleHttp\Client([
        'base_uri' => 'https://api.becoolcouriers.com.au',
        'timeout'  => 20,
    ]);

    $getLocal = static function (int $farmerId): ?array {
        return (new \craft\db\Query())
            ->from('{{%becool_webhooks}}')
            ->where(['farmerId' => $farmerId])
            ->one();
    };

    // signature: (farmerId, webhookId, webhookKey, enabled=true)
  $upsertLocal = static function (int $farmerId, string $webhookId, ?string $webhookKey, bool $enabled = true): void {
    Craft::info("BeCool: upsert local record farmerId={$farmerId}, webhookId={$webhookId}, key={$webhookKey}", __METHOD__);

    $now = \craft\helpers\Db::prepareDateForDb(new \DateTime());

    \craft\helpers\Db::upsert(
        '{{%becool_webhooks}}',
        // INSERT values (used on first insert)
        [
            'farmerId'    => $farmerId,
            'webhookId'   => (string)$webhookId,
            'webhookKey'  => $webhookKey,
            'enabled'     => $enabled,
            'dateCreated' => $now,
            'dateUpdated' => $now,
        ],
        // UPDATE values (used on duplicate key)
        [
            'webhookId'   => (string)$webhookId,
            'webhookKey'  => $webhookKey,
            'enabled'     => $enabled,
            'dateUpdated' => $now,
        ]
    );
};

    try {
        Craft::info("BeCool: attempting CREATE webhook", __METHOD__);
        $resp = $client->post('/webhooks', [
            'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
            'json'    => ['types' => array_values($types), 'url' => $url, 'enabled' => true],
        ]);

        $body = (string)$resp->getBody();
        Craft::info("BeCool: CREATE response status=".$resp->getStatusCode()." body=".$body, __METHOD__);

        $data = json_decode($body, true) ?: [];
        $id   = $data['_id'] ?? $data['id'] ?? null;
        $key  = $data['_key'] ?? $data['key'] ?? null; // <-- accept both

        if ($id) {
            // ✅ correct argument order; no $userId here
            $upsertLocal($farmerId, (string)$id, $key, true);
        }

        $local = $getLocal($farmerId);
        Craft::info("BeCool: webhook created/updated, local record=".json_encode($local), __METHOD__);

        return [
            'success' => true,
            'data' => [
                'becool' => ['id' => $id, 'enabled' => true, 'types' => $types],
                'user'   => ['id' => $userId],
                'record' => $local,
            ],
        ];
    } catch (\GuzzleHttp\Exception\ClientException $e) {
        $resp = $e->getResponse();
        Craft::warning("BeCool: ClientException code=".$e->getCode()." message=".$e->getMessage(), __METHOD__);

        if ($resp && $resp->getStatusCode() === 409) {
            Craft::info("BeCool: webhook already exists, attempting PATCH", __METHOD__);
            $local   = $getLocal($farmerId);
            $savedId = $local['webhookId'] ?? null;

            if (!$savedId) {
                try {
                    $list = $client->get('/webhooks', [
                        'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
                    ]);
                    $listed = json_decode((string)$list->getBody(), true);
                    Craft::info("BeCool: discovered webhooks list=".json_encode($listed), __METHOD__);
                    if (is_array($listed)) {
                        foreach ($listed as $wh) {
                            if (($wh['url'] ?? null) === $url) {
                                $savedId = $wh['_id'] ?? $wh['id'] ?? null;
                                break;
                            }
                        }
                    }
                } catch (\Throwable $ignore) {
                    Craft::warning("BeCool: failed to fetch existing webhooks: ".$ignore->getMessage(), __METHOD__);
                }
            }

            if (!$savedId) {
                Craft::error("BeCool: no savedId found for farmerId={$farmerId}", __METHOD__);
                return ['success' => false, 'error' => 'Webhook exists but no local id found and URL lookup failed.'];
            }

            $patch = $client->patch('/webhooks/' . urlencode((string)$savedId), [
                'headers' => ['x-api-key' => $apiKey, 'Accept' => 'application/json'],
                'json'    => ['types' => array_values($types), 'url' => $url, 'enabled' => true],
            ]);

            $pdata = json_decode((string)$patch->getBody(), true) ?: [];
            Craft::info("BeCool: PATCH response=".json_encode($pdata), __METHOD__);

            $id  = $pdata['_id'] ?? $pdata['id'] ?? $savedId;
            $key = $pdata['_key'] ?? $pdata['key'] ?? ($local['webhookKey'] ?? null); // <-- accept both

            // ✅ correct argument order
            $upsertLocal($farmerId, (string)$id, $key, true);
            $local = $getLocal($farmerId);

            return [
                'success' => true,
                'data' => [
                    'becool' => ['id' => $id, 'enabled' => true, 'types' => $types],
                    'user'   => ['id' => $userId],
                    'record' => $local,
                ],
            ];
        }

        return [
            'success' => false,
            'error'   => 'BeCool API error: '.$e->getMessage(),
            'status'  => $resp ? $resp->getStatusCode() : null,
        ];
    } catch (\Throwable $t) {
        Craft::error("BeCool: unexpected exception: ".$t->getMessage(), __METHOD__);
        return ['success' => false, 'error' => 'Unexpected error: '.$t->getMessage()];
    }
}


}
