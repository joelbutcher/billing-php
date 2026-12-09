<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\RefundPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;
use Psl\Type\Exception\CoercionException;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(RefundPayloads::class)]
final class RefundPayloadsTest extends TestCase
{
    private function charge(string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private function creditNote(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'credit_note', 'cn_1');
    }

    private function linkage(): RefundedCharge
    {
        return RefundedCharge::of(
            PaymentId::fromString('pay-1'),
            TransactionId::fromString('txn-ch-1'),
            $this->charge(),
        );
    }

    #[Test]
    public function anExternalRefRoundTrips(): void
    {
        $ref = $this->charge();

        self::assertTrue(RefundPayloads::externalRefFrom(RefundPayloads::externalRef($ref))->equals($ref));
    }

    #[Test]
    public function anOptionalExternalRefEncodesNoneAsNull(): void
    {
        self::assertNull(RefundPayloads::optionalExternalRef(None()));
        self::assertTrue(RefundPayloads::optionalExternalRefFrom(null)->isNone());
    }

    #[Test]
    public function anOptionalExternalRefRoundTripsSome(): void
    {
        $encoded = RefundPayloads::optionalExternalRef(Some($this->charge()));
        self::assertNotNull($encoded);

        self::assertTrue(
            RefundPayloads::optionalExternalRefFrom($encoded)->expect('a ref was encoded')->equals($this->charge()),
        );
    }

    #[Test]
    public function aChargeLinkageWithoutACreditNoteRoundTrips(): void
    {
        $linkage = $this->linkage();
        $encoded = RefundPayloads::refundedCharge($linkage);
        self::assertSame('pay-1', $encoded['payment']);
        self::assertSame('txn-ch-1', $encoded['charge_transaction']);

        $restored = RefundPayloads::refundedChargeFrom($encoded);

        self::assertTrue($restored->equals($linkage));
        self::assertTrue($restored->payment->equals(PaymentId::fromString('pay-1')));
        self::assertTrue($restored->chargeTransaction->equals(TransactionId::fromString('txn-ch-1')));
        self::assertTrue($restored->creditNote->isNone());
    }

    #[Test]
    public function aChargeLinkageWithACreditNoteRoundTrips(): void
    {
        $linkage = new RefundedCharge(
            PaymentId::fromString('pay-1'),
            TransactionId::fromString('txn-ch-1'),
            $this->charge(),
            Some($this->creditNote()),
        );
        $restored = RefundPayloads::refundedChargeFrom(RefundPayloads::refundedCharge($linkage));

        self::assertTrue($restored->equals($linkage));
    }

    #[Test]
    public function anAbsentCreditNoteEncodesAsNull(): void
    {
        $encoded = RefundPayloads::refundedCharge($this->linkage());

        self::assertNull($encoded['credit_note']);
    }

    #[Test]
    public function everyRefundReasonRoundTrips(): void
    {
        foreach (RefundReason::cases() as $reason) {
            self::assertSame($reason, RefundPayloads::refundReasonFrom(RefundPayloads::refundReason($reason)));
        }
    }

    #[Test]
    public function everyRefundDestinationRoundTrips(): void
    {
        foreach (RefundDestination::cases() as $destination) {
            self::assertSame(
                $destination,
                RefundPayloads::refundDestinationFrom(RefundPayloads::refundDestination($destination)),
            );
        }
    }

    #[Test]
    public function aGatewayRouteRoundTripsWithNoBalanceOnTheWire(): void
    {
        $route = RefundRoute::toGateway();

        self::assertNull(RefundPayloads::customerBalanceOf($route));

        $restored = RefundPayloads::refundRouteFrom(
            RefundPayloads::refundDestination($route->destination),
            RefundPayloads::customerBalanceOf($route),
        );

        self::assertSame(RefundDestination::Gateway, $restored->destination);
        self::assertTrue($restored->customerBalance->isNone());
    }

    #[Test]
    public function aBalanceRouteRoundTripsCarryingTheBalanceItSettlesOnto(): void
    {
        $route = RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-7'));

        self::assertSame('cust-7', RefundPayloads::customerBalanceOf($route));

        $restored = RefundPayloads::refundRouteFrom(
            RefundPayloads::refundDestination($route->destination),
            RefundPayloads::customerBalanceOf($route),
        );

        self::assertSame(RefundDestination::CustomerBalance, $restored->destination);
        self::assertTrue($restored->customerBalance->isSomeAnd(static fn(CustomerBalanceId $id): bool => $id->equals(CustomerBalanceId::fromString(
            'cust-7',
        ))));
    }

    #[Test]
    public function aBalanceRouteWithNoBalanceOnTheWireIsACorruptEvent(): void
    {
        // The encoder can never write this pair, so reading it means the stored
        // event is not what this context wrote: coerce and let it raise.
        $this->expectException(CoercionException::class);

        RefundPayloads::refundRouteFrom('customer_balance', null);
    }

    #[Test]
    public function aRefundDimensionedToALineRoundTripsThatLine(): void
    {
        $line = Some(LineId::fromString('line-2'));

        self::assertSame('line-2', RefundPayloads::optionalLineId($line));
        self::assertTrue(RefundPayloads::optionalLineIdFrom(RefundPayloads::optionalLineId(
            $line,
        ))->isSomeAnd(static fn(LineId $id): bool => $id->equals(LineId::fromString('line-2'))));
    }

    #[Test]
    public function aRefundWithNoLineRoundTripsAsNull(): void
    {
        self::assertNull(RefundPayloads::optionalLineId(None()));
        self::assertTrue(RefundPayloads::optionalLineIdFrom(null)->isNone());
    }

    #[Test]
    public function aGatewayErrorWithAProviderCodeRoundTrips(): void
    {
        $error = new GatewayError(
            Provider::fromString('stripe'),
            'card_declined',
            'The card was declined.',
            true,
            Some(Type\non_empty_string()->coerce('generic_decline')),
        );

        $restored = RefundPayloads::gatewayErrorFrom(RefundPayloads::gatewayError($error));

        self::assertTrue($restored->provider->equals(Provider::fromString('stripe')));
        self::assertSame('card_declined', $restored->code);
        self::assertSame('The card was declined.', $restored->message);
        self::assertTrue($restored->retryable);
        self::assertSame('generic_decline', $restored->providerCode->expect('a provider code was supplied'));
    }

    #[Test]
    public function aGatewayErrorWithoutAProviderCodeRoundTrips(): void
    {
        $error = new GatewayError(Provider::fromString('gocardless'), 'refund_failed', 'Refund failed.', false, None());

        $encoded = RefundPayloads::gatewayError($error);
        self::assertNull($encoded['provider_code']);
        self::assertFalse($encoded['retryable']);

        $restored = RefundPayloads::gatewayErrorFrom($encoded);
        self::assertTrue($restored->providerCode->isNone());
        self::assertFalse($restored->retryable);
    }
}
