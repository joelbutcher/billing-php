<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Money;

/**
 * Comparisons against the gateway mirror. The aggregate uses them to decide
 * whether to also record a discrepancy fact, never to refuse what the provider
 * reported, so they return booleans rather than throwing.
 */
final class MirrorReconciliation
{
    /**
     * Whether an application the provider reported shows it held more than the
     * mirror did, meaning the mirror has drifted low.
     */
    public static function hasDrifted(Money $ingested, Money $mirrorBefore): bool
    {
        return $ingested->isGreaterThan($mirrorBefore);
    }

    public static function disagrees(Money $reported, Money $mirrored): bool
    {
        return !$reported->isEqualTo($mirrored);
    }
}
