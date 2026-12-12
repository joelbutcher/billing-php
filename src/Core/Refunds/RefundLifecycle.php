<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds;

use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Psl\Iter;

/**
 * The refund state machine. It is dimensioned by {@see RefundDestination} because
 * the two routes have genuinely different shapes: a gateway refund is an
 * instruction whose outcome comes back later, so it must pass through
 * {@see RefundState::SubmittedToGateway}; a refund onto stored balance instructs
 * nobody — the core is authoritative for internal credit — so it settles straight
 * out of {@see RefundState::Requested}.
 *
 * That asymmetry is the whole reason the destination is a parameter here rather
 * than a second guard in the aggregate: if `Requested -> Succeeded` were simply
 * allowed, a gateway refund could be marked settled before any provider had ever
 * seen it.
 *
 * A provider's messages arrive in any order and may arrive twice. Its success can
 * come before its acknowledgement, and the refund then records both facts at once
 * under the provider's reference. An acknowledgement or a success that repeats the
 * reference already recorded is moot ({@see self::alreadyRecorded()}), so it changes
 * nothing.
 *
 * A provider can also fail a refund after reporting it succeeded, when the money comes
 * back to the merchant. That is {@see RefundState::Reversed}, reached only from
 * `Succeeded` and only on the gateway route: a balance refund instructs no provider, so
 * nothing can send its money back.
 */
final class RefundLifecycle
{
    public static function canTransition(RefundDestination $destination, RefundState $from, RefundState $to): bool
    {
        return Iter\contains(self::allowedFrom($destination, $from), $to);
    }

    /**
     * Whether a provider's report names the refund reference this refund already
     * holds. Such a report repeats a recorded fact and changes nothing.
     */
    public static function alreadyRecorded(?ExternalRef $recorded, ExternalRef $reported): bool
    {
        return $recorded?->equals($reported) ?? false;
    }

    /**
     * The {@see RefundState::SubmittedToGateway} row is deliberately not scoped by
     * destination. It is only reachable on the gateway route — the `Requested` row
     * is what refuses a balance refund entry to it — so scoping it would add an arm
     * describing a state that route can never be in.
     *
     * {@see RefundState::Failed} is likewise absent from the `CustomerBalance` row.
     * Failure is the gateway declining an instruction — synchronously from
     * `Requested`, or later from `SubmittedToGateway` — and a balance refund
     * instructs no provider: {@see \JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalancePolicy::assertCanCredit()}
     * is the only guard a balance settlement passes through, and it can only reject
     * a non-positive amount, which `ChargeRefundability::permits()` has already
     * refused before a refund is ever requested. Reaching `Failed` here would mean
     * fabricating a {@see \JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError}
     * — which requires a {@see \JoelButcher\Billing\Contracts\Shared\Provider} — for
     * a route that has none.
     *
     * @return list<RefundState>
     */
    private static function allowedFrom(RefundDestination $destination, RefundState $from): array
    {
        return match ($from) {
            RefundState::Requested => match ($destination) {
                RefundDestination::Gateway => [RefundState::SubmittedToGateway, RefundState::Failed],
                RefundDestination::CustomerBalance => [RefundState::Succeeded],
            },
            RefundState::SubmittedToGateway => [RefundState::Succeeded, RefundState::Failed],
            RefundState::Succeeded => match ($destination) {
                RefundDestination::Gateway => [RefundState::Reversed],
                RefundDestination::CustomerBalance => [],
            },
            RefundState::Failed, RefundState::Reversed => [],
        };
    }
}
