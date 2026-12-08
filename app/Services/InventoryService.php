<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessRuleException;
use App\Models\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Single entry point for every stock change. Each change:
 *  1. updates the affected batch(es),
 *  2. updates the cached items.stock_qty,
 *  3. appends an immutable row to stock_movements (audit ledger).
 * All public methods must be called inside a DB transaction (they open one if needed).
 */
class InventoryService
{
    /** Receive new stock (from a GRN or a positive adjustment) as a new batch. */
    public function receive(Item $item, int $qty, array $batch, ?Model $reference, ?int $userId, StockMovementType $type = StockMovementType::GrnIn, ?string $note = null): StockBatch
    {
        if ($qty <= 0) {
            throw new BusinessRuleException('Received quantity must be greater than zero.');
        }

        return DB::transaction(function () use ($item, $qty, $batch, $reference, $userId, $type, $note) {
            $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();

            $stockBatch = StockBatch::create([
                'item_id' => $item->id,
                'grn_item_id' => $batch['grn_item_id'] ?? null,
                'batch_number' => $batch['batch_number'] ?? ('ADJ-'.now()->format('YmdHis')),
                'manufacture_date' => $batch['manufacture_date'] ?? null,
                'expiry_date' => $batch['expiry_date'] ?? null,
                'qty_received' => $qty,
                'qty_available' => $qty,
                'unit_cost' => $batch['unit_cost'] ?? $item->cost_price ?? 0,
                'received_at' => now(),
            ]);

            // Weighted average cost keeps margin reports accurate.
            if (isset($batch['unit_cost'])) {
                $onHand = max(0, (int) $item->stock_qty);
                $currentAvg = (float) ($item->avg_price ?: $item->cost_price);
                $newAvg = ($onHand * $currentAvg + $qty * (float) $batch['unit_cost']) / ($onHand + $qty);
                $item->avg_price = round($newAvg, 2);
                $item->cost_price = $batch['unit_cost'];
            }

            $item->stock_qty = $item->stock_qty + $qty;
            $item->save();

            $this->record($item, $stockBatch, $type, $qty, $reference, $userId, $note);

            return $stockBatch;
        });
    }

    /** Quantity that can physically be sold today (in-stock, non-expired batches). */
    public function sellableQuantity(int $itemId): int
    {
        return (int) StockBatch::where('item_id', $itemId)->sellable()->sum('qty_available');
    }

    /** Quantity promised to pending (not yet confirmed) orders. */
    public function reservedQuantity(int $itemId, ?int $excludeOrderId = null): int
    {
        return (int) OrderItem::query()
            ->where('item_id', $itemId)
            ->whereHas('order', function ($q) use ($excludeOrderId) {
                $q->where('status', OrderStatus::Pending->value);
                if ($excludeOrderId) {
                    $q->where('id', '!=', $excludeOrderId);
                }
            })
            ->sum('quantity');
    }

    /** Available-to-promise = sellable stock minus pending reservations. */
    public function availableToPromise(int $itemId, ?int $excludeOrderId = null): int
    {
        return max(0, $this->sellableQuantity($itemId) - $this->reservedQuantity($itemId, $excludeOrderId));
    }

    /** Bulk version of sellableQuantity for listings (one query). */
    public function sellableQuantities(array $itemIds): Collection
    {
        if (! $itemIds) {
            return collect();
        }

        return StockBatch::query()
            ->whereIn('item_id', $itemIds)
            ->sellable()
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(qty_available) as qty')
            ->pluck('qty', 'item_id')
            ->map(fn ($q) => (int) $q);
    }

