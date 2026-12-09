<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use InvalidArgumentException;

/**
 * A fully-resolved reference to a ledger account: its stable {@see $code}
 * (e.g. `accounts_receivable`, `gateway_clearing:acme`, `bank:acme`) and its
 * {@see AccountType}.
 *
 * References are produced by a {@see ChartOfAccounts}; a journal line carries one
 * so entries are self-describing without a second lookup. Equality is by exact
 * type and code.
 */
final readonly class AccountReference
{
    /** @var non-empty-string */
    public string $code;

    public function __construct(
        public AccountType $type,
        string $code,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('An account code cannot be empty.');
        }

        $this->code = $code;
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->code === $this->code;
    }
}
