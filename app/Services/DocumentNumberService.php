<?php

namespace App\Services;

use App\Models\Grn;
use App\Models\Order;
use Illuminate\Support\Str;

/**
 * Generates human-friendly, unique document numbers.
 * Uniqueness is also enforced by unique DB indexes; callers run inside transactions.
 */
class DocumentNumberService
{
    public function nextGrnNumber(): string
    {
        $prefix = 'GRN-'.now()->format('Ymd').'-';
        $last = Grn::where('grn_number', 'like', $prefix.'%')->orderByDesc('grn_number')->lockForUpdate()->value('grn_number');
        $seq = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    public function nextOrderNumber(): string
    {
        // Random suffix: not guessable / enumerable by other customers.
        do {
            $number = 'BF-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (Order::where('order_number', $number)->exists());

        return $number;
    }
}
