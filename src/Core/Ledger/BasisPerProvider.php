<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;

/**
 * A holding basis per counterparty: the provider named on the transaction's
 * external reference. It lets one business hold different money on different
 * bases when each counterparty's money arrives and leaves on its own basis, such
 * as one gateway collecting customers' money held for them and another collecting
 * money held as a principal's agent:
 *
 * ```php
 * $bases = new BasisPerProvider()
 *     ->route('acme', HoldingBasis::Customers)
 *     ->route('acme_bank', HoldingBasis::Principal)
 *     ->route('acme_lender', HoldingBasis::Principal);
 * ```
 *
 * Route money to one basis for its whole life. A payout routed to one basis and a
 * remittance of the same money routed to another credits an account that never
 * received it: no shipped type moves money between the customer-money and principal-money
 * accounts.
 *
 * There is no fallback: a transaction whose provider has no route throws
 * {@see UnroutablePayout}, because money placed in the wrong kind of account cannot
 * be put right by a later deploy.
 */
final readonly class BasisPerProvider implements HoldingBasisRouting
{
    /** @var array<non-empty-string, HoldingBasis> */
    private array $bases;

    /**
     * @param array<string, HoldingBasis> $bases provider => basis
     */
    public function __construct(array $bases = [])
    {
        $validated = [];

        foreach ($bases as $provider => $basis) {
            if ($provider === '') {
                throw new InvalidArgumentException('A holding basis route needs a provider.');
            }

            $validated[$provider] = $basis;
        }

        $this->bases = $validated;
    }

    /**
     * Adds one route, returning a new routing; a later route for the same
     * provider replaces the earlier one.
     */
    public function route(string $provider, HoldingBasis $basis): self
    {
        // Assign rather than spread: unpacking renumbers integer-like keys such as "123".
        $bases = $this->bases;
        $bases[$provider] = $basis;

        return new self($bases);
    }

    public function basisFor(Transaction $transaction): HoldingBasis
    {
        $provider = $transaction->externalRef->provider->value;

        return $this->bases[$provider] ?? throw UnroutablePayout::noHoldingBasis($provider);
    }
}
