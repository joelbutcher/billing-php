<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Records commission the lender takes back on an advance, under its reference
 * `$clawback`, as the `commission_clawback` transaction `$transactionId`. Handle it
 * with `LenderAdvance::recordCommissionClawback()`.
 */
final readonly class RecordCommissionClawback
{
    public function __construct(
        public LenderAdvanceId $advanceId,
        public TransactionId $transactionId,
        public Money $amount,
        public ExternalRef $clawback,
        public Instant $recordedAt,
    ) {}
}
