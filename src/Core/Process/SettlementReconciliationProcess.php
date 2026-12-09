<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Process\Notification\SettlementDiscrepancyEscalated;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The saga that makes sure a settlement disagreement reaches a human.
 *
 * When a gateway report and the ledger disagree, the Settlement aggregate raises the
 * fact and deliberately does **not** resolve it. This process is the other end of that
 * contract: it escalates, and that is all it can do. There is no command in its
 * reaction and no method that resolves, nets off or dismisses a discrepancy — an
 * unmatched line or an unexplained payout stays visible until a person deals with it.
 *
 * Ingestion is what dates an escalation. `billing.settlement.discrepancy_detected` carries no
 * instant of its own, and reading a clock here would make replays disagree with each
 * other, so the process takes the instant from the report it belongs to. A discrepancy
 * that somehow arrives first is left alone rather than dated by guesswork.
 *
 * ## Deduplication is by event, never by payload
 *
 * The escalation record holds {@see EventId}s, not discrepancy values. The same charge
 * reference can go unmatched in two different reports and the same two amounts can
 * mismatch again next week; suppressing the second because it *looks* like the first
 * would bury a real unreconciled discrepancy. Only true redelivery of the same event is
 * suppressed.
 *
 * It never completes: that record **is** the deduplication memory, and discarding it on
 * completion would page someone a second time about a disagreement already being worked.
 */
final class SettlementReconciliationProcess implements ProcessManager
{
    private SettlementReconciliationState $state;

    private ?ProcessReaction $reaction = null;

    public function __construct(?SettlementReconciliationState $state = null)
    {
        $this->state = $state ?? SettlementReconciliationState::fresh();
    }

    public static function type(): ProcessType
    {
        return ProcessType::fromString('settlement_reconciliation');
    }

    /**
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array
    {
        return [
            SettlementReportIngested::class => MessageHeaders::CORRELATION_ID,
            SettlementDiscrepancyDetected::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    /** One report is one process. */
    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        $subscribed = $payload instanceof SettlementReportIngested || $payload instanceof SettlementDiscrepancyDetected;

        if (!$subscribed) {
            return ProcessRoute::none();
        }

        $settlement = $message->aggregateRootId();

        return $settlement instanceof SettlementId ? ProcessRoute::scopes($settlement->value) : ProcessRoute::none();
    }

    /**
     * This saga plans no money, so it needs no read-side facts.
     *
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option
    {
        return None();
    }

    public function handle(ProcessInput $input): void
    {
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        if ($payload instanceof SettlementReportIngested) {
            $this->openReport($input, $payload);
        } elseif ($payload instanceof SettlementDiscrepancyDetected) {
            $this->escalate($input, $payload->discrepancy);
        }
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet, so it has decided nothing.');
        }

        return $this->reaction;
    }

    /**
     * Always false — see the class docblock: the escalation record is the dedupe memory,
     * so this process is never torn down.
     */
    public function isComplete(): bool
    {
        return false;
    }

    /**
     * Everything this process must have handed back to resume: the report it opened and the
     * events it has already escalated. A store that dropped the report would restore a saga
     * that could never escalate again — see {@see SettlementReconciliationState}.
     */
    public function state(): SettlementReconciliationState
    {
        return $this->state;
    }

    /**
     * The settlement this message was recorded on, when it is the one this process is
     * scoped to. `null` means the message is not ours.
     */
    private function addressedSettlement(ProcessInput $input): ?SettlementId
    {
        $scope = $input->scope()->unwrapOr(null);
        $addressed = $input->message->aggregateRootId();

        if (
            $scope === null
            || !$addressed instanceof SettlementId
            || !$addressed->equals(SettlementId::fromString($scope))
        ) {
            return null;
        }

        return $addressed;
    }

    private function openReport(ProcessInput $input, SettlementReportIngested $ingested): void
    {
        $settlement = $this->addressedSettlement($input);

        if ($settlement === null) {
            return;
        }

        $this->state = $this->state->opened($settlement, $ingested->report->settledAt);
    }

    private function escalate(ProcessInput $input, SettlementDiscrepancy $discrepancy): void
    {
        $settlement = $this->addressedSettlement($input);

        if ($settlement === null) {
            return;
        }

        // Dated by the report this process opened, and only if the discrepancy belongs to it.
        $this->state
            ->settledAtFor($settlement)
            ->andThen(fn(Instant $settledAt): Option => SettlementEscalation::escalate(
                $settlement,
                $input->eventId(),
                $discrepancy,
                $settledAt,
                ...$this->state->escalated,
            ))
            ->inspect(function (SettlementDiscrepancyEscalated $escalation): void {
                $this->state = $this->state->raised($escalation->detectedBy);
                $this->reaction = $this->reaction()->withNotification($escalation);
            });
    }
}
