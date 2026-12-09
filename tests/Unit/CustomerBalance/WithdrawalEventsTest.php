<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Pins each withdrawal event's stored payload exactly, and that it reads back, so a
 * renamed key or a changed encoding fails here before it reaches a stored event.
 */
#[CoversClass(BalanceWithdrawalRequested::class)]
#[CoversClass(BalanceWithdrawalSubmitted::class)]
#[CoversClass(BalanceWithdrawalPaid::class)]
#[CoversClass(BalanceWithdrawalFailed::class)]
#[CoversClass(CustomerBalancePayloads::class)]
final class WithdrawalEventsTest extends TestCase
{
    #[Test]
    public function aRequestedWithdrawalStoresItsIdAmountAndTopUpCharge(): void
    {
        $event = new BalanceWithdrawalRequested(
            WithdrawalId::fromString('wd-1'),
            Money::of('16.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
        );

        $payload = $event->toPayload();

        self::assertSame(
            [
                'withdrawal' => 'wd-1',
                'amount' => ['amount' => '16.00', 'currency' => 'GBP'],
                'charge' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            ],
            $payload,
        );
        self::assertEquals($event, BalanceWithdrawalRequested::fromPayload($payload));
    }

    #[Test]
    public function aSubmittedWithdrawalStoresTheGatewaysReferenceAndWhenItAcknowledged(): void
    {
        $event = new BalanceWithdrawalSubmitted(
            WithdrawalId::fromString('wd-1'),
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            Instant::of(1_750_000_000),
        );

        $payload = $event->toPayload();

        self::assertSame(
            [
                'withdrawal' => 'wd-1',
                'gateway_ref' => ['provider' => 'stripe', 'type' => 'refund', 'id' => 're_1'],
                'acknowledged_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $payload,
        );
        self::assertEquals($event, BalanceWithdrawalSubmitted::fromPayload($payload));
    }

    #[Test]
    public function aPaidWithdrawalStoresTheTransactionItProducesAndWhenItWasPaid(): void
    {
        $event = new BalanceWithdrawalPaid(
            WithdrawalId::fromString('wd-1'),
            TransactionId::fromString('balance_payout:bal-1:wd-1'),
            Instant::of(1_750_000_100),
        );

        $payload = $event->toPayload();

        self::assertSame(
            [
                'withdrawal' => 'wd-1',
                'transaction' => 'balance_payout:bal-1:wd-1',
                'paid_at' => ['second' => 1_750_000_100, 'nano' => 0],
            ],
            $payload,
        );
        self::assertEquals($event, BalanceWithdrawalPaid::fromPayload($payload));
    }

    #[Test]
    public function aFailedWithdrawalStoresTheGatewaysErrorAndWhenItFailed(): void
    {
        $event = new BalanceWithdrawalFailed(
            WithdrawalId::fromString('wd-1'),
            new GatewayError(
                Provider::fromString('stripe'),
                'card_declined',
                'Declined',
                false,
                Some(Type\non_empty_string()->coerce('do_not_honor')),
            ),
            Instant::of(1_750_000_200),
        );

        $payload = $event->toPayload();

        self::assertSame(
            [
                'withdrawal' => 'wd-1',
                'error' => [
                    'provider' => 'stripe',
                    'code' => 'card_declined',
                    'message' => 'Declined',
                    'retryable' => false,
                    'provider_code' => 'do_not_honor',
                ],
                'failed_at' => ['second' => 1_750_000_200, 'nano' => 0],
            ],
            $payload,
        );
        self::assertEquals($event, BalanceWithdrawalFailed::fromPayload($payload));
    }

    #[Test]
    public function aGatewayErrorWithNoProviderCodeStoresNull(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'timeout', 'Timed out', true, None());

        $encoded = CustomerBalancePayloads::gatewayError($error);

        self::assertNull($encoded['provider_code']);
        self::assertTrue($encoded['retryable']);
        self::assertEquals($error, CustomerBalancePayloads::gatewayErrorFrom($encoded));
    }
}
