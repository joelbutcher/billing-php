<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Ledger\Contracts\TransactionId;

/**
 * Records that the lender took back `$amount` of an advance while the sale stands,
 * under its reference `$clawback`, as the `clawback` transaction `$transactionId`.
 * Handle it with `LenderAdvance::recordClawback()`.
 */
final readonly class RecordAdvanceClawback
{
    public function __construct(
        public LenderAdvanceId $advanceId,
        public TransactionId $transactionId,
        public Money $amount,
        public ExternalRef $clawback,
        public Instant $recordedAt,
    ) {}
}
