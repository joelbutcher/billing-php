<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * A transfer between the operating account and the money held for others that is
 * owed but not yet made. {@see FeeFundingPolicy} returns one for each gateway fee
 * taken from, or handed back to, held money.
 *
 * Move {@see $amount} at your bank first, then record {@see confirmed()} with the
 * bank transfer's reference. Several dues may share one bank transfer: record each
 * with the same reference. {@see $id} is derived from the fee, so asking again for
 * the same fee gives the same id. Key your payments on it and skip one already
 * made: recording the same id a second time throws, but only after the money has
 * moved twice.
 */
final readonly class OperatingTransferDue
{
    public function __construct(
        public TransactionId $id,
        public TransferFromOperating|TransferToOperating $type,
        public Provider $counterparty,
        public Money $amount,
        private string $reason,
    ) {}

    /**
     * The transfer as made, to record once the bank confirms it.
     *
     * @throws \InvalidArgumentException when the bank reference is empty
     */
    public function confirmed(string $bankReference, Instant $transferredAt): Transaction
    {
        $factory = $this->type instanceof TransferFromOperating
            ? OperatingTransferTransactionFactory::fromOperating(...)
            : OperatingTransferTransactionFactory::toOperating(...);

        return $factory($this->id, $this->counterparty, $this->amount, $this->reason, $bankReference, $transferredAt);
    }
}
