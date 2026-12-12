<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceAggregateRoot;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Financing\LenderAdvancePolicy;
use JoelButcher\Billing\Core\Financing\LenderAdvanceTransactionFactory;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;

/**
 * The EventSauce aggregate root behind {@see LenderAdvanceAggregateRoot}.
 *
 * Every command checks its money against {@see LenderAdvancePolicy} before it records, so
 * a refused command leaves the stream untouched. The ledger {@see Transaction} facts an
 * advance produces are rebuilt from its events and exposed through
 * {@see self::producedTransactions()}.
 */
final class LenderAdvance implements LenderAdvanceAggregateRoot
{
    /** @use AggregateRootBehaviour<LenderAdvanceId> */
    use AggregateRootBehaviour;

    private Provider $lender;

    private Money $amount;

    /** @var VectorInterface<OrderId> */
    private VectorInterface $orderIds;

    private Money $commission;

    private Money $commissionClawedBack;

    private Money $returned;

    /** @var list<Transaction> */
    private array $transactions = [];

    /**
     * Every fact recorded so far, by the id of its reference, so a lender fact received twice
     * is recorded once and a reused reference is refused.
     *
     * An early ending's entry also keeps its undone part, so the same reference with another
     * split is refused rather than taken for a repeat.
     *
     * @var array<string, array{kind: non-empty-string, amount: Money, undone?: Money}>
     */
    private array $references = [];

    /**
     * Open an advance from the lender's payment. The policy runs before `new self(...)`, so a
     * refused advance leaves no instance and no buffered event behind it.
     */
    public static function fund(FundLenderAdvance $command): self
    {
        LenderAdvancePolicy::assertFundable($command->lender, $command->orderIds, $command->amount, $command->advance);

        $advance = new self($command->advanceId);
        $advance->recordThat(
            new LenderAdvanceFunded(
                $command->lender,
                $command->orderIds,
                $command->amount,
                $command->advance,
                $command->transactionId,
                $command->fundedAt,
            ),
        );

        return $advance;
    }

    public function recordCommission(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $commission,
        Instant $recordedAt,
    ): void {
        LenderAdvancePolicy::assertNamesTheLender($this->lender, $commission, 'commission');

        if (LenderAdvancePolicy::isRepeat($this->references, $commission, 'commission', $amount)) {
            return;
        }

        LenderAdvancePolicy::assertCommission($this->lender, $this->amount, $amount, $commission);

        $this->recordThat(new LenderAdvanceCommissionRecorded($transactionId, $amount, $commission, $recordedAt));
    }

    public function recordCommissionClawback(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $clawback,
        Instant $recordedAt,
    ): void {
        LenderAdvancePolicy::assertNamesTheLender($this->lender, $clawback, 'commission clawback');

        if (LenderAdvancePolicy::isRepeat($this->references, $clawback, 'commission_clawback', $amount)) {
            return;
        }

        LenderAdvancePolicy::assertCommissionClawback(
            $this->lender,
            $this->amount,
            $this->commission,
            $this->commissionClawedBack,
            $amount,
            $clawback,
        );

        $this->recordThat(new LenderAdvanceCommissionClawbackRecorded($transactionId, $amount, $clawback, $recordedAt));
    }

    public function recordClawback(
        TransactionId $transactionId,
        Money $amount,
        ExternalRef $clawback,
        Instant $recordedAt,
    ): void {
        LenderAdvancePolicy::assertNamesTheLender($this->lender, $clawback, 'clawback');

        if (LenderAdvancePolicy::isRepeat($this->references, $clawback, 'clawback', $amount)) {
            return;
        }

        LenderAdvancePolicy::assertReturn(
            $this->lender,
            $this->amount,
            $this->returned,
            $amount,
            $clawback,
            'clawback',
        );

        $this->recordThat(
            new LenderAdvanceClawbackRecorded($transactionId, $amount, $clawback, $this->orderIds, $recordedAt),
        );
    }

    public function refundToLender(
        TransactionId $transactionId,
        Money $gross,
        array $taxes,
        ExternalRef $refund,
        Instant $refundedAt,
    ): void {
        LenderAdvancePolicy::assertNamesTheLender($this->lender, $refund, 'refund to the lender');

        if (LenderAdvancePolicy::isRepeat($this->references, $refund, 'refund_to_lender', $gross)) {
            return;
        }

        LenderAdvancePolicy::assertReturn(
            $this->lender,
            $this->amount,
            $this->returned,
            $gross,
            $refund,
            'refund to the lender',
        );

        // The transaction validates the breakdown against the gross. Built here, before
        // anything is recorded, so a breakdown it refuses can never reach history.
        LenderAdvanceTransactionFactory::forRefundToLender(
            $this->aggregateRootId(),
            $refund,
            $gross,
            $taxes,
            $transactionId,
            $refundedAt,
        );

        $this->recordThat(
            new LenderAdvanceRefundedToLender($transactionId, $gross, $taxes, $refund, $this->orderIds, $refundedAt),
        );
    }

