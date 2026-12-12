<?php

use App\Models\StockAlert;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/**
 * End-to-end API scenario covering every module working together:
 * admin sets up catalogue and receives goods -> customer registers, browses and checks out
 * -> admin processes the order -> stock, alerts, reviews and reports all update automatically.
 */
it('runs the complete Beauty Flow business process through the HTTP API', function () {
    Notification::fake();

    // Each call resets resolved guards so switching between the admin and customer tokens
    // behaves like separate HTTP requests (Laravel otherwise caches the first authenticated user).
    $api = function (string $method, string $uri, array $data = [], array $headers = []) {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $headers);
    };
    config(['beautyflow.shipping_fee' => 350, 'beautyflow.free_shipping_threshold' => 10000]);

    // ---- Admin: login --------------------------------------------------------------
    User::factory()->admin()->create(['email' => 'owner@beautyflow.lk', 'password' => 'Owner1234']);
    $adminToken = $api('POST', '/api/admin/login', ['email' => 'owner@beautyflow.lk', 'password' => 'Owner1234'])->assertOk()->json('token');
    $admin = ['Authorization' => "Bearer {$adminToken}"];

    // ---- Admin: catalogue + supplier ------------------------------------------------
    $categoryId = $api('POST', '/api/admin/category/create', ['name' => 'Skin Care'], $admin)->assertCreated()->json('data.id');
    $subId = $api('POST', '/api/admin/sub-category/create', ['name' => 'Serums', 'category_id' => $categoryId], $admin)->assertCreated()->json('data.id');
    $brandId = $api('POST', '/api/admin/brand/create', ['name' => 'Glow Lab', 'category_id' => $categoryId, 'sub_category_id' => $subId], $admin)->assertCreated()->json('data.id');
    $supplierId = $api('POST', '/api/admin/supplier/create', ['fname' => 'Ceylon', 'lname' => 'Beauty Imports', 'email' => 'orders@ceylon.lk', 'phone' => '0112223344', 'lead_time_days' => 3], $admin)->assertCreated()->json('supplier.id');
    $itemId = $api('POST', '/api/admin/item/create', [
        'item_name' => 'Niacinamide 10% Serum', 'category_id' => $categoryId, 'sub_category_id' => $subId, 'brand_id' => $brandId,
        'supplier_id' => $supplierId, 'cost_price' => 1500, 'list_price' => 2900, 'reorder_level' => 5,
    ], $admin)->assertCreated()->json('data.id');

    // Not purchasable yet: no stock.
    $api('GET', "/api/shop/item/{$itemId}")->assertJsonPath('in_stock', false);

    // ---- Admin: goods arrive (GRN) ----------------------------------------------------
    $api('POST', '/api/admin/grn/create', [
        'supplier_id' => $supplierId, 'expected_date' => now()->toDateString(), 'received_date' => now()->toDateString(),
        'items' => [
            ['item_id' => $itemId, 'batch_number' => 'NIA-OLD', 'expiry_date' => now()->addMonths(4)->toDateString(), 'qty_received' => 4, 'unit_cost' => 1500],
        ],
    ], $admin)->assertCreated();
    $api('POST', '/api/admin/grn/create', [
        'supplier_id' => $supplierId, 'expected_date' => now()->subDays(2)->toDateString(), 'received_date' => now()->toDateString(),
        'items' => [
            ['item_id' => $itemId, 'batch_number' => 'NIA-NEW', 'expiry_date' => now()->addYear()->toDateString(), 'qty_received' => 10, 'qty_rejected' => 2, 'unit_cost' => 1600],
        ],
    ], $admin)->assertCreated();

    $api('GET', "/api/shop/item/{$itemId}")->assertJsonPath('available_qty', 12);

    // ---- Customer: register, browse, wishlist, checkout -------------------------------
    $customerToken = $api('POST', '/api/customer/register', [
        'fname' => 'Kavindi', 'lname' => 'Silva', 'email' => 'kavindi@example.com', 'phone' => '0779998887',
        'password' => 'Kavindi99', 'password_confirmation' => 'Kavindi99', 'address' => '5 Temple Rd', 'city' => 'Galle',
    ])->assertCreated()->json('token');
    $customer = ['Authorization' => "Bearer {$customerToken}"];

    $api('GET', '/api/shop/items?search=niacinamide')->assertJsonPath('data.0.id', $itemId);
    $api('POST', '/api/customer/wishlist', ['item_id' => $itemId], $customer)->assertCreated();

    $quote = $api('POST', '/api/shop/cart/validate', ['items' => [['item_id' => $itemId, 'quantity' => 9]]])->json('data');
    expect($quote['problems'])->toBeEmpty()->and((float) $quote['total'])->toBe(26100.0); // 9 x 2900, free shipping

    $order = $api('POST', '/api/customer/orders', ['items' => [['item_id' => $itemId, 'quantity' => 9]], 'shipping' => shippingPayload()], $customer)
        ->assertCreated()->json('data');

    // ---- Admin: process the order ------------------------------------------------------
    foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
        $api('POST', "/api/admin/order/{$order['id']}/status", ['status' => $status], $admin)->assertOk()->assertJsonPath('data.status', $status);
    }

    // FEFO: the 4 older units went first, then 5 of the newer batch. 12 - 9 = 3 left.
    $batches = collect($api('GET', "/api/admin/inventory/{$itemId}/batches", [], $admin)->json('data'))->keyBy('batch_number');
    expect($batches['NIA-OLD']['qty_available'])->toBe(0)->and($batches['NIA-NEW']['qty_available'])->toBe(3);

    // Real-time low-stock alert (3 <= reorder level 5)
    expect(StockAlert::open()->where('item_id', $itemId)->where('type', 'LOW_STOCK')->exists())->toBeTrue();

    // ---- Customer: track order and review ---------------------------------------------
    $api('GET', "/api/customer/orders/{$order['order_number']}", [], $customer)
        ->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.payment.status', 'paid')->assertJsonCount(5, 'data.history');
    $api('POST', "/api/customer/items/{$itemId}/reviews", ['rating' => 5, 'comment' => 'Cleared my skin!'], $customer)->assertCreated();

    // ---- Reports reflect everything ----------------------------------------------------
    $dash = $api('GET', '/api/admin/dashboard', [], $admin)->assertOk()->json('data');
    expect((float) $dash['kpis']['sales_today'])->toBe(26100.0)->and($dash['kpis']['low_stock'])->toBe(1);

    $sales = $api('GET', '/api/admin/reports/sales', [], $admin)->json('data.totals');
    // cost: 4 x 1500 + 5 x 1600 = 14000
    expect($sales['revenue'])->toEqual(26100)->and($sales['cost'])->toEqual(14000)->and($sales['gross_profit'])->toEqual(12100);

    $supplier = collect($api('GET', '/api/admin/reports/suppliers', [], $admin)->json('data'))->firstWhere('supplier_id', $supplierId);
    expect($supplier['grn_count'])->toBe(2)->and($supplier['on_time_rate'])->toEqual(50)->and($supplier['units_rejected'])->toBe(2);

    // Ledger is consistent with batches and cached stock.
    $api('POST', '/api/admin/inventory/reconcile', [], $admin)->assertJsonPath('message', 'Stock is fully reconciled');

    // Customer logout revokes the token (fresh app instance so the guard re-reads it).
    $api('POST', '/api/customer/logout', [], $customer)->assertOk();
    $api('GET', '/api/customer/orders', [], $customer)->assertUnauthorized();
});
