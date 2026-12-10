<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Ordering\OrderAllocationPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderAllocationPolicy::class)]
final class OrderAllocationPolicyTest extends TestCase
{
    private const string DUE = '100.00';

    #[Test]
    #[DataProvider('validPartialAllocations')]
    public function assertPartialAllocationPassesAboveZeroUpToJustBelowDue(string $allocated): void
    {
        OrderAllocationPolicy::assertPartialAllocation($this->due(), Money::of($allocated, 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string}> */
    public static function validPartialAllocations(): iterable
    {
        yield 'smallest positive' => ['0.01'];
        yield 'just below due' => ['99.99'];
    }

    #[Test]
    #[DataProvider('invalidPartialAllocations')]
    public function assertPartialAllocationThrowsAtZeroOrBelowOrAtOrAboveDue(string $allocated): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A partial allocation must be greater than zero and less than the amount due.');

        OrderAllocationPolicy::assertPartialAllocation($this->due(), Money::of($allocated, 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPartialAllocations(): iterable
    {
        yield 'negative' => ['-0.01'];
        yield 'zero' => ['0.00'];
        yield 'equal to due' => ['100.00'];
        yield 'above due' => ['100.01'];
    }

    #[Test]
    public function assertFullAllocationPassesWhenEqualToDue(): void
    {
        OrderAllocationPolicy::assertFullAllocation($this->due(), Money::of('100.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('unequalAmounts')]
    public function assertFullAllocationThrowsWhenNotEqualToDue(string $allocated): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Marking an order paid requires the allocation to equal the amount due exactly.');

        OrderAllocationPolicy::assertFullAllocation($this->due(), Money::of($allocated, 'GBP'));
    }

    #[Test]
    #[DataProvider('validPartialRefunds')]
    public function assertPartialRefundPassesAboveZeroUpToJustBelowTotal(string $refunded): void
    {
        OrderAllocationPolicy::assertPartialRefund($this->due(), Money::zero('GBP'), Money::of($refunded, 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string}> */
    public static function validPartialRefunds(): iterable
    {
        yield 'smallest positive' => ['0.01'];
        yield 'just below total' => ['99.99'];
    }

    #[Test]
    #[DataProvider('invalidPartialRefunds')]
    public function assertPartialRefundThrowsAtZeroOrAtOrAboveTotal(string $refunded): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A partial refund must be greater than zero and less than the paid total.');

        OrderAllocationPolicy::assertPartialRefund($this->due(), Money::zero('GBP'), Money::of($refunded, 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPartialRefunds(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'equal to total' => ['100.00'];
        yield 'above total' => ['100.01'];
    }

    #[Test]
    public function assertFullRefundPassesWhenEqualToTotal(): void
    {
        OrderAllocationPolicy::assertFullRefund($this->due(), Money::of('40.00', 'GBP'), Money::of('100.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('unequalAmounts')]
    public function assertFullRefundThrowsWhenNotEqualToTotal(string $refunded): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Marking an order refunded requires the refund to equal the paid total exactly.');

        OrderAllocationPolicy::assertFullRefund($this->due(), Money::zero('GBP'), Money::of($refunded, 'GBP'));
    }

    #[Test]
    #[DataProvider('totalsThatDoNotGrow')]
    public function aPartialRefundTotalMustGrowPastWhatWasAlreadyRefunded(string $already): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            "A refunded total only grows: 40.00 is not more than the {$already} already refunded.",
        );

        OrderAllocationPolicy::assertPartialRefund($this->due(), Money::of($already, 'GBP'), Money::of('40.00', 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function totalsThatDoNotGrow(): iterable
    {
        yield 'the same total again' => ['40.00'];
        yield 'a larger earlier total' => ['60.00'];
    }

    #[Test]
    public function aPartialRefundTotalJustAboveWhatWasAlreadyRefundedPasses(): void
    {
        OrderAllocationPolicy::assertPartialRefund($this->due(), Money::of('39.99', 'GBP'), Money::of('40.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aFullRefundOfAnOrderAlreadyMarkedRefundedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A refunded total only grows: 100.00 is not more than the 100.00 already refunded.',
        );

        OrderAllocationPolicy::assertFullRefund($this->due(), Money::of('100.00', 'GBP'), Money::of('100.00', 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function unequalAmounts(): iterable
    {
        yield 'just below' => ['99.99'];
        yield 'just above' => ['100.01'];
    }

    /**
     * @param non-empty-string $refunded
     * @param non-empty-string $allocated
     * @param non-empty-string $expected
     */
    #[Test]
    #[DataProvider('fundingOfARefundedOrder')]
    public function aRefundedOrderKeepsWhatItsNewAllocationDoesNotGiveBack(
        OrderState $from,
        string $refunded,
        string $allocated,
        string $expected,
    ): void {
        self::assertTrue(OrderAllocationPolicy::refundedAfterFunding(
            $from,
            $this->due(),
            Money::of($refunded, 'GBP'),
            Money::of($allocated, 'GBP'),
        )->isEqualTo(Money::of($expected, 'GBP')));
    }

    /** @return iterable<string, array{OrderState, non-empty-string, non-empty-string, non-empty-string}> */
    public static function fundingOfARefundedOrder(): iterable
    {
        yield 'a reversed refund of a refunded order gives all of it back' => [
            OrderState::Refunded,
            '100.00',
            '100.00',
            '0.00',
        ];
        yield 'a reversed refund of a refunded order gives part of it back' => [
            OrderState::Refunded,
            '100.00',
            '30.00',
            '70.00',
        ];
        yield 'a reversed refund of a partially refunded order' => [
            OrderState::PartiallyRefunded,
            '50.00',
            '70.00',
            '30.00',
        ];
        yield 'a chargeback of a partially refunded order leaves its refunds' => [
            OrderState::PartiallyRefunded,
            '30.00',
            '20.00',
            '30.00',
        ];
        yield 'new funding of a partially paid order leaves its refunds' => [
            OrderState::PartiallyPaid,
            '30.00',
            '100.00',
            '30.00',
        ];
        yield 'new funding of an unpaid order leaves its refunds' => [OrderState::Placed, '30.00', '100.00', '30.00'];
    }

    private function due(): Money
    {
        return Money::of(self::DUE, 'GBP');
    }
}
