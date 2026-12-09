<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use Psl\Vec;

use function Superscript\Monads\Option\None;

/**
 * Builds a credit line: a line on a corrective document that credits a line an
 * earlier order already charged.
 *
 * A credit can never take a line below zero. You cannot credit more than the
 * original line was charged, so the cumulative credit against a line is capped
 * by construction rather than checked at placement ({@see CreditableLine}). This
 * bounds each line, not the document: a credit note can still net below zero
 * overall, which places it at zero and records the excess as
 * `billing.order.netted_to_credit`.
 *
 * Over-capacity credits are refused, not clamped. Crediting 70.01 against 70.00
 * of remaining capacity would move a different amount than the caller asked for,
 * and a caller that asked for 70.01 believes something this line cannot make
 * true; it needs to hear no. The CustomerBalance aggregate takes the same stance
 * on an over-application.
 *
 * The tax is yours to supply, as on every other line: a credit's tax is a fact you
 * record, worked out by the rules that applied to the original supply, never a
 * figure the core derives. What the core does is refuse tax that cannot be right
 * against the line's position: a code the line never bore, a code named twice,
 * more than a bucket has left, or a credit that clears the line's net but leaves
 * tax behind in any bucket ({@see LineCreditFit}, which a refund that states its
 * tax is bounded by too). {@see CreditableLine::taxFor()} works out the share
 * at the line's original rate if you want a starting figure; the core never calls
 * it.
 */
final class CreditNotePolicy
{
    /**
     * Adds what this order has already credited against the line to the
     * caller-supplied position's own `credited` figures.
     *
     * The caller's position is kept, not replaced: it can carry credits this order
     * never saw (a document migrated with prior history, say). What is added is
     * what a stale caller cannot see, namely sibling credit lines already recorded
     * on this order's own stream. Pass the order's replayed totals as
     * `$creditedNet` and `$creditedTaxByCode`; that is what makes the cumulative
     * cap authoritative within this order, so two credits on it raced against
     * the same stale position still net correctly once each is recorded. Credits
     * on other documents against the same line are not visible here.
     *
     * @param array<string, Money> $creditedTaxByCode already-credited tax, keyed by {@see CreditableTax::$code}
     */
    public static function reconcileCreditedPosition(
        CreditableLine $position,
        Money $creditedNet,
        array $creditedTaxByCode,
    ): CreditableLine {
        $taxes = Vec\map(
            $position->taxes,
            static fn(CreditableTax $tax): CreditableTax => new CreditableTax(
                $tax->code,
                $tax->charged,
                $tax->credited->plus($creditedTaxByCode[$tax->code] ?? Money::zero($tax->credited->getCurrency())),
            ),
        );

        return new CreditableLine(
            $position->credits,
            $position->chargedNet,
            $position->creditedNet->plus($creditedNet),
            $taxes,
        );
    }

    /**
     * Builds the credit line for `$net` and the tax you credit with it, against the
     * position. Pass a position already reconciled through
     * {@see self::reconcileCreditedPosition()}, so the tax checks see every credit
     * this order has already recorded.
     *
     * @param LineId $lineId the credit line's own identity — never the original's, which it
     *                        names through {@see CreditableLine::$credits} instead
     * @param list<TaxTotal> $taxes the tax credited with `$net`, at most one entry per code the
     *                              original line bore, each zero or positive. Leave a code out to
     *                              credit none of it, unless this credit clears the line's net.
     * @param non-empty-string $description
     *
     * @throws DomainException when the document cannot carry the credit, the credit exceeds capacity,
     *     or its tax cannot be right against the position
     */
    public static function creditLine(
        OrderState $state,
        OrderOrigin $origin,
        Currency $currency,
        LineId $lineId,
        CreditableLine $position,
        Money $net,
        array $taxes,
        string $description,
    ): OrderLine {
        OrderMutationPolicy::assertDrafted($state, 'add a credit line to');

        if (!$origin->isCorrective()) {
            throw new DomainException(
                'A credit line belongs on only a corrective document; a fresh commitment has nothing to correct.',
            );
        }

        OrderMutationPolicy::assertCurrencyMatches($currency, $net->getCurrency(), 'credit');

        $refusal = LineCreditFit::refusal($position, $net, $taxes);

        if ($refusal->isSome()) {
            throw new DomainException($refusal->unwrap());
        }

        return new OrderLine(
            $lineId,
            None(),
            $description,
            1,
            $net->negated(),
            [],
            Vec\map(
                $taxes,
                static fn(TaxTotal $tax): TaxLine => new TaxLine(
                    $tax->code,
                    // The code is the stable identifier a report groups by; display
                    // text belongs to the consumer's projection, which resolves it
                    // from the code rather than from whatever wording was in use the
                    // day the original line was raised.
                    $tax->code,
                    // Treatment is deliberately normalised to Exclusive here, whatever the
                    // original line's own treatment was: CreditableLine tracks net and tax
                    // as separate figures, so there is nothing carved out of the net for an
                    // inclusive credit to be inclusive of, and -net plus -tax reconciles
                    // correctly as exclusive either way (no money is wrong). What this does
                    // not preserve is round-tripping: a projection that pairs an original
                    // Inclusive line with its credit by matching treatment will not find one
                    // here. CreditableTax carries no original treatment for this method to
                    // echo even if it wanted to — a consumer needing that pairing must look
                    // it up from the original line, not from the credit.
                    TaxTreatment::Exclusive,
                    $tax->amount->negated(),
                ),
            ),
            self::total($net, $taxes),
        );
    }

    /**
     * A credit line's total: the net credited plus the tax credited with it, all
     * signed. Tax is exclusive by construction — the position tracks net and tax
     * separately, so there is nothing carved out of the net to be inclusive of.
     *
     * @param list<TaxTotal> $taxes
     */
    private static function total(Money $net, array $taxes): Money
    {
        $total = $net;

        foreach ($taxes as $tax) {
            $total = $total->plus($tax->amount);
        }

        return $total->negated();
    }
}
