<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use JoelButcher\Billing\Core\Payments\PaymentLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Iter;

#[CoversClass(PaymentLifecycle::class)]
final class PaymentLifecycleTest extends TestCase
{
    /**
     * Assert the EXACT allowed target set for a (family, from): every listed
     * target is permitted and every other state is refused. Exhaustive so no
     * mutant that adds/removes/flips a single edge can survive.
     *
     * @param list<PaymentState> $allowed
     */
    private function assertRow(MethodFamily $family, PaymentState $from, array $allowed): void
    {
        foreach (PaymentState::cases() as $to) {
            $expected = Iter\contains($allowed, $to);

            self::assertSame(
                $expected,
                PaymentLifecycle::canTransition($family, $from, $to),
                "{$family->value}: {$from->value} -> {$to->value} should be " . ($expected ? 'allowed' : 'refused'),
            );
        }
    }

    #[Test]
    public function instantIsAnImmediateSingleCaptureFamily(): void
    {
        $family = MethodFamily::Instant;

        $this->assertRow(
            $family,
            PaymentState::Initiated,
            [
                PaymentState::RequiresAction,
                PaymentState::Captured,
                PaymentState::Failed,
            ],
        );
        $this->assertRow($family, PaymentState::RequiresAction, [PaymentState::Captured, PaymentState::Failed]);
        // Single capture: Captured -> Captured is refused (no partial re-capture for instant).
        $this->assertRow($family, PaymentState::Captured, [PaymentState::Disputed]);
        // Disputed is terminal in the table: no re-capture; resolution moves state explicitly.
        $this->assertRow($family, PaymentState::Disputed, []);
        // A lost dispute is the end of the attempt: nothing leaves it, ever.
        $this->assertRow($family, PaymentState::DisputeLost, []);

        // Terminal / unreachable states have no outbound edge.
        $this->assertRow($family, PaymentState::Failed, []);
        $this->assertRow($family, PaymentState::Authorized, []);
        $this->assertRow($family, PaymentState::Submitted, []);
        $this->assertRow($family, PaymentState::Confirmed, []);
        $this->assertRow($family, PaymentState::Voided, []);
        $this->assertRow($family, PaymentState::AuthorizationExpired, []);
    }

    #[Test]
    public function recurringSharesTheImmediateCaptureTable(): void
    {
        $this->assertRow(
            MethodFamily::Recurring,
            PaymentState::Initiated,
            [
                PaymentState::RequiresAction,
                PaymentState::Captured,
                PaymentState::Failed,
            ],
        );
        $this->assertRow(MethodFamily::Recurring, PaymentState::Captured, [PaymentState::Disputed]);
        $this->assertRow(MethodFamily::Recurring, PaymentState::DisputeLost, []);
    }

    #[Test]
    public function authCaptureAllowsPartialCaptureAndVoidingAndExpiry(): void
    {
        $family = MethodFamily::AuthCapture;

        $this->assertRow(
            $family,
            PaymentState::Initiated,
            [
                PaymentState::RequiresAction,
                PaymentState::Authorized,
                PaymentState::Failed,
            ],
        );
        $this->assertRow($family, PaymentState::RequiresAction, [PaymentState::Authorized, PaymentState::Failed]);
        $this->assertRow(
            $family,
            PaymentState::Authorized,
            [
                PaymentState::Captured,
                PaymentState::Voided,
                PaymentState::AuthorizationExpired,
            ],
        );
        // Partial capture: Captured -> Captured is permitted (accumulating slices).
        $this->assertRow($family, PaymentState::Captured, [PaymentState::Captured, PaymentState::Disputed]);
        // Disputed is terminal in the table; resolution moves state explicitly.
        $this->assertRow($family, PaymentState::Disputed, []);
        // A lost dispute is the end of the attempt: nothing leaves it, ever.
        $this->assertRow($family, PaymentState::DisputeLost, []);

        $this->assertRow($family, PaymentState::Failed, []);
        $this->assertRow($family, PaymentState::Voided, []);
        $this->assertRow($family, PaymentState::AuthorizationExpired, []);
        $this->assertRow($family, PaymentState::Submitted, []);
        $this->assertRow($family, PaymentState::Confirmed, []);
    }

