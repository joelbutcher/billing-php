<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DateTimeImmutable;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RecurringChargeRequest;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class FakeInstantChargeGatewayTest extends TestCase
{
    #[Test]
    public function itReportsItsProvider(): void
    {
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'));

        self::assertTrue($gateway->provider()->equals(Provider::fromString('stripe')));
    }

    #[Test]
    public function itAcksAChargeByDefaultStampedByItsClock(): void
    {
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'), new FrozenClock(Instant::of(1_000)));

        $result = $gateway->charge($this->request());

        self::assertTrue($result->isOk());
        $ack = $result->unwrap();
        self::assertTrue($ack->ref->provider->equals(Provider::fromString('stripe')));
        self::assertTrue($ack->acknowledgedAt->isEqualTo(Instant::of(1_000)));
    }

    #[Test]
    public function itStampsAcksToTheMicrosecondItsClockReports(): void
    {
        // An ack is stamped through the PSR-20 clock, which carries microseconds, so a
        // FrozenClock holding finer nanoseconds stamps them truncated.
        $clock = new FrozenClock(Instant::of(1_000, 123_456_789));
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'), $clock);

        $ack = $gateway->charge($this->request())->expect('the charge acks');

        self::assertTrue($ack->acknowledgedAt->isEqualTo(Instant::of(1_000, 123_456_000)));
    }

    #[Test]
    public function itAcceptsAnyPsrClock(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@1000.250000');
            }
        };
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'), $clock);

        $ack = $gateway->charge($this->request())->expect('the charge acks');

        self::assertTrue($ack->acknowledgedAt->isEqualTo(Instant::of(1_000, 250_000_000)));
    }

    #[Test]
    public function itRecordsEveryChargeRequestItReceives(): void
    {
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'));
        $request = $this->request();

        $gateway->charge($request);

        self::assertSame([$request], $gateway->charges());
        self::assertSame($request, $gateway->lastCharge());
    }

    #[Test]
    public function eachAckCarriesADistinctReference(): void
    {
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'));

        $first = $gateway->charge($this->request())->expect('the fake acks by default');
        $second = $gateway->charge($this->request())->expect('the fake acks by default');

        self::assertFalse($first->ref->equals($second->ref));
    }

    #[Test]
    public function whenConfiguredToDeclineItReturnsTheErrorAsAValue(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Card declined', false, None());
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'))->willDecline($error);

        $result = $gateway->charge($this->request());

        self::assertTrue($result->isErr());
        self::assertSame($error, $result->unwrapErr());
    }

    #[Test]
    public function aDeclinedChargeIsStillRecorded(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Card declined', false, None());
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'))->willDecline($error);
        $request = $this->request();

        $gateway->charge($request);

        self::assertSame([$request], $gateway->charges());
    }

    #[Test]
    public function decliningCanBeClearedBackToAcking(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Card declined', false, None());
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'))->willDecline($error);

        $gateway->willAck();

        self::assertTrue($gateway->charge($this->request())->isOk());
    }

    private function request(): ChargeRequest
    {
        return new ChargeRequest(
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'payment_method', 'pm_123'),
            Some(new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_123')),
            None(),
            IdempotencyKey::fromString('key-1'),
        );
    }

    #[Test]
    public function itAcksAndRecordsARecurringChargeWithItsStoredCredential(): void
    {
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'));
        $request = new RecurringChargeRequest(
            $this->request(),
            StoredCredential::merchantInitiated(
                new ExternalRef(Provider::fromString('stripe'), 'network_transaction', 'ntid_1'),
            ),
        );

        $result = $gateway->chargeStoredCredential($request);

        self::assertTrue($result->isOk());
        // Recorded separately from one-off charges: what the scheme needs to see on the wire is
        // different, and a test asserting on a recurring charge must not match a plain one.
        self::assertSame([$request], $gateway->recurringCharges());
        self::assertSame([], $gateway->charges());
    }

    #[Test]
    public function aConfiguredDeclineAppliesToARecurringChargeToo(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined', false, None());
        $gateway = new FakeInstantChargeGateway(Provider::fromString('stripe'))->willDecline($error);

        self::assertTrue(
            $gateway
                ->chargeStoredCredential(new RecurringChargeRequest($this->request(), StoredCredential::initial()))
                ->isErr(),
        );
    }
}
