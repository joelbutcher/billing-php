<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(EndingReason::class)]
final class EndingReasonTest extends TestCase
{
    #[Test]
    public function theBuiltInReasonsAreStoredAndNeverChange(): void
    {
        self::assertSame('cancelled', EndingReason::cancelled()->value);
        self::assertSame('settled_early', EndingReason::settledEarly()->value);
        self::assertSame('defaulted', EndingReason::defaulted()->value);
    }

    #[Test]
    public function aConsumersOwnReasonRoundTrips(): void
    {
        self::assertSame('written_off_by_lender', EndingReason::fromString('written_off_by_lender')->value);
        self::assertSame('stage2', EndingReason::fromString('stage2')->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedReasons(): iterable
    {
        yield 'empty' => [''];
        yield 'words and capitals' => ['Not Snake'];
        yield 'a leading digit' => ['2nd_default'];
        yield 'a leading underscore' => ['_cancelled'];
        yield 'a trailing newline' => ["cancelled\n"];
    }

    #[Test]
    #[DataProvider('malformedReasons')]
    public function aReasonThatIsNotLowerSnakeCaseIsRefused(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a lower_snake_case name');

        EndingReason::fromString($value);
    }

    #[Test]
    public function reasonsAreEqualByValue(): void
    {
        self::assertTrue(EndingReason::cancelled()->equals(EndingReason::fromString('cancelled')));
        self::assertFalse(EndingReason::cancelled()->equals(EndingReason::defaulted()));
    }
}
