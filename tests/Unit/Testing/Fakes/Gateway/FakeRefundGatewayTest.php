<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeRefundGateway;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class FakeRefundGatewayTest extends TestCase
{
    #[Test]
    public function itConfirmsARefundAndRecordsTheCall(): void
    {
        $gateway = new FakeRefundGateway(Provider::fromString('stripe'));
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');

        $result = $gateway->refund($charge, Money::of('42.00', 'GBP'), RefundReason::CustomerRequest);

        self::assertTrue($result->isOk());
        self::assertCount(1, $gateway->refunds());
        $refund = $gateway->refunds()[0];
        self::assertTrue($refund->charge->equals($charge));
        self::assertTrue($refund->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertSame(RefundReason::CustomerRequest, $refund->reason);
    }

    #[Test]
    public function whenConfiguredToRejectItReturnsTheErrorButStillRecordsTheCall(): void
    {
        $error = new GatewayError(
            Provider::fromString('stripe'),
            'charge_already_refunded',
            'Already refunded',
            false,
            None(),
        );
        $gateway = new FakeRefundGateway(Provider::fromString('stripe'))->willDecline($error);
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');

        $result = $gateway->refund($charge, Money::of('42.00', 'GBP'), RefundReason::Duplicate);

        self::assertTrue($result->isErr());
        self::assertSame($error, $result->unwrapErr());
        self::assertCount(1, $gateway->refunds());
    }
}
