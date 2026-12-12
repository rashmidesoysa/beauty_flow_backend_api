<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a request is valid but violates a business rule
 * (e.g. insufficient stock, illegal order status transition).
 * Rendered as a 422 JSON response with a safe, user-facing message.
 */
class BusinessRuleException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422, private readonly array $context = [])
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function context(): array
    {
        return $this->context;
    }
}
