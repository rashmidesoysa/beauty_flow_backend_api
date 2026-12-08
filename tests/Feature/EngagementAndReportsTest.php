<?php

use App\Enums\OrderStatus;
use App\Models\Item;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(fn () => Notification::fake());

function deliveredOrderFor(User $customer, Item $item): Order
{
    stockUp($item, 5);
    $service = app(OrderService::class);
    $order = $service->place($customer->load('customer'), [['item_id' => $item->id, 'quantity' => 1]], shippingPayload());
    foreach ([OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered] as $s) {
        $order = $service->transition($order, $s, null);
    }

    return $order;
}

describe('wishlist', function () {
    it('adds, lists and removes wishlist items without duplicates', function () {
        $item = Item::factory()->create();
        $this->actingAsCustomer();

        $this->postJson('/api/customer/wishlist', ['item_id' => $item->id])->assertCreated();
        $this->postJson('/api/customer/wishlist', ['item_id' => $item->id])->assertCreated();
        $this->getJson('/api/customer/wishlist')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $item->id);

        $this->deleteJson("/api/customer/wishlist/{$item->id}")->assertOk();
        $this->getJson('/api/customer/wishlist')->assertJsonCount(0, 'data');
    });

    it('shows admins the most wished-for products', function () {
        $item = Item::factory()->create();
        foreach (range(1, 3) as $i) {
            $this->actingAsCustomer();
            $this->postJson('/api/customer/wishlist', ['item_id' => $item->id]);
        }
        $this->actingAsAdmin();
        $this->getJson('/api/admin/wishlists')->assertOk()->assertJsonPath('data.0.wish_count', 3);
    });
});

describe('reviews', function () {
    it('only allows verified purchasers to review', function () {
        $item = Item::factory()->create();
        $customer = $this->actingAsCustomer();

        $this->postJson("/api/customer/items/{$item->id}/reviews", ['rating' => 5])->assertForbidden();
        $this->getJson("/api/customer/items/{$item->id}/review-eligibility")->assertJsonPath('data.eligible', false);

        deliveredOrderFor($customer, $item);

        $this->postJson("/api/customer/items/{$item->id}/reviews", ['rating' => 6])->assertUnprocessable();
        $this->postJson("/api/customer/items/{$item->id}/reviews", ['rating' => 4, 'title' => 'Lovely', 'comment' => 'Smells great'])->assertCreated();
        $this->postJson("/api/customer/items/{$item->id}/reviews", ['rating' => 5])->assertOk(); // edit, not duplicate
        expect(Review::count())->toBe(1);

        $this->getJson("/api/shop/item/{$item->id}")->assertJsonPath('rating', 5)->assertJsonPath('review_count', 1);
        $this->getJson("/api/shop/item/{$item->id}/reviews")->assertJsonPath('data.0.rating', 5);
    });

    it('lets admins hide reviews from the shop', function () {
        $item = Item::factory()->create();
        $customer = User::factory()->customer()->create();
        $order = deliveredOrderFor($customer, $item);
        $review = Review::create(['user_id' => $customer->id, 'item_id' => $item->id, 'order_id' => $order->id, 'rating' => 1, 'comment' => 'spam']);

        $this->actingAsAdmin();
        $this->postJson("/api/admin/review/{$review->id}/toggle")->assertOk()->assertJsonPath('data.is_approved', false);
        $this->getJson("/api/shop/item/{$item->id}/reviews")->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/reviews?status=hidden')->assertJsonPath('meta.total', 1);
    });
});

describe('reports and dashboard', function () {
    it('builds the dashboard from live data', function () {
        $item = Item::factory()->create(['list_price' => 2000]);
        deliveredOrderFor(User::factory()->customer()->create(), $item);
        $this->actingAsAdmin();

        $res = $this->getJson('/api/admin/dashboard')->assertOk();
        expect((float) $res->json('data.kpis.sales_today'))->toBe(2350.0)
            ->and($res->json('data.order_status.delivered'))->toBe(1)
            ->and($res->json('data.sales_last_30_days'))->toHaveCount(30)
            ->and($res->json('data.top_items.0.item_id'))->toBe($item->id);
    });

    it('returns daily and monthly sales and exports CSV', function () {
        $item = Item::factory()->create(['list_price' => 1000]);
        deliveredOrderFor(User::factory()->customer()->create(), $item);
        $this->actingAsAdmin();

        $this->getJson('/api/admin/reports/sales?group=month')->assertOk()->assertJsonPath('data.group', 'month');
        $this->getJson('/api/admin/reports/sales?from=2026-12-10&to=2026-12-01')->assertUnprocessable();

        $csv = $this->get('/api/admin/reports/sales/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->streamedContent();
        expect($csv)->toContain('Period,Orders,"Items sold",Revenue');
    });

    it('exports the stock and supplier reports', function () {
        Item::factory()->create(['item_name' => '=HYPERLINK("evil")']);
        $this->actingAsAdmin();

        $stock = $this->get('/api/admin/reports/stock/export')->assertOk()->streamedContent();
        expect($stock)->toContain("'=HYPERLINK"); // CSV injection neutralised

        $this->getJson('/api/admin/reports/suppliers')->assertOk();
        $this->get('/api/admin/reports/suppliers/export')->assertOk();
    });

    it('lists and marks admin notifications as read', function () {
        $admin = User::factory()->admin()->create();
        $admin->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'x', 'data' => ['title' => 'Hi']]);
        $this->actingAsAdmin($admin);

        $this->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('unread_count', 1);
        $this->postJson('/api/admin/notifications/read-all')->assertOk();
        $this->getJson('/api/admin/notifications')->assertJsonPath('unread_count', 0);
    });

    it('lists customers with spend and lets admins deactivate them', function () {
        $customer = User::factory()->customer()->create();
        deliveredOrderFor($customer, Item::factory()->create(['list_price' => 500]));
        $this->actingAsAdmin();

        $this->getJson('/api/admin/customers')->assertOk()->assertJsonPath('data.0.orders_count', 1)->assertJsonPath('data.0.total_spent', 850);
        $this->postJson("/api/admin/customer/{$customer->customer->id}/toggle-status")->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson("/api/admin/customer/{$customer->customer->id}")->assertOk()->assertJsonCount(1, 'data.orders');
    });
});
