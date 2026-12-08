<?php

namespace App\Enums;

enum StockAlertType: string
{
    case LowStock = 'LOW_STOCK';
    case OutOfStock = 'OUT_OF_STOCK';
    case NearExpiry = 'NEAR_EXPIRY';
    case Expired = 'EXPIRED';
}
