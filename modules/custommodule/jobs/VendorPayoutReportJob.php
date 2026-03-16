<?php

namespace modules\custommodule\jobs;

use Craft;
use craft\queue\BaseJob;
use modules\custommodule\services\VendorPayoutReportService;

class VendorPayoutReportJob extends BaseJob
{
    /**
     * The ID of the vendor_payout_reports row to process.
     */
    public int $reportId;

    public function execute($queue): void
    {
        /** @var VendorPayoutReportService $service */
        $service = Craft::$app->get('vendorPayoutReportService');

        Craft::info("VendorPayoutReportJob started for reportId={$this->reportId}", __METHOD__);

        $report = $service->getReportById($this->reportId);
        if (!$report) {
            Craft::error("VendorPayoutReportJob: report {$this->reportId} not found", __METHOD__);
            return;
        }

        try {
            // Mark as processing
            $service->updateReportStatus($this->reportId, 'processing');

            // Generate file
            $relativePath = $service->generateReport($report);

            // Calculate expiry
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $expiresAt = $now->modify('+30 days');

            $service->updateReportStatus($this->reportId, 'complete', [
                'filePath' => $relativePath,
                'completedAt' => \craft\helpers\Db::prepareDateForDb($now),
                'expiresAt' => \craft\helpers\Db::prepareDateForDb($expiresAt),
            ]);

            Craft::info("VendorPayoutReportJob completed for reportId={$this->reportId}", __METHOD__);
        } catch (\Throwable $e) {
            Craft::error("VendorPayoutReportJob failed for reportId={$this->reportId}: " . $e->getMessage(), __METHOD__);

            $service->updateReportStatus($this->reportId, 'failed', [
                'errorMessage' => mb_substr($e->getMessage(), 0, 1000),
            ]);
        }
    }

    protected function defaultDescription(): string
    {
        return 'Generate vendor payout reconciliation report';
    }
}

