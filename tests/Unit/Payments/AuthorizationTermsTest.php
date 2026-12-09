<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuthorizationTerms::class)]
final class AuthorizationTermsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    #[Test]
    public function singleCaptureIsTheConservativeShapeMostCardProgrammesImpose(): void
    {
        $terms = AuthorizationTerms::singleCapture($this->gbp('100.00'));

        self::assertFalse($terms->holdSurvivesPartialCapture);
        self::assertTrue($terms->overcaptureAllowance->isEqualTo($this->gbp('0.00')));
        // The allowance takes the authorization's own currency, so a ceiling can be computed
        // without a second currency argument.
        self::assertSame('GBP', $terms->overcaptureAllowance->getCurrency()->getCurrencyCode());
    }

    #[Test]
    public function aHoldMaySurvivePartialCapture(): void
    {
        $terms = AuthorizationTerms::survivingPartialCapture($this->gbp('100.00'));

        self::assertTrue($terms->holdSurvivesPartialCapture);
        self::assertTrue($terms->overcaptureAllowance->isEqualTo($this->gbp('0.00')));
    }

    #[Test]
    public function theCeilingIsTheAuthorizedAmountPlusTheOvercaptureAllowance(): void
    {
        // Tips and fuel: the programme permits capturing above the amount held.
        $terms = new AuthorizationTerms(false, $this->gbp('15.00'));

        self::assertTrue($terms->ceilingFor($this->gbp('100.00'))->isEqualTo($this->gbp('115.00')));
    }

    #[Test]
    public function withNoAllowanceTheCeilingIsTheAuthorizedAmountItself(): void
    {
        self::assertTrue(
            AuthorizationTerms::singleCapture($this->gbp('100.00'))
                ->ceilingFor($this->gbp('100.00'))
                ->isEqualTo($this->gbp('100.00')),
        );
    }

    #[Test]
    public function aNegativeOvercaptureAllowanceIsRejected(): void
    {
        // A negative allowance would silently lower the ceiling below the amount actually held,
        // which is a partial reversal wearing the wrong name.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An overcapture allowance cannot be negative.');

        new AuthorizationTerms(false, $this->gbp('-0.01'));
    }

    #[Test]
    public function aZeroAllowanceIsAccepted(): void
    {
        self::assertTrue(new AuthorizationTerms(true, $this->gbp('0.00'))->overcaptureAllowance->isZero());
    }
}
