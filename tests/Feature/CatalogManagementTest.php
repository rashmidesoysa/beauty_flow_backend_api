<?php

use App\Models\Category;
use App\Models\Item;
use App\Models\Supplier;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    $this->admin = $this->actingAsAdmin();
});

it('creates a category with an image and keeps the image when updating without a new file', function () {
    $id = $this->post('/api/admin/category/create', ['name' => 'Skin Care', 'image' => fakePng()], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');
    $path = Category::find($id)->image_url;
    Storage::disk('public')->assertExists($path);

    $this->postJson("/api/admin/category/update/{$id}", ['name' => 'Skincare'])->assertOk();

    expect(Category::find($id))->name->toBe('Skincare')->image_url->toBe($path);
});

it('removes the image only when asked to', function () {
    $id = $this->post('/api/admin/category/create', ['name' => 'Hair', 'image' => fakePng()], ['Accept' => 'application/json'])->json('data.id');
    $this->postJson("/api/admin/category/update/{$id}", ['name' => 'Hair', 'remove_image' => true])->assertOk();
    expect(Category::find($id)->image_url)->toBeNull();
});

it('blocks deleting a category that still has products', function () {
    $item = Item::factory()->create();
    $this->deleteJson("/api/admin/category/delete/{$item->category_id}")->assertStatus(409)->assertJsonPath('success', false);
    expect(Category::find($item->category_id))->not->toBeNull();
});

it('soft-deletes an empty category and records who deleted it', function () {
    $category = Category::factory()->create();
    $this->deleteJson("/api/admin/category/delete/{$category->id}")->assertOk();
    $trashed = Category::withTrashed()->find($category->id);
    expect($trashed->trashed())->toBeTrue()->and((int) $trashed->deleted_by)->toBe($this->admin->id);
});

it('creates an item with a generated code, reorder level and zero stock', function () {
    $category = Category::factory()->create();

    $this->postJson('/api/admin/item/create', [
        'item_name' => 'Rose Water Toner', 'category_id' => $category->id, 'cost_price' => 800, 'list_price' => 1450, 'reorder_level' => 12,
    ])->assertCreated()
        ->assertJsonPath('data.item_code', 'ITEM00001')
        ->assertJsonPath('data.reorder_level', 12)
        ->assertJsonPath('data.stock_qty', 0);
});

it('validates item input', function () {
    $this->postJson('/api/admin/item/create', ['item_name' => '', 'category_id' => 99999, 'list_price' => -5])
        ->assertUnprocessable()->assertJsonValidationErrors(['item_name', 'category_id', 'list_price']);
});

it('refuses to delete an item that still has stock', function () {
    $item = Item::factory()->create();
    stockUp($item, 5);
    $this->deleteJson("/api/admin/item/delete/{$item->id}")->assertStatus(409);
});

it('toggles item status', function () {
    $item = Item::factory()->create();
    $this->postJson("/api/admin/item/update-status/{$item->id}")->assertOk()->assertJsonPath('data.is_active', false);
});

it('creates and updates a supplier including balance, lead time and terms', function () {
    $id = $this->postJson('/api/admin/supplier/create', [
        'fname' => 'Lanka', 'lname' => 'Cosmetics', 'email' => 'sales@lanka.lk', 'phone' => '0112345678',
        'currentBalance' => 2500, 'lead_time_days' => 5, 'payment_terms' => 'Net 30', 'Taxcode' => 'VAT1',
    ])->assertCreated()->assertJsonPath('supplier.sup_code', 'SUP00001')->json('supplier.id');

    expect((float) Supplier::find($id)->currentBalance)->toBe(2500.0);

    $this->putJson("/api/admin/supplier/update/{$id}", [
        'fname' => 'Lanka', 'lname' => 'Cosmetics Ltd', 'email' => 'sales@lanka.lk', 'phone' => '0112345678', 'lead_time_days' => 10,
    ])->assertOk()->assertJsonPath('supplier.lead_time_days', 10);
});

it('rejects duplicate supplier e-mails', function () {
    Supplier::factory()->create(['email' => 'dup@x.lk']);
    $this->postJson('/api/admin/supplier/create', ['fname' => 'A', 'lname' => 'B', 'email' => 'dup@x.lk', 'phone' => '0111111111'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});
