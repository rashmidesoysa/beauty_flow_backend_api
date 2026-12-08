<?php

use App\Enums\OrderStatus;

it('allows only the documented order transitions', function (OrderStatus $from, array $allowed) {
    foreach (OrderStatus::cases() as $to) {
        expect($from->canTransitionTo($to))->toBe(in_array($to, $allowed, true), "{$from->value} -> {$to->value}");
    }
})->with([
    'pending' => [OrderStatus::Pending, [OrderStatus::Confirmed, OrderStatus::Cancelled]],
    'confirmed' => [OrderStatus::Confirmed, [OrderStatus::Processing, OrderStatus::Cancelled]],
    'processing' => [OrderStatus::Processing, [OrderStatus::Shipped, OrderStatus::Cancelled]],
    'shipped' => [OrderStatus::Shipped, [OrderStatus::Delivered]],
    'delivered' => [OrderStatus::Delivered, [OrderStatus::Returned]],
    'cancelled' => [OrderStatus::Cancelled, []],
    'returned' => [OrderStatus::Returned, []],
]);

it('knows which states hold allocated stock', function () {
    expect(OrderStatus::Pending->holdsAllocatedStock())->toBeFalse()
        ->and(OrderStatus::Confirmed->holdsAllocatedStock())->toBeTrue()
        ->and(OrderStatus::Shipped->holdsAllocatedStock())->toBeTrue()
        ->and(OrderStatus::Cancelled->holdsAllocatedStock())->toBeFalse();
});

it('lets customers cancel only before processing', function () {
    expect(OrderStatus::Pending->customerCancellable())->toBeTrue()
        ->and(OrderStatus::Confirmed->customerCancellable())->toBeTrue()
        ->and(OrderStatus::Processing->customerCancellable())->toBeFalse()
        ->and(OrderStatus::Delivered->customerCancellable())->toBeFalse();
});
