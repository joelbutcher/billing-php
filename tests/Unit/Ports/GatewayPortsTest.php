<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ports;

use Brick\DateTime\Instant;
use Brick\DateTime\LocalDate;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Payments\StoredCredentialInitiator;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\Gateway\RecurringChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Some;

#[CoversClass(GatewayAck::class)]
#[CoversClass(GatewayError::class)]
#[CoversClass(RawGatewayEvent::class)]
#[CoversClass(ChargeRequest::class)]
#[CoversClass(RecurringChargeRequest::class)]
#[CoversClass(AuthorizeRequest::class)]
#[CoversClass(CollectionRequest::class)]
#[CoversClass(RefundReason::class)]
#[CoversClass(BalanceReason::class)]
final class GatewayPortsTest extends TestCase
{
    #[Test]
    public function anAckCarriesTheProviderReferenceAndTime(): void
    {
        $ack = new GatewayAck($this->ref('charge', 'ch_1'), Instant::of(1_750_000_000));

        self::assertSame('ch_1', $ack->ref->id, 'The ack must expose the provider reference.');
        self::assertSame(1_750_000_000, $ack->acknowledgedAt->getEpochSecond(), 'The ack must expose its time.');
    }

    #[Test]
    public function anErrorCarriesTheNeutralCodeAndRetryability(): void
    {
        $error = new GatewayError(
            Provider::fromString('stripe'),
            'card_declined',
            'The card was declined.',
            false,
            new Some('do_not_honor'),
        );

        self::assertSame('card_declined', $error->code, 'The error must expose the provider-neutral code.');
        self::assertFalse($error->retryable, 'A decline must not be marked retryable.');
        self::assertSame(
            'do_not_honor',
            $error->providerCode->expect('The test constructed Some.'),
            'The raw provider code must be preserved when present.',
        );
    }

    #[Test]
    public function anEmptyErrorCodeIsRefused(): void
    {
        // The decoders coerce this field to non-empty-string, so an empty code encodes
        // fine and then makes the stored event unreadable. Refuse it at construction.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A gateway error code cannot be empty.');

        new GatewayError(Provider::fromString('stripe'), '', 'The card was declined.', false, new None());
    }

    #[Test]
    public function aRawEventCarriesTheIdempotencySource(): void
    {
        $event = new RawGatewayEvent(
            Provider::fromString('gocardless'),
            'evt_123',
            'payments.confirmed',
            ['id' => 'PM123'],
            Instant::of(1_750_000_000),
        );

        self::assertSame('evt_123', $event->eventId, 'The provider event id drives idempotency.');
        self::assertSame(['id' => 'PM123'], $event->payload, 'The payload must stay untranslated.');
    }

    #[Test]
    public function requestsCarryMoneyMethodAndIdempotency(): void
    {
        $charge = new ChargeRequest(
            Money::of('42.00', 'GBP'),
            $this->ref('payment_method', 'pm_1'),
            new None(),
            new Some('INV-1'),
            IdempotencyKey::fromString('charge-1'),
        );
        $authorize = new AuthorizeRequest(
            Money::of('100.00', 'GBP'),
            $this->ref('payment_method', 'pm_1'),
            new None(),
            new Some(Instant::of(1_750_600_000)),
            new None(),
            IdempotencyKey::fromString('auth-1'),
        );
        $collection = new CollectionRequest(
            Money::of('9.99', 'GBP'),
            $this->ref('mandate', 'md_1'),
            new Some(LocalDate::of(2026, 8, 1)),
            new None(),
            IdempotencyKey::fromString('collect-1'),
        );

        self::assertTrue(
            Money::of('42.00', 'GBP')->isEqualTo($charge->amount),
            'The charge request must carry its exact amount.',
        );
        self::assertSame(
            'INV-1',
            $charge->description->expect('The test constructed Some.'),
            'The charge description must round-trip.',
        );
        self::assertSame(
            1_750_600_000,
            $authorize->captureBy->expect('The test constructed Some.')->getEpochSecond(),
            'The capture deadline must round-trip.',
        );
        self::assertSame('md_1', $collection->mandate->id, 'The collection must reference the mandate token.');
        self::assertSame(
            '2026-08-01',
            $collection->chargeDate->expect('The test constructed Some.')->toISOString(),
            'The charge date must round-trip.',
        );
        self::assertSame('collect-1', $collection->idempotencyKey->toString(), 'The key must round-trip.');
    }

    #[Test]
    public function theReasonTaxonomiesAreStableWireValues(): void
    {
        self::assertSame(
            ['customer_request', 'duplicate', 'fraudulent', 'order_cancelled', 'goodwill', 'other'],
            Vec\map(RefundReason::cases(), static fn(RefundReason $reason): string => $reason->value),
            'Refund reasons are wire values adapters map — never change them.',
        );
        self::assertSame(
            ['overpayment', 'refund_to_balance', 'goodwill', 'credit_note', 'balance_application', 'other'],
            Vec\map(BalanceReason::cases(), static fn(BalanceReason $reason): string => $reason->value),
            'Balance reasons are wire values adapters map — never change them.',
        );
    }

    private function ref(string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    #[Test]
    public function aRecurringChargeRequestWrapsAnOrdinaryChargeWithItsSchemeContext(): void
    {
        // Composed rather than flattened: a recurring charge is an ordinary charge that has to say
        // more about itself, so the money half keeps exactly one shape.
        $request = new RecurringChargeRequest(
            new ChargeRequest(
                Money::of('12.00', 'GBP'),
                $this->ref('payment_method', 'pm_1'),
                new None(),
                new None(),
                IdempotencyKey::fromString('recurring-1'),
            ),
            StoredCredential::merchantInitiated($this->ref('network_transaction', 'ntid_1')),
        );

        self::assertTrue(
            Money::of('12.00', 'GBP')->isEqualTo($request->charge->amount),
            'The charge half must carry the amount unchanged.',
        );
        self::assertSame(
            StoredCredentialInitiator::Merchant,
            $request->storedCredential->initiator,
            'The scheme has to be told the merchant initiated this.',
        );
        self::assertSame(
            'ntid_1',
            $request->storedCredential->initialNetworkTransaction->expect('an MIT names its initial transaction')->id,
            'The chain to the initial transaction is what keeps the liability shift.',
        );
    }
}
