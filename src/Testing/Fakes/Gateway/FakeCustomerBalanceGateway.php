<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsCustomerBalance;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * A {@see SupportsCustomerBalance} fake holding a real, single-currency balance per
 * customer. Credits and debits move the balance and ack; {@see self::fetch()}
 * returns the current balance (zero for an untouched customer). A configured
 * decline fails every operation and leaves balances untouched — but the operation
 * is recorded regardless, so failure paths remain assertable.
 */
final class FakeCustomerBalanceGateway extends RecordingGateway implements SupportsCustomerBalance
{
    /** @var array<string, Money> */
    private array $balances = [];

    /** @var list<RecordedBalanceMutation> */
    private array $credits = [];

    /** @var list<RecordedBalanceMutation> */
    private array $debits = [];

    /** @var list<ExternalRef> */
    private array $fetches = [];

    public function __construct(
        Provider $provider,
        private readonly Currency $currency,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($provider, $clock);
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function credit(ExternalRef $customer, Money $amount, BalanceReason $reason): Result
    {
        $this->credits[] = new RecordedBalanceMutation($customer, $amount, $reason);

        return $this->configuredError()->mapOrElse(
            function () use ($customer, $amount): Result {
                $this->balances[$customer->id] = $this->balanceOf($customer)->plus($amount);

                return Ok(new GatewayAck($this->reference('balance_credit'), $this->acknowledgedAt()));
            },
            static fn(GatewayError $error): Result => Err($error),
        );
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function debit(ExternalRef $customer, Money $amount, BalanceReason $reason): Result
    {
        $this->debits[] = new RecordedBalanceMutation($customer, $amount, $reason);

        return $this->configuredError()->mapOrElse(
            function () use ($customer, $amount): Result {
                $this->balances[$customer->id] = $this->balanceOf($customer)->minus($amount);

                return Ok(new GatewayAck($this->reference('balance_debit'), $this->acknowledgedAt()));
            },
            static fn(GatewayError $error): Result => Err($error),
        );
    }

    /**
     * @return Result<Money, GatewayError>
     */
    public function fetch(ExternalRef $customer): Result
    {
        $this->fetches[] = $customer;

        return $this->configuredError()->mapOrElse(
            fn(): Result => Ok($this->balanceOf($customer)),
            static fn(GatewayError $error): Result => Err($error),
        );
    }

    /**
     * @return list<RecordedBalanceMutation>
     */
    public function credits(): array
    {
        return $this->credits;
    }

    /**
     * @return list<RecordedBalanceMutation>
     */
    public function debits(): array
    {
        return $this->debits;
    }

    /**
     * The customers whose balance was read, in order — including reads that were
     * declined.
     *
     * @return list<ExternalRef>
     */
    public function fetches(): array
    {
        return $this->fetches;
    }

    private function balanceOf(ExternalRef $customer): Money
    {
        return $this->balances[$customer->id] ?? Money::zero($this->currency);
    }
}
