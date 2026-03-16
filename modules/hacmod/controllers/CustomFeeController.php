<?php

namespace modules\hacmod\controllers;

use Craft;
use craft\elements\Entry;
use craft\errors\InvalidFieldException;
use craft\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class CustomFeeController extends Controller
{
    private const ALLOWED_EMAILS = [
        'nenad.halfacow@gmail.com',
        'moo@halfacow.farm',
    ];

    private const DEFAULT_COMMISSION_RATE = 6.6;

    private function requireAllowedUser(): void
    {
        $this->requireLogin();
        $user = Craft::$app->getUser()->getIdentity();
        $email = mb_strtolower(trim((string)($user->email ?? '')));

        if (!in_array($email, self::ALLOWED_EMAILS, true)) {
            throw new ForbiddenHttpException('You are not allowed to access this page.');
        }
    }

    private function elementSupportsField(Entry $entry, string $handle): bool
    {
        $field = Craft::$app->getFields()->getFieldByHandle($handle);
        if (!$field) {
            return false;
        }

        $layout = $entry->getFieldLayout();
        if (!$layout || !method_exists($layout, 'getCustomFields')) {
            return false;
        }

        foreach ($layout->getCustomFields() as $layoutField) {
            if ((string)$layoutField->handle === $handle) {
                return true;
            }
        }

        return false;
    }

    private function readNumericField(Entry $entry, string $handle): ?float
    {
        if (!$this->elementSupportsField($entry, $handle)) {
            return null;
        }

        try {
            $value = $entry->getFieldValue($handle);
        } catch (InvalidFieldException $e) {
            return null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric((string)$value) ? (float)$value : null;
    }

    private function parseNullableFloat(mixed $rawValue, string $fieldLabel): ?float
    {
        $raw = trim((string)$rawValue);
        if ($raw === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $raw);
        if (!is_numeric($normalized)) {
            throw new \InvalidArgumentException($fieldLabel . ' must be numeric.');
        }

        return (float)$normalized;
    }

    private function applyNumericField(Entry $entry, string $handle, mixed $rawValue, string $fieldLabel): bool
    {
        if (!$this->elementSupportsField($entry, $handle)) {
            return false;
        }

        $nextValue = $this->parseNullableFloat($rawValue, $fieldLabel);
        $currentValue = $this->readNumericField($entry, $handle);

        $isSame = ($currentValue === null && $nextValue === null)
            || ($currentValue !== null && $nextValue !== null && abs($currentValue - $nextValue) < 0.00001);

        if ($isSame) {
            return false;
        }

        $entry->setFieldValue($handle, $nextValue);
        return true;
    }

    private function getVendorForFarm(Entry $farm): ?Entry
    {
        if (!$this->elementSupportsField($farm, 'vendorId')) {
            return null;
        }

        try {
            $relation = $farm->getFieldValue('vendorId');
        } catch (InvalidFieldException $e) {
            return null;
        }

        if (!$relation || !method_exists($relation, 'one')) {
            return null;
        }

        $vendor = $relation->one();
        return $vendor instanceof Entry ? $vendor : null;
    }

    private function getFarmCommissionRate(Entry $farm): ?float
    {
        $value = $this->readNumericField($farm, 'comissionRate');
        if ($value !== null) {
            return $value;
        }

        return $this->readNumericField($farm, 'commissionRate');
    }

    private function applyFarmCommissionRate(Entry $farm, mixed $rawValue): bool
    {
        if ($this->elementSupportsField($farm, 'comissionRate')) {
            return $this->applyNumericField($farm, 'comissionRate', $rawValue, 'Commission Rate');
        }

        if ($this->elementSupportsField($farm, 'commissionRate')) {
            return $this->applyNumericField($farm, 'commissionRate', $rawValue, 'Commission Rate');
        }

        return false;
    }

    public function actionIndex(): Response
    {
        $this->requireAllowedUser();

        $farms = Entry::find()
            ->section('businesses')
            ->type('farm')
            ->status(null)
            ->orderBy('title asc')
            ->limit(null)
            ->all();

        $vendors = Entry::find()
            ->section('vendors')
            ->status(null)
            ->orderBy('title asc')
            ->limit(null)
            ->all();

        $vendorToFarms = [];
        $farmRows = [];
        foreach ($farms as $farm) {
            $vendor = $this->getVendorForFarm($farm);
            $vendorId = (int)($vendor->id ?? 0);

            if ($vendorId > 0) {
                $vendorToFarms[$vendorId][] = (string)($farm->title ?? ('Farm #' . $farm->id));
            }

            $farmCommission = $this->getFarmCommissionRate($farm);
            $vendorDefaultPlatform = $vendor ? $this->readNumericField($vendor, 'defaultPlatformCost') : null;
            $vendorPlatformPerTransaction = $vendor ? $this->readNumericField($vendor, 'platformFeePerTranscation') : null;
            $vendorTransactionCharge = $vendor ? $this->readNumericField($vendor, 'transactionCharge') : null;

            $effectiveCommission = $farmCommission;
            if ($effectiveCommission === null || $effectiveCommission <= 0) {
                $effectiveCommission = ($vendorDefaultPlatform !== null && $vendorDefaultPlatform > 0)
                    ? $vendorDefaultPlatform
                    : self::DEFAULT_COMMISSION_RATE;
            }

            $farmRows[] = [
                'id' => (int)$farm->id,
                'title' => (string)($farm->title ?? ('Farm #' . $farm->id)),
                'vendorId' => $vendorId > 0 ? $vendorId : null,
                'vendorTitle' => $vendor ? (string)($vendor->title ?? ('Vendor #' . $vendorId)) : '',
                'comissionRate' => $farmCommission,
                'effectiveCommission' => $effectiveCommission,
                'vendorDefaultPlatformCost' => $vendorDefaultPlatform,
                'vendorPlatformFeePerTranscation' => $vendorPlatformPerTransaction,
                'vendorTransactionCharge' => $vendorTransactionCharge,
            ];
        }

        $vendorRows = [];
        foreach ($vendors as $vendor) {
            $vendorId = (int)$vendor->id;
            $vendorRows[] = [
                'id' => $vendorId,
                'title' => (string)($vendor->title ?? ('Vendor #' . $vendorId)),
                'linkedFarms' => array_values(array_unique($vendorToFarms[$vendorId] ?? [])),
                'defaultPlatformCost' => $this->readNumericField($vendor, 'defaultPlatformCost'),
                'platformFeePerTranscation' => $this->readNumericField($vendor, 'platformFeePerTranscation'),
                'transactionCharge' => $this->readNumericField($vendor, 'transactionCharge'),
            ];
        }

        return $this->renderTemplate('custom-fee/index', [
            'farmRows' => $farmRows,
            'vendorRows' => $vendorRows,
            'allowedEmails' => self::ALLOWED_EMAILS,
            'defaultCommissionRate' => self::DEFAULT_COMMISSION_RATE,
        ]);
    }

    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireAllowedUser();

        $request = Craft::$app->getRequest();
        $elementsService = Craft::$app->getElements();

        $farmFees = $request->getBodyParam('farmFees', []);
        $vendorFees = $request->getBodyParam('vendorFees', []);

        $updatedFarmCount = 0;
        $updatedVendorCount = 0;

        if (is_array($farmFees)) {
            foreach ($farmFees as $farmId => $row) {
                $farmId = (int)$farmId;
                if ($farmId <= 0 || !is_array($row)) {
                    continue;
                }

                $farm = Entry::find()
                    ->section('businesses')
                    ->type('farm')
                    ->id($farmId)
                    ->status(null)
                    ->one();

                if (!$farm) {
                    continue;
                }

                try {
                    $changed = $this->applyFarmCommissionRate($farm, $row['comissionRate'] ?? null);
                } catch (\InvalidArgumentException $e) {
                    Craft::$app->getSession()->setError('Farm "' . $farm->title . '": ' . $e->getMessage());
                    return $this->redirect($request->getReferrer() ?: 'adminv2/custom-fee');
                }

                if ($changed) {
                    if (!$elementsService->saveElement($farm, false)) {
                        $errors = implode(' ', $farm->getErrorSummary(true));
                        Craft::$app->getSession()->setError('Could not save farm "' . $farm->title . '". ' . $errors);
                        return $this->redirect($request->getReferrer() ?: 'adminv2/custom-fee');
                    }
                    $updatedFarmCount++;
                }
            }
        }

        if (is_array($vendorFees)) {
            foreach ($vendorFees as $vendorId => $row) {
                $vendorId = (int)$vendorId;
                if ($vendorId <= 0 || !is_array($row)) {
                    continue;
                }

                $vendor = Entry::find()
                    ->section('vendors')
                    ->id($vendorId)
                    ->status(null)
                    ->one();

                if (!$vendor) {
                    continue;
                }

                try {
                    $changed = false;
                    $changed = $this->applyNumericField(
                        $vendor,
                        'defaultPlatformCost',
                        $row['defaultPlatformCost'] ?? null,
                        'Default Platform Cost'
                    ) || $changed;
                    $changed = $this->applyNumericField(
                        $vendor,
                        'platformFeePerTranscation',
                        $row['platformFeePerTranscation'] ?? null,
                        'Platform Fee Per Transaction'
                    ) || $changed;
                    $changed = $this->applyNumericField(
                        $vendor,
                        'transactionCharge',
                        $row['transactionCharge'] ?? null,
                        'Transaction Charge'
                    ) || $changed;
                } catch (\InvalidArgumentException $e) {
                    Craft::$app->getSession()->setError('Vendor "' . $vendor->title . '": ' . $e->getMessage());
                    return $this->redirect($request->getReferrer() ?: 'adminv2/custom-fee');
                }

                if ($changed) {
                    if (!$elementsService->saveElement($vendor, false)) {
                        $errors = implode(' ', $vendor->getErrorSummary(true));
                        Craft::$app->getSession()->setError('Could not save vendor "' . $vendor->title . '". ' . $errors);
                        return $this->redirect($request->getReferrer() ?: 'adminv2/custom-fee');
                    }
                    $updatedVendorCount++;
                }
            }
        }

        Craft::$app->getSession()->setNotice(
            "Custom fees saved. Updated farms: {$updatedFarmCount}, updated vendors: {$updatedVendorCount}."
        );

        return $this->redirect($request->getReferrer() ?: 'adminv2/custom-fee');
    }
}
