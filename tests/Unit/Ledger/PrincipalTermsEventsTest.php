<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the stored bytes of the two principal-terms events. Both shapes are
 * permanent: a later key may be added with a default, but none here may change.
 */
#[CoversClass(TaxPassThroughElected::class)]
#[CoversClass(TaxPassThroughRevoked::class)]
final class PrincipalTermsEventsTest extends TestCase
{
    #[Test]
    public function anElectionStoresItsCodeAndInstantAndRoundTrips(): void
    {
        $event = new TaxPassThroughElected('TAX', Instant::of(1_798_761_600, 7));
        $bytes = ['code' => 'TAX', 'effective_from' => ['second' => 1_798_761_600, 'nano' => 7]];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, TaxPassThroughElected::fromPayload($bytes));
    }

    #[Test]
    public function aRevocationStoresItsCodeAndInstantAndRoundTrips(): void
    {
        $event = new TaxPassThroughRevoked('TAX', Instant::of(1_830_297_600, 3));
        $bytes = ['code' => 'TAX', 'effective_from' => ['second' => 1_830_297_600, 'nano' => 3]];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, TaxPassThroughRevoked::fromPayload($bytes));
    }
}