    /**
     * Deduct stock for a confirmed order using First-Expiry-First-Out.
     * Expired batches are never allocated. Throws if stock is insufficient.
     */
    public function allocateForOrder(Order $order, ?int $userId): void
    {
        DB::transaction(function () use ($order, $userId) {
            $lines = $order->items()->orderBy('item_id')->get();

            foreach ($lines as $line) {
                $item = Item::whereKey($line->item_id)->lockForUpdate()->firstOrFail();
                $remaining = $line->quantity;
                $costTotal = 0.0;

                $batches = StockBatch::where('item_id', $item->id)->sellable()->fefo()->lockForUpdate()->get();

                if ($batches->sum('qty_available') < $remaining) {
                    throw new BusinessRuleException(
                        "Insufficient sellable stock for {$item->item_name}. Available: {$batches->sum('qty_available')}, required: {$remaining}.",
                        422,
                        ['item_id' => $item->id, 'available' => (int) $batches->sum('qty_available')]
                    );
                }

                foreach ($batches as $batch) {
                    if ($remaining === 0) {
                        break;
                    }
                    $take = min($remaining, $batch->qty_available);
                    $batch->decrement('qty_available', $take);
                    $item->stock_qty -= $take;
                    $costTotal += $take * (float) $batch->unit_cost;
                    $remaining -= $take;
                    $this->record($item, $batch, StockMovementType::SaleOut, -$take, $order, $userId, "Order {$order->order_number}");
                }

                $item->save();
                $line->update(['unit_cost' => round($costTotal / max(1, $line->quantity), 2), 'cost_total' => round($costTotal, 2)]);
            }
        });
    }

    /** Put back every unit previously allocated to this order (cancellation or customer return). */
    public function releaseOrder(Order $order, StockMovementType $type, ?int $userId): void
    {
        DB::transaction(function () use ($order, $type, $userId) {
            $allocations = StockMovement::query()
                ->where('reference_type', $order->getMorphClass())
                ->where('reference_id', $order->id)
                ->where('type', StockMovementType::SaleOut->value)
                ->orderBy('item_id')
                ->get();

            foreach ($allocations as $movement) {
                $item = Item::whereKey($movement->item_id)->lockForUpdate()->firstOrFail();
                $qty = abs($movement->quantity);
                $batch = $movement->stock_batch_id ? StockBatch::whereKey($movement->stock_batch_id)->lockForUpdate()->first() : null;
                $batch?->increment('qty_available', $qty);
                $item->stock_qty += $qty;
                $item->save();
                $this->record($item, $batch, $type, $qty, $order, $userId, "Order {$order->order_number}");
            }
        });
    }

    /**
     * Manual stock correction. Positive delta creates/extends a batch, negative delta removes
     * from a given batch or FEFO across batches (expired first, since they are the likely loss).
     */
    public function adjust(Item $item, int $delta, string $reason, ?int $userId, ?int $batchId = null, array $batchData = []): void
    {
        if ($delta === 0) {
            throw new BusinessRuleException('Adjustment quantity cannot be zero.');
        }

        DB::transaction(function () use ($item, $delta, $reason, $userId, $batchId, $batchData) {
            if ($delta > 0) {
                if ($batchId) {
                    $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
                    $batch = StockBatch::where('item_id', $item->id)->whereKey($batchId)->lockForUpdate()->firstOrFail();
                    $batch->increment('qty_available', $delta);
                    $item->stock_qty += $delta;
                    $item->save();
                    $this->record($item, $batch, StockMovementType::AdjustIn, $delta, null, $userId, $reason);
                } else {
                    $this->receive($item, $delta, $batchData + ['unit_cost' => $item->avg_price ?: $item->cost_price], null, $userId, StockMovementType::AdjustIn, $reason);
                }

                return;
            }

            $item = Item::whereKey($item->id)->lockForUpdate()->firstOrFail();
            $remaining = abs($delta);
            $query = StockBatch::where('item_id', $item->id)->where('qty_available', '>', 0);
            $batches = $batchId ? $query->whereKey($batchId)->lockForUpdate()->get() : $query->fefo()->lockForUpdate()->get();

            if ($batches->sum('qty_available') < $remaining) {
                throw new BusinessRuleException("Cannot remove {$remaining} units of {$item->item_name}; only {$batches->sum('qty_available')} on hand in the selected batch(es).");
            }

            foreach ($batches as $batch) {
                if ($remaining === 0) {
                    break;
                }
                $take = min($remaining, $batch->qty_available);
                $batch->decrement('qty_available', $take);
                $item->stock_qty -= $take;
                $remaining -= $take;
                $this->record($item, $batch, StockMovementType::AdjustOut, -$take, null, $userId, $reason);
            }
            $item->save();
        });
    }

