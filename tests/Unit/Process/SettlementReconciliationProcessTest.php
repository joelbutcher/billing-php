<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\OpenedSettlementReport;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Process\Notification\SettlementDiscrepancyEscalated;
use JoelButcher\Billing\Core\Process\SettlementReconciliationProcess;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use stdClass;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

#[CoversClass(SettlementReconciliationProcess::class)]
#[CoversClass(SettlementReconciliationState::class)]
#[CoversClass(OpenedSettlementReport::class)]
final class SettlementReconciliationProcessTest extends TestCase
{
    private const int SETTLED_AT = 1_700_000_000;

    private const string TYPE = 'settlement_reconciliation';

    private static function settlement(): SettlementId
    {
        return SettlementId::fromString('settlement-1');
    }

    private static function unmatched(string $charge): SettlementDiscrepancy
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

    /**
     * The report the discrepancies belong to. Ingestion is what dates an escalation:
     * `billing.settlement.discrepancy_detected` carries no instant of its own, and the report's
     * own settlement instant is both deterministic under replay and the moment an
     * operator actually cares about.
     */
    private static function report(): SettlementReportIngested
    {
        return new SettlementReportIngested(
            new SettlementReport(
                Provider::fromString('stripe'),
                new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
                Money::of('97.50', 'GBP'),
                Instant::of(self::SETTLED_AT),
                new SettlementLine(
                    SettlementLineType::Charge,
                    new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_0'),
                    Money::of('100.00', 'GBP'),
                    Money::of('2.50', 'GBP'),
                ),
            ),
        );
    }

    private static function deliver(SettlementReconciliationProcess $process, object $payload, string $eventId): void
    {
        $process->handle(Delivery::of(self::TYPE, $payload, $eventId, self::settlement(), 'settlement-1'));
    }

    private static function detect(
        SettlementReconciliationProcess $process,
        SettlementDiscrepancy $discrepancy,
        string $eventId,
    ): void {
        self::deliver($process, new SettlementDiscrepancyDetected($discrepancy), $eventId);
    }

    /**
     * Restart the process through a store that persists its state field by field, as scalars —
     * the strictest thing a consumer's snapshot mapper can do. Anything the saga needs but its
     * state does not expose is lost here, exactly as it would be across a real restart.
     */
    private static function persistAndRestore(SettlementReconciliationProcess $process): SettlementReconciliationProcess
    {
        $state = $process->state();

        $row = [
            'report' => $state->report->mapOr(null, static fn(OpenedSettlementReport $report): array => [
                'settlement' => $report->settlement->value,
                'settled_at' => [
                    'second' => $report->settledAt->getEpochSecond(),
                    'nano' => $report->settledAt->getNano(),
                ],
            ]),
            'escalated' => Vec\map($state->escalated, static fn(EventId $event): string => $event->value),
        ];

        return new SettlementReconciliationProcess(
            new SettlementReconciliationState(
                Option::from($row['report'])->map(
                    static fn(array $report): OpenedSettlementReport => new OpenedSettlementReport(
                        SettlementId::fromString($report['settlement']),
                        Instant::of($report['settled_at']['second'], $report['settled_at']['nano']),
                    ),
                ),
                Vec\map($row['escalated'], static fn(string $event): EventId => EventId::fromString($event)),
            ),
        );
    }

