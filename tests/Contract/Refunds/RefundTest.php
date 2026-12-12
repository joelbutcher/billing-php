<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund as RefundTransaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejectionReason;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\None as NoneOption;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class RefundTest extends TestCase
{
    /**
     * A refund is only ever brought into being by `request()`, so every scenario
     * starts from the `RefundRequested` fact rather than an empty stream.
     *
     * @return AggregateScenario<Refund>
     */
    private static function scenario(string $id = 'refund-1'): AggregateScenario
    {
        return AggregateScenario::for(Refund::class, RefundId::fromString($id));
    }

    private static function charge(string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private static function linkage(): RefundedCharge
    {
        return RefundedCharge::of(
            PaymentId::fromString('pay-1'),
            TransactionId::fromString('txn-ch-1'),
            self::charge(),
        );
    }

    private static function ack(): GatewayAck
    {
        return new GatewayAck(new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'), Instant::of(1_000));
    }

    private static function providerRef(string $id = 're_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'refund', $id);
    }

    private static function error(): GatewayError
    {
        return new GatewayError(Provider::fromString('stripe'), 'refund_failed', 'Refund failed.', false, None());
    }

    // --- Prior facts, for replay -------------------------------------------

    private static function requested(string $amount = '42.00', ?RefundRoute $route = null): RefundRequested
    {
        return new RefundRequested(
            self::linkage(),
            Money::of($amount, 'GBP'),
            RefundReason::CustomerRequest,
            $route ?? RefundRoute::toGateway(),
        );
    }

    private static function requestedToBalance(string $amount = '42.00'): RefundRequested
    {
        return self::requested($amount, RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')));
    }

    private static function submitted(): RefundSubmittedToGateway
    {
        return new RefundSubmittedToGateway(self::ack()->ref, self::ack()->acknowledgedAt);
    }

    private static function succeeded(): RefundSucceeded
    {
        return new RefundSucceeded(TransactionId::fromString('txn-1'), Instant::of(2_000));
    }

    private static function failed(): RefundFailed
    {
        return new RefundFailed(self::error(), Instant::of(2_000));
    }

    /**
     * @param Option<LineId>|null $line
     *
     * @return Result<Refund, \JoelButcher\Billing\Contracts\Refunds\RefundRejection>
     */
    private static function request(
        string $amount = '42.00',
        string $captured = '42.00',
        string $alreadyRefunded = '0.00',
        ?RefundRoute $route = null,
        ?Option $line = null,
    ): Result {
        return Refund::request(
            new RequestRefund(
                RefundId::fromString('refund-1'),
                self::linkage(),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of($captured, 'GBP'), Money::of($alreadyRefunded, 'GBP')),
                $route ?? RefundRoute::toGateway(),
                $line ?? new NoneOption(),
            ),
        );
    }

    // --- Requesting ---------------------------------------------------------
    //
    // `request()` is a creating command that answers with a Result, so these stay in
    // the direct style: there is no prior stream to replay and no root to hand to an
    // interaction until the request has been accepted.

    #[Test]
    public function requestingARefundOpensItInTheRequestedState(): void
    {
        $result = self::request();

        self::assertTrue($result->isOk());
        $refund = $result->expect('the refund request is valid');
        self::assertSame(RefundState::Requested, $refund->state());
        self::assertTrue($refund->aggregateRootId()->equals(RefundId::fromString('refund-1')));
        self::assertTrue($refund->producedTransaction()->isNone());
    }

    #[Test]
    public function aRefundExceedingTheRefundableRemainingIsRejectedAsAnExpectedFailure(): void
    {
        // Captured 100, already refunded 80 -> only 20 remains; a 30 refund is rejected.
        $result = self::request(amount: '30.00', captured: '100.00', alreadyRefunded: '80.00');

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::ExceedsRefundable, $result->unwrapErr()->reason);
    }

    #[Test]
    public function aRefundExactlyExhaustingTheRemainingIsAccepted(): void
    {
        $result = self::request(amount: '20.00', captured: '100.00', alreadyRefunded: '80.00');

        self::assertTrue($result->isOk());
        self::assertSame(RefundState::Requested, $result->expect('the refund request is valid')->state());
    }

    #[Test]
    public function aZeroRefundIsRejected(): void
    {
        $result = self::request(amount: '0.00');

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::ExceedsRefundable, $result->unwrapErr()->reason);
    }

    #[Test]
    public function aNegativeRefundIsRejected(): void
    {
        $result = self::request(amount: '-1.00');

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::ExceedsRefundable, $result->unwrapErr()->reason);
    }

    #[Test]
    public function aRefundToCustomerBalanceIsBoundByTheSameCumulativeCap(): void
    {
        // Crediting the balance directly would never consult the charge's refundable
        // remaining, so a balance refund must pass the same cap as a gateway one.
        $result = self::request(
            amount: '30.00',
            captured: '100.00',
            alreadyRefunded: '80.00',
            route: RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::ExceedsRefundable, $result->unwrapErr()->reason);
    }

    #[Test]
    public function aRefundToCustomerBalanceIsOpenedAndRecordsTheBalanceItWillSettleOnto(): void
    {
        $result = self::request(route: RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')));

        self::assertTrue($result->isOk());
        $refund = $result->expect('the refund request is valid');
        self::assertSame(RefundState::Requested, $refund->state());

        $released = $refund->releaseEvents();
        self::assertCount(1, $released);
        $requested = $released[0];
        self::assertInstanceOf(RefundRequested::class, $requested);
        self::assertSame(RefundDestination::CustomerBalance, $requested->route->destination);
        self::assertTrue(
            $requested
                ->route
                ->customerBalance
                ->isSomeAnd(static fn(CustomerBalanceId $id): bool => $id->equals(CustomerBalanceId::fromString(
                    'cust-1',
                ))),
        );
    }

    #[Test]
    public function aSingleItemReturnRecordsTheLineItReverses(): void
    {
        // The line has to survive onto the recorded fact, because that fact is what
        // bounds the reversal of that line's allocation later.
        $result = self::request(amount: '30.00', captured: '100.00', line: Some(LineId::fromString('line-2')));

        $released = $result->expect('the refund request is valid')->releaseEvents();
        self::assertCount(1, $released);
        $requested = $released[0];
        self::assertInstanceOf(RefundRequested::class, $requested);
        self::assertTrue($requested->line->isSomeAnd(static fn(LineId $line): bool => $line->equals(LineId::fromString(
            'line-2',
        ))));
    }

    // --- The lifecycle ------------------------------------------------------

    #[Test]
    public function submittingARefundRecordsTheGatewayReferenceAndProducesNoTransactionYet(): void
    {
        self::scenario()
            ->given(self::requested())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(self::ack()))
            ->then(self::submitted())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::SubmittedToGateway, $refund->state());
                // Acknowledgement is not settlement — no transaction until the gateway confirms.
                self::assertTrue($refund->producedTransaction()->isNone());
            });
    }

    #[Test]
    public function aFullRefundThatTheGatewayConfirmsSucceedsAndProducesItsTransaction(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Succeeded, $refund->state());

                $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
                self::assertInstanceOf(Transaction::class, $transaction);
                self::assertInstanceOf(RefundTransaction::class, $transaction->type);
                self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
                self::assertTrue($transaction->externalRef->equals(self::charge()));
                self::assertSame(ProvenanceType::Refund, $transaction->provenance->type);
                self::assertSame('refund-1', $transaction->provenance->reference);
                self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-1')));
                self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(2_000)));
            });
    }

    #[Test]
    public function aPartialRefundSucceedsForItsOwnAmountLeavingTheChargeUntouched(): void
    {
        self::scenario()
            ->given(self::requested('30.00'), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded())
            ->andState(static function (Refund $refund): void {
                $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
                self::assertTrue($transaction->money->isEqualTo(Money::of('30.00', 'GBP')));
                self::assertTrue($transaction->externalRef->equals(self::charge()));
            });
    }

    #[Test]
    public function aRefundTheGatewayRejectsFailsAndProducesNoTransaction(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->fail(self::error(), Instant::of(2_000)))
            ->then(self::failed())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Failed, $refund->state());
                self::assertTrue($refund->producedTransaction()->isNone());
            });
    }

    #[Test]
    public function aRefundDeclinedSynchronouslyFailsWithoutSubmission(): void
    {
        self::scenario()
            ->given(self::requested())
            ->when(static fn(Refund $refund) => $refund->fail(self::error(), Instant::of(2_000)))
            ->then(self::failed())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Failed, $refund->state());
                self::assertTrue($refund->producedTransaction()->isNone());
            });
    }

    #[Test]
    public function aRefundCannotSucceedBeforeItIsSubmitted(): void
    {
        self::scenario()
            ->given(self::requested())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Requested, $refund->state()));
    }

    #[Test]
    public function aSucceededRefundIsTerminalAndCannotFail(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->when(static fn(Refund $refund) => $refund->fail(self::error(), Instant::of(3_000)))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Succeeded, $refund->state()));
    }

    #[Test]
    public function aFailedRefundIsTerminalAndCannotSucceed(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::failed())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(3_000),
            ))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Failed, $refund->state()));
    }

    #[Test]
    public function aRefundCannotBeSubmittedTwiceUnderDifferentReferences(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(
                new GatewayAck(self::providerRef('re_2'), Instant::of(3_000)),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot submit to the gateway')
            ->andState(static fn(Refund $refund) => self::assertSame(
                RefundState::SubmittedToGateway,
                $refund->state(),
            ));
    }

    #[Test]
    public function aBalanceRefundSettlesWithoutAGatewayAndYieldsARefundToBalanceTransaction(): void
    {
        self::scenario()
            ->given(self::requestedToBalance())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Succeeded, $refund->state());

                $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
                // The contra side is the customer-balance liability, not gateway clearing:
                // no money left the bank.
                self::assertInstanceOf(RefundToBalance::class, $transaction->type);
                self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
                self::assertTrue($transaction->externalRef->equals(self::charge()));
                self::assertSame('refund-1', $transaction->provenance->reference);
            });
    }

    #[Test]
    public function aBalanceRefundCannotBeSubmittedToAGateway(): void
    {
        // There is no provider on this route, so an acknowledgement could only ever
        // be fabricated — and a fabricated one would let the refund succeed twice.
        self::scenario()
            ->given(self::requestedToBalance())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(self::ack()))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Requested, $refund->state()));
    }

    #[Test]
    public function aBalanceRefundCannotFail(): void
    {
        // A balance refund instructs no provider, so there is no decline to
        // receive — see RefundLifecycle::allowedFrom(). Reaching Failed here would
        // mean fabricating a GatewayError, and the Provider it requires, for a
        // route that has none.
        self::scenario()
            ->given(self::requestedToBalance())
            ->when(static fn(Refund $refund) => $refund->fail(self::error(), Instant::of(2_000)))
            ->thenFailsWith(DomainException::class, 'mark failed a refund to customer_balance')
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Requested, $refund->state()));
    }

    #[Test]
    public function aSettledBalanceRefundIsTerminal(): void
    {
        self::scenario()
            ->given(self::requestedToBalance(), self::succeeded())
            ->when(static fn(Refund $refund) => $refund->fail(self::error(), Instant::of(3_000)))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Succeeded, $refund->state()));
    }

    // --- Persistence --------------------------------------------------------

    #[Test]
    public function itReconstitutesItsFullStateFromTheEventStream(): void
    {
        $id = RefundId::fromString('refund-42');

        /** @var EventSourcedAggregateRootRepository<Refund> $repository */
        $repository = new EventSourcedAggregateRootRepository(Refund::class, new InMemoryMessageRepository());

        $refund = Refund::request(
            new RequestRefund(
                $id,
                self::linkage(),
                Money::of('42.00', 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of('42.00', 'GBP'), Money::of('0.00', 'GBP')),
                RefundRoute::toGateway(),
            ),
        )->expect('the refund request is valid');
        $refund->submitToGateway(self::ack());
        $refund->succeed(TransactionId::fromString('txn-7'), Instant::of(2_000));
        $repository->persist($refund);

        $retrieved = $repository->retrieve($id);

        self::assertSame(RefundState::Succeeded, $retrieved->state());
        self::assertSame(3, $retrieved->aggregateRootVersion());

        $transaction = $retrieved->producedTransaction()->expect('a succeeded refund produces a transaction');
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-7')));
        self::assertSame('refund-42', $transaction->provenance->reference);
    }

    #[Test]
    public function aSuccessReportedBeforeTheAcknowledgementRecordsBothFacts(): void
    {
        self::scenario()
            ->given(self::requested())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(
                new RefundSubmittedToGateway(self::providerRef(), Instant::of(2_000)),
                new RefundSucceeded(TransactionId::fromString('txn-1'), Instant::of(2_000)),
            )
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Succeeded, $refund->state());
                self::assertTrue($refund->producedTransaction()->isSome());
            });
    }

    #[Test]
    public function aSuccessAfterTheAcknowledgementRecordsOnlyTheSuccess(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded());
    }

    #[Test]
    public function aSuccessNamingADifferentReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef('re_2'),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class, 'names provider refund');
    }

    #[Test]
    public function aReferenceDifferingOnlyInTypeIsRefusedNamingBothInFull(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                new ExternalRef(Provider::fromString('stripe'), 'payout', 're_1'),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(
                DomainException::class,
                "The provider's report names provider refund stripe/payout/re_1, but this refund was acknowledged "
                . 'as stripe/refund/re_1.',
            );
    }

    #[Test]
    public function aRedeliveredSuccessRecordsNothing(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-2'),
                Instant::of(3_000),
            ))
            ->thenNothingHappened()
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Succeeded, $refund->state()));
    }

    #[Test]
    public function aRedeliveredSuccessNamingAnotherReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef('re_2'),
                TransactionId::fromString('txn-2'),
                Instant::of(3_000),
            ))
            ->thenFailsWith(DomainException::class, 'names provider refund');
    }

    #[Test]
    public function aLateAcknowledgementOfTheSameReferenceRecordsNothing(): void
    {
        self::scenario()
            ->given(
                self::requested(),
                new RefundSubmittedToGateway(self::providerRef(), Instant::of(2_000)),
                self::succeeded(),
            )
            ->when(static fn(Refund $refund) => $refund->submitToGateway(self::ack()))
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredAcknowledgementRecordsNothing(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(self::ack()))
            ->thenNothingHappened();
    }

    #[Test]
    public function aLateAcknowledgementOfAnotherReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(
                new GatewayAck(self::providerRef('re_2'), Instant::of(3_000)),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot submit to the gateway');
    }

    #[Test]
    public function aBalanceRefundCannotBeSucceededFromAGateway(): void
    {
        self::scenario()
            ->given(self::requestedToBalance())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class, 'has no provider');
    }

    #[Test]
    public function anAcknowledgementAfterASynchronousFailureIsStillRefused(): void
    {
        self::scenario()
            ->given(self::requested(), self::failed())
            ->when(static fn(Refund $refund) => $refund->submitToGateway(self::ack()))
            ->thenFailsWith(DomainException::class, 'Cannot submit to the gateway');
    }

    #[Test]
    public function aFailedRefundCannotBeSucceededFromAGateway(): void
    {
        self::scenario()
            ->given(self::requested(), self::failed())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot mark succeeded');
    }

    // --- Stated tax -----------------------------------------------------------

    private static function line(): LineId
    {
        return LineId::fromString('line-1');
    }

    /** A line charged 100.00 net with 20.00 of VAT, none of it credited yet. */
    private static function position(): CreditableLine
    {
        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), self::line(), Instant::of(500)),
            Money::of('100.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            [new CreditableTax('VAT', Money::of('20.00', 'GBP'), Money::of('0.00', 'GBP'))],
        );
    }

    /** @return list<TaxTotal> */
    private static function vat(string $amount): array
    {
        return [new TaxTotal('VAT', Money::of($amount, 'GBP'))];
    }

    /**
     * @param list<TaxTotal> $taxes
     *
     * @return Result<Refund, \JoelButcher\Billing\Contracts\Refunds\RefundRejection>
     */
    private static function requestTaxed(string $amount, array $taxes, string $captured = '120.00'): Result
    {
        return Refund::request(
            new RequestRefund(
                RefundId::fromString('refund-1'),
                self::linkage(),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of($captured, 'GBP'), Money::of('0.00', 'GBP')),
                RefundRoute::toGateway(),
                Some(self::line()),
                $taxes,
                Some(self::position()),
            ),
        );
    }

    private static function requestedWithTax(?RefundRoute $route = null): RefundRequested
    {
        return new RefundRequested(
            self::linkage(),
            Money::of('12.00', 'GBP'),
            RefundReason::CustomerRequest,
            $route ?? RefundRoute::toGateway(),
            Some(self::line()),
            self::vat('2.00'),
        );
    }

    private static function assertCarriesTheStatedTax(Refund $refund): void
    {
        $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');

        self::assertEquals(self::vat('2.00'), $transaction->taxes);
        self::assertTrue($transaction->netOfTax()->isEqualTo(Money::of('10.00', 'GBP')));
    }

    #[Test]
    public function aRefundThatStatesItsTaxRecordsIt(): void
    {
        $refund = self::requestTaxed('12.00', self::vat('2.00'))->expect('the tax fits the line');

        self::assertEquals([self::requestedWithTax()], $refund->releaseEvents());
    }

    #[Test]
    public function aRefundStatingTaxTheLineCannotRelieveIsRejectedAndRecordsNothing(): void
    {
        $result = self::requestTaxed('30.00', self::vat('25.00'));

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::TaxExceedsRelievable, $result->unwrapErr()->reason);
        self::assertSame(
            'Cannot credit 25.00 GBP of tax under VAT against line line-1: that is more than the 20.00 GBP still '
            . 'creditable under it.',
            $result->unwrapErr()->message,
        );
    }

    #[Test]
    public function theCumulativeCapIsCheckedBeforeTheTax(): void
    {
        $result = self::requestTaxed('30.00', self::vat('25.00'), captured: '20.00');

        self::assertTrue($result->isErr());
        self::assertSame(RefundRejectionReason::ExceedsRefundable, $result->unwrapErr()->reason);
    }

    #[Test]
    public function aRefundSucceededByYourOwnCodeCarriesItsTaxIntoTheTransaction(): void
    {
        self::scenario()
            ->given(self::requestedWithTax(), self::submitted())
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded())
            ->andState(self::assertCarriesTheStatedTax(...));
    }

    #[Test]
    public function aRefundSucceededByTheProviderCarriesItsTaxIntoTheTransaction(): void
    {
        self::scenario()
            ->given(self::requestedWithTax())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::providerRef(),
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(new RefundSubmittedToGateway(self::providerRef(), Instant::of(2_000)), self::succeeded())
            ->andState(self::assertCarriesTheStatedTax(...));
    }

    #[Test]
    public function aRefundToBalanceCarriesItsTaxIntoTheTransaction(): void
    {
        self::scenario()
            ->given(self::requestedWithTax(RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1'))))
            ->when(static fn(Refund $refund) => $refund->succeed(
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->then(self::succeeded())
            ->andState(static function (Refund $refund): void {
                self::assertCarriesTheStatedTax($refund);
                self::assertInstanceOf(
                    RefundToBalance::class,
                    $refund->producedTransaction()->expect('a transaction')->type,
                );
            });
    }

    // --- Reversal after success -----------------------------------------------

    private static function reversed(): RefundReversed
    {
        return new RefundReversed(TransactionId::fromString('txn-rev'), self::error(), Instant::of(4_000));
    }

    private static function reverse(Refund $refund): void
    {
        $refund->reverse(self::error(), TransactionId::fromString('txn-rev'), Instant::of(4_000));
    }

    #[Test]
    public function aSucceededGatewayRefundTheProviderFailsIsReversed(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->when(static fn(Refund $refund) => self::reverse($refund))
            ->then(self::reversed())
            ->andState(static function (Refund $refund): void {
                self::assertSame(RefundState::Reversed, $refund->state());

                $original = $refund->producedTransaction()->expect('a reversed refund still produced its refund');
                self::assertInstanceOf(RefundTransaction::class, $original->type);
                self::assertTrue($original->id->equals(TransactionId::fromString('txn-1')));

                $reversal = $refund->reversalTransaction()->expect('a reversed refund produces its reversal');
                self::assertInstanceOf(RefundReversal::class, $reversal->type);
                self::assertTrue($reversal->id->equals(TransactionId::fromString('txn-rev')));
                self::assertTrue($reversal->money->isEqualTo(Money::of('42.00', 'GBP')));
                self::assertTrue($reversal->externalRef->equals(self::charge()));
                self::assertSame('refund-1', $reversal->provenance->reference);
                self::assertTrue($reversal->occurredAt->isEqualTo(Instant::of(4_000)));
            });
    }

    #[Test]
    public function aReversalRaisesTheTaxTheRefundRelieved(): void
    {
        self::scenario()
            ->given(self::requestedWithTax(), self::submitted(), self::succeeded(), self::reversed())
            ->thenState(static function (Refund $refund): void {
                $reversal = $refund->reversalTransaction()->expect('a reversed refund produces its reversal');

                self::assertEquals(self::vat('2.00'), $reversal->taxes);
            });
    }

    #[Test]
    public function aRefundThatWasNotReversedProducesNoReversal(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded())
            ->thenState(static fn(Refund $refund) => self::assertTrue($refund->reversalTransaction()->isNone()));
    }

    /**
     * @return iterable<non-empty-string, array{list<object>, non-empty-string}>
     */
    public static function unreversibleRefunds(): iterable
    {
        yield 'requested' => [[self::requested()], 'Cannot reverse a refund to gateway in the requested state'];
        yield 'submitted' => [
            [self::requested(), self::submitted()],
            'Cannot reverse a refund to gateway in the submitted_to_gateway state',
        ];
        yield 'failed' => [
            [self::requested(), self::failed()],
            'Cannot reverse a refund to gateway in the failed state',
        ];
        yield 'reversed' => [
            [self::requested(), self::submitted(), self::succeeded(), self::reversed()],
            'Cannot reverse a refund to gateway in the reversed state',
        ];
        yield 'to the balance' => [
            [self::requestedToBalance(), self::succeeded()],
            'Cannot reverse a refund to customer_balance in the succeeded state',
        ];
    }

    /**
     * @param list<object> $history
     */
    #[Test]
    #[DataProvider('unreversibleRefunds')]
    public function onlyASucceededGatewayRefundCanBeReversed(array $history, string $refusal): void
    {
        self::scenario()
            ->given(...$history)
            ->when(static fn(Refund $refund) => self::reverse($refund))
            ->thenFailsWith(DomainException::class, $refusal);
    }

    #[Test]
    public function aRepeatedSuccessReportAfterTheReversalChangesNothing(): void
    {
        self::scenario()
            ->given(self::requested(), self::submitted(), self::succeeded(), self::reversed())
            ->when(static fn(Refund $refund) => $refund->succeedFromGateway(
                self::ack()->ref,
                TransactionId::fromString('txn-1'),
                Instant::of(2_000),
            ))
            ->thenNothingHappened()
            ->andState(static fn(Refund $refund) => self::assertSame(RefundState::Reversed, $refund->state()));
    }
}
