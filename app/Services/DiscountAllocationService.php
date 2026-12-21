<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

class DiscountAllocationService
{
    private const PPN_PERCENT = 11;

    /**
     * @param  Collection<int, OrderItem>  $items  Seluruh item order, dengan qty_refunded sebelum permintaan ini.
     * @param  array<int, int>  $refundQtys  [order_item_id => qty]
     */
    public function calculateRefundAmount(Order $order, Collection $items, array $refundQtys): int
    {
        $before = $items->mapWithKeys(fn(OrderItem $item) => [$item->id => (int) $item->qty_refunded]);
        $after = $before->map(fn(int $qty, int $id) => $qty + ($refundQtys[$id] ?? 0));

        if ($items->every(fn(OrderItem $item) => $after[$item->id] >= $item->qty_ordered)) {
            return $order->remainingRefundable();
        }

        $amount = $this->cumulativeValue($items, $after) - $this->cumulativeValue($items, $before);

        return min($amount, $order->remainingRefundable());
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  Collection<int, int>  $qtys
     */
    private function cumulativeValue(Collection $items, Collection $qtys): int
    {
        $net = $items->sum(function (OrderItem $item) use ($qtys): int {
            $qty = $qtys[$item->id];
            $discount = $this->divideRounded((int) $item->allocated_discount * $qty, (int) $item->qty_ordered);

            return max(0, (int) $item->unit_price * $qty - $discount);
        });

        // PPN dibulatkan sekali di level order, sama seperti orders.tax_amount.
        return $net + $this->divideRounded($net * self::PPN_PERCENT, 100);
    }

    /** Pembagian integer dengan pembulatan setengah ke atas (tanpa float). */
    private function divideRounded(int $numerator, int $denominator): int
    {
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }
}
