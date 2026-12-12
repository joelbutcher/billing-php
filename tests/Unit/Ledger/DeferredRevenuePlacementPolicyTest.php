<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DeferredRevenuePlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PlacementEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlacementEntry::class)]
#[CoversClass(DeferredRevenuePlacementPolicy::class)]
final class DeferredRevenuePlacementPolicyTest extends TestCase
{
    #[Test]
    public function itDefersRevenueToALiabilityInsteadOfRecognisingItAtPlacement(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-accrual');

        $entry = new DeferredRevenuePlacementPolicy()
            ->postPlacement(
                $source,
                Instant::of(1_750_000_000),
                new OrderTotals(Money::of('90.00', 'GBP'), []),
                new DefaultChartOfAccounts(),
            )
            ->expect('an untaxed placement must post an entry');

        self::assertSame(2, $entry->lines->count(), 'An untaxed placement posts exactly one balanced pair.');

        $debit = $entry->lines->at(0);
        $credit = $entry->lines->at(1);

        self::assertSame(JournalSide::Debit, $debit->side, 'The first line must be the debit.');
        self::assertSame('accounts_receivable', $debit->account->code, 'Accrual placement still debits receivable.');
        self::assertSame(JournalSide::Credit, $credit->side, 'The second line must be the credit.');
        self::assertSame('deferred_revenue', $credit->account->code, 'Accrual placement credits deferred revenue.');
        self::assertSame(AccountType::Liability, $credit->account->type, 'Deferred revenue is a liability.');
        self::assertTrue(
            $credit->amount->isEqualTo(Money::of('90.00', 'GBP')),
            'The deferred credit must equal the amount due.',
        );
    }

    #[Test]
    public function taxIsNeverDeferredEvenWhenTheRevenueIs(): void
    {
        // The two dates are unrelated. Output VAT is due at the tax point — the
        // supply or invoice date — whether or not the performance obligation has
        // been satisfied, so parking it in deferred_revenue would understate the
        // liability on a return that is already payable.
        $entry = $this->post(new OrderTotals(Money::of('120.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        self::assertSame(3, $entry->lines->count());
        self::assertSame('deferred_revenue', $entry->lines->at(1)->account->code);
        self::assertTrue(
            $entry->lines->at(1)->amount->isEqualTo(Money::of('100.00', 'GBP')),
            'Only the net is deferred.',
        );
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(2)->account->code);
        self::assertTrue(
            $entry->lines->at(2)->amount->isEqualTo(Money::of('20.00', 'GBP')),
            'The tax is recognised in full at placement.',
        );
    }

    #[Test]
    public function aZeroRatedCodeIsNotPostedAtAll(): void
    {
        $entry = $this->post(new OrderTotals(Money::of('100.00', 'GBP'), [
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
        ]));

        self::assertSame(2, $entry->lines->count());
        self::assertSame('deferred_revenue', $entry->lines->at(1)->account->code);
    }

    #[Test]
    public function anOrderThatIsEntirelyTaxDefersNothing(): void
    {
        $entry = $this->post(new OrderTotals(Money::of('20.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        self::assertSame(2, $entry->lines->count());
        self::assertSame('accounts_receivable', $entry->lines->at(0)->account->code);
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(1)->account->code);
    }

    private function post(OrderTotals $totals): JournalEntry
    {
        return new DeferredRevenuePlacementPolicy()
            ->postPlacement(
                JournalSource::fromEvent('billing.order.placed:order-accrual'),
                Instant::of(1_750_000_000),
                $totals,
                new DefaultChartOfAccounts(),
            )
            ->expect('these totals must post an entry');
    }
}
