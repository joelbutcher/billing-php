<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\AttachMandateReference;
use JoelButcher\Billing\Core\Payments\Command\AuthorizePayment;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\ChargeDisputeFee;
use JoelButcher\Billing\Core\Payments\Command\ConfirmCollection;
use JoelButcher\Billing\Core\Payments\Command\DisputePayment;
use JoelButcher\Billing\Core\Payments\Command\ExpireAuthorization;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\IncrementAuthorization;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Core\Payments\Command\RecordNetworkTransaction;
use JoelButcher\Billing\Core\Payments\Command\RequestCapture;
use JoelButcher\Billing\Core\Payments\Command\RequireAction;
use JoelButcher\Billing\Core\Payments\Command\ResolveDispute;
use JoelButcher\Billing\Core\Payments\Command\ReverseAuthorization;
use JoelButcher\Billing\Core\Payments\Command\RevokeMandate;
use JoelButcher\Billing\Core\Payments\Command\SubmitCollection;
use JoelButcher\Billing\Core\Payments\Command\VoidAuthorization;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(InitiatePayment::class)]
#[CoversClass(RecordNetworkTransaction::class)]
#[CoversClass(RequireAction::class)]
#[CoversClass(AuthorizePayment::class)]
#[CoversClass(RequestCapture::class)]
#[CoversClass(CapturePayment::class)]
#[CoversClass(SubmitCollection::class)]
#[CoversClass(ConfirmCollection::class)]
#[CoversClass(FailPayment::class)]
#[CoversClass(VoidAuthorization::class)]
#[CoversClass(ExpireAuthorization::class)]
#[CoversClass(ChargeDisputeFee::class)]
#[CoversClass(DisputePayment::class)]
#[CoversClass(IncrementAuthorization::class)]
#[CoversClass(ReverseAuthorization::class)]
#[CoversClass(ResolveDispute::class)]
#[CoversClass(AttachMandateReference::class)]
#[CoversClass(RevokeMandate::class)]
final class PaymentsCommandsTest extends TestCase
{
    private function ref(string $type = 'charge', string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    #[Test]
    public function initiatePaymentCarriesItsFields(): void
    {
        $command = new InitiatePayment(
            PaymentId::fromString('pay-1'),
            MethodFamily::Instant,
            Money::of('42.00', 'GBP'),
            Provider::fromString('stripe'),
            Some(OrderId::fromString('order-1')),
            Some(new PaymentMethodToken($this->ref('payment_method', 'pm-1'))),
        );

        self::assertTrue($command->paymentId->equals(PaymentId::fromString('pay-1')));
        self::assertSame(MethodFamily::Instant, $command->family);
        self::assertTrue($command->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($command->provider->equals(Provider::fromString('stripe')));
        self::assertTrue($command->orderId->isSomeAnd(static fn(OrderId $id): bool => $id->equals(OrderId::fromString(
            'order-1',
        ))));
        self::assertTrue($command->paymentMethod->isSomeAnd(fn(PaymentMethodToken $t): bool => $t->ref->equals($this->ref(
            'payment_method',
            'pm-1',
        ))));
    }

    #[Test]
    public function initiatePaymentSupportsAStandaloneAttempt(): void
    {
        $command = new InitiatePayment(
            PaymentId::fromString('pay-2'),
            MethodFamily::Mandate,
            Money::of('9.99', 'GBP'),
            Provider::fromString('gocardless'),
            None(),
            None(),
        );

        self::assertTrue($command->orderId->isNone());
        self::assertTrue($command->paymentMethod->isNone());
        self::assertTrue($command->storedCredential->isNone());
    }

    #[Test]
    public function initiatePaymentCarriesAStoredCredentialForARecurringAttempt(): void
    {
        $command = new InitiatePayment(
            PaymentId::fromString('pay-3'),
            MethodFamily::Recurring,
            Money::of('12.00', 'GBP'),
            Provider::fromString('stripe'),
            None(),
            None(),
            Some(StoredCredential::merchantInitiated($this->ref('network_transaction', 'ntid_1'))),
        );

        self::assertTrue($command->storedCredential->isSome());
    }

    #[Test]
    public function recordNetworkTransactionCarriesTheReferenceTheSchemeIssued(): void
    {
        $command = new RecordNetworkTransaction($this->ref('network_transaction', 'ntid_1'));

        self::assertTrue($command->networkTransaction->equals($this->ref('network_transaction', 'ntid_1')));
    }

    #[Test]
    public function referenceBearingCommandsCarryTheirReferences(): void
    {
        self::assertTrue(new RequireAction($this->ref('redirect', '3ds'))->reference->equals($this->ref(
            'redirect',
            '3ds',
        )));
        self::assertTrue(new SubmitCollection($this->ref('collection', 'co'))->reference->equals($this->ref(
            'collection',
            'co',
        )));
        self::assertTrue(new VoidAuthorization($this->ref('authorization', 'auth'))->authorization->equals($this->ref(
            'authorization',
            'auth',
        )));
    }

    #[Test]
    public function authorizeCarriesItsAmountAndAuthorizationRef(): void
    {
        $command = new AuthorizePayment(
            Money::of('100.00', 'GBP'),
            AuthorizationTerms::survivingPartialCapture(Money::of('100.00', 'GBP')),
            $this->ref('authorization', 'auth'),
        );

        self::assertTrue($command->authorizedAmount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($command->authorization->equals($this->ref('authorization', 'auth')));
        self::assertTrue($command->terms->holdSurvivesPartialCapture);

        $increment = new IncrementAuthorization(Money::of('50.00', 'GBP'), $this->ref('authorization', 'auth'));
        self::assertTrue($increment->additionalAmount->isEqualTo(Money::of('50.00', 'GBP')));
        self::assertTrue($increment->authorization->equals($this->ref('authorization', 'auth')));

        $reversal = new ReverseAuthorization(Money::of('40.00', 'GBP'), $this->ref('authorization', 'auth'));
        self::assertTrue($reversal->amount->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertTrue($reversal->authorization->equals($this->ref('authorization', 'auth')));
    }

    #[Test]
    public function requestCaptureCarriesItsAmount(): void
    {
        self::assertTrue(new RequestCapture(Money::of('60.00', 'GBP'))->amount->isEqualTo(Money::of('60.00', 'GBP')));
    }

    #[Test]
    public function moneyAndEventBearingSettlementCommandsCarryTheirFields(): void
    {
        $capture = new CapturePayment(Money::of('42.00', 'GBP'), $this->ref(), 'evt-1', Instant::of(10));
        self::assertTrue($capture->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($capture->reference->equals($this->ref()));
        self::assertSame('evt-1', $capture->gatewayEventId);
        self::assertTrue($capture->occurredAt->isEqualTo(Instant::of(10)));

        $confirm = new ConfirmCollection(
            Money::of('42.00', 'GBP'),
            $this->ref('collection', 'co'),
            'evt-2',
            Instant::of(20),
        );
        self::assertSame('evt-2', $confirm->gatewayEventId);
        self::assertTrue($confirm->occurredAt->isEqualTo(Instant::of(20)));

        $dispute = new DisputePayment(
            Money::of('42.00', 'GBP'),
            $this->ref('indemnity', 'ic'),
            'evt-3',
            Instant::of(30),
        );
        self::assertSame('evt-3', $dispute->gatewayEventId);
        self::assertTrue($dispute->reference->equals($this->ref('indemnity', 'ic')));

        $fee = new ChargeDisputeFee(
            Money::of('15.00', 'GBP'),
            $this->ref('dispute_fee', 'fee'),
            'evt-6',
            Instant::of(40),
        );
        self::assertTrue($fee->fee->isEqualTo(Money::of('15.00', 'GBP')));
        self::assertSame('evt-6', $fee->gatewayEventId);
        self::assertTrue($fee->reference->equals($this->ref('dispute_fee', 'fee')));
        self::assertTrue($fee->occurredAt->isEqualTo(Instant::of(40)));
    }

    #[Test]
    public function failCarriesItsErrorAndEventId(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'declined', false, None());
        $command = new FailPayment($error, 'evt-4');

        self::assertSame('card_declined', $command->error->code);
        self::assertSame('evt-4', $command->gatewayEventId);
    }

    #[Test]
    public function expireCarriesItsInstantAndResolveCarriesItsEventId(): void
    {
        self::assertTrue(new ExpireAuthorization(Instant::of(99))->expiredAt->isEqualTo(Instant::of(99)));
        $resolve = new ResolveDispute(DisputeOutcome::Lost, 'evt-5');

        self::assertSame('evt-5', $resolve->gatewayEventId);
        self::assertSame(DisputeOutcome::Lost, $resolve->outcome);
    }

    #[Test]
    public function mandateCommandsCarryTheirTokenAndMarker(): void
    {
        $mandate = new MandateReference($this->ref('mandate', 'md-123'));

        self::assertTrue(new AttachMandateReference($mandate)->mandate->equals($mandate));
        self::assertInstanceOf(RevokeMandate::class, new RevokeMandate());
    }
}
