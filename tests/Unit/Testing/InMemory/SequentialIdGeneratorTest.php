<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\InMemory;

use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Str\Byte;

#[CoversNothing]
final class SequentialIdGeneratorTest extends TestCase
{
    #[Test]
    public function successiveCallsProduceDistinctIds(): void
    {
        $generator = new SequentialIdGenerator();

        self::assertNotSame($generator->ulid(), $generator->ulid());
    }

    #[Test]
    public function idsAreLexicographicallySortableInGenerationOrder(): void
    {
        $generator = new SequentialIdGenerator();

        $first = $generator->ulid();
        $second = $generator->ulid();

        self::assertLessThan(0, Byte\compare($first, $second));
    }

    #[Test]
    public function everyIdIsAUlidWidthCrockfordString(): void
    {
        $generator = new SequentialIdGenerator();

        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $generator->ulid());
    }

    #[Test]
    public function theSequenceIsDeterministicAcrossInstances(): void
    {
        self::assertSame(new SequentialIdGenerator()->ulid(), new SequentialIdGenerator()->ulid());
    }

    #[Test]
    public function theStartingOrdinalIsConfigurable(): void
    {
        $default = new SequentialIdGenerator();
        $default->ulid();

        self::assertSame($default->ulid(), new SequentialIdGenerator(from: 2)->ulid());
    }
}
