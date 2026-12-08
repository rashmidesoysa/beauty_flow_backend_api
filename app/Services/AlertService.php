<?php

namespace App\Services;

use App\Enums\StockAlertType;
use App\Models\Item;
use App\Models\StockAlert;
use App\Models\StockBatch;
use App\Models\User;
use App\Notifications\StockAlertNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Rule engine for automated stock alerts. Alerts are de-duplicated (one open alert per
 * item/batch and type) and auto-resolved once the condition clears. Newly raised alerts
 * are sent to every admin (mail + in-app) as a single digest.
 */
class AlertService
{
    /** Evaluate low-stock / out-of-stock rules for the given items. */
    public function checkStockLevels(iterable $items, bool $notify = true): Collection
    {
        $raised = collect();

        foreach ($items as $item) {
            if (! $item instanceof Item) {
                $item = Item::find($item);
            }
            if (! $item) {
                continue;
            }

            $type = match (true) {
                ! $item->status => null,
                $item->stock_qty <= 0 => StockAlertType::OutOfStock,
                $item->stock_qty <= $item->reorder_level => StockAlertType::LowStock,
                default => null,
            };

            // Resolve alerts that no longer apply.
            StockAlert::open()->where('item_id', $item->id)
                ->whereIn('type', [StockAlertType::LowStock->value, StockAlertType::OutOfStock->value])
                ->when($type, fn ($q) => $q->where('type', '!=', $type->value))
                ->update(['resolved_at' => now()]);

            if (! $type) {
                continue;
            }

            $exists = StockAlert::open()->where('item_id', $item->id)->where('type', $type->value)->exists();
            if (! $exists) {
                $raised->push(StockAlert::create([
                    'type' => $type,
                    'item_id' => $item->id,
                    'message' => $type === StockAlertType::OutOfStock
                        ? "{$item->item_name} ({$item->item_code}) is out of stock."
                        : "{$item->item_name} ({$item->item_code}) is low on stock: {$item->stock_qty} left (reorder level {$item->reorder_level}).",
                ]));
            }
        }

        if ($notify) {
            $this->notifyAdmins($raised);
        }

        return $raised;
    }

    /** Raise near-expiry alerts for batches expiring within the configured window. */
    public function checkExpiry(?int $days = null, bool $notify = true): Collection
    {
        $days ??= config('beautyflow.expiry_alert_days');
        $raised = collect();

        // Batches that were sold out or written off no longer need an alert.
        StockAlert::open()->where('type', StockAlertType::NearExpiry->value)
            ->whereHas('batch', fn ($q) => $q->where('qty_available', '<=', 0))
            ->update(['resolved_at' => now()]);

        StockBatch::expiringWithin($days)->with('item')->chunkById(200, function ($batches) use ($raised) {
            foreach ($batches as $batch) {
                if (! $batch->item) {
                    continue;
                }
                $exists = StockAlert::open()->where('stock_batch_id', $batch->id)->where('type', StockAlertType::NearExpiry->value)->exists();
                if ($exists) {
                    continue;
                }
                $raised->push(StockAlert::create([
                    'type' => StockAlertType::NearExpiry,
                    'item_id' => $batch->item_id,
                    'stock_batch_id' => $batch->id,
                    'message' => "Batch {$batch->batch_number} of {$batch->item->item_name} ({$batch->qty_available} units) expires on {$batch->expiry_date->toDateString()} ({$batch->daysToExpiry()} days).",
                ]));
            }
        });

        if ($notify) {
            $this->notifyAdmins($raised);
        }

        return $raised;
    }

    /** Record alerts for batches that were just written off as expired. */
    public function recordExpired(Collection $batches, bool $notify = true): Collection
    {
        $raised = collect();
        foreach ($batches as $batch) {
            StockAlert::open()->where('stock_batch_id', $batch->id)->where('type', StockAlertType::NearExpiry->value)->update(['resolved_at' => now()]);
            $raised->push(StockAlert::create([
                'type' => StockAlertType::Expired,
                'item_id' => $batch->item_id,
                'stock_batch_id' => $batch->id,
                'message' => "Batch {$batch->batch_number} of {$batch->item?->item_name} expired and was written off.",
            ]));
        }
        if ($notify) {
            $this->notifyAdmins($raised);
        }

        return $raised;
    }

    /** Full scan used by the scheduler. */
    public function scanAll(): array
    {
        $stock = collect();
        Item::active()->chunkById(200, function ($items) use ($stock) {
            $stock->push(...$this->checkStockLevels($items, false));
        });
        $expiry = $this->checkExpiry(null, false);

        $this->notifyAdmins($stock->merge($expiry));

        return ['stock_alerts' => $stock->count(), 'expiry_alerts' => $expiry->count()];
    }

    public function notifyAdmins(Collection $alerts): void
    {
        if ($alerts->isEmpty()) {
            return;
        }

        (new \Illuminate\Database\Eloquent\Collection($alerts->all()))->loadMissing('item');
        $notification = new StockAlertNotification($alerts);
        Notification::send(User::admins()->get(), $notification);

        foreach (config('beautyflow.alert_emails') as $email) {
            Notification::route('mail', $email)->notify($notification);
        }
    }
}
