<?php
namespace modules\hacmod\commerce;
use craft\base\Component;
use Craft;
use craft\elements\Entry;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\base\AdjusterInterface;
class PaymentFeeAdjuster extends Component implements AdjusterInterface
{
    public const ADJUSTMENT_TYPE = 'paymentFee';

    public function adjust(Order $order): array
    {
        $gatewayId = (int)$order->gatewayId;
        if (!$gatewayId) {
            return [];
        }

        $pct = $this->getPctForGateway($gatewayId, $order);
        if ($pct === null || (float)$pct <= 0) {
            return [];
        }

        // Base = item subtotal + shipping - discounts (pre-tax)
        $base = max(0, (float)$order->getItemSubtotal() + (float)$order->getTotalShippingCost() - (float)$order->getTotalDiscount());
        if ($base <= 0) {
            return [];
        }

        $fee = round($base * ((float)$pct / 100), 2);
        if ($fee <= 0) {
            return [];
        }

        $adj = new OrderAdjustment();
        $adj->type   = self::ADJUSTMENT_TYPE;
        $adj->name   = Craft::t('site', 'Payment fee ({pct}%)', [
            'pct' => rtrim(rtrim(number_format((float)$pct, 2, '.', ''), '0'), '.'),
        ]);
        $adj->amount = $fee;           // positive = surcharge
        $adj->included = false;
        $adj->sourceSnapshot = [
            'pct' => (float)$pct,
            'base' => $base,
            'computed' => $fee,
            'gatewayId' => $gatewayId,
        ];
        $adj->setOrder($order);
  
        return [$adj];
    }

    private function getPctForGateway(int $gatewayId, Order $order): ?float
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            $entries = Entry::find()
                ->section('paymentPercentage')
                ->status(null)
                ->all();

            foreach ($entries as $e) {
                $gid    = (int)($e->gatewayId ?? 0);
                $handle = strtolower((string)($e->gatewayHandle ?? ''));
                $pct    = (float)($e->percentage ?? 0);
                if ($gid)    { $map['id:'.$gid] = $pct; }
                if ($handle) { $map['h:'.$handle] = $pct; }
            }
        }
        // dd($map);
        $handle = strtolower((string)($order->getGateway()->handle ?? ''));

        if (array_key_exists('id:'.$gatewayId, $map)) return (float)$map['id:'.$gatewayId];
        if ($handle && array_key_exists('h:'.$handle, $map)) return (float)$map['h:'.$handle];

        return null;
    }
}
