<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Adjustment;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Clawback;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\FinanceSettlement;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Remittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Core\Ledger\BillingTransactionCodec;
use JoelButcher\Billing\Core\Ledger\BillingTransactionTypes;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Ledger\Contracts\TransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(BillingTransactionTypes::class)]
final class BillingTransactionTypesTest extends TestCase
{
    #[Test]
    public function itIsRegisteredUnderBillingsComposerName(): void
    {
        self::assertSame('joelbutcher/billing', BillingTransactionTypes::NAME);
        self::assertSame('joelbutcher/billing', BillingTransactionTypes::shipped()->name());
    }

    #[Test]
    public function itShipsEveryBillingTypeOnce(): void
    {
        $names = Vec\map(BillingTransactionTypes::shipped()->types(), static fn(
            TransactionType $type,
        ): string => $type->wireName());

        self::assertCount(34, $names);
        self::assertSame($names, Vec\unique($names));
        self::assertContains('charge', $names);
        self::assertContains('shortfall_waiver', $names);
    }

    #[Test]
    public function itRetiresTheFourNamesBillingNoLongerRecords(): void
    {
        self::assertEquals(
            [new Adjustment(), new FinanceSettlement(), new Clawback(), new Remittance()],
            BillingTransactionTypes::shipped()->retired(),
        );
    }

    #[Test]
    public function itStoresEveryFactThroughBillingsCodec(): void
    {
        self::assertInstanceOf(BillingTransactionCodec::class, BillingTransactionTypes::shipped()->codec());
    }

    #[Test]
    public function aPackageOfChosenTypesHoldsOnlyThoseWithBillingsRetiredNames(): void
    {
        $package = BillingTransactionTypes::of(new Charge(), new Fee());

        self::assertEquals([new Charge(), new Fee()], $package->types());
        self::assertEquals(BillingTransactionTypes::shipped()->retired(), $package->retired());
        self::assertSame(BillingTransactionTypes::NAME, $package->name());
    }

    /**
     * `bootstrap/ledger.php` registers the package when Composer's autoloader
     * starts, so this process already holds it, and registering again is harmless.
     */
    #[Test]
    public function theAutoloaderHasRegisteredItAndRegisteringAgainChangesNothing(): void
    {
        self::assertSame(BillingTransactionTypes::NAME, TransactionTypeRegistry::global()->ownerOf('charge'));

        BillingTransactionTypes::register();

        self::assertSame(BillingTransactionTypes::NAME, TransactionTypeRegistry::global()->ownerOf('remittance'));
        self::assertInstanceOf(Charge::class, TransactionTypeNames::default()->named('charge'));
    }
}
