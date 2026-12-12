<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(JournalEntry::class)]
final class JournalEntryReversalTest extends TestCase
{
    #[Test]
    public function aReversalFlipsEverySideAndKeepsEveryAmount(): void
    {
        $reversal = $this->placement()->reversedAs(
            JournalSource::fromEvent('order-1.placement-reversed'),
            Instant::of(1_750_000_500),
        );

        self::assertSame(3, $reversal->lines->count(), 'A reversal has the same lines, the other way round.');

        self::assertSame(JournalSide::Credit, $reversal->lines->at(0)->side);
        self::assertSame('accounts_receivable', $reversal->lines->at(0)->account->code);
        self::assertTrue($reversal->lines->at(0)->amount->isEqualTo(Money::of('120.00', 'GBP')));

        self::assertSame(JournalSide::Debit, $reversal->lines->at(1)->side);
        self::assertSame('revenue', $reversal->lines->at(1)->account->code);

        self::assertSame(JournalSide::Debit, $reversal->lines->at(2)->side);
        self::assertSame('tax_liability:VAT_STD', $reversal->lines->at(2)->account->code);
    }

    #[Test]
    public function aReversalCarriesItsOwnSourceAndItsOwnTimestamp(): void
    {
        // The reversal is a new posting on the date it was decided, not a rewrite
        // of the original: the ledger records one entry per source, and history is
        // corrected by adding to it.
        $source = JournalSource::fromEvent('order-1.placement-reversed');
        $reversal = $this->placement()->reversedAs($source, Instant::of(1_750_000_500));

        self::assertTrue($reversal->source->equals($source));
        self::assertTrue($reversal->occurredAt->isEqualTo(Instant::of(1_750_000_500)));
    }

    #[Test]
    public function reversingTwiceReturnsToTheOriginalPosting(): void
    {
        $original = $this->placement();
        $back = $original->reversedAs(JournalSource::fromEvent('a'), Instant::of(1))->reversedAs(
            JournalSource::fromEvent('b'),
            Instant::of(2),
        );

        foreach ($original->lines as $index => $line) {
            self::assertSame($line->side, $back->lines->at($index)->side);
            self::assertSame($line->account->code, $back->lines->at($index)->account->code);
        }
    }

    #[Test]
    public function anEntryCannotBeItsOwnReversal(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A reversing entry must carry its own source, not the source it reverses.');

        $this->placement()->reversedAs(JournalSource::fromEvent('order-1.placed'), Instant::of(1_750_000_500));
    }

    #[Test]
    public function aTransactionBackedEntryReversesUnderItsOwnTransaction(): void
    {
        $entry = JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit($this->account('gateway_clearing:stripe', AccountType::Asset), $this->gbp('90.00')),
                JournalLine::credit($this->account('accounts_receivable', AccountType::Asset), $this->gbp('90.00')),
            ]),
        );

        $reversal = $entry->reversedAs(
            JournalSource::fromTransaction(TransactionId::fromString('txn-2')),
            Instant::of(1_750_000_500),
        );

        self::assertTrue($reversal->source->isTransaction());
        self::assertSame(JournalSide::Credit, $reversal->lines->at(0)->side);
    }

    private function placement(): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromEvent('order-1.placed'), Instant::of(1_750_000_000), new Vector([
            JournalLine::debit($this->account('accounts_receivable', AccountType::Asset), $this->gbp('120.00')),
            JournalLine::credit($this->account('revenue', AccountType::Income), $this->gbp('100.00')),
            JournalLine::credit($this->account('tax_liability:VAT_STD', AccountType::Liability), $this->gbp('20.00')),
        ]));
    }

    private function account(string $code, AccountType $type): AccountReference
    {
        return new AccountReference($type, $code);
    }

    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
