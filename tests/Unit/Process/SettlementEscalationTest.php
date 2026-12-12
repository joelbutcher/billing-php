<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Process\Notification\SettlementDiscrepancyEscalated;
use JoelButcher\Billing\Core\Process\SettlementEscalation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(SettlementEscalation::class)]
#[CoversClass(SettlementDiscrepancyEscalated::class)]
final class SettlementEscalationTest extends TestCase
{
    private static function settlement(): SettlementId
    {
        return SettlementId::fromString('settlement-1');
    }

    private static function detectedAt(): Instant
    {
        return Instant::of(1_700_000_000);
    }

    private static function unmatchedLine(string $charge): SettlementDiscrepancy
    {
        return SettlementDiscrepancy::unmatchedLine(
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('stripe'), 'charge', $charge),
                Money::of('100.00', 'GBP'),
                Money::of('2.50', 'GBP'),
            ),
        );
    }

    private static function payoutMismatch(): SettlementDiscrepancy
    {
        return SettlementDiscrepancy::payoutMismatch(Money::of('97.50', 'GBP'), Money::of('90.00', 'GBP'));
    }

    #[Test]
    public function aDiscrepancyIsEscalatedCarryingTheWholeAuditFact(): void
    {
        $discrepancy = self::unmatchedLine('ch_1');

        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-1'),
            $discrepancy,
            self::detectedAt(),
        );

        self::assertTrue($escalation->isSome());

        $notification = $escalation->unwrap();

        self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $notification);
        self::assertTrue($notification->settlement->equals(self::settlement()));
        self::assertSame('evt-1', $notification->detectedBy->value);
        self::assertSame($discrepancy, $notification->discrepancy);
        self::assertTrue($notification->detectedAt->isEqualTo(self::detectedAt()));
        self::assertSame(SettlementDiscrepancyKind::UnmatchedLine, $notification->kind());
    }

    #[Test]
    public function aPayoutMismatchEscalatesUnderItsOwnKind(): void
    {
        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-1'),
            self::payoutMismatch(),
            self::detectedAt(),
        );

        self::assertSame(
            SettlementDiscrepancyKind::PayoutMismatch,
            $escalation->expect('a discrepancy with nothing escalated before it always escalates')->kind(),
        );
    }

    #[Test]
    public function redeliveryOfTheSameEventDoesNotEscalateTwice(): void
    {
        // Dispatch is at-least-once: the SAME `billing.settlement.discrepancy_detected` fact
        // arriving again must not raise a second alert.
        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-1'),
            self::unmatchedLine('ch_1'),
            self::detectedAt(),
            EventId::fromString('evt-1'),
        );

        self::assertTrue($escalation->isNone());
    }

    #[Test]
    public function twoDistinctEventsCarryingIdenticalPayloadsBothEscalate(): void
    {
        // The defect this pins. The same charge can go unmatched in two different
        // settlement reports, and the same two amounts can mismatch again next week.
        // Deduplicating on the payload's value would silently swallow the second —
        // a real unreconciled discrepancy nobody is ever told about, which is exactly
        // what this control exists to prevent.
        $first = self::unmatchedLine('ch_1');
        $second = self::unmatchedLine('ch_1');

        self::assertTrue($first->equals($second), 'the two payloads are deliberately equal by value');

        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-2'),
            $second,
            self::detectedAt(),
            EventId::fromString('evt-1'),
        );

        self::assertTrue($escalation->isSome());
        self::assertSame('evt-2', $escalation->unwrap()->detectedBy->value);
    }

    #[Test]
    public function aDifferentUnmatchedLineIsItsOwnEscalation(): void
    {
        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-2'),
            self::unmatchedLine('ch_2'),
            self::detectedAt(),
            EventId::fromString('evt-1'),
        );

        self::assertTrue($escalation->isSome());
    }

    #[Test]
    public function itSearchesEveryAlreadyEscalatedEventNotJustTheFirst(): void
    {
        $escalation = SettlementEscalation::escalate(
            self::settlement(),
            EventId::fromString('evt-3'),
            self::unmatchedLine('ch_3'),
            self::detectedAt(),
            EventId::fromString('evt-1'),
            EventId::fromString('evt-2'),
            EventId::fromString('evt-3'),
        );

        self::assertTrue($escalation->isNone());
    }

    #[Test]
    public function escalationIsTheOnlyOutcomeAvailableForADiscrepancy(): void
    {
        // A discrepancy is raised for a human, never resolved, netted off or written
        // back by the process. Asserted here so no "auto-resolve" convenience method
        // can slip in unnoticed.
        self::assertSame(
            ['escalate'],
            Vec\map(
                new ReflectionClass(SettlementEscalation::class)->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn(ReflectionMethod $method): string => $method->getName(),
            ),
        );
    }
}
