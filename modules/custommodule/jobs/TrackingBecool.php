<?php
namespace modules\custommodule\jobs;

use Craft;
use craft\elements\Entry;
use craft\helpers\Json;
use craft\queue\BaseJob;
use craft\db\Query;
use craft\helpers\Db;
use GuzzleHttp\Client;

class TrackingBecool extends BaseJob
{
    public string $message = 'Initial run';
    public ?string $date = null;

    public function execute($queue): void
    {
        Craft::info("BeCool job start: {$this->message}", __METHOD__);

        // Get all farmer API keys
        $farmerApiKeys = $this->getFarmerApiKeys();

        // Log all fetched farmer API keys
        Craft::info('Fetched Farmer API Keys: ' . Json::encode($farmerApiKeys), __METHOD__);

        $mutexKey = 'becool:deliveries:sync';
        $mutex    = Craft::$app->getMutex();

        // Don't start if a previous run is still busy
        if (!$mutex->acquire($mutexKey, 0)) {
            Craft::info('BeCool: previous run still in progress, skipping.', __METHOD__);
            return;
        }

        try {
            // Resolve date (default today in Sydney)
            $tz   = new \DateTimeZone('Australia/Sydney');
            $date = $this->date ?: (new \DateTime('today', $tz))->format('Y-m-d');

            // Loop through each farmer's API key
            foreach ($farmerApiKeys as $apiKey) {
                try {
                    // Mask API key for logging (show only last 4 chars)
                    $maskedKey = '***' . substr($apiKey, -4);
                    Craft::info("Processing deliveries for Farmer with API Key: {$maskedKey}", __METHOD__);

                    // Fetch regions using farmer's API key
                    $regions = $this->fetchRegions($apiKey);
                    Craft::info('BeCool Regions count: ' . count($regions), __METHOD__);

                    // Fetch deliveries for each region
                    foreach ($regions as $region) {
                        $regionId   = (int)($region['id'] ?? 0);
                        $regionName = $region['name'] ?? (string)$regionId;
                        $regionCode = $region['code'] ?? '-';

                        if ($regionId <= 0) { continue; }

                        try {
                            // Fetch deliveries for the region
                            $deliveries = $this->fetchDeliveries($apiKey, $regionId, $date);

                            Craft::info(sprintf(
                                'Fetched %d deliveries for region %s (%s)',
                                is_countable($deliveries) ? count($deliveries) : 0,
                                $regionName,
                                $regionCode
                            ), __METHOD__);

                            // Update order tracking from the fetched deliveries
                            $updated = $this->updateOrderTrackingFromDeliveries($deliveries, $apiKey);
                            Craft::info(sprintf(
                                'Updated %d orders for region %s (%s)',
                                $updated,
                                $regionName,
                                $regionCode
                            ), __METHOD__);
                        } catch (\Throwable $regionError) {
                            // Log error but continue with other regions
                            Craft::error("BeCool region {$regionName} error: " . $regionError->getMessage(), __METHOD__);
                        }
                    }
                } catch (\Throwable $farmerError) {
                    // Log error but continue with other farmers
                    Craft::error('BeCool farmer API error: ' . $farmerError->getMessage(), __METHOD__);
                }
            }
        } catch (\Throwable $e) {
            Craft::error('BeCool job critical error: ' . $e->getMessage(), __METHOD__);
        } finally {
            // Always release the lock
            $mutex->release($mutexKey);
        }

        Craft::info("BeCool job finished.", __METHOD__);
    }

    protected function defaultDescription(): string
    {
        return 'BeCool Deliveries Sync';
    }

