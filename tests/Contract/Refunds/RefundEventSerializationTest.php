<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class RefundEventSerializationTest extends TestCase
{
    private static function charge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function refundEvents(): iterable
    {
        yield 'requested' => [
            new RefundRequested(
                new RefundedCharge(
                    PaymentId::fromString('pay-1'),
                    TransactionId::fromString('txn-ch-1'),
                    self::charge(),
                    Some(new ExternalRef(Provider::fromString('stripe'), 'credit_note', 'cn_1')),
                ),
                Money::of('42.00', 'GBP'),
                RefundReason::CustomerRequest,
                RefundRoute::toGateway(),
            ),
            'billing.refund.requested',
        ];

        yield 'requested to balance' => [
            new RefundRequested(
                RefundedCharge::of(
                    PaymentId::fromString('pay-1'),
                    TransactionId::fromString('txn-ch-1'),
                    self::charge(),
                ),
                Money::of('12.00', 'GBP'),
                RefundReason::CustomerRequest,
                RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
            ),
            'billing.refund.requested',
        ];

        yield 'requested with the tax it states' => [
            new RefundRequested(
                RefundedCharge::of(
                    PaymentId::fromString('pay-1'),
                    TransactionId::fromString('txn-ch-1'),
                    self::charge(),
                ),
                Money::of('12.00', 'GBP'),
                RefundReason::CustomerRequest,
                RefundRoute::toGateway(),
                Some(LineId::fromString('line-1')),
                [new TaxTotal('VAT', Money::of('2.00', 'GBP')), new TaxTotal('LEVY', Money::of('0.50', 'GBP'))],
            ),
            'billing.refund.requested',
        ];

        yield 'submitted_to_gateway' => [
            new RefundSubmittedToGateway(
                new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
                Instant::of(1_750_000_000),
            ),
            'billing.refund.submitted_to_gateway',
        ];

        yield 'succeeded' => [
            new RefundSucceeded(TransactionId::fromString('txn-1'), Instant::of(1_750_000_000)),
            'billing.refund.succeeded',
        ];

        yield 'failed' => [
            new RefundFailed(
                new GatewayError(
                    Provider::fromString('stripe'),
                    'refund_failed',
                    'Refund failed.',
                    false,
                    Some(Type\non_empty_string()->coerce('do_not_honor')),
                ),
                Instant::of(1_750_000_000),
            ),
            'billing.refund.failed',
        ];

        yield 'reversed' => [
            new RefundReversed(
                TransactionId::fromString('txn-2'),
                new GatewayError(Provider::fromString('stripe'), 'card_closed', 'Closed.', false, None()),
                Instant::of(1_750_000_100),
            ),
            'billing.refund.reversed',
        ];
    }

    #[Test]
    #[DataProvider('refundEvents')]
    public function refundEventsSerializeUnderTheirStableNamesAndRoundTrip(object $event, string $expectedName): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            RefundsEventNames::MAP,
        )));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            $expectedName,
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the published-language name, not the class name.',
        );

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertEquals($event, $roundTripped);
    }

    #[Test]
    public function theStatedTaxIsStoredUnderTheTaxesKeyInTheTaxBreakdownShape(): void
    {
        $payload = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), self::charge()),
            Money::of('12.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
            Some(LineId::fromString('line-1')),
            [new TaxTotal('VAT', Money::of('2.00', 'GBP'))],
        )->toPayload();

        self::assertSame([['code' => 'VAT', 'amount' => ['amount' => '2.00', 'currency' => 'GBP']]], $payload['taxes']);
    }

    #[Test]
    public function aRequestStoredBeforeRefundsStatedTaxDecodesWithNone(): void
    {
        $payload = new RefundRequested(
            RefundedCharge::of(PaymentId::fromString('pay-1'), TransactionId::fromString('txn-ch-1'), self::charge()),
            Money::of('42.00', 'GBP'),
            RefundReason::CustomerRequest,
            RefundRoute::toGateway(),
        )->toPayload();
        unset($payload['taxes']);

        self::assertSame([], RefundRequested::fromPayload($payload)->taxes);
    }
}
