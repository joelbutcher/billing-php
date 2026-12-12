<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;
use Psl\Vec;

use function Superscript\Monads\Option\Some;

#[CoversClass(RefundRequested::class)]
#[CoversClass(RefundSubmittedToGateway::class)]
#[CoversClass(RefundSucceeded::class)]
#[CoversClass(RefundFailed::class)]
#[CoversClass(RefundReversed::class)]
final class RefundEventsTest extends TestCase
{
    private function charge(string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    #[Test]
    public function refundRequestedExposesAndRoundTripsItsPayload(): void
    {
        $event = new RefundRequested(
            new RefundedCharge(
                PaymentId::fromString('pay-1'),
                TransactionId::fromString('txn-ch-1'),
                $this->charge(),
                Some($this->charge('cn_1')),
            ),
            Money::of('42.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
        );

        self::assertTrue($event->charge->chargeReference->equals($this->charge()));
        self::assertTrue($event->charge->payment->equals(PaymentId::fromString('pay-1')));
        self::assertTrue($event->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertSame(RefundReason::CustomerRequest, $event->reason);
        self::assertSame(RefundDestination::Gateway, $event->route->destination);

        $restored = RefundRequested::fromPayload($event->toPayload());

        self::assertTrue($restored->charge->equals($event->charge));
        self::assertTrue($restored->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertSame(RefundReason::CustomerRequest, $restored->reason);
        self::assertSame(RefundDestination::Gateway, $restored->route->destination);
        self::assertTrue($restored->route->customerBalance->isNone());
    }

    #[Test]
    public function refundRequestedCarriesTheBalanceABalanceRouteSettlesOnto(): void
    {
        // The balance identity has to survive serialization: a consumer crediting
        // the balance reacts to the stored fact, and it may resolve nothing itself.
        $event = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), $this->charge()),
            Money::of('12.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );

        $payload = $event->toPayload();

        self::assertSame('customer_balance', $payload['destination']);
        self::assertSame('cust-1', $payload['customer_balance']);

        $restored = RefundRequested::fromPayload($payload);

        self::assertSame(RefundDestination::CustomerBalance, $restored->route->destination);
        self::assertTrue(
            $restored
                ->route
                ->customerBalance
                ->isSomeAnd(static fn(CustomerBalanceId $id): bool => $id->equals(CustomerBalanceId::fromString(
                    'cust-1',
                ))),
        );
    }

    #[Test]
    public function refundRequestedRecordsNoLineWhenTheRefundIsNotDimensionedToOne(): void
    {
        $event = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), $this->charge()),
            Money::of('42.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
        );

        self::assertTrue($event->line->isNone());
        self::assertNull($event->toPayload()['line']);
        self::assertTrue(RefundRequested::fromPayload($event->toPayload())->line->isNone());
    }

    #[Test]
    public function refundRequestedCarriesTheLineABasketReturnReverses(): void
    {
        $event = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), $this->charge()),
            Money::of('30.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
            Some(LineId::fromString('line-2')),
        );

        self::assertSame('line-2', $event->toPayload()['line']);

        $restored = RefundRequested::fromPayload($event->toPayload());

        self::assertTrue($restored->line->isSomeAnd(static fn(LineId $line): bool => $line->equals(LineId::fromString(
            'line-2',
        ))));
    }

    #[Test]
    public function refundRequestedRoundTripsTheTaxItStates(): void
    {
        $vat = [new TaxTotal('VAT', Money::of('2.00', 'GBP'))];
        $event = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), $this->charge()),
            Money::of('12.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
            Some(LineId::fromString('line-1')),
            $vat,
        );

        self::assertEquals($vat, RefundRequested::fromPayload($event->toPayload())->taxes);
    }

    #[Test]
    public function refundSubmittedToGatewayExposesAndRoundTripsItsPayload(): void
    {
        $gatewayRef = new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1');
        $event = new RefundSubmittedToGateway($gatewayRef, Instant::of(1_750_000_000));

        self::assertTrue($event->gatewayRefundRef->equals($gatewayRef));
        self::assertTrue($event->submittedAt->isEqualTo(Instant::of(1_750_000_000)));

        $restored = RefundSubmittedToGateway::fromPayload($event->toPayload());

        self::assertTrue($restored->gatewayRefundRef->equals($gatewayRef));
        self::assertTrue($restored->submittedAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function refundSucceededExposesAndRoundTripsItsPayload(): void
    {
        $event = new RefundSucceeded(TransactionId::fromString('txn-1'), Instant::of(1_750_000_000));

        self::assertTrue($event->transactionId->equals(TransactionId::fromString('txn-1')));
        self::assertTrue($event->occurredAt->isEqualTo(Instant::of(1_750_000_000)));

        $restored = RefundSucceeded::fromPayload($event->toPayload());

        self::assertTrue($restored->transactionId->equals(TransactionId::fromString('txn-1')));
        self::assertTrue($restored->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function refundFailedExposesAndRoundTripsItsPayload(): void
    {
        $error = new GatewayError(
            Provider::fromString('stripe'),
            'refund_failed',
            'The refund could not be processed.',
            false,
            Some(Type\non_empty_string()->coerce('charge_already_refunded')),
        );
        $event = new RefundFailed($error, Instant::of(1_750_000_000));

        self::assertSame('refund_failed', $event->error->code);
        self::assertTrue($event->failedAt->isEqualTo(Instant::of(1_750_000_000)));

        $restored = RefundFailed::fromPayload($event->toPayload());

        self::assertSame('refund_failed', $restored->error->code);
        self::assertTrue($restored->error->provider->equals(Provider::fromString('stripe')));
        self::assertSame('charge_already_refunded', $restored->error->providerCode->expect('a provider code'));
        self::assertTrue($restored->failedAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function refundReversedExposesAndRoundTripsItsPayload(): void
    {
        $error = new GatewayError(
            Provider::fromString('stripe'),
            'card_closed',
            'The card is closed.',
            false,
            Some(Type\non_empty_string()->coerce('account_closed')),
        );
        $event = new RefundReversed(TransactionId::fromString('txn-9'), $error, Instant::of(1_750_000_000));

        self::assertSame(['transaction_id', 'error', 'reversed_at'], Vec\keys($event->toPayload()));

        $restored = RefundReversed::fromPayload($event->toPayload());

        self::assertTrue($restored->transactionId->equals(TransactionId::fromString('txn-9')));
        self::assertSame('card_closed', $restored->error->code);
        self::assertSame('account_closed', $restored->error->providerCode->expect('a provider code'));
        self::assertTrue($restored->reversedAt->isEqualTo(Instant::of(1_750_000_000)));
    }
}
