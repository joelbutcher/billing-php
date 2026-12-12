<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(DiscountSnapshot::class)]
final class DiscountSnapshotTest extends TestCase
{
    #[Test]
    public function itSnapshotsACouponBackedDiscount(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');
        $discount = new DiscountSnapshot(Some($ref), 'Launch 10%', DiscountKind::Percentage, Money::of('10.00', 'GBP'));

        self::assertTrue($discount->externalDiscountRef->isSome());
        self::assertSame('Launch 10%', $discount->label);
        self::assertSame(DiscountKind::Percentage, $discount->kind);
        self::assertTrue(Money::of('10.00', 'GBP')->isEqualTo($discount->appliedAmount));
    }

    #[Test]
    public function itSupportsADiscountWithNoCouponReference(): void
    {
        $discount = new DiscountSnapshot(None(), 'Goodwill', DiscountKind::Fixed, Money::of('5.00', 'GBP'));

        self::assertTrue($discount->externalDiscountRef->isNone());
    }

    #[Test]
    public function itRejectsAnEmptyLabel(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscountSnapshot(None(), '', DiscountKind::Fixed, Money::of('5.00', 'GBP'));
    }

    #[Test]
    public function itRejectsANegativeAppliedAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DiscountSnapshot(None(), 'Bad', DiscountKind::Fixed, Money::of('-1.00', 'GBP'));
    }

    #[Test]
    public function itAcceptsAZeroAppliedAmount(): void
    {
        $discount = new DiscountSnapshot(None(), 'Zero', DiscountKind::Fixed, Money::of('0.00', 'GBP'));

        self::assertTrue($discount->appliedAmount->isZero());
    }

    #[Test]
    public function itIsEqualOnlyWhenEveryComponentMatches(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');
        $base = new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP'));

        self::assertTrue($base->equals(
            new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP')),
        ));
        self::assertFalse(
            $base->equals(new DiscountSnapshot(None(), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP'))),
            'A differing coupon reference presence must differ.',
        );
        self::assertFalse(
            $base->equals(
                new DiscountSnapshot(Some($ref), 'Other', DiscountKind::Percentage, Money::of('10.00', 'GBP')),
            ),
            'A differing label must differ.',
        );
        self::assertFalse(
            $base->equals(new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Fixed, Money::of('10.00', 'GBP'))),
            'A differing kind must differ.',
        );
        self::assertFalse(
            $base->equals(
                new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Percentage, Money::of('11.00', 'GBP')),
            ),
            'A differing applied amount must differ.',
        );
    }

    #[Test]
    public function twoCouponlessDiscountsWithMatchingFieldsAreEqual(): void
    {
        $a = new DiscountSnapshot(None(), 'Goodwill', DiscountKind::Fixed, Money::of('5.00', 'GBP'));
        $b = new DiscountSnapshot(None(), 'Goodwill', DiscountKind::Fixed, Money::of('5.00', 'GBP'));

        self::assertTrue($a->equals($b), 'Two discounts that both lack a coupon reference must still compare equal.');
    }

    #[Test]
    public function equalityComparesCouponReferencesByValue(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE10');
        $other = new ExternalRef(Provider::fromString('stripe'), 'coupon', 'SAVE20');
        $base = new DiscountSnapshot(Some($ref), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP'));

        self::assertFalse(
            $base->equals(
                new DiscountSnapshot(Some($other), 'Launch', DiscountKind::Percentage, Money::of('10.00', 'GBP')),
            ),
            'A differing coupon reference value must differ.',
        );
    }
}