    public function endEarly(
        TransactionId $refundTransaction,
        TransactionId $clawbackTransaction,
        Money $taken,
        Money $undone,
        array $undoneTaxes,
        ExternalRef $ending,
        EndingReason $reason,
        Instant $endedAt,
    ): void {
        LenderAdvancePolicy::assertNamesTheLender($this->lender, $ending, "lender's early ending");
        LenderAdvancePolicy::assertDistinctTransactions($refundTransaction, $clawbackTransaction);

        // This also refuses an undone part in another currency, so the subtraction below is safe.
        if (LenderAdvancePolicy::isRepeatedEnding($this->references, $ending, $taken, $undone)) {
            return;
        }

        LenderAdvancePolicy::assertEarlyEnding($taken, $undone, $taken->minus($undone));

        // The cap is on the lender's whole figure, never on each part alone.
        LenderAdvancePolicy::assertReturn(
            $this->lender,
            $this->amount,
            $this->returned,
            $taken,
            $ending,
            "lender's early ending",
        );
        LenderAdvancePolicy::assertTaxOnlyOnWhatIsUndone($undone, $undoneTaxes);

        // As for a refund to the lender: the transaction validates the breakdown against the
        // undone part, so it is built here, before anything is recorded.
        if ($undone->isPositive()) {
            LenderAdvanceTransactionFactory::forRefundToLender(
                $this->aggregateRootId(),
                $ending,
                $undone,
                $undoneTaxes,
                $refundTransaction,
                $endedAt,
            );
        }

        $this->recordThat(
            new LenderAdvanceEndedEarly(
                $refundTransaction,
                $clawbackTransaction,
                $taken,
                $undone,
                $undoneTaxes,
                $ending,
                $reason,
                $this->orderIds,
                $endedAt,
            ),
        );
    }

    public function producedTransactions(): VectorInterface
    {
        return new Vector($this->transactions);
    }

    protected function applyLenderAdvanceFunded(LenderAdvanceFunded $event): void
    {
        $zero = Money::zero($event->amount->getCurrency());

        $this->lender = $event->lender;
        $this->amount = $event->amount;
        $this->orderIds = $event->orderIds;
        $this->commission = $zero;
        $this->commissionClawedBack = $zero;
        $this->returned = $zero;
        $this->remember($event->advanceRef, 'advance', $event->amount);
        $this->transactions[] = LenderAdvanceTransactionFactory::forAdvance(
            $this->aggregateRootId(),
            $event->advanceRef,
            $event->amount,
            $event->transactionId,
            $event->fundedAt,
        );
    }

    protected function applyLenderAdvanceCommissionRecorded(LenderAdvanceCommissionRecorded $event): void
    {
        $this->commission = $this->commission->plus($event->amount);
        $this->remember($event->commissionRef, 'commission', $event->amount);
        $this->transactions[] = LenderAdvanceTransactionFactory::forCommission(
            $this->aggregateRootId(),
            $event->commissionRef,
            $event->amount,
            $event->transactionId,
            $event->recordedAt,
        );
    }

    protected function applyLenderAdvanceCommissionClawbackRecorded(
        LenderAdvanceCommissionClawbackRecorded $event,
    ): void {
        $this->commissionClawedBack = $this->commissionClawedBack->plus($event->amount);
        $this->remember($event->clawbackRef, 'commission_clawback', $event->amount);
        $this->transactions[] = LenderAdvanceTransactionFactory::forCommissionClawback(
            $this->aggregateRootId(),
            $event->clawbackRef,
            $event->amount,
            $event->transactionId,
            $event->recordedAt,
        );
    }

    protected function applyLenderAdvanceClawbackRecorded(LenderAdvanceClawbackRecorded $event): void
    {
        $this->returned = $this->returned->plus($event->amount);
        $this->remember($event->clawbackRef, 'clawback', $event->amount);
        $this->transactions[] = LenderAdvanceTransactionFactory::forClawback(
            $this->aggregateRootId(),
            $event->clawbackRef,
            $event->amount,
            $event->transactionId,
            $event->recordedAt,
        );
    }

    protected function applyLenderAdvanceRefundedToLender(LenderAdvanceRefundedToLender $event): void
    {
        $this->returned = $this->returned->plus($event->gross);
        $this->remember($event->refundRef, 'refund_to_lender', $event->gross);
        $this->transactions[] = LenderAdvanceTransactionFactory::forRefundToLender(
            $this->aggregateRootId(),
            $event->refundRef,
            $event->gross,
            $event->taxes,
            $event->transactionId,
            $event->refundedAt,
        );
    }

    protected function applyLenderAdvanceEndedEarly(LenderAdvanceEndedEarly $event): void
    {
        $this->returned = $this->returned->plus($event->taken);
        $this->references[$event->endingRef->id] = [
            'kind' => 'early_ending',
            'amount' => $event->taken,
            'undone' => $event->undone,
        ];

        if ($event->undone->isPositive()) {
            $this->transactions[] = LenderAdvanceTransactionFactory::forRefundToLender(
                $this->aggregateRootId(),
                $event->endingRef,
                $event->undone,
                $event->undoneTaxes,
                $event->refundTransactionId,
                $event->endedAt,
            );
        }

        if ($event->owedAgain()->isPositive()) {
            $this->transactions[] = LenderAdvanceTransactionFactory::forClawback(
                $this->aggregateRootId(),
                $event->endingRef,
                $event->owedAgain(),
                $event->clawbackTransactionId,
                $event->endedAt,
            );
        }
    }

    /**
     * @param non-empty-string $kind
     */
    private function remember(ExternalRef $ref, string $kind, Money $amount): void
    {
        $this->references[$ref->id] = ['kind' => $kind, 'amount' => $amount];
    }
}
