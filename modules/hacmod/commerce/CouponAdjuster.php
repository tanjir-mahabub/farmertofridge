<?php

namespace modules\hacmod\commerce;

use craft\base\Component;
use craft\commerce\base\AdjusterInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\db\Query;
use craft\elements\Entry;
use modules\hacmod\CustomFunctions;

class CouponAdjuster extends Component implements AdjusterInterface
{

     public function adjust(Order $order): array
    {
        $code = trim((string)$order->getFieldValue('customCouponCode'));
        if (!$code) {
            return [];
        }

        // Find coupon row
        $row = (new Query())
            ->from('{{%coupon}}')
            ->where([
                'code'     => $code,
                'isActive' => 1,
            ])
            ->one();

        if (!$row) {
            return [];
        }

        // --- Date validity (validFrom / validTo) ---
        $now = new \DateTimeImmutable('now');

        if (!empty($row['validFrom'])) {
            $validFrom = new \DateTimeImmutable($row['validFrom']);
            if ($now < $validFrom) {
                // Not started yet
                return [];
            }
        }

        if (!empty($row['validTo'])) {
            $validTo = new \DateTimeImmutable($row['validTo']);
            if ($now > $validTo) {
                // Already expired
                return [];
            }
        }

        // --- Max Redemptions (global limit) ---
        // Leave 0 or null = unlimited
        $maxRedemptions = isset($row['maxRedemptions']) ? (int)$row['maxRedemptions'] : 0;

        if ($maxRedemptions > 0) {
            $totalUsed = Order::find()
                ->isCompleted(true)
                ->customCouponCode($code)
                ->count();

            if ($totalUsed >= $maxRedemptions) {
                // Global limit reached
                return [];
            }
        }

        // --- Per User Limit ---
        $perUserLimit = isset($row['perUserLimit']) ? (int)$row['perUserLimit'] : 0;

        if ($perUserLimit > 0) {
            $userQuery = Order::find()
                ->isCompleted(true)
                ->customCouponCode($code);

            // Prefer customerId if available, fallback to email
            if ($order->customerId) {
                $userQuery->customerId($order->customerId);
            } elseif ($order->email) {
                $userQuery->email($order->email);
            }

            $userUsed = $userQuery->count();

            if ($userUsed >= $perUserLimit) {
                // This customer already hit their limit
                return [];
            }
        }

        // --- Discount calculation ---
        $discountType   = $row['discountType']   ?? 'percent';
        $discountAmount = (float)($row['discountAmount'] ?? 0);

        if ($discountAmount <= 0) {
            return [];
        }

        // Base to discount – currently whole itemSubtotal
        $base = (float)$order->itemSubtotal;
        if ($base <= 0) {
            return [];
        }

        if ($discountType === 'percent') {
            $value = round($base * ($discountAmount / 100), 2);
        } else { // fixed
            $value = min($discountAmount, $base);
        }

        if ($value <= 0) {
            return [];
        }

        $adj = new OrderAdjustment();
        $adj->type = 'discount';
        $adj->name = 'Coupon: ' . $code;
        $adj->description = 'Coupon discount';
        $adj->orderId = $order->id;
        $adj->amount = -$value; // negative = discount
        $adj->included = false;
        $adj->sourceSnapshot = [
            'couponCode'      => $code,
            'discountType'    => $discountType,
            'discountAmount'  => $discountAmount,
            'maxRedemptions'  => $maxRedemptions,
            'perUserLimit'    => $perUserLimit,
        ];

        return [$adj];
    }
}

?>