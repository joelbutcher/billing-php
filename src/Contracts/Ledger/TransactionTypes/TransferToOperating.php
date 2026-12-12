<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Money withdrawn from the account holding money for others into the business's
 * own operating account: commission or a fee once it is due, or an excess over what
 * the business must hold. `Dr operating_bank:{ref} / Cr {held bank}:{ref}`, the held
 * bank being the customer-money or principal-money account the transaction's
 * {@see \JoelButcher\Billing\Contracts\Ledger\HoldingBasis} requires.
 *
 * Build one with {@see \JoelButcher\Billing\Core\Ledger\OperatingTransferTransactionFactory::toOperating()},
 * which records why the money left. It posts only against a
 * {@see \JoelButcher\Billing\Contracts\Ledger\SegregatedAgencyChart}, and
 * refuses money routed to the `Own` basis, which is the business's already.
 */
final readonly class TransferToOperating implements TransactionType
{
    public function wireName(): string
    {
        return 'transfer_to_operating';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->operatingBank(), $context->heldBank());
    }
}
