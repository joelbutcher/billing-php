<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;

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
     * @param array<string, OrderLine> $lines the order's lines, keyed by line id
     * @param array<string, Money> $relievedTax tax already relieved on the line, keyed by code
     *
     * @throws DomainException when the order was never placed, has no such line, or the line is not a charge
     */
    public static function position(
        ?Instant $placedAt,
        OrderId $order,
        array $lines,
        LineId $lineId,
        Money $relievedNet,
        array $relievedTax,
    ): CreditableLine {
        if ($placedAt === null) {
            throw new DomainException('Cannot credit a line of an order that was never placed.');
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
