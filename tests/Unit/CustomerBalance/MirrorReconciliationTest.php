<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Core\CustomerBalance\MirrorReconciliation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MirrorReconciliation::class)]
final class MirrorReconciliationTest extends TestCase
{
    #[Test]
    #[DataProvider('driftCases')]
    public function hasDriftedIsTrueOnlyWhenTheIngestedAmountExceedsTheMirror(
        string $ingested,
        string $mirrorBefore,
        bool $expected,
    ): void {
        self::assertSame($expected, MirrorReconciliation::hasDrifted(
            Money::of($ingested, 'GBP'),
            Money::of($mirrorBefore, 'GBP'),
        ));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function driftCases(): iterable
    {
        yield 'above the mirror drifts' => ['100.00', '50.00', true];
        yield 'equal to the mirror does not drift' => ['50.00', '50.00', false];
        yield 'below the mirror does not drift' => ['40.00', '50.00', false];
    }

    #[Test]
    #[DataProvider('disagreementCases')]
    public function disagreesIsTrueOnlyWhenTheReportedBalanceDiffersFromTheMirror(
        string $reported,
        string $mirrored,
        bool $expected,
    ): void {
        self::assertSame($expected, MirrorReconciliation::disagrees(
            Money::of($reported, 'GBP'),
            Money::of($mirrored, 'GBP'),
        ));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function disagreementCases(): iterable
    {
        yield 'equal agrees' => ['50.00', '50.00', false];
        yield 'higher disagrees' => ['50.01', '50.00', true];
        yield 'lower disagrees' => ['49.99', '50.00', true];
    }
}
