<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderAdvancePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(LenderAdvancePolicy::class)]
final class LenderAdvancePolicyTest extends TestCase
{
    private static function lender(): Provider
    {
        return Provider::fromString('acme_lender');
    }

    private static function ref(string $provider = 'acme_lender'): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), 'statement_line', 'line_1');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /**
     * @param string ...$orders
     *
     * @return Vector<OrderId>
     */
    private static function orders(string ...$orders): Vector
    {
        $ids = [];

        foreach ($orders as $order) {
            $ids[] = OrderId::fromString($order);
        }

        return new Vector($ids);
    }

    // --- Funding ----------------------------------------------------------------

    #[Test]
    public function anAdvanceFromItsOwnLenderForDistinctOrdersIsFundable(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1', 'order-2'),
            self::gbp('0.01'),
            self::ref(),
        );
    }

    #[Test]
    public function aZeroAdvanceIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must be strictly positive.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders('order-1'), self::gbp('0.00'), self::ref());
    }

    #[Test]
    public function aNegativeAdvanceIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must be strictly positive.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders('order-1'), self::gbp('-1.00'), self::ref());
    }

    #[Test]
    public function anAdvanceForNoOrderIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must pay for at least one order.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders(), self::gbp('900.00'), self::ref());
    }

    #[Test]
    public function anAdvanceNamingAnOrderTwiceIsRefused(): void
    {
        // Sharing it out would offer the same obligation twice, which no funding plan accepts.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance cannot name order order-1 twice.');

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1', 'order-2', 'order-1'),
            self::gbp('900.00'),
            self::ref(),
        );
    }

    #[Test]
    public function anAdvanceWhoseReferenceNamesAnotherLenderIsRefused(): void
    {
        // The reference's provider picks the lender_clearing account the advance posts to.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The advance reference names other_lender, but the advance is from acme_lender.');

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1'),
            self::gbp('900.00'),
            self::ref('other_lender'),
        );
    }

    // --- Commission -------------------------------------------------------------

    #[Test]
    public function aCommissionInTheAdvanceCurrencyFromTheLenderIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertCommission(self::lender(), self::gbp('900.00'), self::gbp('0.01'), self::ref());
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedCommissions(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A commission must be strictly positive.'];
        yield 'negative' => [self::gbp('-5.00'), self::ref(), 'A commission must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A commission must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The commission reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedCommissions')]
    public function aMalformedCommissionIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertCommission(self::lender(), self::gbp('900.00'), $amount, $ref);
    }

    // --- Commission clawback ----------------------------------------------------

    #[Test]
    public function commissionCanBeTakenBackUpToExactlyWhatWasRecorded(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('60.00'),
            self::gbp('40.00'),
            self::ref(),
        );
    }

    #[Test]
    public function takingBackMoreCommissionThanWasRecordedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Commission taken back cannot exceed the GBP 100.00 of commission recorded on the advance.',
        );

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('60.00'),
            self::gbp('40.01'),
            self::ref(),
        );
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedCommissionClawbacks(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A commission clawback must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A commission clawback must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The commission clawback reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedCommissionClawbacks')]
    public function aMalformedCommissionClawbackIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('0.00'),
            $amount,
            $ref,
        );
    }

    // --- Returns ----------------------------------------------------------------

    #[Test]
    public function returnsCanGiveBackExactlyTheWholeAdvance(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('500.00'),
            self::gbp('400.00'),
            self::ref(),
            'refund to the lender',
        );
    }

    #[Test]
    public function returnsBeyondTheAdvanceAreRefusedRatherThanCapped(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A clawback of GBP 400.01 would give back more than the GBP 900.00 advanced; GBP 500.00 has gone back already.',
        );

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('500.00'),
            self::gbp('400.01'),
            self::ref(),
            'clawback',
        );
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedReturns(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A refund to the lender must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A refund to the lender must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The refund to the lender reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedReturns')]
    public function aMalformedReturnIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('0.00'),
            $amount,
            $ref,
            'refund to the lender',
        );
    }
}
