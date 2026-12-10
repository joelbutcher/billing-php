<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\RefundLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundLifecycle::class)]
final class RefundLifecycleTest extends TestCase
{
    #[Test]
    public function aRequestedGatewayRefundCanBeSubmittedToTheGateway(): void
    {
        self::assertTrue(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::Requested,
            RefundState::SubmittedToGateway,
        ));
    }

    #[Test]
    public function aRequestedRefundCanFailWhenTheGatewayDeclinesSynchronously(): void
    {
        // A gateway can decline the instruction outright (Result::err before any
        // ack), so failure is reachable without a prior submission.
        self::assertTrue(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::Requested,
            RefundState::Failed,
        ));
    }

    #[Test]
    public function aRequestedGatewayRefundCannotJumpStraightToSucceeded(): void
    {
        // Success requires the gateway to have accepted the instruction first.
        self::assertFalse(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::Requested,
            RefundState::Succeeded,
        ));
    }

    #[Test]
    public function aRequestedBalanceRefundSettlesStraightOutOfRequested(): void
    {
        // No provider is instructed, so there is no acknowledgement to wait for:
        // the core is authoritative for internal credit and the refund settles.
        self::assertTrue(RefundLifecycle::canTransition(
            RefundDestination::CustomerBalance,
            RefundState::Requested,
            RefundState::Succeeded,
        ));
    }

    #[Test]
    public function aBalanceRefundIsNeverSubmittedToAGateway(): void
    {
        // The whole point of the route: it reaches no provider, so the state that
        // means "a provider has it" is unreachable on it.
        self::assertFalse(RefundLifecycle::canTransition(
            RefundDestination::CustomerBalance,
            RefundState::Requested,
            RefundState::SubmittedToGateway,
        ));
    }

    #[Test]
    public function aBalanceRefundCannotFail(): void
    {
        // A balance refund instructs no provider, so there is no decline to receive:
        // the only guard it passes through can reject nothing a real refund request
        // could ever supply. Reaching Failed here would mean fabricating a
        // GatewayError — and the Provider it requires — for a route that has none.
        self::assertFalse(RefundLifecycle::canTransition(
            RefundDestination::CustomerBalance,
            RefundState::Requested,
            RefundState::Failed,
        ));
    }

    #[Test]
    public function aSubmittedRefundCanSucceedOrFail(): void
    {
        self::assertTrue(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::SubmittedToGateway,
            RefundState::Succeeded,
        ));
        self::assertTrue(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::SubmittedToGateway,
            RefundState::Failed,
        ));
    }

    #[Test]
    public function aSubmittedRefundCannotReturnToRequested(): void
    {
        self::assertFalse(RefundLifecycle::canTransition(
            RefundDestination::Gateway,
            RefundState::SubmittedToGateway,
            RefundState::Requested,
        ));
    }

    /**
     * @return iterable<string, array{RefundDestination, RefundState, RefundState}>
     */
    public static function transitionsOutOfTerminalStates(): iterable
    {
        foreach (RefundDestination::cases() as $destination) {
            foreach ([RefundState::Failed, RefundState::Reversed] as $terminal) {
                foreach (RefundState::cases() as $target) {
                    yield "{$destination->value}: {$terminal->value} -> {$target->value}" => [
                        $destination,
                        $terminal,
                        $target,
                    ];
                }
            }
        }
    }

    #[Test]
    #[DataProvider('transitionsOutOfTerminalStates')]
    public function terminalStatesPermitNoFurtherTransition(
        RefundDestination $destination,
        RefundState $from,
        RefundState $to,
    ): void {
        self::assertFalse(RefundLifecycle::canTransition($destination, $from, $to));
    }

    #[Test]
    public function noStateCanTransitionToItself(): void
    {
        foreach (RefundDestination::cases() as $destination) {
            foreach (RefundState::cases() as $state) {
                self::assertFalse(
                    RefundLifecycle::canTransition($destination, $state, $state),
                    "{$state->value} should not transition to itself on the {$destination->value} route",
                );
            }
        }
    }

    #[Test]
    public function alreadyRecordedIsFalseWithNothingRecorded(): void
    {
        self::assertFalse(RefundLifecycle::alreadyRecorded(null, self::ref('re_1')));
    }

    #[Test]
    public function alreadyRecordedIsTrueForTheSameReference(): void
    {
        self::assertTrue(RefundLifecycle::alreadyRecorded(self::ref('re_1'), self::ref('re_1')));
    }

    #[Test]
    public function alreadyRecordedIsFalseForADifferentReference(): void
    {
        self::assertFalse(RefundLifecycle::alreadyRecorded(self::ref('re_1'), self::ref('re_2')));
    }

    private static function ref(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme'), 'refund', $id);
    }

    #[Test]
    public function aSucceededGatewayRefundCanOnlyBeReversed(): void
    {
        foreach (RefundState::cases() as $to) {
            self::assertSame(
                $to === RefundState::Reversed,
                RefundLifecycle::canTransition(RefundDestination::Gateway, RefundState::Succeeded, $to),
                "succeeded -> {$to->value} on the gateway route",
            );
        }
    }

    #[Test]
    public function aSucceededBalanceRefundIsFinal(): void
    {
        foreach (RefundState::cases() as $to) {
            self::assertFalse(RefundLifecycle::canTransition(
                RefundDestination::CustomerBalance,
                RefundState::Succeeded,
                $to,
            ));
        }
    }

    #[Test]
    public function onlyASucceededRefundCanBeReversed(): void
    {
        foreach (RefundDestination::cases() as $destination) {
            foreach ([RefundState::Requested, RefundState::SubmittedToGateway, RefundState::Failed] as $from) {
                self::assertFalse(RefundLifecycle::canTransition($destination, $from, RefundState::Reversed));
            }
        }
    }
}
