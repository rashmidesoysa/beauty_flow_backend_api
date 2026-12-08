<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Grn;
use App\Models\Item;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

/**
 * Goods Received Note processing: records what arrived from a supplier and
 * automatically posts accepted quantities into inventory as expiry-tracked batches.
 */
class GrnService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AlertService $alerts,
        private readonly DocumentNumberService $numbers,
    ) {}

    public function create(array $data, int $userId): Grn
    {
        $grn = DB::transaction(function () use ($data, $userId) {
            $supplier = Supplier::findOrFail($data['supplier_id']);
            if (! $supplier->is_active) {
                throw new BusinessRuleException('Cannot receive goods from an inactive supplier.');
            }

            $grn = Grn::create([
                'grn_number' => $this->numbers->nextGrnNumber(),
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
                'expected_date' => $data['expected_date'] ?? null,
                'received_date' => $data['received_date'] ?? now()->toDateString(),
                'remarks' => $data['remarks'] ?? null,
                'created_by' => $userId,
            ]);

            $totalAmount = 0;
            $totalReceived = 0;
            $totalRejected = 0;

            foreach ($data['items'] as $line) {
                $item = Item::findOrFail($line['item_id']);
                $received = (int) $line['qty_received'];
                $rejected = (int) ($line['qty_rejected'] ?? 0);
                $accepted = $received - $rejected;

                if ($accepted < 0) {
                    throw new BusinessRuleException("Rejected quantity cannot exceed received quantity for {$item->item_name}.");
                }
                if ($item->track_expiry && empty($line['expiry_date'])) {
                    throw new BusinessRuleException("Expiry date is required for {$item->item_name}.");
                }

                $lineTotal = round($accepted * (float) $line['unit_cost'], 2);
                $grnItem = $grn->items()->create([
                    'item_id' => $item->id,
                    'batch_number' => $line['batch_number'],
                    'manufacture_date' => $line['manufacture_date'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'qty_received' => $received,
                    'qty_rejected' => $rejected,
                    'unit_cost' => $line['unit_cost'],
                    'line_total' => $lineTotal,
                ]);

                if ($accepted > 0) {
                    $this->inventory->receive($item, $accepted, [
                        'grn_item_id' => $grnItem->id,
                        'batch_number' => $line['batch_number'],
                        'manufacture_date' => $line['manufacture_date'] ?? null,
                        'expiry_date' => $line['expiry_date'] ?? null,
                        'unit_cost' => (float) $line['unit_cost'],
                    ], $grn, $userId, note: "GRN {$grn->grn_number}");
                }

                $totalAmount += $lineTotal;
                $totalReceived += $received;
                $totalRejected += $rejected;
            }

            // Accepted goods are payable to the supplier.
            $supplier->currentBalance = (float) $supplier->currentBalance + $totalAmount;
            $supplier->save();

            $grn->update(['total_amount' => $totalAmount, 'total_received' => $totalReceived, 'total_rejected' => $totalRejected]);

            return $grn;
        });

        $grn->load(['items.item', 'supplier']);
        // Restocking may clear low-stock alerts; new batches may already be near expiry.
        $this->alerts->checkStockLevels($grn->items->pluck('item')->unique('id'));
        $this->alerts->checkExpiry();

        return $grn;
    }
}
