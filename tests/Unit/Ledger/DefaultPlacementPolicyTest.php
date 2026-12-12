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
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PlacementEntry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlacementEntry::class)]
#[CoversClass(DefaultPlacementPolicy::class)]
final class DefaultPlacementPolicyTest extends TestCase
{
    #[Test]
    public function itPostsReceivableAgainstRevenueFromTheEventSource(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');
        $occurredAt = Instant::of(1_750_000_000);

        $entry = $this->post(new OrderTotals(Money::of('90.00', 'GBP'), []), $source, $occurredAt);

        self::assertTrue($entry->source->equals($source), 'The entry must carry the placement event source.');
        self::assertFalse($entry->source->isTransaction(), 'Placement is never transaction-backed.');
        self::assertTrue($entry->occurredAt->isEqualTo($occurredAt), 'The entry must carry the placement time.');
        self::assertSame(2, $entry->lines->count(), 'An untaxed placement posts exactly one balanced pair.');

        $debit = $entry->lines->at(0);
        $credit = $entry->lines->at(1);

        self::assertSame(JournalSide::Debit, $debit->side, 'The first line must be the debit.');
        self::assertSame('accounts_receivable', $debit->account->code, 'Placement debits accounts receivable.');
        self::assertTrue($debit->amount->isEqualTo(Money::of('90.00', 'GBP')), 'The debit must equal the amount due.');
        self::assertSame(JournalSide::Credit, $credit->side, 'The second line must be the credit.');
        self::assertSame('revenue', $credit->account->code, 'Placement credits revenue on the merchant chart.');
        self::assertTrue(
            $credit->amount->isEqualTo(Money::of('90.00', 'GBP')),
            'An untaxed order credits the whole amount due to revenue.',
        );
    }

