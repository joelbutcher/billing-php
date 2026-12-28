<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;

/**
 * A translated gateway payout/settlement report: what the gateway says it paid
 * out, and the lines it says add up to that.
 *
 * The declared payout is signed. A negative payout — the gateway taking money
 * back off the merchant because the period's refunds and chargebacks exceeded its
 * sales — is routine for a low-volume merchant and after any large chargeback,
 * and a core that could not ingest one would simply lose those periods.
 */
final readonly class SettlementReport
{
    /** @var VectorInterface<SettlementLine> */
    public VectorInterface $lines;

    public function __construct(
        public Provider $provider,
        public ExternalRef $payout,
        public Money $declaredPayout,
        public Instant $settledAt,
        SettlementLine ...$lines,
    ) {
        if (!$payout->provider->equals($provider)) {
            throw new InvalidArgumentException(
                'A settlement report payout reference must belong to the report provider.',
            );
        }

        if ($lines === []) {
            throw new InvalidArgumentException('A settlement report must carry at least one line.');
        }

        foreach ($lines as $line) {
            if ($line->gross->getCurrency()->getCurrencyCode() !== $declaredPayout->getCurrency()->getCurrencyCode()) {
                throw new InvalidArgumentException('Every settlement line must share the declared payout currency.');
            }

            if (!$line->reference->provider->equals($provider)) {
                throw new InvalidArgumentException(
                    'Every settlement line reference must belong to the report provider.',
                );
            }
        }

        $this->lines = new Vector($lines);
    }

    /** The sum of every line's gross, matched or not. */
    public function grossTotal(): Money
    {
        $total = Money::zero($this->declaredPayout->getCurrency());

        foreach ($this->lines as $line) {
            $total = $total->plus($line->gross);
        }

        return $total;
    }

    /** The sum of every line's fee, matched or not. */
    public function feeTotal(): Money
    {
        $total = Money::zero($this->declaredPayout->getCurrency());

        foreach ($this->lines as $line) {
            $total = $total->plus($line->fee);
        }

        return $total;
    }

    /**
     * What the lines say the payout should be: gross minus fees, both signed.
     *
     * This may legitimately be negative — a period whose refunds and chargebacks
     * outweigh its sales, so the gateway debits the merchant's bank instead of
     * paying out. A negative expected payout is therefore not evidence of a broken
     * report; only disagreement with the DECLARED payout is.
     */
    public function expectedPayout(): Money
    {
        return $this->grossTotal()->minus($this->feeTotal());
    }
}
