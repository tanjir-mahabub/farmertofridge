<?php

namespace modules\custommodule\services;

use Craft;
use craft\base\Component;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use yii\base\InvalidArgumentException;
use yii\base\UserException;

class VendorPayoutReportService extends Component
{
    private const TABLE = '{{%vendor_payout_reports}}';
    private const STATUS_PENDING = 'pending';
    private const STATUS_PROCESSING = 'processing';
    private const STATUS_COMPLETE = 'complete';
    private const STATUS_FAILED = 'failed';

    // 30 days retention by default
    private const RETENTION_DAYS = 30;

    /**
     * Validate request data and create a report row for the current vendor user.
     *
     * @throws UserException|\Throwable
     */
    public function createReportRequestForVendor(\craft\elements\User $user, string $from, string $to): int
    {
        $vendorId = $this->getCurrentVendorIdForUser($user);
        if (!$vendorId) {
            throw new UserException('You are not associated with a vendor account.');
        }

        [$fromDate, $toDate] = $this->normaliseDateRange($from, $to);

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();

        try {
            $now = Db::prepareDateForDb(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            $db->createCommand()
                ->insert(self::TABLE, [
                    'vendorId' => $vendorId,
                    'userId' => (int)$user->id,
                    'dateFrom' => Db::prepareDateForDb($fromDate),
                    'dateTo' => Db::prepareDateForDb($toDate),
                    'status' => self::STATUS_PENDING,
                    'requestedAt' => $now,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => Db::uid(),
                ])
                ->execute();

            $reportId = (int)$db->getLastInsertID();

            Craft::info("Vendor payout report requested: id={$reportId}, vendorId={$vendorId}, userId={$user->id}, from={$fromDate->format('c')}, to={$toDate->format('c')}", __METHOD__);

            $transaction->commit();

            return $reportId;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Craft::error('Failed to create vendor payout report request: ' . $e->getMessage(), __METHOD__);
            throw $e;
        }
    }

    /**
     * Fetch a single report row by ID.
     */
    public function getReportById(int $id): ?array
    {
        return (new Query())
            ->from(self::TABLE)
            ->where(['id' => $id])
            ->one();
    }

    /**
     * Fetch reports for a given vendor for vendor UI.
     */
    public function getReportsForVendor(int $vendorId, int $limit = 20): array
    {
        return (new Query())
            ->from(self::TABLE)
            ->where(['vendorId' => $vendorId])
            ->orderBy(['requestedAt' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * Fetch all reports for admin UI.
     */
    public function getAllReports(int $limit = 100): array
    {
        return (new Query())
            ->from(self::TABLE)
            ->orderBy(['requestedAt' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * Update status and optional payload fields for a report.
     */
    public function updateReportStatus(int $id, string $status, array $fields = []): void
    {
        $allowed = [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_COMPLETE,
            self::STATUS_FAILED,
        ];

        if (!in_array($status, $allowed, true)) {
            throw new InvalidArgumentException("Invalid report status: {$status}");
        }

        $data = array_merge($fields, [
            'status' => $status,
            'dateUpdated' => Db::prepareDateForDb(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ]);

        Craft::$app->getDb()->createCommand()
            ->update(self::TABLE, $data, ['id' => $id])
            ->execute();
    }

    /**
     * Generate the report Excel file and return its relative storage path.
     *
     * This is intended to be called from the queue job.
     *
     * @throws \Throwable
     */
    public function generateReport(array $reportRow): string
    {
        $vendorId = (int)$reportRow['vendorId'];
        $dateFrom = new \DateTimeImmutable($reportRow['dateFrom']);
        $dateTo = new \DateTimeImmutable($reportRow['dateTo']);

        // Fetch orders attached to this vendor and date range
        $orders = $this->findVendorOrders($vendorId, $dateFrom, $dateTo);

        // Build aggregated structures
        $summary = $this->buildSummary($orders);
        $ordersSheetRows = $this->buildOrdersSheetRows($orders);
        $lineItemsSheetRows = $this->buildLineItemsSheetRows($orders);
        $adjustmentsSheetRows = $this->buildAdjustmentsSheetRows($orders);

        // Create spreadsheet
        $spreadsheet = new Spreadsheet();

        $this->populateSummarySheet($spreadsheet, $summary);
        $this->populateOrdersSheet($spreadsheet, $ordersSheetRows);
        $this->populateLineItemsSheet($spreadsheet, $lineItemsSheetRows);
        $this->populateAdjustmentsSheet($spreadsheet, $adjustmentsSheetRows);

        // Determine storage path
        $relativePath = $this->buildStoragePath($vendorId, $dateFrom, $dateTo, (int)$reportRow['id']);
        $absolutePath = Craft::getAlias('@storage') . DIRECTORY_SEPARATOR . $relativePath;

        $dir = dirname($absolutePath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Failed to create report directory: ' . $dir);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($absolutePath);

        Craft::info("Vendor payout report generated at {$absolutePath}", __METHOD__);

        return $relativePath;
    }

    /**
     * Determine if a report is expired based on its row.
     */
    public function isExpired(array $reportRow): bool
    {
        if (empty($reportRow['expiresAt'])) {
            return false;
        }

        $expiresAt = new \DateTimeImmutable($reportRow['expiresAt']);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $expiresAt < $now;
    }

    /**
     * Resolve vendorId for the current user.
     *
     * This implementation assumes a link via the Businesses section
     * and should be adapted if the actual mapping differs.
     */
    private function getCurrentVendorIdForUser(\craft\elements\User $user): ?int
    {
        // Assumption: each vendor user is related to a 'businesses' entry via a custom field
        // Adapt this logic to match the actual project mapping if needed.

        $businessEntryId = (int)($user->getFieldValue('business')->id ?? 0);
        if ($businessEntryId > 0) {
            return $businessEntryId;
        }

        return null;
    }

    /**
     * Normalise and validate the user-supplied date range.
     *
     * @return \DateTimeImmutable[]
     * @throws UserException
     */
    private function normaliseDateRange(string $from, string $to): array
    {
        try {
            $fromDate = new \DateTimeImmutable($from, new \DateTimeZone(App::env('DEFAULT_TIMEZONE') ?: 'Australia/Adelaide'));
            $toDate = new \DateTimeImmutable($to, new \DateTimeZone(App::env('DEFAULT_TIMEZONE') ?: 'Australia/Adelaide'));
        } catch (\Throwable $e) {
            throw new UserException('Invalid date format.');
        }

        if ($fromDate > $toDate) {
            throw new UserException('The start date must be before the end date.');
        }

        $diff = $toDate->diff($fromDate)->days;
        if ($diff > 90) {
            throw new UserException('The date range cannot exceed 90 days.');
        }

        // Normalise to full days
        $fromDate = $fromDate->setTime(0, 0, 0);
        $toDate = $toDate->setTime(23, 59, 59);

        return [$fromDate, $toDate];
    }

    /**
     * Find orders belonging to a vendor in the specified date range.
     *
     * NOTE: This uses a placeholder vendor mapping and should be
     * adjusted to match the actual multi-vendor data model.
     *
     * @return Order[]
     */
    private function findVendorOrders(int $vendorId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        // Assumption: orders are linked to vendors via a custom field handle `vendor`
        // on the order or via the customer's business. This should be updated once
        // the exact mapping is confirmed.

        return Order::find()
            ->orderStatus('completed')
            ->datePaid([
                'and',
                '>= ' . Db::prepareDateForDb($from),
                '<= ' . Db::prepareDateForDb($to),
            ])
            ->customField('vendor', $vendorId)
            ->all();
    }

    /**
     * Build summary row data from the list of orders.
     */
    private function buildSummary(array $orders): array
    {
        $totalGross = 0;
        $totalDiscounts = 0;
        $totalShipping = 0;
        $totalPlatformAdjustments = 0;
        $netPayout = 0;

        foreach ($orders as $order) {
            /** @var Order $order */
            $orderGross = 0;
            foreach ($order->lineItems as $lineItem) {
                $orderGross += (int)round($lineItem->subtotal * 100);
            }

            $discounts = 0;
            $shipping = 0;
            $platform = 0;

            foreach ($order->getAdjustments() as $adjustment) {
                $amountCents = (int)round($adjustment->amount * 100);

                $class = $adjustment->type ?? '';

                if (stripos($class, 'coupon') !== false) {
                    $discounts += $amountCents;
                } elseif (stripos($class, 'shipping') !== false) {
                    $shipping += $amountCents;
                } elseif (stripos($class, 'fee') !== false || stripos($class, 'commission') !== false) {
                    $platform += $amountCents;
                }
            }

            $orderTotalCents = (int)round($order->getTotalPrice() * 100);

            $totalGross += $orderGross;
            $totalDiscounts += $discounts;
            $totalShipping += $shipping;
            $totalPlatformAdjustments += $platform;
            $netPayout += $orderTotalCents - $platform;
        }

        return [
            'totalGrossSales' => $totalGross,
            'totalDiscounts' => $totalDiscounts,
            'totalShippingCollected' => $totalShipping,
            'totalPlatformAdjustments' => $totalPlatformAdjustments,
            'netPayout' => $netPayout,
        ];
    }

    /**
     * Build rows for the Orders sheet.
     */
    private function buildOrdersSheetRows(array $orders): array
    {
        $rows = [];

        foreach ($orders as $order) {
            /** @var Order $order */
            $subtotal = 0;
            foreach ($order->lineItems as $lineItem) {
                $subtotal += $lineItem->subtotal;
            }

            $shipping = 0;
            $adjustmentsTotal = 0;
            foreach ($order->getAdjustments() as $adjustment) {
                if (stripos($adjustment->type ?? '', 'shipping') !== false) {
                    $shipping += $adjustment->amount;
                } else {
                    $adjustmentsTotal += $adjustment->amount;
                }
            }

            $rows[] = [
                'orderNumber' => $order->number,
                'date' => $order->datePaid ? $order->datePaid->format('Y-m-d H:i') : $order->dateCreated->format('Y-m-d H:i'),
                'customerName' => trim(($order->billingAddress->firstName ?? '') . ' ' . ($order->billingAddress->lastName ?? '')),
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'adjustments' => $adjustmentsTotal,
                'total' => $order->getTotalPrice(),
            ];
        }

        return $rows;
    }

    /**
     * Build rows for the Line Items sheet.
     */
    private function buildLineItemsSheetRows(array $orders): array
    {
        $rows = [];

        foreach ($orders as $order) {
            /** @var Order $order */
            foreach ($order->lineItems as $lineItem) {
                $rows[] = [
                    'orderNumber' => $order->number,
                    'productName' => $lineItem->description ?? ($lineItem->purchasable->title ?? ''),
                    'sku' => $lineItem->purchasable->sku ?? ($lineItem->snapshot['sku'] ?? ''),
                    'quantity' => $lineItem->qty,
                    'unitPrice' => $lineItem->salePrice,
                    'lineTotal' => $lineItem->salePrice * $lineItem->qty,
                ];
            }
        }

        return $rows;
    }

    /**
     * Build rows for the Adjustments sheet.
     */
    private function buildAdjustmentsSheetRows(array $orders): array
    {
        $rows = [];

        foreach ($orders as $order) {
            /** @var Order $order */
            foreach ($order->getAdjustments() as $adjustment) {
                $rows[] = [
                    'orderNumber' => $order->number,
                    'type' => $adjustment->type,
                    'class' => $adjustment->sourceSnapshot['class'] ?? '',
                    'amount' => $adjustment->amount,
                ];
            }
        }

        return $rows;
    }

    private function populateSummarySheet(Spreadsheet $spreadsheet, array $summary): void
    {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Summary');

        $sheet->fromArray(
            [
                ['Metric', 'Amount'],
                ['Total Gross Sales', $summary['totalGrossSales'] / 100],
                ['Total Discounts', $summary['totalDiscounts'] / 100],
                ['Total Shipping Collected', $summary['totalShippingCollected'] / 100],
                ['Total Platform Adjustments', $summary['totalPlatformAdjustments'] / 100],
                ['Net Payout', $summary['netPayout'] / 100],
            ]
        );
    }

    private function populateOrdersSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Orders');

        $data = [['Order Number', 'Date', 'Customer', 'Subtotal', 'Shipping', 'Adjustments', 'Total']];
        foreach ($rows as $row) {
            $data[] = [
                $row['orderNumber'],
                $row['date'],
                $row['customerName'],
                $row['subtotal'],
                $row['shipping'],
                $row['adjustments'],
                $row['total'],
            ];
        }

        $sheet->fromArray($data);
    }

    private function populateLineItemsSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Line Items');

        $data = [['Order Number', 'Product Name', 'SKU', 'Quantity', 'Unit Price', 'Line Total']];
        foreach ($rows as $row) {
            $data[] = [
                $row['orderNumber'],
                $row['productName'],
                $row['sku'],
                $row['quantity'],
                $row['unitPrice'],
                $row['lineTotal'],
            ];
        }

        $sheet->fromArray($data);
    }

    private function populateAdjustmentsSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Adjustments');

        $data = [['Order Number', 'Adjustment Type', 'Adjuster Class', 'Amount']];
        foreach ($rows as $row) {
            $data[] = [
                $row['orderNumber'],
                $row['type'],
                $row['class'],
                $row['amount'],
            ];
        }

        $sheet->fromArray($data);
    }

    private function buildStoragePath(int $vendorId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $reportId): string
    {
        $safeFrom = $from->format('Ymd');
        $safeTo = $to->format('Ymd');

        return 'vendor-reports' . DIRECTORY_SEPARATOR . $vendorId . DIRECTORY_SEPARATOR .
            "vendor-payout-{$vendorId}-{$safeFrom}_{$safeTo}-{$reportId}.xlsx";
    }
}