    #[Test]
    public function taxIsCreditedToTheAuthorityAndOnlyTheNetReachesRevenue(): void
    {
        $entry = $this->post(new OrderTotals(Money::of('120.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        self::assertSame(3, $entry->lines->count(), 'Receivable, revenue, and one liability per tax code.');

        self::assertSame('accounts_receivable', $entry->lines->at(0)->account->code);
        self::assertTrue(
            $entry->lines->at(0)->amount->isEqualTo(Money::of('120.00', 'GBP')),
            'The customer owes the gross.',
        );

        self::assertSame('revenue', $entry->lines->at(1)->account->code);
        self::assertTrue(
            $entry->lines->at(1)->amount->isEqualTo(Money::of('100.00', 'GBP')),
            'Revenue is the net; the tax was never the business to earn.',
        );

        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(2)->account->code);
        self::assertSame(AccountType::Liability, $entry->lines->at(2)->account->type);
        self::assertSame(JournalSide::Credit, $entry->lines->at(2)->side);
        self::assertTrue($entry->lines->at(2)->amount->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aMixedRateBasketPostsOneLiabilityLinePerCode(): void
    {
        $entry = $this->post(new OrderTotals(Money::of('126.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]));

        self::assertSame(4, $entry->lines->count());
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(2)->account->code);
        self::assertTrue($entry->lines->at(2)->amount->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertSame('tax_liability:VAT_RED', $entry->lines->at(3)->account->code);
        self::assertTrue($entry->lines->at(3)->amount->isEqualTo(Money::of('6.00', 'GBP')));
    }

    #[Test]
    public function aZeroRatedCodeIsNotPostedAtAll(): void
    {
        // A journal line's amount is strictly positive by construction, so a
        // zero-rated code has nothing to post. It stays on the billing.order.placed event
        // — a zero-rated supply is still a reportable one — but the ledger, which
        // only records movement, sees nothing move.
        $entry = $this->post(new OrderTotals(Money::of('100.00', 'GBP'), [
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
        ]));

        self::assertSame(2, $entry->lines->count());
        self::assertSame('revenue', $entry->lines->at(1)->account->code);
        self::assertTrue($entry->lines->at(1)->amount->isEqualTo(Money::of('100.00', 'GBP')));
    }

    #[Test]
    public function aZeroRatedCodeAheadOfARatedOneSkipsOnlyItself(): void
    {
        // A mixed basket of zero-rated food and standard-rated goods: the zero code
        // is passed over, and the standard code after it is still owed to the authority.
        $entry = $this->post(new OrderTotals(Money::of('120.00', 'GBP'), [
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        self::assertSame(3, $entry->lines->count());
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(2)->account->code);
        self::assertTrue($entry->lines->at(2)->amount->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aNegativeTaxCodeTotalDebitsTheLiabilityInsteadOfBeingDropped(): void
    {
        // A recurring invoice can net a signed credit line, with its own tax,
        // against a larger charge. Summed by code the order-wide total can
        // go negative even though the order as a whole nets positive — here an
        // 84.00 net against an 80.00 amount due, because VAT_STD is -4.00 overall.
        // The liability is debited for the credit rather than dropped, or the
        // entry cannot balance.
        $entry = $this->post(new OrderTotals(Money::of('80.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('-4.00', 'GBP')),
        ]));

        self::assertSame(3, $entry->lines->count());

        self::assertSame('accounts_receivable', $entry->lines->at(0)->account->code);
        self::assertTrue($entry->lines->at(0)->amount->isEqualTo(Money::of('80.00', 'GBP')));

        self::assertSame('revenue', $entry->lines->at(1)->account->code);
        self::assertSame(JournalSide::Credit, $entry->lines->at(1)->side);
        self::assertTrue(
            $entry->lines->at(1)->amount->isEqualTo(Money::of('84.00', 'GBP')),
            'Revenue is the net of the amount due and the (negative) tax total.',
        );

        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(2)->account->code);
        self::assertSame(
            JournalSide::Debit,
            $entry->lines->at(2)->side,
            'A negative total relieves the liability rather than adding to it.',
        );
        self::assertTrue(
            $entry->lines->at(2)->amount->isEqualTo(Money::of('4.00', 'GBP')),
            'The journal line amount is strictly positive; the debit side carries the sign.',
        );
    }

    #[Test]
    public function anOrderThatIsEntirelyTaxCreditsNothingToRevenue(): void
    {
        // A wholly inclusive-taxed line nets to zero revenue. Crediting a zero
        // revenue line would throw, and posting it would be a lie either way:
        // nothing was earned.
        $entry = $this->post(new OrderTotals(Money::of('20.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        self::assertSame(2, $entry->lines->count());
        self::assertSame('accounts_receivable', $entry->lines->at(0)->account->code);
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(1)->account->code);
    }

    #[Test]
    public function itPostsNothingWhenAFullyOffsetDocumentCancelsToZero(): void
    {
        // A charge and a signed credit line that cancel exactly: nothing is
        // receivable, nothing is earned, and the tax code nets to zero. The
        // order is still placeable, so absence must be a value rather than a
        // throw — a zero receivable reaching JournalLine::debit() would make
        // such an order placeable but unpostable.
        $entry = new DefaultPlacementPolicy()->postPlacement(
            JournalSource::fromEvent('billing.order.placed:order-offset'),
            Instant::of(1_750_000_000),
            new OrderTotals(Money::zero('GBP'), [new TaxTotal('VAT_STD', Money::zero('GBP'))]),
            new DefaultChartOfAccounts(),
        );

        self::assertTrue($entry->isNone());
    }

    #[Test]
    public function itPostsTheReclassificationWhenNothingIsOwedButTaxCodesStillMove(): void
    {
        // Zero receivable does not mean zero movement: a correction can net the
        // amount due to nothing while shifting tax between codes. Those lines
        // balance each other, so an entry must still be posted — and it must
        // carry no receivable line at all.
        $entry = $this->post(new OrderTotals(Money::zero('GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-20.00', 'GBP')),
        ]));

        self::assertSame(2, $entry->lines->count());
        self::assertSame('tax_liability:VAT_STD', $entry->lines->at(0)->account->code);
        self::assertSame(JournalSide::Credit, $entry->lines->at(0)->side);
        self::assertSame('tax_liability:VAT_RED', $entry->lines->at(1)->account->code);
        self::assertSame(JournalSide::Debit, $entry->lines->at(1)->side);
    }

    private function post(OrderTotals $totals, ?JournalSource $source = null, ?Instant $occurredAt = null): JournalEntry
    {
        return new DefaultPlacementPolicy()
            ->postPlacement(
                $source ?? JournalSource::fromEvent('billing.order.placed:order-1'),
                $occurredAt ?? Instant::of(1_750_000_000),
                $totals,
                new DefaultChartOfAccounts(),
            )
            ->expect('these totals must post an entry');
    }
}
