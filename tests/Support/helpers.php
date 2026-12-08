<?php

use App\Models\Item;
use App\Models\StockBatch;
use App\Services\InventoryService;
use Illuminate\Http\UploadedFile;

/** Put stock for an item into inventory as a batch (goes through the real InventoryService). */
function stockUp(Item $item, int $qty, ?string $expiry = '+180 days', float $unitCost = 100, ?string $batch = null): StockBatch
{
    return app(InventoryService::class)->receive($item, $qty, [
        'batch_number' => $batch ?? 'B-'.uniqid(),
        'expiry_date' => $expiry ? now()->modify($expiry)->toDateString() : null,
        'unit_cost' => $unitCost,
    ], null, null);
}

function shippingPayload(): array
{
    return ['name' => 'Nethmi Perera', 'phone' => '0771234567', 'address' => '12 Galle Road', 'city' => 'Colombo', 'postal_code' => '00300'];
}

/** A real 1x1 PNG (works without the GD extension). */
function fakePng(string $name = 'image.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
}
