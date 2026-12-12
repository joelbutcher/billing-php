<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BasisPerProvider;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SingleBasis::class)]
#[CoversClass(BasisPerProvider::class)]
#[CoversClass(UnroutablePayout::class)]
final class HoldingBasisRoutingTest extends TestCase
{
    #[Test]
    public function aSingleBasisHoldsEveryTransactionOnOneBasis(): void
    {
        $bases = new SingleBasis(HoldingBasis::Principal);

        self::assertSame(HoldingBasis::Principal, $bases->basisFor($this->transaction('stripe')));
        self::assertSame(HoldingBasis::Principal, $bases->basisFor($this->transaction('acme')));
    }

    #[Test]
    public function aBasisPerProviderHoldsEachCounterpartysMoneyOnItsOwnBasis(): void
    {
        $bases = new BasisPerProvider(['stripe' => HoldingBasis::Customers])->route('acme', HoldingBasis::Principal);

        self::assertSame(HoldingBasis::Customers, $bases->basisFor($this->transaction('stripe')));
        self::assertSame(HoldingBasis::Principal, $bases->basisFor($this->transaction('acme')));
    }

    #[Test]
    public function routingAProviderReturnsANewRoutingAndLeavesTheOriginalAlone(): void
    {
        $original = new BasisPerProvider();
        $original->route('acme', HoldingBasis::Customers);

        $this->expectException(UnroutablePayout::class);

        $original->basisFor($this->transaction('acme'));
    }

    #[Test]
    public function aLaterRouteForTheSameProviderReplacesTheEarlierOne(): void
    {
        $bases = new BasisPerProvider(['acme' => HoldingBasis::Customers])->route('acme', HoldingBasis::Own);

        self::assertSame(HoldingBasis::Own, $bases->basisFor($this->transaction('acme')));
    }

    #[Test]
    public function aNumericProviderKeepsItsRouteWhenAnotherIsAdded(): void
    {
        $bases = new BasisPerProvider()
            ->route('123', HoldingBasis::Customers)
            ->route('acme', HoldingBasis::Principal);

        self::assertSame(HoldingBasis::Customers, $bases->basisFor($this->transaction('123')));
        self::assertSame(HoldingBasis::Principal, $bases->basisFor($this->transaction('acme')));

        $this->expectException(UnroutablePayout::class);

        $bases->basisFor($this->transaction('0'));
    }

    #[Test]
    public function aBasisPerProviderHasNoFallback(): void
    {
        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('No holding basis is routed for provider "acme".');

        new BasisPerProvider(['stripe' => HoldingBasis::Customers])->basisFor($this->transaction('acme'));
    }

    #[Test]
    public function aBasisPerProviderRejectsAnEmptyProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A holding basis route needs a provider.');

        new BasisPerProvider(['' => HoldingBasis::Customers]);
    }

    /**
     * @param non-empty-string $provider
     */
    private function transaction(string $provider): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Payout(),
            Money::of('10.00', 'GBP'),
            new ExternalRef(Provider::fromString($provider), 'payout', 'po_1'),
            new Provenance(ProvenanceType::Payment, 'po_1'),
            Instant::of(1_750_000_000),
        );
    }
}
