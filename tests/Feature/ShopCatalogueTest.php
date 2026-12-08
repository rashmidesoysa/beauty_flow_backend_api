<?php

use App\Models\Category;
use App\Models\Item;

it('lists only active products and never exposes cost or supplier data', function () {
    $active = Item::factory()->create(['item_name' => 'Visible Serum']);
    Item::factory()->inactive()->create(['item_name' => 'Hidden Serum']);
    stockUp($active, 4);

    $response = $this->getJson('/api/shop/items')->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    $row = $response->json('data.0');
    expect($row['item_name'])->toBe('Visible Serum')
        ->and($row['available_qty'])->toBe(4)
        ->and($row['in_stock'])->toBeTrue()
        ->and($row)->not->toHaveKeys(['cost_price', 'avg_price', 'supplier_id', 'supplier_name']);
    expect($response->json('meta.total'))->toBe(1);
});

it('filters by search, category, price range and stock', function () {
    $face = Category::factory()->create();
    $a = Item::factory()->create(['item_name' => 'Vitamin C Serum', 'category_id' => $face->id, 'list_price' => 2500]);
    Item::factory()->create(['item_name' => 'Matte Lipstick', 'list_price' => 900]);
    Item::factory()->create(['item_name' => 'Vitamin E Cream', 'list_price' => 5000]);
    stockUp($a, 2);

    expect($this->getJson('/api/shop/items?search=vitamin')->json('meta.total'))->toBe(2)
        ->and($this->getJson("/api/shop/items?category={$face->id}")->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/shop/items?min_price=1000&max_price=3000')->json('data.0.item_name'))->toBe('Vitamin C Serum')
        ->and($this->getJson('/api/shop/items?in_stock=1')->json('meta.total'))->toBe(1);
});

it('sorts by price', function () {
    Item::factory()->create(['list_price' => 300]);
    Item::factory()->create(['list_price' => 100]);
    Item::factory()->create(['list_price' => 200]);

    $prices = collect($this->getJson('/api/shop/items?sort=price_low')->json('data'))->pluck('list_price')->map(fn ($p) => (float) $p)->all();
    expect($prices)->toBe([100.0, 200.0, 300.0]);
});

it('does not count expired stock as available on the product page', function () {
    $item = Item::factory()->create();
    stockUp($item, 10, '-1 day');
    stockUp($item, 3, '+90 days');

    $this->getJson("/api/shop/item/{$item->id}")->assertOk()->assertJsonPath('available_qty', 3)->assertJsonMissingPath('cost_price');
});

it('returns 404 for inactive product details', function () {
    $item = Item::factory()->inactive()->create();
    $this->getJson("/api/shop/item/{$item->id}")->assertNotFound();
});

it('re-prices a cart from the database and flags stock problems', function () {
    config(['beautyflow.shipping_fee' => 350, 'beautyflow.free_shipping_threshold' => 10000]);
    $a = Item::factory()->create(['list_price' => 1000]);
    $b = Item::factory()->create(['list_price' => 500]);
    stockUp($a, 5);
    stockUp($b, 1);

    $res = $this->postJson('/api/shop/cart/validate', ['items' => [
        ['item_id' => $a->id, 'quantity' => 2],
        ['item_id' => $b->id, 'quantity' => 3],
    ]])->assertOk();

    expect($res->json('data.subtotal'))->toEqual(3500)
        ->and($res->json('data.shipping_fee'))->toEqual(350)
        ->and($res->json('data.problems.0.item_id'))->toBe($b->id)
        ->and($res->json('data.problems.0.available'))->toBe(1);
});

it('lists categories and brands with active product counts', function () {
    $item = Item::factory()->create();
    Item::factory()->inactive()->create(['category_id' => $item->category_id]);

    $cat = collect($this->getJson('/api/shop/categories')->assertOk()->json('data'))->firstWhere('id', $item->category_id);
    expect($cat['items_count'])->toBe(1);
    $this->getJson('/api/shop/brands')->assertOk();
});
