<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Currency;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;

/**
 * Checks for changing an order's contents: only while it is drafted, only in the
 * order's own currency, and signed (negative) lines only on a corrective document.
 * Each method throws a `DomainException` saying what was refused.
 */
final class OrderMutationPolicy
{
    public static function assertDrafted(OrderState $state, string $verb): void
    {
        if ($state !== OrderState::Drafted) {
            throw new DomainException(
                "Cannot {$verb} an order in the {$state->value} state; lines are frozen once placed.",
            );
        }
    }

    public static function assertCurrencyMatches(Currency $order, Currency $incoming, string $noun): void
    {
        if ($incoming->getCurrencyCode() !== $order->getCurrencyCode()) {
            throw new DomainException(
                "The {$noun} currency must match the order currency {$order->getCurrencyCode()}.",
            );
        }
    }

    public static function assertLineAllowed(OrderLine $line, OrderOrigin $origin, Currency $order): void
    {
        self::assertCurrencyMatches($order, $line->currency(), 'order line');

        if ($line->isSigned() && !$origin->isCorrective()) {
            throw new DomainException(
                'Signed (negative) order lines are only permitted on corrective documents '
                . '— a recurring invoice, an adjustment or a credit note.',
            );
        }
    }
}
