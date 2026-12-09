<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeAuthorizeCaptureGateway;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class FakeAuthorizeCaptureGatewayTest extends TestCase
{
    #[Test]
    public function authorizingAcksAndRecordsTheRequest(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $request = $this->authorizeRequest();

        $result = $gateway->authorize($request);

        self::assertTrue($result->isOk());
        self::assertSame([$request], $gateway->authorizations());
    }

    #[Test]
    public function capturingAcksAndRecordsTheAuthorizationAndAmount(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        $result = $gateway->capture($authorization, Money::of('60.00', 'GBP'));

        self::assertTrue($result->isOk());
        self::assertCount(1, $gateway->captures());
        $capture = $gateway->captures()[0];
        self::assertTrue($capture->authorization->equals($authorization));
        self::assertTrue($capture->amount->isEqualTo(Money::of('60.00', 'GBP')));
    }

    #[Test]
    public function partialCapturesAreEachRecordedInOrder(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        $gateway->capture($authorization, Money::of('60.00', 'GBP'));
        $gateway->capture($authorization, Money::of('40.00', 'GBP'));

        self::assertCount(2, $gateway->captures());
        self::assertTrue($gateway->captures()[1]->amount->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function voidingAcksAndRecordsTheAuthorization(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        $result = $gateway->void($authorization);

        self::assertTrue($result->isOk());
        self::assertCount(1, $gateway->voids());
        self::assertTrue($gateway->voids()[0]->equals($authorization));
    }

    #[Test]
    public function incrementingAcksAndRecordsTheAuthorizationAndAddition(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        $result = $gateway->incrementAuthorization($authorization, Money::of('50.00', 'GBP'));

        self::assertTrue($result->isOk());
        self::assertCount(1, $gateway->increments());
        self::assertTrue($gateway->increments()[0]->authorization->equals($authorization));
        self::assertTrue($gateway->increments()[0]->amount->isEqualTo(Money::of('50.00', 'GBP')));
    }

    #[Test]
    public function reversingAcksAndRecordsTheAuthorizationAndAmount(): void
    {
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'));
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        $result = $gateway->reverseAuthorization($authorization, Money::of('40.00', 'GBP'));

        self::assertTrue($result->isOk());
        self::assertCount(1, $gateway->authorizationReversals());
        self::assertTrue($gateway->authorizationReversals()[0]->amount->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function aConfiguredDeclineAppliesToEveryOperation(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'expired_card', 'Expired', false, None());
        $gateway = new FakeAuthorizeCaptureGateway(Provider::fromString('stripe'))->willDecline($error);
        $authorization = new ExternalRef(Provider::fromString('stripe'), 'authorization', 'auth_1');

        self::assertTrue($gateway->authorize($this->authorizeRequest())->isErr());
        self::assertTrue($gateway->capture($authorization, Money::of('1.00', 'GBP'))->isErr());
        self::assertTrue($gateway->void($authorization)->isErr());
        self::assertTrue($gateway->incrementAuthorization($authorization, Money::of('1.00', 'GBP'))->isErr());
        self::assertTrue($gateway->reverseAuthorization($authorization, Money::of('1.00', 'GBP'))->isErr());
    }

    private function authorizeRequest(): AuthorizeRequest
    {
        return new AuthorizeRequest(
            Money::of('100.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'payment_method', 'pm_1'),
            None(),
            None(),
            None(),
            IdempotencyKey::fromString('key-1'),
        );
    }
}