    /* =========================
     * Fetch ALL regions (you already have this working)
     * ========================= */
private function fetchRegions($api_key): array
{
    $client  = $this->httpClient();
    $headers = $this->authHeaders($api_key);

    // Try a few common paths; if 404, fall back to static list
    foreach (['regions', 'v1/regions', 'locations'] as $path) {
        try {
            $res    = $client->get($path, ['headers' => $headers, 'timeout' => 20]);
            $status = $res->getStatusCode();
            $body   = (string)$res->getBody();

            if ($status >= 200 && $status < 300) {
                $data = $this->safeJsonDecode($body);
                if (!empty($data)) {
                    return $data;
                }
            } elseif ($status == 404) {
                // try next path
                continue;
            } else {
                Craft::warning("Regions {$path} -> {$status}: " . mb_substr($body, 0, 200) . '…', __METHOD__);
            }
        } catch (\Throwable $e) {
            Craft::warning("Regions attempt '{$path}' failed: " . $e->getMessage(), __METHOD__);
        }
    }

    Craft::warning('Regions endpoint not found; using static fallback.', __METHOD__);
    return $this->fallbackRegions();
}

private function fallbackRegions(): array
{
    return [
        ["id"=>1,"name"=>"Sydney","code"=>"SYD","ops_email"=>"nswops@becoolcouriers.com.au","timezone"=>"Australia/Sydney"],
        ["id"=>2,"name"=>"Melbourne","code"=>"MEL","ops_email"=>"vicops@becoolcouriers.com.au","timezone"=>"Australia/Melbourne"],
        ["id"=>3,"name"=>"Perth","code"=>"PER","ops_email"=>"waops@becoolcouriers.com.au","timezone"=>"Australia/Perth"],
        ["id"=>4,"name"=>"Canberra","code"=>"CBR","ops_email"=>"actops@becoolcouriers.com.au","timezone"=>"Australia/Sydney"],
        ["id"=>5,"name"=>"Adelaide","code"=>"ADL","ops_email"=>"saops@becoolcouriers.com.au","timezone"=>"Australia/Adelaide"],
        ["id"=>6,"name"=>"Brisbane","code"=>"BNE","ops_email"=>"qldops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>7,"name"=>"Darwin","code"=>"DRW","ops_email"=>"ntops@becoolcouriers.com.au","timezone"=>"Australia/Darwin"],
        ["id"=>8,"name"=>"Cairns","code"=>"CNS","ops_email"=>"cairnsops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>9,"name"=>"Rockhampton","code"=>"ROK","ops_email"=>"rokops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>10,"name"=>"Townsville","code"=>"TSV","ops_email"=>"tsvops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>11,"name"=>"Mackay","code"=>"MKY","ops_email"=>"mkyops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>12,"name"=>"Bundaberg","code"=>"BDB","ops_email"=>"bdbops@becoolcouriers.com.au","timezone"=>"Australia/Brisbane"],
        ["id"=>13,"name"=>"Mildura","code"=>"MQL","ops_email"=>"milduraops@becoolcouriers.com.au","timezone"=>"Australia/Melbourne"],
        ["id"=>14,"name"=>"Albury","code"=>"ALB","ops_email"=>"albops@becoolcouriers.com.au","timezone"=>"Australia/Melbourne"],
        ["id"=>15,"name"=>"Hobart","code"=>"HBA","ops_email"=>"tasops@becoolcouriers.com.au","timezone"=>"Australia/Hobart"],
    ];
}

    /* =========================
     * Fetch deliveries for a region + date
     * ========================= */
private function fetchDeliveries($apiKey, $regionId, $date): array
{
    $client  = $this->httpClient();
    $headers = $this->authHeaders($apiKey);

    $res = $client->get('deliveries', [
        'headers' => $headers,
        'query'   => ['region' => $regionId, 'date' => $date],
        'timeout' => 30,
    ]);

    $status = $res->getStatusCode();
    $body   = (string)$res->getBody();

    Craft::info(
        "Deliveries GET {$this->apiBaseUrl()}/deliveries?region={$regionId}&date={$date} -> {$status}",
        __METHOD__
    );

    // ✅ 204 (No Content) or empty body = no deliveries; return empty array
    if ($status === 204 || trim($body) === '') {
        return [];
    }

    if ($status < 200 || $status >= 300) {
        Craft::warning('Deliveries non-2xx: ' . mb_substr($body, 0, 400) . '…', __METHOD__);
        throw new \RuntimeException("Unexpected status {$status}");
    }

    // Normal JSON path
    return $this->safeJsonDecode($body, true);
}

    /* =========================
     * Update DB from deliveries
     * delivery.invoice -> hc_wc_orderlists.order_number
     * set tracking_code = delivery.tracking
     * ========================= */


    /* =========================
     * Helpers
     * ========================= */
    private function httpClient(): Client
    {
        $baseUrl = rtrim($this->apiBaseUrl(), '/') . '/';
        return new Client([
            'base_uri'    => $baseUrl,
            'http_errors' => false,
        ]);
    }

    private function authHeaders($api_key): array
    {
        return [
            'Accept'    => 'application/json',
            'X-Api-Key' => $api_key,
        ];
    }

    private function apiBaseUrl(): string
    {
        return 'https://api.becoolcouriers.com.au';
    }

private function getFarmerApiKeys(): array
{
    // Get all entries in the 'businesses' section with type 'farm'
    $entries = Entry::find()
        ->section('businesses')
        ->type('farm')
        ->status(null) // include all statuses
        ->all();

    Craft::info('Businesses (farm type) list: ' . count($entries), __METHOD__);

    $apiKeys = [];

    foreach ($entries as $entry) {
        // Replace with the exact custom field handle in your Businesses section
        $apiKey = $entry->getFieldValue('becoolApiIntegrationKey');

        if (!empty($apiKey)) {
            $apiKeys[] = $apiKey;
        }
    }

    Craft::info('Farmers API Keys: ' . \craft\helpers\Json::encode($apiKeys), __METHOD__);

    return $apiKeys;
}


    /**
     * Robust JSON decode: trims BOM, invisible chars; logs preview on failure.
     */
    private function safeJsonDecode(string $body, bool $logPreviewOnError = false): array
    {
        // Strip UTF-8 BOM and any leading garbage
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $body);
        // Some APIs accidentally return HTML error pages or CSV—guard it
        $trim  = ltrim($clean);
        if ($trim === '' || $trim[0] !== '{' && $trim[0] !== '[') {
            if ($logPreviewOnError) {
                Craft::warning('Non-JSON response: ' . mb_substr($trim, 0, 400) . '…', __METHOD__);
            }
            throw new \RuntimeException('Expected JSON but body did not start with { or [');
        }

        $data = json_decode($clean, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            if ($logPreviewOnError) {
                Craft::warning('JSON decode error (' . json_last_error_msg() . '): ' . mb_substr($clean, 0, 400) . '…', __METHOD__);
            }
            throw new \RuntimeException('JSON decode error: ' . json_last_error_msg());
        }
        return is_array($data) ? $data : [];
    }

