<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Dict;
use Psl\Iter;

/**
 * What an agency placement splits into: the amount owed onward to the
 * principal, the agent's own fee and commission, and the tax the placement
 * carries. Posted by {@see AgencyPostingPolicy}, and booked on the
 * placement's own stream, against which {@see AgencyReversalPolicy} decides
 * each reversal in the same proportions.
 *
 * Every amount shares one currency. The amount owed onward must be positive; the
 * fee, the commission and each code's tax may be zero but never negative. The tax
 * is totalled by code, so a code may appear only once. The constructor throws
 * `InvalidArgumentException` otherwise.
 *
 * Keep the tax out of the amount owed onward. Folding it in would credit it to
 * the principal rather than to `tax_liability:{code}`, and a reversal carrying the
 * tax would then relieve a liability the placement never booked.
 *
 * Each code's tax is settled by the agent unless the components say otherwise
 * ({@see $taxSettlements}). A code the principal settles itself is owed to the
 * principal, on `principal_tax_creditor:{principal}`, rather than to the
 * authority. Build the routing from the principal's terms at the placement's
 * instant with {@see settledUnder()}, so the placement books, and its reversals
 * later relieve, the account its terms named when it was placed.
 */
final readonly class AgencyComponents
{
    /** @var list<TaxTotal> */
    public array $taxes;

    /** @var array<non-empty-string|int, TaxSettlement> the codes the principal settles; every other code is the agent's */
    public array $taxSettlements;

    /**
     * @param list<TaxTotal>                         $taxes          the tax the customer pays on top of the other
     *                                                               components, one entry per code
     * @param array<non-empty-string|int, TaxSettlement> $taxSettlements who settles each code with the authority, keyed
     *                                                               by code; a code left out is settled by the agent
     */
    public function __construct(
        public Provider $principal,
        public Money $owedOnward,
        public Money $fee,
        public Money $commission,
        array $taxes = [],
        array $taxSettlements = [],
    ) {
        $currency = $owedOnward->getCurrency();

        if (
            $fee->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()
            || $commission->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()
        ) {
            throw new InvalidArgumentException('Agency components must share a single currency.');
        }

        if (!$owedOnward->isPositive()) {
            throw new InvalidArgumentException('The amount owed onward must be strictly positive.');
        }

        if ($fee->isNegative() || $commission->isNegative()) {
            throw new InvalidArgumentException('Fee and commission components cannot be negative.');
        }

        $codes = [];

        foreach ($taxes as $tax) {
            if ($tax->amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('Agency components must share a single currency.');
            }

            if ($tax->amount->isNegative()) {
                throw new InvalidArgumentException("Tax code {$tax->code} cannot be negative on a placement.");
            }

            if (Iter\contains($codes, $tax->code)) {
                throw new InvalidArgumentException(
                    "Tax code {$tax->code} appears twice on one placement; a breakdown is totalled by code.",
                );
            }

            $codes[] = $tax->code;
        }

        foreach ($taxSettlements as $code => $_) {
            // A code that reads as a number is an int key; it names the same code.
            if (!Iter\contains($codes, (string) $code)) {
                throw new InvalidArgumentException(
                    "Tax code {$code} is routed, but the placement carries no tax under it.",
                );
            }
        }

        $this->taxes = $taxes;
        // Only the exceptions are kept, so routing a code to the agent explicitly and
        // leaving it out build equal components.
        $this->taxSettlements = Dict\filter(
            $taxSettlements,
            static fn(TaxSettlement $settlement): bool => $settlement === TaxSettlement::Principal,
        );
    }

    /**
     * The same components, with every tax code settled as the principal's terms
     * say it was at an instant: the instant the placement is booked.
     *
     * ```php
     * $terms = $principalTerms->retrieve(PrincipalTermsId::forPrincipal($components->principal));
     * $components = $components->settledUnder($terms, $placedAt);
     * ```
     *
     * @throws InvalidArgumentException when the terms are another principal's (programmer error)
     */
    public function settledUnder(PrincipalTermsAggregateRoot $terms, Instant $at): self
    {
        $expected = PrincipalTermsId::forPrincipal($this->principal)->toString();

        if ($terms->aggregateRootId()->toString() !== $expected) {
            throw new InvalidArgumentException(
                "Placements for principal {$this->principal->value} are settled under {$expected}, "
                . "not {$terms->aggregateRootId()->toString()}.",
            );
        }

        $settlements = [];

        foreach ($this->taxes as $tax) {
            $settlements[$tax->code] = $terms->taxSettlementAt($tax->code, $at);
        }

        return new self($this->principal, $this->owedOnward, $this->fee, $this->commission, $this->taxes, $settlements);
    }

    /** Who settles a code with the authority: the agent, unless the components route it to the principal. */
    public function settlementOf(string $code): TaxSettlement
    {
        return $this->taxSettlements[$code] ?? TaxSettlement::Agent;
    }

    /**
     * The total the customer owes: the sum of every component, tax included, and
     * the amount debited to `accounts_receivable`.
     */
    public function total(): Money
    {
        return $this->netOfTax()->plus($this->taxTotal());
    }

    /** The total less its tax: the onward share, the fee and the commission. */
    public function netOfTax(): Money
    {
        return $this->owedOnward->plus($this->fee)->plus($this->commission);
    }

    /** Every code's tax, summed. Zero when the placement carries none. */
    public function taxTotal(): Money
    {
        $total = Money::zero($this->owedOnward->getCurrency(), $this->owedOnward->getContext());

        foreach ($this->taxes as $tax) {
            $total = $total->plus($tax->amount);
        }

        return $total;
    }

    /** The tax booked under one code, or zero when the placement booked none under it. */
    public function taxFor(string $code): Money
    {
        foreach ($this->taxes as $tax) {
            if ($tax->code === $code) {
                return $tax->amount;
            }
        }

        return Money::zero($this->owedOnward->getCurrency(), $this->owedOnward->getContext());
    }
}