    /**
     * @return list<array{non-empty-string, non-empty-string, int}>
     */
    private static function escalations(SettlementReconciliationProcess $process): array
    {
        return Vec\map($process->reaction()->notifications(), static function (object $notification): array {
            self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $notification);

            return [
                $notification->settlement->value,
                $notification->detectedBy->value,
                $notification->detectedAt->getEpochSecond(),
            ];
        });
    }

    /** A process that has ingested its report and is ready to escalate. */
    private static function process(): SettlementReconciliationProcess
    {
        $process = new SettlementReconciliationProcess();
        self::deliver($process, self::report(), 'evt-ingested');

        return $process;
    }

    #[Test]
    public function itIsStoredUnderItsStableProcessType(): void
    {
        self::assertSame('settlement_reconciliation', SettlementReconciliationProcess::type()->value);
    }

    #[Test]
    public function itSubscribesToTheReportAndItsDiscrepancies(): void
    {
        self::assertSame(
            [SettlementReportIngested::class, SettlementDiscrepancyDetected::class],
            Vec\keys(SettlementReconciliationProcess::correlateBy()),
        );

        foreach (SettlementReconciliationProcess::correlateBy() as $header) {
            self::assertSame(MessageHeaders::CORRELATION_ID, $header);
        }
    }

    #[Test]
    public function oneReportIsOneProcessScopedByItsSettlement(): void
    {
        // Not merely by correlation: nothing stops two payout reports sharing one, and an
        // unscoped process would overwrite its settlement — dating and attributing the
        // first report's discrepancies to the second.
        $route = SettlementReconciliationProcess::route(new Message(self::report(), [
            Header::AGGREGATE_ROOT_ID => self::settlement(),
        ]));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame(['settlement-1'], $route->scopes);
        self::assertSame(
            ProcessRouteKind::None,
            SettlementReconciliationProcess::route(new Message(self::report()))->kind,
            'a report with no aggregate identity routes nowhere',
        );
        self::assertSame(
            ProcessRouteKind::None,
            SettlementReconciliationProcess::route(new Message(new stdClass()))->kind,
        );
    }

    #[Test]
    public function aDiscrepancyRecordedOnAnotherSettlementIsNotEscalated(): void
    {
        // Escalating it here would attribute — and date — it to the wrong payout, sending
        // an operator to investigate a report that is perfectly reconciled.
        $process = self::process();

        $process->handle(Delivery::of(
            self::TYPE,
            new SettlementDiscrepancyDetected(self::unmatched('ch_1')),
            'evt-other',
            SettlementId::fromString('settlement-9'),
            'settlement-1',
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function anUnsubscribedMessageOnASettlementStreamRoutesNowhere(): void
    {
        // Being recorded on a settlement is not enough: only the report and its discrepancies
        // open or reach a reconciliation.
        $route = SettlementReconciliationProcess::route(new Message(new stdClass(), [
            Header::AGGREGATE_ROOT_ID => self::settlement(),
        ]));

        self::assertSame(ProcessRouteKind::None, $route->kind);
        self::assertSame(['settlement-1'], SettlementReconciliationProcess::route(new Message(
            new SettlementDiscrepancyDetected(self::unmatched('ch_1')),
            [Header::AGGREGATE_ROOT_ID => self::settlement()],
        ))->scopes);
    }

    #[Test]
    public function aReportAndItsDiscrepancyRecordedOnAnotherSettlementOpenAndEscalateNothing(): void
    {
        // Both delivered to settlement-1's process but recorded on settlement-9: neither is ours, so
        // the report must not be opened here — or its discrepancy would be dated and raised by the
        // wrong process.
        $process = new SettlementReconciliationProcess();
        $process->handle(Delivery::of(
            self::TYPE,
            self::report(),
            'evt-ingested',
            SettlementId::fromString('settlement-9'),
            'settlement-1',
        ));

        $process->handle(Delivery::of(
            self::TYPE,
            new SettlementDiscrepancyDetected(self::unmatched('ch_1')),
            'evt-detected',
            SettlementId::fromString('settlement-9'),
            'settlement-1',
        ));

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function aProcessRestoredWithItsOpenedReportEscalatesWithoutReIngesting(): void
    {
        // The settlement and its instant are restored alongside the escalation record, so a
        // discrepancy arriving after a restart is still raised — and dated by the report.
        $restored = new SettlementReconciliationProcess(SettlementReconciliationState::fresh()->opened(
            self::settlement(),
            Instant::of(self::SETTLED_AT),
        ));

        self::detect($restored, self::unmatched('ch_1'), 'evt-detected');

        $notifications = $restored->reaction()->notifications();
        self::assertCount(1, $notifications);
        self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $notifications[0]);
        self::assertTrue($notifications[0]->settlement->equals(self::settlement()));
        self::assertTrue($notifications[0]->detectedAt->isEqualTo(Instant::of(self::SETTLED_AT)));
    }

    #[Test]
    public function aDiscrepancyIsNeverAttributedToAReportThisProcessDidNotOpen(): void
    {
        // Restored holding another payout's report, the process must not date and raise this
        // settlement's discrepancy under it.
        $restored = new SettlementReconciliationProcess(SettlementReconciliationState::fresh()->opened(
            SettlementId::fromString('settlement-9'),
            Instant::of(self::SETTLED_AT),
        ));

        self::detect($restored, self::unmatched('ch_1'), 'evt-detected');

        self::assertTrue($restored->reaction()->isEmpty());
        self::assertSame([], $restored->state()->escalated);
    }

    #[Test]
    public function itNeverNeedsReadSideFacts(): void
    {
        self::assertTrue(
            new SettlementReconciliationProcess()
                ->requires(new Message(self::report()))
                ->isNone(),
        );
    }

    #[Test]
    public function ingestingAReportEscalatesNothingByItself(): void
    {
        $process = new SettlementReconciliationProcess();

        self::deliver($process, self::report(), 'evt-ingested');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function aDiscrepancyArrivingBeforeItsReportCannotBeEscalated(): void
    {
        // Without the report there is no settlement to name and no instant to date the
        // escalation with — and a discrepancy is far too important to guess at.
        $process = new SettlementReconciliationProcess();

        self::detect($process, self::unmatched('ch_1'), 'evt-detected');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function aDiscrepancyIsEscalatedRatherThanResolved(): void
    {
        $process = self::process();
        $discrepancy = self::unmatched('ch_1');

        self::detect($process, $discrepancy, 'evt-detected');

        $reaction = $process->reaction();

        // Escalation is the ONLY output: no command is issued, because the process must
        // never write the disagreement away.
        self::assertSame([], $reaction->commands());
        self::assertSame([], $reaction->deadlines());
        self::assertCount(1, $reaction->notifications());

        $escalation = $reaction->notifications()[0];

        self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $escalation);
        self::assertTrue($escalation->settlement->equals(self::settlement()));
        self::assertSame('evt-detected', $escalation->detectedBy->value);
        self::assertTrue($escalation->discrepancy->equals($discrepancy));
        self::assertSame(SettlementDiscrepancyKind::UnmatchedLine, $escalation->kind());
        self::assertTrue($escalation->detectedAt->isEqualTo(Instant::of(self::SETTLED_AT)));
    }

    #[Test]
    public function everyDistinctDiscrepancyInAReportIsEscalatedSeparately(): void
    {
        // No report line is folded into another's alert.
        $process = self::process();

        self::detect($process, self::unmatched('ch_1'), 'evt-1');
        self::detect($process, self::unmatched('ch_2'), 'evt-2');

        self::assertCount(1, $process->reaction()->notifications());
        self::assertSame(
            ['evt-1', 'evt-2'],
            Vec\map($process->state()->escalated, static fn(EventId $event): string => $event->value),
        );
    }

    #[Test]
    public function aRedeliveredDiscrepancyEventIsNotEscalatedTwice(): void
    {
        $process = self::process();
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertCount(1, $process->state()->escalated);
    }

    #[Test]
    public function twoDistinctEventsCarryingIdenticalPayloadsBothEscalate(): void
    {
        // The defect this pins. The same charge can go unmatched in two different reports.
        // Deduplicating on the payload's value would bury the second one — a real
        // unreconciled discrepancy nobody is ever told about.
        $process = self::process();
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::detect($process, self::unmatched('ch_1'), 'evt-2');

        self::assertCount(1, $process->reaction()->notifications());

        $escalation = $process->reaction()->notifications()[0];

        self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $escalation);
        self::assertSame('evt-2', $escalation->detectedBy->value);
        self::assertCount(2, $process->state()->escalated);
    }

    #[Test]
    public function aPayoutMismatchEscalatesAlongsideAnUnmatchedLine(): void
    {
        $process = self::process();
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::detect(
            $process,
            SettlementDiscrepancy::payoutMismatch(Money::of('97.50', 'GBP'), Money::of('90.00', 'GBP')),
            'evt-2',
        );

        self::assertCount(1, $process->reaction()->notifications());

        $escalation = $process->reaction()->notifications()[0];

        self::assertInstanceOf(SettlementDiscrepancyEscalated::class, $escalation);
        self::assertSame(SettlementDiscrepancyKind::PayoutMismatch, $escalation->kind());
        self::assertCount(2, $process->state()->escalated);
    }

    #[Test]
    public function anEscalationRecordIsNeverCompleteSoRedeliveryStaysRecognisable(): void
    {
        // Completing would discard the dedupe memory, and the next redelivery would page
        // someone a second time about a disagreement already being worked.
        $process = self::process();

        self::assertFalse($process->isComplete());

        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::assertFalse($process->isComplete());
    }

    #[Test]
    public function aReportWithoutASettlementIdentityStartsNothing(): void
    {
        // The escalation has to name the settlement it came from, or an operator cannot
        // investigate it.
        $process = new SettlementReconciliationProcess();
        $process->handle(Delivery::of(self::TYPE, self::report(), 'evt-ingested', null, 'settlement-1'));

        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function anUnsubscribedMessageIsIgnored(): void
    {
        $process = self::process();

        self::deliver($process, new stdClass(), 'evt-other');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertSame([], $process->state()->escalated);
    }

    #[Test]
    public function aProcessThatHasHandledNothingHasDecidedNothingToRead(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('This process has not handled a message yet, so it has decided nothing.');

        new SettlementReconciliationProcess()->reaction();
    }

    #[Test]
    public function aRestoredProcessStillRecognisesWhatItAlreadyEscalated(): void
    {
        // Rehydration: the dedupe memory has to survive a restart, or every restart
        // re-pages an operator about disagreements already being worked.
        $process = self::process();
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        // Only the escalation record is restored; the report is re-ingested, exactly as a
        // store that persists state and replays the stream would leave things.
        $restored = new SettlementReconciliationProcess(
            new SettlementReconciliationState(None(), $process->state()->escalated),
        );
        self::deliver($restored, self::report(), 'evt-ingested');
        self::detect($restored, self::unmatched('ch_1'), 'evt-1');

        self::assertTrue($restored->reaction()->isEmpty());
        self::assertCount(1, $restored->state()->escalated);
    }

    #[Test]
    public function aDiscrepancyArrivingAfterARestartIsStillEscalated(): void
    {
        // The defect this pins: a store that saved only the escalation record would restore a
        // saga that had forgotten its report, and a discrepancy delivered after the restart would
        // never reach anyone — the one failure this saga exists to prevent.
        $restored = self::persistAndRestore(self::process());

        self::detect($restored, self::unmatched('ch_1'), 'evt-1');

        self::assertSame([['settlement-1', 'evt-1', self::SETTLED_AT]], self::escalations($restored));
        self::assertSame(
            ['evt-1'],
            Vec\map($restored->state()->escalated, static fn(EventId $event): string => $event->value),
        );
    }

    #[Test]
    public function aRestartChangesNoDecision(): void
    {
        // The same messages, once to a process that never stopped and once to one restarted
        // before every message: each must decide exactly what the other does.
        $continuous = self::process();
        $restarted = self::persistAndRestore(self::process());

        $messages = [
            ['evt-1', self::unmatched('ch_1')],
            ['evt-1', self::unmatched('ch_1')],
            ['evt-2', SettlementDiscrepancy::payoutMismatch(Money::of('97.50', 'GBP'), Money::of('90.00', 'GBP'))],
            ['evt-2', SettlementDiscrepancy::payoutMismatch(Money::of('97.50', 'GBP'), Money::of('90.00', 'GBP'))],
        ];

        foreach ($messages as [$eventId, $discrepancy]) {
            self::detect($continuous, $discrepancy, $eventId);
            self::detect($restarted, $discrepancy, $eventId);

            self::assertSame(self::escalations($continuous), self::escalations($restarted), $eventId);

            $restarted = self::persistAndRestore($restarted);
        }

        self::assertEquals($continuous->state(), $restarted->state());
        self::assertCount(2, $restarted->state()->escalated);
    }

    #[Test]
    public function aFreshProcessPersistsAsNothingOpenedAndNothingRaised(): void
    {
        $state = new SettlementReconciliationProcess()->state();

        self::assertTrue($state->report->isNone());
        self::assertSame([], $state->escalated);
    }

    #[Test]
    public function aRedeliveredReportKeepsTheEscalationRecord(): void
    {
        // Re-opening the same report must not wipe what has already been raised, or the next
        // redelivered discrepancy would page an operator twice.
        $process = self::process();
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::deliver($process, self::report(), 'evt-ingested');
        self::detect($process, self::unmatched('ch_1'), 'evt-1');

        self::assertTrue($process->reaction()->isEmpty());
        self::assertCount(1, $process->state()->escalated);
    }
}
