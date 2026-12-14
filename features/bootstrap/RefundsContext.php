<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund as RefundTransaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRejectionReason;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Command\SubmitRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefundFromGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Refunds\Refund;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\Some;

/**
 * Acceptance steps for the Refunds context. Drives the production
 * aggregate; success posts through the production policy into a persisted
 * ledger stream (suite idiom); rejection is a typed Result value.
 *
 * Both destinations run through the same request step, which is the point: the
 * cumulative cap is enforced once, before the route is ever consulted.
 */
final class RefundsContext implements Context
{
    private ?Provider $provider = null;

    private ?RefundedCharge $charge = null;

    private ?ChargeRefundability $refundability = null;

    private ?Refund $refund = null;

    private ?RefundRejection $rejection = null;

    private ?RefundRequested $requested = null;

    #[Given('payment :paymentId captured :amount GBP through :provider')]
    public function aCapturedCharge(string $paymentId, string $amount, string $provider): void
    {
        $this->initialiseCharge($amount, $paymentId, $provider, '0.00');
    }

    #[Given(
        'payment :paymentId captured :amount GBP through :provider, of which :refunded GBP has already been refunded',
    )]
    public function aCapturedChargeAlreadyRefunded(
        string $paymentId,
        string $amount,
        string $provider,
        string $refunded,
    ): void {
        $this->initialiseCharge($amount, $paymentId, $provider, $refunded);
    }

    #[When('a refund of :amount GBP is requested')]
    public function aRefundIsRequested(string $amount): void
    {
        $this->requestRefund($amount, RefundRoute::toGateway());
    }

    #[When('a refund of :amount GBP for line :line is requested and the gateway confirms it')]
    public function aLineRefundIsRequestedAndConfirmed(string $amount, string $line): void
    {
        $this->requestRefund($amount, RefundRoute::toGateway(), Some(LineId::fromString($line)));
        $this->confirmThroughTheGateway();
    }

    #[When('a refund of :amount GBP is requested onto the stored balance of customer :customer')]
    public function aRefundIsRequestedOntoTheBalance(string $amount, string $customer): void
    {
        $this->requestRefund($amount, RefundRoute::toCustomerBalance(CustomerBalanceId::fromString($customer)));

        // No gateway is instructed on this route, so nothing acknowledges it: the
        // refund settles as soon as it is accepted. A rejected request has no refund
        // to settle.
        $this->refund?->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(1_750_900_100));
    }

    /**
     * @param Option<LineId> $line
     */
    private function requestRefund(string $amount, RefundRoute $route, ?Option $line = null): void
    {
        $result = Refund::request(
            new RequestRefund(
                RefundId::fromString('ref-1'),
                $this->charge ?? throw new RuntimeException('The scenario has no charge.'),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                $this->refundability ?? throw new RuntimeException('The scenario has no refundability.'),
                $route,
                $line ?? new None(),
            ),
        );

        if ($result->isOk()) {
            $this->refund = $result->expect('Just checked ok.');
            $this->rejection = null;
            // Read back the fact that was actually recorded, rather than trusting the
            // command we just built.
            $this->requested = $this->recordedRequest($this->refund);

            return;
        }

        $this->rejection = $result->expectErr('Just checked err.');
        $this->refund = null;
        $this->requested = null;
    }

    #[When('a refund of :amount GBP is requested and the gateway confirms it')]
    public function aRefundIsRequestedAndConfirmed(string $amount): void
    {
        $this->aRefundIsRequested($amount);
        $this->confirmThroughTheGateway();
    }

    #[When('a refund of :amount GBP is requested and the gateway rejects it with code :code')]
    public function aRefundIsRequestedAndRejected(string $amount, string $code): void
    {
        if ($code === '') {
            throw new RuntimeException('A rejection code cannot be empty.');
        }

        $this->aRefundIsRequested($amount);
        $refund = $this->requireRefund();
        $refund->submitToGateway(new GatewayAck($this->ref('refund', 'rf-1'), Instant::of(1_750_900_000)));
        $refund->fail(
            new GatewayError($this->requireProvider(), $code, 'The refund was rejected.', false, new None()),
            Instant::of(1_750_900_100),
        );
    }

    #[When('a refund of :amount GBP is requested and the provider later reports it was sent and succeeded')]
    public function aRefundsSubmissionAndSuccessAreHandledAsCommands(string $amount): void
    {
        $this->aRefundIsRequested($amount);
        $this->handleSubmission();

        $command = new SucceedRefundFromGateway(
            RefundId::fromString('ref-1'),
            $this->ref('refund', 'rf-1'),
            TransactionId::fromString('txn-refund-1'),
            Instant::of(1_750_900_100),
        );

        $this->addressedRefund($command->refundId)->succeedFromGateway(
            $command->providerRef,
            $command->transactionId,
            $command->occurredAt,
        );
    }

    #[When(
        'a refund of :amount GBP is requested and the provider later reports it was sent and then failed with code :code',
    )]
    public function aRefundsSubmissionAndFailureAreHandledAsCommands(string $amount, string $code): void
    {
        $this->aRefundIsRequested($amount);
        $this->handleSubmission();

        $command = new FailRefund(
            RefundId::fromString('ref-1'),
            new GatewayError($this->requireProvider(), $code, 'The refund was rejected.', false, new None()),
            Instant::of(1_750_900_100),
        );

        $this->addressedRefund($command->refundId)->fail($command->error, $command->failedAt);
    }

    private function handleSubmission(): void
    {
        $command = new SubmitRefund(
            RefundId::fromString('ref-1'),
            new GatewayAck($this->ref('refund', 'rf-1'), Instant::of(1_750_900_000)),
        );

        $this->addressedRefund($command->refundId)->submitToGateway($command->ack);
    }

    /**
     * The loaded refund, provided the command addresses it, as a handler that loads
     * a refund by the command's id would check.
     */
    private function addressedRefund(RefundId $refundId): Refund
    {
        $refund = $this->requireRefund();

        if (!$refund->aggregateRootId()->equals($refundId)) {
            throw new RuntimeException('The refund command addresses a different refund.');
        }

        return $refund;
    }

    #[Then('the refund has :state')]
    public function theRefundStateIs(string $state): void
    {
        $actual = $this->requireRefund()->state()->value;

        if ($actual !== $state) {
            throw new RuntimeException("Expected refund state {$state}, got {$actual}.");
        }
    }

    #[Then('the refund produces a :type of :amount GBP, traced back to the original charge')]
    public function theRefundYieldsATransaction(string $type, string $amount): void
    {
        $expected = match ($type) {
            'refund' => new RefundTransaction(),
            'refund to balance' => new RefundToBalance(),
            default => throw new RuntimeException("Unexpected transaction type {$type} in a refund scenario."),
        };

        $transaction = $this->producedTransaction();
        $charge = $this->charge ?? throw new RuntimeException('The scenario has no charge.');

        if ($transaction->type->wireName() !== $expected->wireName()) {
            throw new RuntimeException("Expected a {$type} transaction, got {$transaction->type->wireName()}.");
        }

        if (!$transaction->money->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected GBP {$amount}, got {$transaction->money}.");
        }

        if (!$transaction->externalRef->equals($charge->chargeReference)) {
            throw new RuntimeException('The refund transaction must anchor to the originating charge reference.');
        }
    }

    #[Then('the refund is for line :line')]
    public function theRefundRecordsThatItReversesLine(string $line): void
    {
        $reverses = $this->requireRequest()->line->unwrapOr(null);

        if (!$reverses instanceof LineId || !$reverses->equals(LineId::fromString($line))) {
            throw new RuntimeException("Expected the refund to record that it reverses line {$line}.");
        }
    }

    #[Then('the refund is for no particular line')]
    public function theRefundRecordsNoParticularLine(): void
    {
        if ($this->requireRequest()->line->isSome()) {
            throw new RuntimeException('Expected the refund to name no line.');
        }
    }

    #[Then('no money is recorded as refunded')]
    public function theRefundYieldsNoTransaction(): void
    {
        if ($this->requireRefund()->producedTransaction()->isSome()) {
            throw new RuntimeException('A failed refund must not produce a transaction.');
        }
    }

    #[Then('the refund is refused because it is more than is left to refund')]
    public function theRefundRequestIsRejectedAsExceedingTheRefundable(): void
    {
        $rejection = $this->rejection ?? throw new RuntimeException('The refund request was not rejected.');

        if ($rejection->reason !== RefundRejectionReason::ExceedsRefundable) {
            throw new RuntimeException("Expected rejection exceeds_refundable, got {$rejection->reason->value}.");
        }
    }

    #[Then('posting the refund debits :amount GBP to :debit and credits it to :credit')]
    public function recordingItInTheLedgerForRefunds(string $amount, string $debit, string $credit): void
    {
        $transaction = $this->producedTransaction();
        $messages = new InMemoryMessageRepository();

        /** @var EventSourcedAggregateRootRepository<Ledger> $repository */
        $repository = new EventSourcedAggregateRootRepository(Ledger::class, $messages);
        $ledgerId = LedgerId::fromString('ledger-refund');
        $ledger = Ledger::open($ledgerId);
        $entry = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts());
        $ledger->recordTransaction($transaction, $entry);
        $repository->persist($ledger);

        $posted = null;

        foreach ($messages->retrieveAll($ledgerId) as $message) {
            if (!$message->payload() instanceof JournalEntryPosted) {
                continue;
            }

            $posted = $message->payload()->entry;
        }

        if ($posted === null) {
            throw new RuntimeException('The persisted ledger stream has no posted journal entry.');
        }

        $money = Money::of($amount, 'GBP');
        $foundDebit = false;
        $foundCredit = false;

        foreach ($posted->lines as $line) {
            $foundDebit =
                $foundDebit
                || $line->side === JournalSide::Debit
                && $line->account->code === $debit
                && $line->amount->isEqualTo($money);
            $foundCredit =
                $foundCredit
                || $line->side === JournalSide::Credit
                && $line->account->code === $credit
                && $line->amount->isEqualTo($money);
        }

        if (!$foundDebit || !$foundCredit) {
            throw new RuntimeException("Expected Dr {$debit} / Cr {$credit} at GBP {$amount} in the posted entry.");
        }
    }

    private function initialiseCharge(string $amount, string $paymentId, string $provider, string $refunded): void
    {
        $this->provider = Provider::fromString($provider);
        $this->charge = new RefundedCharge(
            PaymentId::fromString($paymentId),
            TransactionId::fromString('txn-charge-1'),
            $this->ref('charge', 'ch-1'),
            new None(),
        );
        $this->refundability = new ChargeRefundability(Money::of($amount, 'GBP'), Money::of($refunded, 'GBP'));
        $this->refund = null;
        $this->rejection = null;
    }

    private function confirmThroughTheGateway(): void
    {
        $refund = $this->requireRefund();
        $refund->submitToGateway(new GatewayAck($this->ref('refund', 'rf-1'), Instant::of(1_750_900_000)));
        $refund->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(1_750_900_100));
    }

    private function recordedRequest(Refund $refund): RefundRequested
    {
        foreach ($refund->releaseEvents() as $event) {
            if ($event instanceof RefundRequested) {
                return $event;
            }
        }

        throw new RuntimeException('Requesting a refund must record that it was requested.');
    }

    private function requireRequest(): RefundRequested
    {
        return $this->requested ?? throw new RuntimeException('The scenario has no requested refund.');
    }

    private function producedTransaction(): Transaction
    {
        return $this
            ->requireRefund()
            ->producedTransaction()
            ->expect('The succeeded refund should expose its transaction.');
    }

    private function requireRefund(): Refund
    {
        return $this->refund ?? throw new RuntimeException('The scenario has no refund.');
    }

    private function requireProvider(): Provider
    {
        return $this->provider ?? throw new RuntimeException('The scenario has no provider.');
    }

    private function ref(string $type, string $id): ExternalRef
    {
        return new ExternalRef($this->requireProvider(), $type, $id);
    }
}