    /** Write off every expired batch that still has quantity. Returns the number of batches written off. */
    public function writeOffExpired(?int $userId = null): Collection
    {
        return DB::transaction(function () use ($userId) {
            $batches = StockBatch::expired()->with('item')->lockForUpdate()->get();

            foreach ($batches as $batch) {
                $item = Item::whereKey($batch->item_id)->lockForUpdate()->firstOrFail();
                $qty = $batch->qty_available;
                $batch->update(['qty_available' => 0]);
                $item->stock_qty -= $qty;
                $item->save();
                $this->record($item, $batch, StockMovementType::ExpiredOut, -$qty, null, $userId, "Batch {$batch->batch_number} expired on {$batch->expiry_date->toDateString()}");
            }

            return $batches;
        });
    }

    /**
     * Automated stock reconciliation: compares the cached stock_qty, the sum of batches and the
     * movement ledger for every item. With $fix=true, corrects the cache from batches and posts a
     * correcting ledger entry when the ledger drifted.
     *
     * @return list<array{item_id:int,item_code:string,item_name:string,cached:int,batches:int,ledger:int}>
     */
    public function reconcile(bool $fix = false, ?int $userId = null): array
    {
        $batchSums = StockBatch::groupBy('item_id')->selectRaw('item_id, SUM(qty_available) as qty')->pluck('qty', 'item_id');
        $ledgerSums = StockMovement::groupBy('item_id')->selectRaw('item_id, SUM(quantity) as qty')->pluck('qty', 'item_id');
        $discrepancies = [];

        Item::withTrashed()->select(['id', 'item_code', 'item_name', 'stock_qty'])->orderBy('id')->chunk(200, function ($items) use ($batchSums, $ledgerSums, $fix, $userId, &$discrepancies) {
            foreach ($items as $item) {
                $batches = (int) ($batchSums[$item->id] ?? 0);
                $ledger = (int) ($ledgerSums[$item->id] ?? 0);
                if ($item->stock_qty === $batches && $ledger === $batches) {
                    continue;
                }
                $discrepancies[] = [
                    'item_id' => $item->id,
                    'item_code' => $item->item_code,
                    'item_name' => $item->item_name,
                    'cached' => (int) $item->stock_qty,
                    'batches' => $batches,
                    'ledger' => $ledger,
                ];

                if ($fix) {
                    DB::transaction(function () use ($item, $batches, $ledger, $userId) {
                        $locked = Item::withTrashed()->whereKey($item->id)->lockForUpdate()->first();
                        $locked->stock_qty = $batches;
                        $locked->save();
                        if ($ledger !== $batches) {
                            $diff = $batches - $ledger;
                            $this->record($locked, null, $diff > 0 ? StockMovementType::AdjustIn : StockMovementType::AdjustOut, $diff, null, $userId, 'Automated reconciliation correction');
                        }
                    });
                }
            }
        });

        return $discrepancies;
    }

    private function record(Item $item, ?StockBatch $batch, StockMovementType $type, int $qty, ?Model $reference, ?int $userId, ?string $note): StockMovement
    {
        return StockMovement::create([
            'item_id' => $item->id,
            'stock_batch_id' => $batch?->id,
            'type' => $type,
            'quantity' => $qty,
            'balance_after' => (int) $item->stock_qty,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'note' => $note ? mb_substr($note, 0, 500) : null,
            'created_by' => $userId,
        ]);
    }
}
