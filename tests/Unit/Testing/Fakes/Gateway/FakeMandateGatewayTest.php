<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeMandateGateway;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class FakeMandateGatewayTest extends TestCase
{
    #[Test]
    public function collectingAcksAndRecordsTheRequest(): void
    {
        $gateway = new FakeMandateGateway(Provider::fromString('gocardless'));
        $request = $this->collectionRequest();

        $result = $gateway->collect($request);

        self::assertTrue($result->isOk());
        self::assertSame([$request], $gateway->collections());
    }

    #[Test]
    public function collectingCanBeConfiguredToDecline(): void
    {
        $error = new GatewayError(Provider::fromString('gocardless'), 'mandate_cancelled', 'Cancelled', false, None());
        $gateway = new FakeMandateGateway(Provider::fromString('gocardless'))->willDecline($error);

        self::assertTrue($gateway->collect($this->collectionRequest())->isErr());
    }

    #[Test]
    public function itBuildsASchemeConfirmationWebhookForACollection(): void
    {
        $gateway = new FakeMandateGateway(Provider::fromString('gocardless'), new FrozenClock(Instant::of(2_000)));
        $collection = new ExternalRef(Provider::fromString('gocardless'), 'collection', 'pay_1');

        $event = $gateway->schemeConfirmation($collection, 'evt-1');

        self::assertTrue($event->provider->equals(Provider::fromString('gocardless')));
        self::assertSame('evt-1', $event->eventId);
        self::assertSame('collection.confirmed', $event->type);
        self::assertSame('pay_1', $event->payload['collection']);
        self::assertTrue($event->receivedAt->isEqualTo(Instant::of(2_000)));
    }

    #[Test]
    public function itBuildsASchemeFailureWebhookCarryingTheReason(): void
    {
        $gateway = new FakeMandateGateway(Provider::fromString('gocardless'));
        $collection = new ExternalRef(Provider::fromString('gocardless'), 'collection', 'pay_1');

        $event = $gateway->schemeFailure($collection, 'evt-2', 'insufficient_funds');

        self::assertSame('evt-2', $event->eventId);
        self::assertSame('collection.failed', $event->type);
        self::assertSame('pay_1', $event->payload['collection']);
        self::assertSame('insufficient_funds', $event->payload['reason']);
    }

    #[Test]
    public function aSchemeFailureDefaultsToInsufficientFunds(): void
    {
        $gateway = new FakeMandateGateway(Provider::fromString('gocardless'));
        $collection = new ExternalRef(Provider::fromString('gocardless'), 'collection', 'pay_1');

        $event = $gateway->schemeFailure($collection, 'evt-3');

        self::assertSame('insufficient_funds', $event->payload['reason']);
    }

    private function collectionRequest(): CollectionRequest
    {
        return new CollectionRequest(
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('gocardless'), 'mandate', 'md-1'),
            None(),
            None(),
            IdempotencyKey::fromString('key-1'),
        );
    }
}
