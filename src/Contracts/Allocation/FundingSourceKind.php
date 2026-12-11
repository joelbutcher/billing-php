<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

/**
 * The kind of funding a {@see FundingSourceRef} points at. The value is stored on
 * every allocation event that names a funding source, so a case may be added but
 * never renamed.
 */
enum FundingSourceKind: string
{
    case CapturedPayment = 'captured_payment';
    case BalanceApplication = 'balance_application';
    case LenderAdvance = 'lender_advance';
    case Waiver = 'waiver';
}
