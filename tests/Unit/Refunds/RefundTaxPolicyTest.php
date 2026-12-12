<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRejectionReason;
use JoelButcher\Billing\Core\Refunds\RefundTaxPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(RefundTaxPolicy::class)]
final class RefundTaxPolicyTest extends TestCase
{
    #[Test]
    public function aRefundWithNoPositionAndNoTaxFits(): void
    {
        self::assertTrue(RefundTaxPolicy::refusal(self::gbp('12.00'), [], None())->isNone());
    }

    #[Test]
    public function taxWithoutAPositionIsRefused(): void
    {
        self::assertRefused('A refund can state tax only against the position of the line it reverses.', RefundTaxPolicy::refusal(
            self::gbp('12.00'),
            [self::vat('2.00')],
            None(),
        ));
    }

    #[Test]
    public function aRefundWithinTheLinesNetAndBucketsFits(): void
    {
        self::assertTrue(
            RefundTaxPolicy::refusal(self::gbp('12.00'), [self::vat('2.00')], Some(self::position()))->isNone(),
        );
    }

    #[Test]
    public function aRefundThatClearsTheLineAndItsTaxFits(): void
    {
        self::assertTrue(
            RefundTaxPolicy::refusal(self::gbp('120.00'), [self::vat('20.00')], Some(self::position()))->isNone(),
        );
    }

    #[Test]
    public function theNetIsTheAmountLessEveryTaxStated(): void
    {
        // 112.00 less 20.00 VAT and 2.00 LEVY is 90.00 net: within the line. Counting only
        // one code would put the net at 92.00 or 110.00, and taking none at 112.00.
        self::assertTrue(
            RefundTaxPolicy::refusal(
                self::gbp('112.00'),
                [self::vat('20.00'), new TaxTotal('LEVY', self::gbp('2.00'))],
                Some(self::position(withLevy: true)),
            )->isNone(),
        );
        self::assertRefused('Cannot credit 100.01 GBP against line line-1: that is more than the 100.00 GBP still creditable on it.', RefundTaxPolicy::refusal(
            self::gbp('122.01'),
            [self::vat('20.00'), new TaxTotal('LEVY', self::gbp('2.00'))],
            Some(self::position(withLevy: true)),
        ));
    }

    #[Test]
    public function aRefundThatIsAllTaxIsRefused(): void
    {
        self::assertRefused('Cannot credit 0.00 GBP: a credit must be strictly positive, and a negative one is a charge that '
        . 'belongs on its own document.', RefundTaxPolicy::refusal(
            self::gbp('2.00'),
            [self::vat('2.00')],
            Some(self::position()),
        ));
    }

    #[Test]
    public function aRefundOverTheLinesRemainingNetIsRefused(): void
    {
        self::assertRefused('Cannot credit 100.01 GBP against line line-1: that is more than the 100.00 GBP still creditable on it.', RefundTaxPolicy::refusal(
            self::gbp('102.01'),
            [self::vat('2.00')],
            Some(self::position()),
        ));
    }

    #[Test]
    public function taxOverTheBucketIsRefused(): void
    {
        self::assertRefused('Cannot credit 25.00 GBP of tax under VAT against line line-1: that is more than the 20.00 GBP still '
        . 'creditable under it.', RefundTaxPolicy::refusal(
            self::gbp('30.00'),
            [self::vat('25.00')],
            Some(self::position()),
        ));
    }

    #[Test]
    public function aClearingRefundThatLeavesTaxIsRefused(): void
    {
        self::assertRefused('Crediting the rest of line line-1 would leave 0.01 GBP of tax under VAT uncredited; a credit that '
        . 'clears the line must clear each of its tax buckets.', RefundTaxPolicy::refusal(
            self::gbp('119.99'),
            [self::vat('19.99')],
            Some(self::position()),
        ));
    }

    #[Test]
    public function taxInAnotherCurrencyIsRefusedRatherThanThrown(): void
    {
        self::assertRefused('The credited tax currency must match the order currency GBP.', RefundTaxPolicy::refusal(
            self::gbp('12.00'),
            [new TaxTotal('VAT', Money::of('2.00', 'EUR'))],
            Some(self::position()),
        ));
    }

    #[Test]
    public function aTaxInAnotherCurrencyLeavesTheRestOfTheTaxOutOfTheNet(): void
    {
        // 101.00 less the 2.00 LEVY is 99.00 net, within the line, so the EUR tax is
        // refused by name. Stopping at the EUR tax would leave 101.00 net and report
        // the net as over the line instead.
        self::assertRefused('The credited tax currency must match the order currency GBP.', RefundTaxPolicy::refusal(
            self::gbp('101.00'),
            [new TaxTotal('VAT', Money::of('1.00', 'EUR')), new TaxTotal('LEVY', self::gbp('2.00'))],
            Some(self::position(withLevy: true)),
        ));
    }

    #[Test]
    public function aPositionBoundsAnUntaxedRefund(): void
    {
        self::assertRefused('Cannot credit 100.01 GBP against line line-1: that is more than the 100.00 GBP still creditable on it.', RefundTaxPolicy::refusal(
            self::gbp('100.01'),
            [],
            Some(self::position()),
        ));
    }

    /**
     * @param Option<RefundRejection> $refusal
     */
    private static function assertRefused(string $message, Option $refusal): void
    {
        $rejection = $refusal->expect('a refusal');

        self::assertSame(RefundRejectionReason::TaxExceedsRelievable, $rejection->reason);
        self::assertSame($message, $rejection->message);
    }

    private static function position(bool $withLevy = false): CreditableLine
    {
        $taxes = [new CreditableTax('VAT', self::gbp('20.00'), self::gbp('0.00'))];

        if ($withLevy) {
            $taxes[] = new CreditableTax('LEVY', self::gbp('2.00'), self::gbp('0.00'));
        }

        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(1_750_000_000)),
            self::gbp('100.00'),
            self::gbp('0.00'),
            $taxes,
        );
    }

    private static function vat(string $amount): TaxTotal
    {
        return new TaxTotal('VAT', self::gbp($amount));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
