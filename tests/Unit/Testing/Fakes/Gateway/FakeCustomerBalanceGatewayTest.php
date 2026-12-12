<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Fakes\Gateway;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeCustomerBalanceGateway;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class FakeCustomerBalanceGatewayTest extends TestCase
{
    #[Test]
    public function anUntouchedCustomerHasAZeroBalanceInTheConfiguredCurrency(): void
    {
        $gateway = $this->gateway();

        $balance = $gateway->fetch($this->customer('cus_1'));

        self::assertTrue($balance->isOk());
        self::assertTrue($balance->expect('the balance read succeeds')->isEqualTo(Money::zero('GBP')));
    }

    #[Test]
    public function itStampsBalanceAcksWithItsClock(): void
    {
        $gateway = new FakeCustomerBalanceGateway(
            Provider::fromString('stripe'),
            Currency::of('GBP'),
            new FrozenClock(Instant::of(3_000, 250_000_000)),
        );

        $credit = $gateway->credit($this->customer('cus_1'), Money::of('30.00', 'GBP'), BalanceReason::Overpayment);
        $debit = $gateway->debit($this->customer('cus_1'), Money::of('5.00', 'GBP'), BalanceReason::BalanceApplication);

        self::assertTrue(
            $credit->expect('the credit acks')->acknowledgedAt->isEqualTo(Instant::of(3_000, 250_000_000)),
        );
        self::assertTrue($debit->expect('the debit acks')->acknowledgedAt->isEqualTo(Instant::of(3_000, 250_000_000)));
    }

    #[Test]
    public function creditingRaisesTheBalanceAndAcks(): void
    {
        $gateway = $this->gateway();

        $result = $gateway->credit($this->customer('cus_1'), Money::of('30.00', 'GBP'), BalanceReason::Overpayment);

        self::assertTrue($result->isOk());
        self::assertTrue(
            $gateway
                ->fetch($this->customer('cus_1'))
                ->expect('the balance read succeeds')
                ->isEqualTo(Money::of('30.00', 'GBP')),
        );
    }

    #[Test]
    public function debitingLowersTheBalanceAndAcks(): void
    {
        $gateway = $this->gateway();
        $gateway->credit($this->customer('cus_1'), Money::of('30.00', 'GBP'), BalanceReason::Overpayment);

        $result = $gateway->debit(
            $this->customer('cus_1'),
            Money::of('12.00', 'GBP'),
            BalanceReason::BalanceApplication,
        );

        self::assertTrue($result->isOk());
        self::assertTrue(
            $gateway
                ->fetch($this->customer('cus_1'))
                ->expect('the balance read succeeds')
                ->isEqualTo(Money::of('18.00', 'GBP')),
        );
    }

    #[Test]
    public function balancesAreTrackedPerCustomer(): void
    {
        $gateway = $this->gateway();

        $gateway->credit($this->customer('cus_1'), Money::of('30.00', 'GBP'), BalanceReason::Overpayment);

        self::assertTrue(
            $gateway
                ->fetch($this->customer('cus_2'))
                ->expect('the balance read succeeds')
                ->isEqualTo(Money::zero('GBP')),
        );
    }

    #[Test]
    public function creditsAndDebitsAreRecordedSeparately(): void
    {
        $gateway = $this->gateway();
        $customer = $this->customer('cus_1');

        $gateway->credit($customer, Money::of('30.00', 'GBP'), BalanceReason::Overpayment);
        $gateway->debit($customer, Money::of('12.00', 'GBP'), BalanceReason::BalanceApplication);

        self::assertCount(1, $gateway->credits());
        self::assertCount(1, $gateway->debits());
        self::assertSame(BalanceReason::Overpayment, $gateway->credits()[0]->reason);
        self::assertTrue($gateway->debits()[0]->amount->isEqualTo(Money::of('12.00', 'GBP')));
    }

    #[Test]
    public function aConfiguredDeclineFailsEveryOperationWithoutMovingTheBalance(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'balance_unavailable', 'Unavailable', true, None());
        $gateway = $this->gateway()->willDecline($error);
        $customer = $this->customer('cus_1');

        self::assertTrue($gateway->credit($customer, Money::of('30.00', 'GBP'), BalanceReason::Overpayment)->isErr());
        self::assertTrue(
            $gateway->debit($customer, Money::of('5.00', 'GBP'), BalanceReason::BalanceApplication)->isErr(),
        );

        $fetch = $gateway->fetch($customer);
        self::assertTrue($fetch->isErr());
        self::assertSame($error, $fetch->unwrapErr());
    }

    #[Test]
    public function declinedCreditsAndDebitsAreStillRecordedButLeaveTheBalanceUntouched(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'balance_unavailable', 'Unavailable', true, None());
        $gateway = $this->gateway()->willDecline($error);
        $customer = $this->customer('cus_1');

        $gateway->credit($customer, Money::of('30.00', 'GBP'), BalanceReason::Overpayment);
        $gateway->debit($customer, Money::of('5.00', 'GBP'), BalanceReason::BalanceApplication);

        self::assertCount(1, $gateway->credits());
        self::assertCount(1, $gateway->debits());
        self::assertTrue($gateway->credits()[0]->amount->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function everyFetchIsRecordedIncludingDeclinedOnes(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'balance_unavailable', 'Unavailable', true, None());
        $gateway = $this->gateway();

        $gateway->fetch($this->customer('cus_1'));
        $gateway->willDecline($error)->fetch($this->customer('cus_2'));

        self::assertCount(2, $gateway->fetches());
        self::assertTrue($gateway->fetches()[0]->equals($this->customer('cus_1')));
        self::assertTrue($gateway->fetches()[1]->equals($this->customer('cus_2')));
    }

    private function gateway(): FakeCustomerBalanceGateway
    {
        return new FakeCustomerBalanceGateway(Provider::fromString('stripe'), Currency::of('GBP'));
    }

    private function customer(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'customer', $id);
    }
}
