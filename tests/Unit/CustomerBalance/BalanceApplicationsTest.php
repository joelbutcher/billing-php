<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\CustomerBalance\BalanceApplications;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceApplications::class)]
final class BalanceApplicationsTest extends TestCase
{
    #[Test]
    public function aBalanceThatAppliedNothingKnowsNoApplication(): void
    {
        self::assertNull(BalanceApplications::none()->firstApplied('draw-1', self::order()));
    }

    #[Test]
    public function anApplicationIsRecognisedByItsIdentity(): void
    {
        $applications = BalanceApplications::none();
        $applications->record('draw-1', self::order(), Money::of('30.00', 'GBP'));

        self::assertEquals(Money::of('30.00', 'GBP'), $applications->firstApplied('draw-1', self::order()));
        self::assertNull($applications->firstApplied('draw-2', self::order()));
    }

    #[Test]
    public function theFirstAmountRecordedUnderAnIdentityIsKept(): void
    {
        $applications = BalanceApplications::none();
        $applications->record('draw-1', self::order(), Money::of('30.00', 'GBP'));
        $applications->record('draw-1', self::order(), Money::of('10.00', 'GBP'));

        self::assertEquals(Money::of('30.00', 'GBP'), $applications->firstApplied('draw-1', self::order()));
    }

    #[Test]
    public function anApplicationThatNamesNothingIsNeverRecognised(): void
    {
        $applications = BalanceApplications::none();
        $applications->record(null, self::order(), Money::of('30.00', 'GBP'));

        self::assertNull($applications->firstApplied(null, self::order()));
        self::assertEquals(BalanceApplications::none(), $applications);
    }

    #[Test]
    public function aRecordKeepsEveryApplicationItWasGiven(): void
    {
        $applications = BalanceApplications::none();
        $applications->record('draw-1', self::order(), Money::of('30.00', 'GBP'));
        $applications->record('draw-2', self::order(), Money::of('5.00', 'EUR'));

        self::assertEquals(Money::of('30.00', 'GBP'), $applications->firstApplied('draw-1', self::order()));
        self::assertEquals(Money::of('5.00', 'EUR'), $applications->firstApplied('draw-2', self::order()));
    }

    #[Test]
    public function anIdentityAlreadyAppliedToAnotherOrderIsRefused(): void
    {
        $applications = BalanceApplications::none();
        $applications->record('draw-1', self::order(), Money::of('30.00', 'GBP'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The application "draw-1" was already made to order order-1; it cannot be made to order order-2.',
        );

        $applications->firstApplied('draw-1', OrderId::fromString('order-2'));
    }

    private static function order(): OrderId
    {
        return OrderId::fromString('order-1');
    }
}
