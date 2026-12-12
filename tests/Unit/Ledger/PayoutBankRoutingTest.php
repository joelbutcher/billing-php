<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SingleBank::class)]
#[CoversClass(BankPerCurrency::class)]
#[CoversClass(UnroutablePayout::class)]
final class PayoutBankRoutingTest extends TestCase
{
    #[Test]
    public function aSingleBankTakesEveryPayoutWhateverItsCurrencyOrProvider(): void
    {
        $banks = new SingleBank('ops-account');

        self::assertSame('ops-account', $banks->bankFor($this->payout('500.00', 'GBP', 'stripe')));
        self::assertSame('ops-account', $banks->bankFor($this->payout('500.00', 'EUR', 'adyen')));
    }

    #[Test]
    public function aSingleBankDefaultsToTheOneAccountCaseSoNothingHadToBeConfiguredBefore(): void
    {
        self::assertSame('default', new SingleBank()->bankFor($this->payout('500.00', 'GBP', 'stripe')));
    }

    #[Test]
    public function aSingleBankRejectsAnEmptyReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout bank reference cannot be empty.');

        new SingleBank('');
    }

    #[Test]
    public function aBankPerCurrencyRoutesEachCurrencyToItsOwnAccount(): void
    {
        // The case a core cannot leave to a string: Money is currency-typed, and
        // a GBP payout physically cannot land in a EUR bank account.
        $banks = new BankPerCurrency()
            ->route('GBP', 'acme_bank_gbp')
            ->route('EUR', 'acme_bank_eur');

        self::assertSame('acme_bank_gbp', $banks->bankFor($this->payout('500.00', 'GBP', 'stripe')));
        self::assertSame('acme_bank_eur', $banks->bankFor($this->payout('500.00', 'EUR', 'stripe')));
    }

    #[Test]
    public function routingACurrencyTwiceKeepsTheLastRouteRatherThanRefusing(): void
    {
        $banks = new BankPerCurrency()
            ->route('GBP', 'old_gbp')
            ->route('GBP', 'new_gbp');

        self::assertSame('new_gbp', $banks->bankFor($this->payout('500.00', 'GBP', 'stripe')));
    }

    #[Test]
    public function routingIsImmutableSoAnEarlierConfigurationIsNotMutatedByALaterOne(): void
    {
        $base = new BankPerCurrency()->route('GBP', 'acme_bank_gbp');
        $extended = $base->route('EUR', 'acme_bank_eur');

        self::assertSame('acme_bank_gbp', $extended->bankFor($this->payout('1.00', 'GBP', 'stripe')));
        self::assertNotSame($base, $extended);

        $this->expectException(UnroutablePayout::class);
        $base->bankFor($this->payout('1.00', 'EUR', 'stripe'));
    }

    #[Test]
    public function anUnroutedCurrencyIsRefusedRatherThanFallingBackToSomeOtherAccount(): void
    {
        // A fallback would silently pay USD into a GBP account. Money that ends up
        // in the wrong bank is not recoverable by a later deploy.
        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('No payout bank is routed for USD.');

        new BankPerCurrency()
            ->route('GBP', 'acme_bank_gbp')
            ->bankFor($this->payout('500.00', 'USD', 'stripe'));
    }

    #[Test]
    public function aBankPerCurrencyRejectsAnEmptyReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout bank reference cannot be empty.');

        new BankPerCurrency()->route('GBP', '');
    }

    #[Test]
    public function aBankPerCurrencyRejectsAnEmptyCurrencyCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout routing currency cannot be empty.');

        new BankPerCurrency()->route('', 'acme_bank_gbp');
    }

    #[Test]
    public function bothImplementationsSatisfyTheRoutingPort(): void
    {
        self::assertInstanceOf(PayoutBankRouting::class, new SingleBank());
        self::assertInstanceOf(PayoutBankRouting::class, new BankPerCurrency());
    }

    private function payout(string $amount, string $currency, string $provider): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Payout(),
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString($provider), 'payout', 'po_1'),
            new Provenance(ProvenanceType::Settlement, 'set_1'),
            Instant::of(1_750_000_000),
        );
    }
}
