<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ShortfallWaiver;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShortfallWaiver::class)]
final class ShortfallWaiverTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('shortfall_waiver', new ShortfallWaiver()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new ShortfallWaiver()->direction());
    }

    #[Test]
    public function aWaiverPostsFromWaiversToAccountsReceivable(): void
    {
        $context = self::context(new ShortfallWaiver());

        $declared = new ShortfallWaiver()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('waivers', $declared->debit->code);
        self::assertSame('accounts_receivable', $declared->credit->code);
        self::assertSame('waivers', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }

    #[Test]
    public function itCannotCarryTaxBecauseTheSupplyStandsAndItsTaxStaysOwed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot carry tax');

        new Transaction(
            TransactionId::fromString('txn-1'),
            new ShortfallWaiver(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'shortfall_waiver', 'WVR-1'),
            new Provenance(ProvenanceType::Manual, 'WVR-1'),
            Instant::of(1_750_000_000),
            [new TaxTotal('VAT', Money::of('7.00', 'GBP'))],
        );
    }
}
