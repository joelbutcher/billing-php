<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use Psl\Iter;

/**
 * The withdrawal state machine. A withdrawal is an instruction to the gateway, so
 * it must be acknowledged before it can be paid: a withdrawal can never be marked
 * paid straight from `Requested`, which would post money out that no provider was
 * ever asked to send. It can fail from either open state, because a gateway may
 * decline straight away or report the failure later.
 */
final class WithdrawalLifecycle
{
    public static function canTransition(WithdrawalState $from, WithdrawalState $to): bool
    {
        return Iter\contains(self::allowedFrom($from), $to);
    }

    /**
     * @return list<WithdrawalState>
     */
    private static function allowedFrom(WithdrawalState $from): array
    {
        return match ($from) {
            WithdrawalState::Requested => [WithdrawalState::SubmittedToGateway, WithdrawalState::Failed],
            WithdrawalState::SubmittedToGateway => [WithdrawalState::Paid, WithdrawalState::Failed],
            WithdrawalState::Paid, WithdrawalState::Failed => [],
        };
    }
}
