<?php

namespace App\Enums;

enum StockMovementType: string
{
    case GrnIn = 'GRN_IN';
    case SaleOut = 'SALE_OUT';
    case CancelIn = 'CANCEL_IN';
    case ReturnIn = 'RETURN_IN';
    case AdjustIn = 'ADJUST_IN';
    case AdjustOut = 'ADJUST_OUT';
    case ExpiredOut = 'EXPIRED_OUT';
}
