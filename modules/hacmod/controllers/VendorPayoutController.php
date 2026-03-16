<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\web\Controller;
use craft\web\Response;
use modules\custommodule\services\VendorPayoutReportService;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\BadRequestHttpException;

class VendorPayoutController extends Controller
{
    protected array|int|bool $allowAnonymous = false;

    private ?\craft\elements\User $currentUser = null;
    private ?VendorPayoutReportService $reportService = null;

    public function init(): void
    {
        parent::init();

        $this->currentUser = Craft::$app->getUser()->getIdentity();

        // Register service if not already registered
        if (!Craft::$app->has('vendorPayoutReportService')) {
            Craft::$app->set('vendorPayoutReportService', VendorPayoutReportService::class);
        }

        /** @var VendorPayoutReportService $service */
        $service = Craft::$app->get('vendorPayoutReportService');
        $this->reportService = $service;
    }

    /**
     * Show vendor payout reports list + request form.
     */
    public function actionIndex(): Response
    {
        $this->requireLogin();

        if (!$this->currentUser) {
            throw new ForbiddenHttpException('You must be logged in as a vendor.');
        }

        $vendorId = Craft::$app->getView()->getTwig()->getGlobals()['vendor']->id ?? 0;

        $reports = $this->reportService->getReportsForVendor((int)$vendorId, 50);

        return $this->renderTemplate('_vendor/orders/payout-reports', [
            'reports' => $reports,
        ]);
    }

    /**
     * Handle payout report request submission (POST).
     */
    public function actionRequest(): ?Response
    {
        $this->requirePostRequest();
        $this->requireLogin();

        if (!$this->currentUser) {
            throw new ForbiddenHttpException('You must be logged in as a vendor.');
        }

        $request = Craft::$app->getRequest();
        $from = (string)$request->getBodyParam('from');
        $to = (string)$request->getBodyParam('to');

        try {
            $reportId = $this->reportService->createReportRequestForVendor($this->currentUser, $from, $to);

            // Enqueue job
            Craft::$app->getQueue()->push(new \modules\custommodule\jobs\VendorPayoutReportJob([
                'reportId' => $reportId,
            ]));

            Craft::$app->getSession()->setNotice('Payout report requested. It will appear in the list once generated.');
        } catch (\Throwable $e) {
            Craft::error('Failed to request vendor payout report: ' . $e->getMessage(), __METHOD__);
            Craft::$app->getSession()->setError($e->getMessage());
        }

        return $this->redirectToPostedUrl() ?: $this->redirect('v/orders/payout-reports');
    }

    /**
     * Download a completed payout report.
     */
    public function actionDownload(int $id): Response
    {
        $this->requireLogin();

        if (!$this->currentUser) {
            throw new ForbiddenHttpException('You must be logged in as a vendor.');
        }

        $report = $this->reportService->getReportById($id);
        if (!$report) {
            throw new NotFoundHttpException('Report not found.');
        }

        // Basic ownership check: vendor must match current vendor in template globals
        $vendorGlobal = Craft::$app->getView()->getTwig()->getGlobals()['vendor'] ?? null;
        $currentVendorId = $vendorGlobal->id ?? 0;

        if ((int)$report['vendorId'] !== (int)$currentVendorId && !Craft::$app->getUser()->getIsAdmin()) {
            throw new ForbiddenHttpException('You are not allowed to download this report.');
        }

        if ($report['status'] !== 'complete') {
            throw new BadRequestHttpException('This report is not ready for download.');
        }

        if ($this->reportService->isExpired($report)) {
            throw new BadRequestHttpException('This report has expired. Please generate a new one.');
        }

        if (empty($report['filePath'])) {
            throw new NotFoundHttpException('Report file not found.');
        }

        $absolutePath = Craft::getAlias('@storage') . DIRECTORY_SEPARATOR . $report['filePath'];
        if (!is_file($absolutePath)) {
            throw new NotFoundHttpException('Report file not found.');
        }

        $filename = basename($absolutePath);

        return Craft::$app->getResponse()->sendFile($absolutePath, $filename, [
            'mimeType' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}

