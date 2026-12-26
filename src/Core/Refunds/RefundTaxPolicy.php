<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Core\Ordering\LineCreditFit;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Whether the tax a refund states can be relieved against the line it reverses.
 *
 * The tax is the consumer's to state, worked out by the rules that applied to the
 * original supply; the core never derives it. What the core checks is that it can
 * be right: the refund's net (its amount less the tax it states) and each tax must
 * fit the line's credit position by the same rules a credit note's credit line
 * must ({@see LineCreditFit}). A refund and a credit note both relieve the line,
 * so neither may take it further than the other could.
 *
 * A refund that states tax with no position is refused: with nothing to relieve
 * against, the relievable tax is zero. A refund with a position and no tax is
 * still bounded by it, so its whole amount must fit the line's remaining net.
 */
final class RefundTaxPolicy
{
    /**
     * @param list<TaxTotal> $taxes the tax inside `$amount`, at most one entry per code
     * @param Option<CreditableLine> $position the credit position of the line the refund reverses
     *
     * @return Option<RefundRejection> why the tax cannot be relieved, or `None` when it can
     */
    public static function refusal(Money $amount, array $taxes, Option $position): Option
    {
        if ($position->isNone()) {
            return $taxes === []
                ? None()
                : Some(RefundRejection::taxExceedsRelievable(
                    'A refund can state tax only against the position of the line it reverses.',
                ));
        }

        $net = $amount;

        foreach ($taxes as $tax) {
            // A tax in another currency cannot be taken out of the amount; leaving it in the
            // net lets the fit check refuse it by name instead of the arithmetic throwing.
            if ($tax->amount->getCurrency()->getCurrencyCode() !== $amount->getCurrency()->getCurrencyCode()) {
                continue;
            }

            $net = $net->minus($tax->amount);
        }

        return LineCreditFit::refusal($position->unwrap(), $net, $taxes)->map(
            RefundRejection::taxExceedsRelievable(...),
        );
    }
}
