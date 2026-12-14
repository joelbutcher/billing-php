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
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RecurringChargeRequest;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use Psl\Iter;
use Psl\Str;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

/**
 * Acceptance steps for the Payments context. Drives the production
 * aggregate; the decline path goes through the Testing fake gateway so the
 * GatewayError is produced exactly as an adapter would produce it. Ledger
 * assertions read back from a persisted stream (suite idiom).
 */
final class PaymentsContext implements Context
{
    /** @var list<Payment> */
    private array $attempts = [];

    private ?FakeInstantChargeGateway $recurringGateway = null;

    private ?DomainException $refusedOpening = null;

    private ?Transaction $transaction = null;

    private int $eventsBeforeReplay = 0;

    private int $eventsAfterReplay = 0;

    private ?Provider $provider = null;

    /**
     * The payment ignores a gateway event id it has already seen, so each step that
     * stands for a new notification needs its own id. Scenarios name an id only
     * when the repeat is what they test.
     */
    private int $notifications = 0;

    private ?Money $lastCaptured = null;

    #[Given('an immediate card payment of :amount GBP is started through :provider')]
    public function anInstantPayment(string $amount, string $provider): void
    {
        $this->reset();
        $this->provider = Provider::fromString($provider);
        $this->attempts[] = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString('pay-' . (Iter\count($this->attempts) + 1)),
                MethodFamily::Instant,
                Money::of($amount, 'GBP'),
                $this->provider,
                new None(),
                new None(),
            ),
        );
    }

    /**
     * The conservative programme, and the commoner one: the first capture releases whatever
     * is left of the hold. Stated as the bare step so a scenario that needs the permissive
     * shape has to say so.
     */
    #[Given('a card payment of :amount GBP is authorised through :provider')]
    public function anAuthorizedPayment(string $amount, string $provider): void
    {
        $this->authorizeWith($amount, $provider, AuthorizationTerms::singleCapture(Money::of($amount, 'GBP')));
    }

    #[Given(
        'a card payment of :amount GBP is authorised through :provider, and the hold stays open after a partial capture',
    )]
    public function anAuthorizedPaymentWhoseHoldSurvives(string $amount, string $provider): void
    {
        $this->authorizeWith(
            $amount,
            $provider,
            AuthorizationTerms::survivingPartialCapture(Money::of($amount, 'GBP')),
        );
    }

    #[Given('a card payment of :amount GBP is authorised through :provider, with room to capture :allowance GBP more')]
    public function anAuthorizedPaymentWithAnOvercaptureAllowance(
        string $amount,
        string $provider,
        string $allowance,
    ): void {
        $this->authorizeWith($amount, $provider, new AuthorizationTerms(false, Money::of($allowance, 'GBP')));
    }

    private function authorizeWith(string $amount, string $provider, AuthorizationTerms $terms): void
    {
        $this->reset();
        $this->provider = Provider::fromString($provider);
        $payment = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString('pay-1'),
                MethodFamily::AuthCapture,
                Money::of($amount, 'GBP'),
                $this->provider,
                new None(),
                new None(),
            ),
        );
        $payment->authorize(Money::of($amount, 'GBP'), $terms, $this->ref('authorization', 'auth-1'));
        $this->attempts[] = $payment;
    }

    #[Given('a renewal payment of :amount GBP through :provider that follows network reference :reference')]
    public function aRecurringPayment(string $amount, string $provider, string $reference): void
    {
        $this->reset();
        $this->provider = Provider::fromString($provider);
        $this->attempts[] = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString('pay-1'),
                MethodFamily::Recurring,
                Money::of($amount, 'GBP'),
                $this->provider,
                new None(),
                new None(),
                new Some(StoredCredential::merchantInitiated($this->ref('network_transaction', $reference))),
            ),
        );
    }

    #[Given('a renewal payment of :amount GBP through :provider with no saved card details')]
    public function aRecurringPaymentWithNoCredential(string $amount, string $provider): void
    {
        $this->reset();
        $this->provider = Provider::fromString($provider);

        try {
            $this->attempts[] = Payment::initiate(
                new InitiatePayment(
                    PaymentId::fromString('pay-1'),
                    MethodFamily::Recurring,
                    Money::of($amount, 'GBP'),
                    $this->provider,
                    new None(),
                    new None(),
                ),
            );
        } catch (DomainException $refusal) {
            $this->refusedOpening = $refusal;
        }
    }

    #[Given('a direct debit of :amount GBP is sent to :provider')]
    public function aDirectDebitSubmitted(string $amount, string $provider): void
    {
        $this->reset();
        $this->provider = Provider::fromString($provider);
        $payment = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString('pay-1'),
                MethodFamily::Mandate,
                Money::of($amount, 'GBP'),
                $this->provider,
                new None(),
                new None(),
            ),
        );
        $payment->submit($this->ref('collection', 'col-1'));
        $this->attempts[] = $payment;
    }

    #[Given('a direct debit of :amount GBP has been collected by :provider')]
    public function aConfirmedDirectDebit(string $amount, string $provider): void
    {
        $this->aDirectDebitSubmitted($amount, $provider);
        $this->latest()->confirm(
            Money::of($amount, 'GBP'),
            $this->ref('collection', 'col-1'),
            'evt-confirm',
            Instant::of(1_750_000_000),
        );
    }

    #[When('the renewal is sent to the gateway')]
    public function theRecurringChargeIsSent(): void
    {
        $payment = $this->latest();
        $provider = $this->provider ?? throw new RuntimeException('The scenario has no provider.');
        // Through the capability port, exactly as an adapter would: a provider that cannot carry
        // the stored-credential fields cannot implement this interface at all.
        $this->recurringGateway = new FakeInstantChargeGateway($provider);
        $result = $this->recurringGateway->chargeStoredCredential(
            new RecurringChargeRequest(
                new ChargeRequest(
                    $payment->amount(),
                    $this->ref('payment_method', 'pm-1'),
                    new None(),
                    new None(),
                    IdempotencyKey::fromString('recurring-1'),
                ),
                $payment->storedCredential()->expect('a recurring attempt holds its credential'),
            ),
        );

        $result->expect('The fake gateway acks by default.');
    }

    #[When('the card network gives the payment the reference :reference')]
    public function theSchemeIssuesANetworkTransaction(string $reference): void
    {
        $this->latest()->recordNetworkTransaction($this->ref('network_transaction', $reference));
    }

    #[When('the gateway asks the payer to confirm the payment with their bank')]
    public function theGatewayRequiresPayerAction(): void
    {
        $this->latest()->requireAction($this->ref('action', 'act-1'));
    }

    #[When('the gateway confirms it captured :amount GBP')]
    public function theGatewayConfirmsCapture(string $amount): void
    {
        $this->theGatewayConfirmsCaptureInNotification($amount, $this->nextNotification());
    }

    #[When('the gateway confirms it captured :amount GBP in notification :eventId')]
    public function theGatewayConfirmsCaptureInNotification(string $amount, string $eventId): void
    {
        if ($eventId === '') {
            throw new RuntimeException('A gateway event id cannot be empty.');
        }

        $this->lastCaptured = Money::of($amount, 'GBP');
        $this->latest()->capture(
            $this->lastCaptured,
            $this->ref('charge', 'ch-1'),
            $eventId,
            Instant::of(1_750_000_000),
        );
    }

    #[When('notification :eventId arrives again')]
    public function theSameCaptureWebhookIsDeliveredAgain(string $eventId): void
    {
        if ($eventId === '') {
            throw new RuntimeException('A gateway event id cannot be empty.');
        }

        $payment = $this->latest();
        $this->eventsBeforeReplay = Iter\count($payment->releaseEvents());
        $payment->capture(
            $this->lastCaptured ?? throw new RuntimeException('Nothing was captured before the repeat.'),
            $this->ref('charge', 'ch-1'),
            $eventId,
            Instant::of(1_750_000_000),
        );
        $this->eventsAfterReplay = Iter\count($payment->releaseEvents());
    }

    #[When('the card is declined with code :code')]
    public function theGatewayDeclinesTheCharge(string $code): void
    {
        if ($code === '') {
            throw new RuntimeException('A decline code cannot be empty.');
        }

        $provider = $this->provider ?? throw new RuntimeException('The scenario has no provider.');
        // The decline comes out of the Testing fake exactly as an adapter would surface it.
        $gateway = new FakeInstantChargeGateway($provider)->willDecline(
            new GatewayError($provider, $code, 'The charge was declined.', false, new None()),
        );
        $result = $gateway->charge(
            new ChargeRequest(
                $this->latest()->amount(),
                $this->ref('payment_method', 'pm-1'),
                new None(),
                new None(),
                IdempotencyKey::fromString('charge-1'),
            ),
        );
        $error = $result->expectErr('The fake gateway was configured to decline.');
        $this->latest()->fail($error, 'evt-decline');
    }

    #[When('the customer tries again and the new attempt captures :amount GBP')]
    public function aFreshAttemptCaptures(string $amount): void
    {
        $provider = $this->provider ?? throw new RuntimeException('The scenario has no provider.');
        $payment = Payment::initiate(
            new InitiatePayment(
                PaymentId::fromString('pay-' . (Iter\count($this->attempts) + 1)),
                MethodFamily::Instant,
                Money::of($amount, 'GBP'),
                $provider,
                new None(),
                new None(),
            ),
        );
        $payment->capture(
            Money::of($amount, 'GBP'),
            $this->ref('charge', 'ch-2'),
            $this->nextNotification(),
            Instant::of(1_750_000_100),
        );
        $this->attempts[] = $payment;
    }

    #[When('the authorisation is raised by :amount GBP')]
    public function theAuthorizationIsIncremented(string $amount): void
    {
        $this->latest()->incrementAuthorization(Money::of($amount, 'GBP'), $this->ref('authorization', 'auth-1'));
    }

    #[When('the remaining :amount GBP of the hold is released')]
    public function theResidualAuthorizationIsReversed(string $amount): void
    {
        $this->latest()->reverseAuthorization(Money::of($amount, 'GBP'), $this->ref('authorization', 'auth-1'));
    }

    #[When('the authorisation is cancelled')]
    public function theAuthorizationIsVoided(): void
    {
        $this->latest()->void($this->ref('authorization', 'auth-1'));
    }

    #[When('the authorisation runs out unused')]
    public function theAuthorizationWindowLapses(): void
    {
        $this->latest()->expireAuthorization(Instant::of(1_750_600_000));
    }

    #[When('the bank confirms the money was collected')]
    public function theSchemeConfirmsTheCollection(): void
    {
        $payment = $this->latest();
        $payment->confirm(
            $payment->amount(),
            $this->ref('collection', 'col-1'),
            $this->nextNotification(),
            Instant::of(1_750_000_000),
        );
    }

    #[When('the collection fails with code :code')]
    public function theSchemeReportsFailure(string $code): void
    {
        if ($code === '') {
            throw new RuntimeException('A failure code cannot be empty.');
        }

        $provider = $this->provider ?? throw new RuntimeException('The scenario has no provider.');
        $this->latest()->fail(
            new GatewayError($provider, $code, 'The collection failed.', false, new None()),
            'evt-fail',
        );
    }

    #[When("the payer's bank claims back :amount GBP")]
    #[When("the cardholder's bank raises a chargeback of :amount GBP")]
    public function anIndemnityClaimArrives(string $amount): void
    {
        $this->latest()->dispute(
            Money::of($amount, 'GBP'),
            $this->ref('chargeback', 'cb-1'),
            $this->nextNotification(),
            Instant::of(1_750_800_000),
        );
    }

    #[When('the merchant wins the dispute')]
    public function theMerchantWinsTheDispute(): void
    {
        $this->latest()->resolveDispute(DisputeOutcome::Won, $this->nextNotification());
    }

    #[When('the merchant loses the dispute')]
    public function theMerchantLosesTheDispute(): void
    {
        $this->latest()->resolveDispute(DisputeOutcome::Lost, $this->nextNotification());
    }

    #[When('a dispute fee of :amount GBP is charged')]
    public function theSchemeChargesADisputeFee(string $amount): void
    {
        $this->latest()->chargeDisputeFee(
            Money::of($amount, 'GBP'),
            $this->ref('dispute_fee', 'fee-1'),
            $this->nextNotification(),
            Instant::of(1_750_900_000),
        );
    }

    #[When('the :provider mandate :reference is attached to the payment')]
    public function aMandateReferenceIsAttached(string $reference, string $provider): void
    {
        $this->latest()->attachMandateReference(new MandateReference(
            new ExternalRef(Provider::fromString($provider), 'mandate', $reference),
        ));
    }

    #[When('the mandate is revoked')]
    public function theMandateIsRevoked(): void
    {
        $this->latest()->revokeMandate();
    }

    /**
     * The state is written in words ("requires action"); the stored value joins
     * them with underscores.
     */
    #[Then('the payment is :state')]
    #[Then('the latest attempt is :state')]
    public function thePaymentStateIs(string $state): void
    {
        $actual = $this->latest()->state()->value;
        $state = Str\replace($state, ' ', '_');

        if ($actual !== $state) {
            throw new RuntimeException("Expected payment state {$state}, got {$actual}.");
        }
    }

    #[Then('a further capture of :amount GBP is refused because the hold was released')]
    public function aFurtherCaptureIsRefused(string $amount): void
    {
        try {
            $this->latest()->capture(
                Money::of($amount, 'GBP'),
                $this->ref('charge', 'ch-2'),
                'evt-refused',
                Instant::of(1_750_000_100),
            );
        } catch (DomainException $refusal) {
            if (!Str\contains($refusal->getMessage(), 'hold was released by the first capture')) {
                throw new RuntimeException("The refusal named the wrong reason: {$refusal->getMessage()}");
            }

            return;
        }

        throw new RuntimeException('A second draw on a released hold should have been refused.');
    }

    #[Then('the captured total is :amount GBP')]
    public function theCapturedTotalIs(string $amount): void
    {
        $total = $this->latest()->capturedTotal();

        if (!$total->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected captured total GBP {$amount}, got {$total}.");
        }
    }

    #[Then('the settled total is still :amount GBP')]
    public function theSettledTotalIsStill(string $amount): void
    {
        // A chargeback reverses money in the ledger; it does not un-happen the capture.
        $this->theCapturedTotalIs($amount);
    }

    #[Then('nothing more was recorded the second time')]
    public function noAdditionalEventsFromReplay(): void
    {
        if ($this->eventsAfterReplay !== 0) {
            throw new RuntimeException("The webhook replay recorded {$this->eventsAfterReplay} extra events.");
        }

        if ($this->eventsBeforeReplay === 0) {
            throw new RuntimeException('The first delivery should have recorded events.');
        }
    }

    #[Then('the failure is recorded with the code :code')]
    public function theRecordedFailureCarriesTheCode(string $code): void
    {
        $failure = $this->latest()->failure()->expect('A failed payment carries its gateway error.');

        if ($failure->code !== $code) {
            throw new RuntimeException("Expected failure code {$code}, got {$failure->code}.");
        }
    }

    #[Then('there have been :count separate payment attempts')]
    public function thereAreDistinctAttempts(string $count): void
    {
        $ids = [];

        foreach ($this->attempts as $attempt) {
            $ids[$attempt->aggregateRootId()->toString()] = true;
        }

        if (Iter\count($ids) !== (int) $count) {
            throw new RuntimeException("Expected {$count} distinct attempts, got " . Iter\count($ids) . '.');
        }
    }

    /**
     * The transaction type is written in words ("dispute fee"); its stored name
     * joins them with underscores.
     */
    #[Then('this produces a :type of :amount GBP, traced back to the payment')]
    public function anEventYieldsATransaction(string $type, string $amount): void
    {
        $payment = $this->latest();
        $paymentId = PaymentId::fromString($payment->aggregateRootId()->toString());
        $transactionId = TransactionId::fromString('txn-1');
        $money = Money::of($amount, 'GBP');
        $source = null;

        foreach ($payment->releaseEvents() as $event) {
            $source = match (true) {
                $event instanceof PaymentCaptured => PaymentTransactionFactory::fromCaptured(
                    $event,
                    $transactionId,
                    $paymentId,
                ),
                $event instanceof PaymentConfirmed => PaymentTransactionFactory::fromConfirmed(
                    $event,
                    $transactionId,
                    $paymentId,
                ),
                $event instanceof PaymentDisputed => PaymentTransactionFactory::fromDisputed(
                    $event,
                    $transactionId,
                    $paymentId,
                ),
                $event instanceof PaymentDisputeFeeCharged => PaymentTransactionFactory::fromDisputeFeeCharged(
                    $event,
                    $transactionId,
                    $paymentId,
                ),
                default => $source,
            };
        }

        $transaction = $source ?? throw new RuntimeException('No transaction-producing event was recorded.');
        $expectedType = TransactionTypeNames::default()->named(Str\replace($type, ' ', '_'));

        if ($transaction->type->wireName() !== $expectedType->wireName()) {
            throw new RuntimeException("Expected a {$type} transaction, got {$transaction->type->wireName()}.");
        }

        if (!$transaction->money->isEqualTo($money)) {
            throw new RuntimeException("Expected GBP {$amount}, got {$transaction->money}.");
        }

        if ($transaction->provenance->reference !== $paymentId->value) {
            throw new RuntimeException('The transaction must be traced back to the payment.');
        }

        $this->transaction = $transaction;
    }

    #[Then('no money was taken, so nothing is recorded')]
    public function noTransactionCanBeProduced(): void
    {
        foreach ($this->latest()->releaseEvents() as $event) {
            if ($event instanceof PaymentCaptured || $event instanceof PaymentConfirmed) {
                throw new RuntimeException('A failed attempt must not record capture/confirmation events.');
            }
        }
    }

    #[Then('posting the charge debits :amount GBP to :debit and credits it to :credit')]
    #[Then('posting the dispute fee debits :amount GBP to :debit and credits it to :credit')]
    public function recordingItInTheLedger(string $amount, string $debit, string $credit): void
    {
        $transaction = $this->transaction ?? throw new RuntimeException('The scenario produced no transaction.');
        $messages = new InMemoryMessageRepository();

        /** @var EventSourcedAggregateRootRepository<Ledger> $repository */
        $repository = new EventSourcedAggregateRootRepository(Ledger::class, $messages);
        $ledgerId = LedgerId::fromString('ledger-pay');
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

    #[Then('the gateway was told the charge was started by the :initiator and follows :reference')]
    public function theGatewayWasToldTheChargeIs(string $initiator, string $reference): void
    {
        $gateway = $this->recurringGateway ?? throw new RuntimeException('No recurring charge was sent.');
        $requests = $gateway->recurringCharges();

        if (Iter\count($requests) !== 1) {
            throw new RuntimeException('Expected exactly one recurring charge to have been sent.');
        }

        $credential = $requests[0]->storedCredential;

        if ($credential->initiator->value !== $initiator) {
            throw new RuntimeException(
                "Expected a {$initiator}-initiated charge, got {$credential->initiator->value}.",
            );
        }

        $chained = $credential->initialNetworkTransaction->expect('an MIT names its initial transaction');

        if ($chained->id !== $reference) {
            throw new RuntimeException("Expected the charge to chain to {$reference}, got {$chained->id}.");
        }
    }

    #[Then('starting it is refused because a renewal needs saved card details')]
    public function openingIsRefused(): void
    {
        $refusal = $this->refusedOpening ?? throw new RuntimeException('Opening the attempt was not refused.');

        if (!Str\contains($refusal->getMessage(), 'must carry a stored credential')) {
            throw new RuntimeException("The refusal named the wrong reason: {$refusal->getMessage()}");
        }
    }

    #[Then('the payment keeps network reference :reference')]
    public function thePaymentHoldsNetworkTransaction(string $reference): void
    {
        $held = $this->latest()->networkTransaction()->expect('The payment should hold a network transaction.');

        if ($held->id !== $reference) {
            throw new RuntimeException("Expected network transaction {$reference}, got {$held->id}.");
        }
    }

    #[Then('the payment is linked to mandate :reference')]
    public function thePaymentHoldsMandateReference(string $reference): void
    {
        $mandate = $this->latest()->mandate()->expect('The payment should hold a mandate.');

        if ($mandate->ref->id !== $reference) {
            throw new RuntimeException("Expected mandate {$reference}, got {$mandate->ref->id}.");
        }
    }

    #[Then('the payment is linked to no mandate')]
    public function thePaymentHoldsNoMandateReference(): void
    {
        if ($this->latest()->mandate()->isSome()) {
            throw new RuntimeException('The mandate should have been revoked.');
        }
    }

    private function latest(): Payment
    {
        $latest = end($this->attempts);

        return $latest instanceof Payment
            ? $latest
            : throw new RuntimeException('The scenario has no payment attempt.');
    }

    private function ref(string $type, string $id): ExternalRef
    {
        $provider = $this->provider ?? throw new RuntimeException('The scenario has no provider.');

        return new ExternalRef($provider, $type, $id);
    }

    /**
     * @return non-empty-string
     */
    private function nextNotification(): string
    {
        $this->notifications++;

        return 'evt-' . $this->notifications;
    }

    private function reset(): void
    {
        $this->notifications = 0;
        $this->lastCaptured = null;
        $this->attempts = [];
        $this->transaction = null;
        $this->eventsBeforeReplay = 0;
        $this->eventsAfterReplay = 0;
        $this->provider = null;
        $this->recurringGateway = null;
        $this->refusedOpening = null;
    }
}
