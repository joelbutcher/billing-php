<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Event\MandateRevoked;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type\Exception\CoercionException;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class PaymentEventSerializationTest extends TestCase
{
    #[Test]
    public function aCapturedEventSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            PaymentsEventNames::MAP,
        )));
        $event = new PaymentCaptured(
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            'evt-1',
            Instant::of(1_750_000_000),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame('billing.payment.captured', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(PaymentCaptured::class, $roundTripped);
        self::assertTrue($roundTripped->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertSame('evt-1', $roundTripped->gatewayEventId);
    }

    #[Test]
    public function anInitiatedEventSerializesUnderItsStableName(): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            PaymentsEventNames::MAP,
        )));
        $event = new PaymentInitiated(
            MethodFamily::Instant,
            Money::of('42.00', 'GBP'),
            Provider::fromString('stripe'),
            None(),
            None(),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame('billing.payment.initiated', $serialized['headers'][Header::EVENT_TYPE] ?? null);
    }

    #[Test]
    public function anEmptyMandateRevokedMarkerSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            PaymentsEventNames::MAP,
        )));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message(new MandateRevoked()));

        self::assertSame('billing.payment.mandate_revoked', $serialized['headers'][Header::EVENT_TYPE] ?? null);
        self::assertInstanceOf(MandateRevoked::class, $serializer->unserializePayload($serialized)->payload());
    }

    #[Test]
    public function anAuthorizedPayloadWithNoTermsKeyIsMalformed(): void
    {
        $this->expectException(CoercionException::class);

        PaymentAuthorized::fromPayload([
            'authorized_amount' => ['amount' => '100.00', 'currency' => 'GBP'],
            'authorization' => ['provider' => 'stripe', 'type' => 'authorization', 'id' => 'auth_1'],
        ]);
    }

    #[Test]
    public function anAuthorizedPayloadWithAnExplicitNullTermsIsMalformed(): void
    {
        $this->expectException(CoercionException::class);

        PaymentAuthorized::fromPayload([
            'authorized_amount' => ['amount' => '100.00', 'currency' => 'GBP'],
            'terms' => null,
            'authorization' => ['provider' => 'stripe', 'type' => 'authorization', 'id' => 'auth_1'],
        ]);
    }

    #[Test]
    public function aDisputeResolvedPayloadWithNoOutcomeKeyIsMalformed(): void
    {
        // A missing outcome must not read back as either ending: a win would put back money
        // that never came back.
        $this->expectException(CoercionException::class);

        PaymentDisputeResolved::fromPayload(['gateway_event_id' => 'evt-1']);
    }

    #[Test]
    public function aDisputeResolvedPayloadWithAnExplicitNullOutcomeIsMalformed(): void
    {
        $this->expectException(CoercionException::class);

        PaymentDisputeResolved::fromPayload(['outcome' => null, 'gateway_event_id' => 'evt-1']);
    }
}
