<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;

/**
 * A wire name billing retired before its first public release
 * ({@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::RETIRED}).
 *
 * The ledger keeps a retired name by holding a type for it: the registry refuses
 * to record one, refuses to let anyone register the name again, and still reads a
 * stored fact of it back. Billing never shipped these types in a release, so no
 * billing store should hold such a fact, and how each one posted was not kept.
 * Rather than invent a direction or accounts for them, every subclass refuses to
 * answer: {@see direction()} and {@see forwardPair()} throw. Only the wire name is
 * real.
 */
abstract readonly class RetiredTransactionType implements TransactionType
{
    /**
     * @throws UnsupportedTransactionType always: how this type moved money was not kept (programmer error)
     */
    final public function direction(): Direction
    {
        throw UnsupportedTransactionType::retiredWithoutAPosting($this->wireName());
    }

    /**
     * @throws UnsupportedTransactionType always: which accounts this type posted to was not kept (programmer error)
     */
    final public function forwardPair(PostingContext $context): AccountPair
    {
        throw UnsupportedTransactionType::retiredWithoutAPosting($this->wireName());
    }
}
