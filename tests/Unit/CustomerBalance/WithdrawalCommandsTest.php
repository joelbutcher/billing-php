<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Command\FailBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\MarkBalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Command\RequestBalanceWithdrawal;
use JoelButcher\Billing\Core\CustomerBalance\Command\SubmitBalanceWithdrawal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversClass(RequestBalanceWithdrawal::class)]
#[CoversClass(SubmitBalanceWithdrawal::class)]
#[CoversClass(MarkBalanceWithdrawalPaid::class)]
#[CoversClass(FailBalanceWithdrawal::class)]
final class WithdrawalCommandsTest extends TestCase
{
    #[Test]
    public function requestingAWithdrawalNamesTheBalanceTheAmountAndTheTopUpItIsRefundedAgainst(): void
    {
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
        $refundability = new ChargeRefundability(Money::of('20.00', 'GBP'), Money::of('0.00', 'GBP'));

        $command = new RequestBalanceWithdrawal(
            CustomerBalanceId::fromString('bal-1'),
            WithdrawalId::fromString('wd-1'),
            Money::of('16.00', 'GBP'),
            $charge,
            $refundability,
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('wd-1', $command->withdrawalId->value);
        self::assertTrue(Money::of('16.00', 'GBP')->isEqualTo($command->amount));
        self::assertSame($charge, $command->topUpCharge);
        self::assertSame($refundability, $command->refundability);
    }

    #[Test]
    public function submittingAWithdrawalCarriesTheGatewaysAcknowledgement(): void
    {
        $ack = new GatewayAck(
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            Instant::of(1_750_000_000),
        );

        $command = new SubmitBalanceWithdrawal(
            CustomerBalanceId::fromString('bal-1'),
            WithdrawalId::fromString('wd-1'),
            $ack,
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('wd-1', $command->withdrawalId->value);
        self::assertSame($ack, $command->ack);
    }

    #[Test]
    public function markingAWithdrawalPaidCarriesWhenTheGatewayPaidIt(): void
    {
        $command = new MarkBalanceWithdrawalPaid(
            CustomerBalanceId::fromString('bal-1'),
            WithdrawalId::fromString('wd-1'),
            Instant::of(1_750_000_100),
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('wd-1', $command->withdrawalId->value);
        self::assertTrue(Instant::of(1_750_000_100)->isEqualTo($command->paidAt));
    }

    #[Test]
    public function failingAWithdrawalCarriesTheGatewaysErrorAndWhenItFailed(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined', false, None());

        $command = new FailBalanceWithdrawal(
            CustomerBalanceId::fromString('bal-1'),
            WithdrawalId::fromString('wd-1'),
            $error,
            Instant::of(1_750_000_200),
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('wd-1', $command->withdrawalId->value);
        self::assertSame($error, $command->error);
        self::assertTrue(Instant::of(1_750_000_200)->isEqualTo($command->failedAt));
    }
}
