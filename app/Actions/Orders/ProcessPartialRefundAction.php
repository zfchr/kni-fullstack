<?php

namespace App\Actions\Orders;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\WarehouseStock;
use App\Services\CreditLedgerService;
use App\Services\DiscountAllocationService;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class ProcessPartialRefundAction
{
    public function __construct(
        private readonly DiscountAllocationService $discountService,
        private readonly CreditLedgerService $creditLedgerService,
    ) {}

    /**
     * @param  array<int, array{order_item_id: int, qty: int}>  $items
     * @return array<string, mixed> Data order setelah refund.
     */
    public function execute(Order $order, array $items, ?string $idempotencyKey = null, ?int $userId = null): array
    {
        $refundQtys = $this->sumQtyPerItem($items);

        return DB::transaction(function () use ($order, $refundQtys, $idempotencyKey, $userId): array {
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $fingerprint = hash('sha256', json_encode($refundQtys));

            if ($idempotencyKey !== null && ! $this->claimKey($idempotencyKey, $lockedOrder)) {
                return $this->replay($idempotencyKey, $lockedOrder, $fingerprint);
            }

            $orderItems = OrderItem::where('order_id', $lockedOrder->id)
                ->orderBy('warehouse_id')
                ->orderBy('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($refundQtys as $itemId => $qty) {
                $item = $orderItems->get($itemId)
                    ?? throw (new ModelNotFoundException)->setModel(OrderItem::class, [$itemId]);

                if ($qty <= 0 || $qty > $item->qtyRefundable()) {
                    throw new DomainException("Invalid refund qty for item #{$item->id}.");
                }
            }

            $refundedItems = $orderItems->only(array_keys($refundQtys));
            $stocks = $this->lockStocks($refundedItems);

            // Harus dihitung sebelum qty_refunded diubah.
            $totalRefund = $this->discountService->calculateRefundAmount($lockedOrder, $orderItems, $refundQtys);

            foreach ($refundedItems as $item) {
                $qty = $refundQtys[$item->id];
                $stock = $stocks->get("{$item->warehouse_id}:{$item->product_id}")
                    ?? throw (new ModelNotFoundException)->setModel(WarehouseStock::class);

                // Barang retur masuk karantina, bukan stok siap jual.
                $stock->increment('stock_quarantine', $qty);
                $item->increment('qty_refunded', $qty);
            }

            $lockedOrder->refunded_amount += $totalRefund;
            $lockedOrder->save();

            $this->creditLedgerService->credit(
                customer: $lockedOrder->customer,
                amount: $totalRefund,
                reference: $lockedOrder,
                notes: "Partial refund for {$lockedOrder->invoice_no}",
                userId: $userId,
            );

            $data = $lockedOrder->fresh(['customer', 'items.product', 'items.warehouse'])->toArray();

            if ($idempotencyKey !== null) {
                IdempotencyKey::where('key', $idempotencyKey)->firstOrFail()->update([
                    'response_body' => ['fingerprint' => $fingerprint, 'data' => $data],
                ]);
            }

            return $data;
        }, attempts: 3);
    }

    /**
     * @param  array<int, array{order_item_id: int, qty: int}>  $items
     * @return array<int, int> [order_item_id => total qty], terurut berdasarkan id.
     */
    private function sumQtyPerItem(array $items): array
    {
        $totals = [];

        foreach ($items as $entry) {
            $id = (int) $entry['order_item_id'];
            $totals[$id] = ($totals[$id] ?? 0) + (int) $entry['qty'];
        }

        ksort($totals);

        return $totals;
    }

    /**
     * Lock semua baris stok sekaligus dengan urutan tetap untuk mencegah deadlock.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return Collection<string, WarehouseStock>
     */
    private function lockStocks(Collection $items): Collection
    {
        return WarehouseStock::query()
            ->where(function ($query) use ($items): void {
                foreach ($items as $item) {
                    $query->orWhere(fn($pair) => $pair
                        ->where('warehouse_id', $item->warehouse_id)
                        ->where('product_id', $item->product_id));
                }
            })
            ->orderBy('warehouse_id')
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn(WarehouseStock $stock) => "{$stock->warehouse_id}:{$stock->product_id}");
    }

    /**
     * Klaim key di dalam transaksi. Unique index membuat request kembar menunggu,
     * dan klaim ikut ter-rollback bila refund gagal.
     */
    private function claimKey(string $key, Order $order): bool
    {
        return IdempotencyKey::insertOrIgnore([
            'key' => $key,
            'endpoint' => $this->endpoint($order),
            'response_status' => 200,
            'response_body' => '{}',
        ]) === 1;
    }

    private function replay(string $key, Order $order, string $fingerprint): array
    {
        $stored = IdempotencyKey::where('key', $key)->firstOrFail();

        if (
            $stored->endpoint !== $this->endpoint($order)
            || ($stored->response_body['fingerprint'] ?? null) !== $fingerprint
        ) {
            throw new DomainException('Idempotency key already used for a different request.');
        }

        return $stored->response_body['data'];
    }

    private function endpoint(Order $order): string
    {
        return "orders/{$order->id}/refund";
    }
}
