<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgencyReversalSplit::class)]
#[CoversClass(AgencyPlacementId::class)]
final class AgencyReversalSplitTest extends TestCase
{
    #[Test]
    public function itSumsEverythingButTheTaxAndReadsTaxByCode(): void
    {
        $split = self::split('3.30', '0.05', '0.85', [
            new TaxTotal('TAX', Money::of('0.45', 'GBP')),
            new TaxTotal('OTHER', Money::of('0.01', 'GBP')),
        ]);

        self::assertTrue($split->netOfTax()->isEqualTo(Money::of('4.20', 'GBP')));
        self::assertTrue($split->taxFor('TAX')->isEqualTo(Money::of('0.45', 'GBP')));
        self::assertTrue($split->taxFor('OTHER')->isEqualTo(Money::of('0.01', 'GBP')));
        self::assertTrue($split->taxFor('NONE')->isEqualTo(Money::zero('GBP')));
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    #[Test]
    #[DataProvider('invalidSplits')]
    public function anInvalidSplitIsRefused(
        string $onward,
        string $fee,
        string $commission,
        array $taxes,
        string $message,
        string $feeCurrency = 'GBP',
        string $commissionCurrency = 'GBP',
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of($onward, 'GBP'),
            Money::of($fee, $feeCurrency),
            Money::of($commission, $commissionCurrency),
            $taxes,
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: list<TaxTotal>, 4: string, 5?: string, 6?: string}>
     */
    public static function invalidSplits(): iterable
    {
        $single = 'A reversal split must be in a single currency.';
        $negative = 'A reversal split cannot give back a negative amount.';

        yield 'a fee in another currency' => ['1.00', '0.00', '0.00', [], $single, 'EUR'];
        yield 'a commission in another currency' => ['1.00', '0.00', '0.00', [], $single, 'GBP', 'EUR'];
        yield 'tax in another currency' => [
            '1.00',
            '0.00',
            '0.00',
            [new TaxTotal('TAX', Money::of('0.10', 'EUR'))],
            $single,
        ];
        yield 'a negative onward share' => ['-0.01', '0.00', '0.00', [], $negative];
        yield 'a negative fee' => ['1.00', '-0.01', '0.00', [], $negative];
        yield 'a negative commission' => ['1.00', '0.00', '-0.01', [], $negative];
        yield 'negative tax' => ['1.00', '0.00', '0.00', [new TaxTotal('TAX', Money::of('-0.01', 'GBP'))], $negative];
        yield 'a code named twice' => [
            '1.00',
            '0.00',
            '0.00',
            [new TaxTotal('TAX', Money::of('0.10', 'GBP')), new TaxTotal('TAX', Money::of('0.10', 'GBP'))],
            'Tax code TAX appears twice on one reversal split; a breakdown is totalled by code.',
        ];
    }

    #[Test]
    public function aPlacementIsKeyedByItsOrder(): void
    {
        $id = AgencyPlacementId::forOrder(OrderId::fromString('order-7'));

        // Prefixed, so the placement's stream never shares an aggregate-root id with the order's.
        self::assertSame('agency_placement:order-7', $id->toString());
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function split(
        string $onward,
        string $fee,
        string $commission,
        array $taxes = [],
    ): AgencyReversalSplit {
        return new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of($onward, 'GBP'),
            Money::of($fee, 'GBP'),
            Money::of($commission, 'GBP'),
            $taxes,
        );
    }
}
