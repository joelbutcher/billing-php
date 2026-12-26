<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Iter;

/**
 * A translated lender statement: the net the lender says it settles and the lines
 * it says make that net up.
 *
 * The net is signed. A statement whose clawbacks outweigh its advances nets
 * negative, and a statement may list no lines at all (a nil statement), so
 * neither is refused. Whether the lines actually add up to the net is a finding to
 * record during reconciliation, not a reason to refuse the statement.
 *
 * A line is identified by its reference id alone: the provider is already the
 * statement's lender, so the same id under two types is still the same lender
 * resource listed twice.
 */
final readonly class LenderStatementReport
{
    /** @var VectorInterface<LenderStatementLine> */
    public VectorInterface $lines;

    public function __construct(
        public Provider $lender,
        public string $reference,
        public Money $net,
        public Instant $issuedAt,
        LenderStatementLine ...$lines,
    ) {
        if ($reference === '') {
            throw new InvalidArgumentException('A lender statement needs a reference.');
        }

        $seen = [];

        foreach ($lines as $line) {
            if ($line->amount->getCurrency()->getCurrencyCode() !== $net->getCurrency()->getCurrencyCode()) {
                throw new InvalidArgumentException('Every lender statement line must share the net currency.');
            }

            if (!$line->reference->provider->equals($lender)) {
                throw new InvalidArgumentException('Every lender statement line must belong to the statement lender.');
            }

            if (Iter\contains($seen, $line->reference->id)) {
                throw new InvalidArgumentException('A lender statement cannot carry the same reference twice.');
            }

            $seen[] = $line->reference->id;
        }

        $this->lines = new Vector($lines);
    }

    /** The signed sum of every line, in the net's currency; zero when there are none. */
    public function linesTotal(): Money
    {
        $total = Money::zero($this->net->getCurrency());

        foreach ($this->lines as $line) {
            $total = $total->plus($line->amount);
        }

        return $total;
    }
}
