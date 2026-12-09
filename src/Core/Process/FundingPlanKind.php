<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

/**
 * Which direction a funding plan moves money, so the guards shared by
 * {@see FundingDistribution} and {@see FundingCompensation} can name themselves
 * in the failure an operator reads. The two directions are deliberately
 * symmetrical — compensation is how this package undoes money without ever
 * deleting or rewriting a recorded fact.
 */
enum FundingPlanKind: string
{
    /** Money in: a captured payment, a balance application, a lender advance. */
    case Distribution = 'distribution';

    /** Money back out: a chargeback, a refund, a return to a lender. */
    case Compensation = 'compensation';

    /**
     * @return non-empty-string
     */
    public function participle(): string
    {
        return match ($this) {
            self::Distribution => 'distributed',
            self::Compensation => 'compensated',
        };
    }
}
