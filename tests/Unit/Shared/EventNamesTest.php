<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(EventNames::class)]
final class EventNamesTest extends TestCase
{
    #[Test]
    public function itMergesMapsFromSeveralContexts(): void
    {
        $merged = EventNames::merge([stdClass::class => 'billing.order.placed'], [
            Identifier::class => 'billing.payment.captured',
        ]);

        self::assertSame(
            [stdClass::class => 'billing.order.placed', Identifier::class => 'billing.payment.captured'],
            $merged,
            'Maps from different contexts should merge preserving class => name pairs.',
        );
    }

    #[Test]
    public function itRejectsANameReservedForAnEventTheCoreHasNotShipped(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Serialized event name "billing.balance.shortfall_refused" for stdClass is reserved for an event the core has '
            . 'not shipped.',
        );

        EventNames::merge([stdClass::class => 'billing.balance.shortfall_refused']);
    }

    #[Test]
    public function noShippedEventTakesAReservedName(): void
    {
        self::assertSame(['billing.balance.shortfall_refused'], EventNames::RESERVED);

        foreach (BillingClassNames::map() as $name) {
            self::assertNotContains($name, EventNames::RESERVED);
        }
    }

    #[Test]
    public function itRejectsAClassMappedTwice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('mapped more than once');

        EventNames::merge([stdClass::class => 'billing.order.placed'], [stdClass::class => 'billing.order.cancelled']);
    }

    #[Test]
    public function itRejectsANameClaimedByTwoClasses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('claimed by both');

        EventNames::merge([stdClass::class => 'billing.order.placed'], [ExternalRef::class => 'billing.order.placed']);
    }

    #[Test]
    public function itRejectsANameOutsideTheAggregateDotEventConvention(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('convention');

        EventNames::merge([stdClass::class => 'OrderPlaced']);
    }

    #[Test]
    public function itRejectsANameWithoutTheBillingPrefix(): void
    {
        // Unprefixed, the name would collide with a consumer's own `order.placed` in a shared store.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must follow the billing.{aggregate}.{event} convention');

        EventNames::merge([stdClass::class => 'order.placed']);
    }

    #[Test]
    public function itRejectsANameWithAnEmptyAggregateOrEvent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('convention');

        EventNames::merge([stdClass::class => 'billing..placed']);
    }

    #[Test]
    public function itRejectsANameEndingInANewline(): void
    {
        // A `$` anchor matches before a trailing newline, so "billing.order.placed\n" would pass a check
        // written with it — and be stored as a name no decoder looking up "billing.order.placed" finds.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('convention');

        EventNames::merge([stdClass::class => "billing.order.placed\n"]);
    }
}
