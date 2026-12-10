<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use Psl\Iter;

/**
 * The original order's side of relieving one of its lines: what the line still
 * has left to credit, and whether a credit note's or a refund's relief fits it.
 *
 * The order is the one record of what has been relieved against each of its
 * lines. Every credit note and every refund that states tax records its relief
 * here first, so a document built from a stale read of the line is refused by
 * the order, which counts every relief already recorded, whatever position the
 * document was built from.
 */
final class LineReliefPolicy
{
    /**
     * The credit position of one line: its net of tax and its tax per code, as
     * charged, less what has already been relieved. Its tax point is the
     * order's placement.
     *
     * Two tax lines under one code are one bucket, holding their sum. A code
     * charged at zero is still a bucket, so a credit can name it.
     *
     * With `$before`, the reliefs that document carries are left out: the position
     * is the one its handler read before recording them, so a retried handler
     * rebuilds the same document.
     *
     * @param array<string, OrderLine> $lines the order's lines, keyed by line id
     * @param list<OrderLineCredited> $reliefs every relief recorded against the line
     *
     * @throws DomainException when the order was never placed, was cancelled or expired, has no such line,
     *     or the line is not a charge
     */
    public static function position(
        OrderState $state,
        ?Instant $placedAt,
        OrderId $order,
        array $lines,
        LineId $lineId,
        array $reliefs,
        ?RelievingDocument $before = null,
    ): CreditableLine {
        if ($placedAt === null) {
            throw new DomainException('Cannot credit a line of an order that was never placed.');
        }

        // An order called off before it was paid supplied nothing a credit could reverse.
        if ($state === OrderState::Cancelled || $state === OrderState::Expired) {
            throw new DomainException("Cannot credit a line of an order that was {$state->value}.");
        }

        $line = $lines[$lineId->value] ?? throw new DomainException(
            "Cannot credit line {$lineId->value}: order {$order->value} has no such line.",
        );

        if ($line->isSigned()) {
            throw new DomainException(
                "Cannot credit line {$lineId->value}: it is not a charge, so there is nothing on it to credit.",
            );
        }

        /** @var array<string, Money> $charged */
        $charged = [];

        foreach ($line->taxLines as $tax) {
            $charged[$tax->code] = ($charged[$tax->code] ?? Money::zero(
                $tax->amount->getCurrency(),
            ))->plus($tax->amount);
        }

        $relievedNet = Money::zero($line->currency());

        /** @var array<string, Money> $relievedTax */
        $relievedTax = [];

        foreach ($reliefs as $relief) {
            if ($before !== null && $before->isSameDocument($relief->relievedBy)) {
                continue;
            }

            $relievedNet = $relievedNet->plus($relief->net);

            foreach ($relief->taxes as $tax) {
                $relievedTax[$tax->code] = ($relievedTax[$tax->code] ?? Money::zero(
                    $tax->amount->getCurrency(),
                ))->plus($tax->amount);
            }
        }

        $buckets = [];

        foreach ($charged as $code => $amount) {
            $buckets[] = new CreditableTax(
                (string) $code,
                $amount,
                $relievedTax[$code] ?? Money::zero($amount->getCurrency()),
            );
        }

        return new CreditableLine(
            new CreditedLine($order, $lineId, $placedAt),
            $line->netOfTax(),
            $relievedNet,
            $buckets,
        );
    }

    /**
     * Checks that a relief arriving under an identity the order has already
     * recorded is that same relief again: the same net and the same tax under
     * every code. Redelivery repeats a fact exactly, so the order records nothing;
     * a difference means two reliefs share one identity.
     *
     * @param list<TaxTotal> $taxes
     *
     * @throws InvalidArgumentException when the relief differs from the one recorded under its identity
     *     (programmer error)
     */
    public static function assertRedelivery(
        OrderLineCredited $recorded,
        Money $net,
        array $taxes,
        RelievingDocument $relievedBy,
    ): void {
        $same = $recorded->net->isEqualTo($net) && Iter\count($recorded->taxes) === Iter\count($taxes);

        foreach ($taxes as $tax) {
            $amount = self::taxOf($recorded->taxes, $tax->code);
            $same = $same && $amount !== null && $amount->isEqualTo($tax->amount);
        }

        if (!$same) {
            throw new InvalidArgumentException(
                "Relief {$relievedBy->key()} was already recorded with different amounts; one identity names two "
                . 'reliefs.',
            );
        }
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function taxOf(array $taxes, string $code): ?Money
    {
        foreach ($taxes as $tax) {
            if ($tax->code === $code) {
                return $tax->amount;
            }
        }

        return null;
    }

    /**
     * Refuses a relief of `$net` and `$taxes` that does not fit the line's
     * position, by the rules every credit of a line follows ({@see LineCreditFit}).
     *
     * @param list<TaxTotal> $taxes
     *
     * @throws DomainException naming the rule the relief breaks
     */
    public static function assertFits(CreditableLine $position, Money $net, array $taxes): void
    {
        $refusal = LineCreditFit::refusal($position, $net, $taxes);

        if ($refusal->isSome()) {
            throw new DomainException($refusal->unwrap());
        }
    }
}
