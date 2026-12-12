<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use JoelButcher\Billing\Core\Shared\ClassNameMaps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(ClassNameMaps::class)]
final class ClassNameMapsTest extends TestCase
{
    #[Test]
    public function itMergesSeveralMapsPreservingEveryPairInOrder(): void
    {
        $merged = ClassNameMaps::merge([
            stdClass::class => 'billing.order.placed',
            Identifier::class => 'billing.order_id',
        ], [
            ExternalRef::class => 'billing.order',
        ]);

        self::assertSame(
            [
                stdClass::class => 'billing.order.placed',
                Identifier::class => 'billing.order_id',
                ExternalRef::class => 'billing.order',
            ],
            $merged,
        );
    }

    #[Test]
    public function mergingNothingYieldsAnEmptyMap(): void
    {
        self::assertSame([], ClassNameMaps::merge());
    }

    #[Test]
    public function itRejectsAClassMappedTwiceAcrossMaps(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Class ' . stdClass::class . ' is mapped more than once.');

        ClassNameMaps::merge([stdClass::class => 'billing.order.placed'], [stdClass::class => 'billing.order']);
    }

    #[Test]
    public function itRejectsAClassMappedTwiceEvenToTheSameName(): void
    {
        // A spread would let the second entry pass silently; the duplicate is still a wiring mistake.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is mapped more than once');

        ClassNameMaps::merge([stdClass::class => 'billing.order'], [stdClass::class => 'billing.order']);
    }

    #[Test]
    public function itRejectsANameClaimedByTwoClasses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Stored name "billing.order" is claimed by both ' . stdClass::class . ' and ' . ExternalRef::class . '.',
        );

        ClassNameMaps::merge([stdClass::class => 'billing.order'], [ExternalRef::class => 'billing.order']);
    }
}
