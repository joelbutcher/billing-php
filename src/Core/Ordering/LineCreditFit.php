<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Whether a credit of a net amount, and the tax relieved with it, fits one line's
 * credit position. A credit note's credit line and a refund that states its tax
 * both relieve a line, so both are bounded by the same rules:
 *
 * - the net is in the line's currency, strictly positive, and no more than the
 *   line has left ({@see CreditableLine::permits()});
 * - each tax names a code the line bore, at most once, in the line's currency,
 *   zero or positive, and no more than its bucket has left;
 * - a credit that clears the line's net clears every bucket with it, so a line
 *   never closes with tax still on it that no later credit could take back.
 *
 * It answers with the reason a credit does not fit, rather than throwing, so each
 * caller can refuse in its own way: a credit note throws, and a refund answers
 * with a {@see \JoelButcher\Billing\Contracts\Refunds\RefundRejection}.
 */
final class LineCreditFit
{
    /**
     * @param list<TaxTotal> $taxes the tax relieved with `$net`, at most one entry per code
     *
     * @return Option<non-empty-string> why the credit does not fit, or `None` when it does
     */
    public static function refusal(CreditableLine $position, Money $net, array $taxes): Option
    {
        $line = $position->credits->line->value;
        $currency = $position->chargedNet->getCurrency();

        if ($net->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
            return Some(
                "Cannot credit {$net->getCurrency()->getCurrencyCode()} against line {$line}, which was charged in "
                . "{$currency->getCurrencyCode()}.",
            );
        }

        // Refused on its own terms before the capacity check, which would otherwise report a
        // credit of -10.00 as "more than the 100.00 still creditable" — true of no number.
        if (!$net->isPositive()) {
            return Some(
                "Cannot credit {$net->getAmount()} {$currency->getCurrencyCode()}: a credit must be strictly "
                . 'positive, and a negative one is a charge that belongs on its own document.',
            );
        }

        if (!$position->permits($net)) {
            $remaining = $position->remainingNet();

            return Some(
                "Cannot credit {$net->getAmount()} {$currency->getCurrencyCode()} against line {$line}: that is "
                . "more than the {$remaining->getAmount()} {$currency->getCurrencyCode()} still creditable on it.",
            );
        }

        return self::taxRefusal($position, $net, $taxes);
    }

    /**
     * @param list<TaxTotal> $taxes
     *
     * @return Option<non-empty-string>
     */
    private static function taxRefusal(CreditableLine $position, Money $net, array $taxes): Option
    {
        $line = $position->credits->line->value;
        $currency = $net->getCurrency()->getCurrencyCode();

        /** @var array<string, CreditableTax> $buckets */
        $buckets = [];

        foreach ($position->taxes as $bucket) {
            $buckets[$bucket->code] = $bucket;
        }

        /** @var array<string, Money> $supplied */
        $supplied = [];

        foreach ($taxes as $tax) {
            if (Iter\contains_key($supplied, $tax->code)) {
                return Some(
                    "Tax code {$tax->code} is credited twice on one credit line; a credit's tax is totalled by code.",
                );
            }

            $bucket = $buckets[$tax->code] ?? null;

            if ($bucket === null) {
                return Some(
                    "Cannot credit tax under {$tax->code} against line {$line}: the line bore no tax under it.",
                );
            }

            if ($tax->amount->getCurrency()->getCurrencyCode() !== $net->getCurrency()->getCurrencyCode()) {
                return Some("The credited tax currency must match the order currency {$currency}.");
            }

            if ($tax->amount->isNegative()) {
                return Some(
                    "Cannot credit {$tax->amount->getAmount()} {$currency} of tax under {$tax->code}: credited tax "
                    . 'must be zero or positive.',
                );
            }

            $remaining = $bucket->remaining();

            if ($tax->amount->isGreaterThan($remaining)) {
                return Some(
                    "Cannot credit {$tax->amount->getAmount()} {$currency} of tax under {$tax->code} against line "
                    . "{$line}: that is more than the {$remaining->getAmount()} {$currency} still creditable under it.",
                );
            }

            $supplied[$tax->code] = $tax->amount;
        }

        if (!$net->isEqualTo($position->remainingNet())) {
            return None();
        }

        foreach ($buckets as $code => $bucket) {
            $left = $bucket->remaining()->minus($supplied[$code] ?? Money::zero($net->getCurrency()));

            if (!$left->isZero()) {
                return Some(
                    "Crediting the rest of line {$line} would leave {$left->getAmount()} {$currency} of tax under "
                    . "{$code} uncredited; a credit that clears the line must clear each of its tax buckets.",
                );
            }
        }

        return None();
    }
}
