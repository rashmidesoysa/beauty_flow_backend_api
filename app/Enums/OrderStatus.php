<?php

namespace App\Enums;

/**
 * Order lifecycle (state machine).
 *
 * pending -> confirmed -> processing -> shipped -> delivered -> returned
 *    \-----------\------------\-> cancelled
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Returned = 'returned';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered],
            self::Delivered => [self::Returned],
            self::Cancelled, self::Returned => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Stock has been taken out of inventory for orders in these states. */
    public function holdsAllocatedStock(): bool
    {
        return in_array($this, [self::Confirmed, self::Processing, self::Shipped, self::Delivered], true);
    }

    /** Customers may cancel their own order only before it is being processed. */
    public function customerCancellable(): bool
    {
        return in_array($this, [self::Pending, self::Confirmed], true);
    }

    /** Orders counted as revenue in reports. */
    public static function revenueStatuses(): array
    {
        return [self::Confirmed->value, self::Processing->value, self::Shipped->value, self::Delivered->value];
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
