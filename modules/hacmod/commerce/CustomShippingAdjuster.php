<?php

namespace modules\hacmod\commerce;

use Craft;
use craft\base\Component;
use craft\commerce\base\AdjusterInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\db\Query;
use craft\elements\Entry;
use modules\hacmod\CustomFunctions;

class CustomShippingAdjuster extends Component implements AdjusterInterface
{
    public const ADJUSTMENT_TYPE = 'shipping';

    public function adjust(Order $order): array
    {
        $total = 0.0;
        $breakdown = [];

        $orderShippingMethodEntry = $order->getFieldValue('orderShippingMethod')->one();
        $orderShippingType = $orderShippingMethodEntry->type->handle ?? null;
        if ($orderShippingType === 'pickupMethod') {
            return [];
        }

        // Group line items by farm to calculate shipping per farm
        $farmGroups = [];

        foreach ($order->getLineItems() as $li) {
            $opts = $li->getOptions() ?? [];

            // Skip pickup
            if (($opts['shippingType'] ?? 'delivery') === 'pickup' || $orderShippingType === 'pickupMethod') {
                continue;
            }

            // ✅ Always recalculate shipping based on current quantities
            // Don't trust stored shippingCost - it's from when item was first added
            $shippingMethod = $opts['shippingMethod'] ?? null;

            if (is_string($shippingMethod)) {
                $decoded = json_decode($shippingMethod, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $shippingMethod = $decoded;
                }
            }

            // If no shipping method, try to extract from breakdown
            if (!$shippingMethod) {
                $storedBreakdown = $opts['shippingBreakdown'] ?? null;
                if (is_string($storedBreakdown)) {
                    $decoded = json_decode($storedBreakdown, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $storedBreakdown = $decoded;
                    }
                }

                // Extract base and extra from first breakdown item
                if (is_array($storedBreakdown) && !empty($storedBreakdown)) {
                    $firstBreakdown = $storedBreakdown[0];
                    $shippingMethod = [
                        'zone' => [
                            'cost' => $firstBreakdown['base'] ?? 0,
                            'additionalItemCost' => $firstBreakdown['extra'] ?? 0,
                        ]
                    ];
                }
            }

            if (!$shippingMethod) {
                // No shipping info available, skip this item
                Craft::warning("No shipping method found for line item {$li->id} (SKU: {$li->sku})", 'hacmod');
                continue;
            }

            // Get farm ID for grouping
            $purchasable = $li->getPurchasable();
            $product = method_exists($purchasable, 'getProduct') ? $purchasable->getProduct() : null;
            $farmId = $product && $product->farmId ? ($product->farmId->one()->id ?? 0) : 0;

            // Group by farm and shipping method
            $groupKey = $farmId . '_' . ($opts['shippingMethodId'] ?? 'default');

            if (!isset($farmGroups[$groupKey])) {
                $farmGroups[$groupKey] = [
                    'farmId' => $farmId,
                    'shippingMethod' => $shippingMethod,
                    'totalBoxes' => 0,
                    'items' => [],
                ];
            }

            $portion = $opts['portion'] ?? null;
            $nPerUnit = $this->boxesForProduct($product, $portion);
            $boxes = max(1, $nPerUnit * (int)$li->qty);

            $farmGroups[$groupKey]['totalBoxes'] += $boxes;
            $farmGroups[$groupKey]['items'][] = [
                'sku' => $li->sku,
                'qty' => (int)$li->qty,
                'nPerUnit' => $nPerUnit,
                'boxes' => $boxes,
            ];
        }

        // Calculate shipping per farm group
        foreach ($farmGroups as $group) {
            $zone = $group['shippingMethod']['zone'] ?? ($group['shippingMethod']['_raw']['zone'] ?? []);
            $base = (float)($zone['cost'] ?? 0);
            $extra = (float)($zone['additionalItemCost'] ?? 0);

            $totalBoxes = $group['totalBoxes'];

            // Calculate shipping based on total boxes for this farm
            $farmShipping = $base + max(0, $totalBoxes - 1) * $extra;

            if ($farmShipping > 0) {
                $total += $farmShipping;

                // Add breakdown entry for this farm group
                $breakdown[] = [
                    'farmId' => $group['farmId'],
                    'mode' => 'computed',
                    'totalBoxes' => $totalBoxes,
                    'base' => $base,
                    'extra' => $extra,
                    'lineTotal' => $farmShipping,
                    'items' => $group['items'],
                ];
            }
        }

        if ($total <= 0) {
            return [];
        }

        $adj = new OrderAdjustment();
        $adj->type = self::ADJUSTMENT_TYPE;
        $adj->setOrder($order);
        $adj->name = 'Shipping';
        $adj->description = 'Shipping (box-based per farm)';
        $adj->amount = $total; // positive adds to total
        $adj->setSourceSnapshot(['breakdown' => $breakdown]);

        Craft::info('CustomShippingAdjuster total: ' . $total, 'hacmod');

        return [$adj];
    }

    private function boxesForProduct($product, $portion): int
    {
        if (!$product) return 1;

        $type = $product->type->handle ?? null;

        if (in_array($type, ['productBox', 'normalProduct'], true)) {
            $n = (int)($product->numberOfBox ?? 1);
            return $n > 0 ? $n : 1;
        }

        if ($type === 'wholeAnimal') {
            $block = $product->productPortionControl->one();
            if (!$block) return 1;

            switch ((int)$portion) {
                case 1: return (int)($block->portion1boxes ?? 1) ?: 1;
                case 2: return (int)($block->portion2boxes ?? 1) ?: 1;
                case 4: return (int)($block->portion4boxes ?? 1) ?: 1;
                case 8: return (int)($block->portion8boxes ?? 1) ?: 1;
            }
        }

        return 1;
    }
}