    #[Test]
    public function mandateSubmitsThenConfirmsAndDisputesPostConfirmation(): void
    {
        $family = MethodFamily::Mandate;

        $this->assertRow(
            $family,
            PaymentState::Initiated,
            [
                PaymentState::RequiresAction,
                PaymentState::Submitted,
                PaymentState::Failed,
            ],
        );
        $this->assertRow($family, PaymentState::RequiresAction, [PaymentState::Submitted, PaymentState::Failed]);
        $this->assertRow($family, PaymentState::Submitted, [PaymentState::Confirmed, PaymentState::Failed]);
        $this->assertRow($family, PaymentState::Confirmed, [PaymentState::Disputed]);
        // Disputed is terminal in the table; resolution moves state explicitly.
        $this->assertRow($family, PaymentState::Disputed, []);
        // A lost dispute is the end of the attempt: nothing leaves it, ever.
        $this->assertRow($family, PaymentState::DisputeLost, []);

        $this->assertRow($family, PaymentState::Failed, []);
        $this->assertRow($family, PaymentState::Authorized, []);
        $this->assertRow($family, PaymentState::Captured, []);
        $this->assertRow($family, PaymentState::Voided, []);
        $this->assertRow($family, PaymentState::AuthorizationExpired, []);
    }

    #[Test]
    public function captureMayBeRequestedOnlyFromAuthorizedOrCaptured(): void
    {
        $allowed = [PaymentState::Authorized, PaymentState::Captured];

        foreach (PaymentState::cases() as $from) {
            self::assertSame(
                Iter\contains($allowed, $from),
                PaymentLifecycle::canRequestCapture($from),
                "canRequestCapture({$from->value})",
            );
        }
    }

    #[Test]
    public function aDisputeMayBeResolvedOnlyFromDisputed(): void
    {
        foreach (PaymentState::cases() as $from) {
            self::assertSame(
                $from === PaymentState::Disputed,
                PaymentLifecycle::canResolveDispute($from),
                "canResolveDispute({$from->value})",
            );
        }
    }

    /**
     * Exhaustive over every state in both programmes, so no mutant can add or drop an edge of
     * this predicate. It is the single answer to "is there still a hold to draw on?", which
     * governs a further capture, an increment and a partial reversal alike.
     */
    #[Test]
    public function aHoldIsDrawableWhileAuthorizedAndAfterAPartialCaptureOnlyIfItSurvived(): void
    {
        foreach (PaymentState::cases() as $state) {
            self::assertSame(
                $state === PaymentState::Authorized || $state === PaymentState::Captured,
                PaymentLifecycle::holdIsDrawable($state, true),
                "holdIsDrawable({$state->value}, surviving)",
            );
            self::assertSame(
                $state === PaymentState::Authorized,
                PaymentLifecycle::holdIsDrawable($state, false),
                "holdIsDrawable({$state->value}, single capture)",
            );
        }
    }

    /**
     * Exhaustive so no mutant can add or drop a state from the set. Every state that still has
     * something a future fact could attach to — including the settled ones and `Disputed`
     * itself, since a live or won dispute leaves the underlying transaction intact — must read
     * `false`; only the four with no recourse read `true`.
     */
    #[Test]
    public function hasEndedIsExactlyTheFourStatesWithNoRecourse(): void
    {
        $ended = [
            PaymentState::Failed,
            PaymentState::Voided,
            PaymentState::AuthorizationExpired,
            PaymentState::DisputeLost,
        ];

        foreach (PaymentState::cases() as $state) {
            self::assertSame(
                Iter\contains($ended, $state),
                PaymentLifecycle::hasEnded($state),
                "hasEnded({$state->value})",
            );
        }
    }

    /**
     * A win hands the attempt back the state it was disputed from — whichever settled
     * state that was — while a loss ends it. The `from` is varied deliberately: a mapping
     * that ignored it would restore the wrong state for a direct debit.
     */
    #[Test]
    public function aWonResolutionRestoresTheSettledStateAndALostOneIsTerminal(): void
    {
        foreach ([PaymentState::Captured, PaymentState::Confirmed] as $settled) {
            self::assertSame($settled, PaymentLifecycle::stateAfterResolution(DisputeOutcome::Won, $settled));
            self::assertSame(PaymentState::DisputeLost, PaymentLifecycle::stateAfterResolution(
                DisputeOutcome::Lost,
                $settled,
            ));
        }
    }
}
