<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * The business's own money paid into the account holding money for others: to
 * cover a shortfall, such as gateway fees netted from a payout of money that was
 * not the business's to pay them from, or to hold a margin of its own money there.
 * `Dr {held bank}:{ref} / Cr operating_bank:{ref}`, the held bank being the customer-money or
 * principal-money account the transaction's
 * {@see \JoelButcher\Billing\Contracts\Ledger\HoldingBasis} requires.
 *
 * Build one with {@see \JoelButcher\Billing\Core\Ledger\OperatingTransferTransactionFactory::fromOperating()},
 * which records why the money moved. It posts only against a
 * {@see \JoelButcher\Billing\Contracts\Ledger\SegregatedAgencyChart}, and
 * refuses money routed to the `Own` basis.
 */
final readonly class TransferFromOperating implements TransactionType
{
    public function wireName(): string
    {
        return 'transfer_from_operating';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->heldBank(), $context->operatingBank());
    }
}
