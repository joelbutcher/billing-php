<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\TransactionId;
use Psl\Dict;
use Psl\Iter;
use Psl\Vec;

/**
 * How much of an agency placement one reversal gives back, account by
 * account: the principal's onward share, the agent's fee and commission, and each
 * code's tax. It is decided once, when the reversal is recorded against the
 * placement ({@see AgencyPlacementAggregateRoot::reverse()}), and posted from
 * exactly as recorded by `AgencyPostingPolicy::postReversal()`.
 *
 * Each code's tax is relieved from the account the placement booked it to:
 * `tax_liability:{code}`, or `principal_tax_creditor:{principal}` for a code the
 * principal settles itself ({@see $taxSettlements}). The split carries the
 * placement's routing, not the principal's terms at the time of the reversal, so
 * a change to the terms after the placement never moves what it booked.
 *
 * Every amount shares one currency and none is negative. The tax is totalled by
 * code, so a code may appear only once. The constructor throws
 * `InvalidArgumentException` otherwise.
 */
final readonly class AgencyReversalSplit
{
    /** @var list<TaxTotal> */
    public array $taxes;

    /** @var array<non-empty-string|int, TaxSettlement> the codes the principal settles; every other code is the agent's */
    public array $taxSettlements;

    /**
     * @param TransactionId                          $transaction    the reversal this split was decided for
     * @param list<TaxTotal>                         $taxes          the tax the reversal relieves, one entry per code
     * @param array<non-empty-string|int, TaxSettlement> $taxSettlements who the placement booked each code as settled
     *                                                               by, keyed by code; a code left out is the agent's
     */
    public function __construct(
        public TransactionId $transaction,
        public Provider $principal,
        public Money $owedOnward,
        public Money $fee,
        public Money $commission,
        array $taxes = [],
        array $taxSettlements = [],
    ) {
        $currency = $owedOnward->getCurrency();
        $codes = [];

        foreach ([
            $owedOnward,
            $fee,
            $commission,
            ...Vec\map($taxes, static fn(TaxTotal $tax): Money => $tax->amount),
        ] as $amount) {
            if ($amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('A reversal split must be in a single currency.');
            }

            if ($amount->isNegative()) {
                throw new InvalidArgumentException('A reversal split cannot give back a negative amount.');
            }
        }

        foreach ($taxes as $tax) {
            if (Iter\contains($codes, $tax->code)) {
                throw new InvalidArgumentException(
                    "Tax code {$tax->code} appears twice on one reversal split; a breakdown is totalled by code.",
                );
            }

            $codes[] = $tax->code;
        }

        $this->taxes = $taxes;
        $this->taxSettlements = Dict\filter(
            $taxSettlements,
            static fn(TaxSettlement $settlement): bool => $settlement === TaxSettlement::Principal,
        );
    }

    /** Who settles a code with the authority, as the placement booked it: the agent unless routed to the principal. */
    public function settlementOf(string $code): TaxSettlement
    {
        return $this->taxSettlements[$code] ?? TaxSettlement::Agent;
    }

    /** The onward share, the fee and the commission given back: everything but the tax. */
    public function netOfTax(): Money
    {
        return $this->owedOnward->plus($this->fee)->plus($this->commission);
    }

    /** The tax given back under one code, or zero when the split relieves none under it. */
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
