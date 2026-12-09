<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Command;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Records the commission the lender states for an advance, under its reference
 * `$commission`, as the `commission` transaction `$transactionId`. Handle it with
 * `LenderAdvance::recordCommission()`.
 */
final readonly class RecordLenderCommission
{
    public function __construct(
        public LenderAdvanceId $advanceId,
        public TransactionId $transactionId,
        public Money $amount,
        public ExternalRef $commission,
        public Instant $recordedAt,
    ) {}
}