    private function fetchDeliveryByTracking(string $apiKey, string $tracking): ?array
{
    $client  = $this->httpClient();
    $headers = $this->authHeaders($apiKey);

    $res = $client->get("deliveries/{$tracking}", [
        'headers' => $headers,
        'timeout' => 30,
    ]);

    $status = $res->getStatusCode();
    $body   = (string)$res->getBody();

    Craft::info("Delivery detail GET {$this->apiBaseUrl()}/deliveries/{$tracking} -> {$status}", __METHOD__);

    if ($status === 204 || trim($body) === '') {
        return null;
    }

    if ($status < 200 || $status >= 300) {
        Craft::warning('Delivery detail non-2xx: ' . mb_substr($body, 0, 400) . '…', __METHOD__);
        return null;
    }

    try {
        return $this->safeJsonDecode($body, true);
    } catch (\Throwable $e) {
        Craft::warning('Delivery detail decode failed: ' . $e->getMessage(), __METHOD__);
        return null;
    }
}

private function updateOrderTrackingFromDeliveries(array $deliveries, string $apiKey): int
{
    if (empty($deliveries)) {
        return 0;
    }

    $db   = Craft::$app->getDb();
    $tx   = $db->beginTransaction();
    $done = 0;

    try {
        foreach ($deliveries as $d) {
            $invoice  = $d['invoice']  ?? null; // maps to hc_wc_orderlists.order_number
            $tracking = $d['tracking'] ?? null; // maps to hc_wc_orderlists.tracking_code

            if (!$invoice || !$tracking) {
                continue;
            }

            // Look up production_date from detail endpoint (once per tracking)
            $prodDate = null;
            $detail   = $this->fetchDeliveryByTracking($apiKey, (string)$tracking);
            if (is_array($detail)) {
                $prodDate = $this->extractProductionDateFromDetail($detail);
            }

            $columns = ['tracking_code' => (string)$tracking];
            if ($prodDate) {
                $columns['production_date'] = $prodDate; // DATE (Y-m-d)
            }

            $rows = $db->createCommand()
                ->update(
                    'hc_wc_orderlists',
                    $columns,
                    ['order_number' => (string)$invoice]
                )
                ->execute();

            $done += (int)$rows;
        }

        $tx->commit();
    } catch (\Throwable $e) {
        $tx->rollBack();
        Craft::error('DB update error: ' . $e->getMessage(), __METHOD__);
        throw $e;
    }

    return $done;
}
private function extractProductionDateFromDetail(array $detail): ?string
{
    $tags = $detail['tags'] ?? [];
    if (!is_array($tags) || !$tags) {
        return null;
    }

    $dates = [];

    foreach ($tags as $tag) {
        $pd = $tag['production_date'] ?? null;
        if (!$pd) {
            continue;
        }

        // normalize
        try {
            $dt = new \DateTime($pd);
            $dates[] = $dt->format('Y-m-d');
        } catch (\Throwable $e) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$pd)) {
                $dates[] = (string)$pd;
            }
        }
    }

    if (!$dates) {
        return null;
    }

    // choose earliest production date among tags
    sort($dates, SORT_STRING); // YYYY-mm-dd safe to string-sort
    return $dates[0];
}
}
