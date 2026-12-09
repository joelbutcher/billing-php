<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use LogicException;

/**
 * A type under any wire name, for asking the registry what it does with a name
 * no shipped type declares.
 *
 * It lives outside {@see \JoelButcher\Billing\Tests\Contract\Ledger\TransactionTypeWireNamesTest}
 * on purpose. That test must stay unchanged for as long as the wire names are
 * stored, and a fixture written inline would have to implement every method of
 * {@see TransactionType} — so any change to the interface would force an edit to
 * the one file that must not move. Keeping the implementation here means the
 * interface can grow while the contract test only ever constructs this.
 */
final readonly class RegistryOnlyType implements TransactionType
{
    /**
     * @param non-empty-string $wireName
     */
    public function __construct(
        private string $wireName,
    ) {}

    public function wireName(): string
    {
        return $this->wireName;
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        throw new LogicException('A registry fixture is never posted.');
    }
}
