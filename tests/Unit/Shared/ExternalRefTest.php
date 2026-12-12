<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ExternalRef::class)]
final class ExternalRefTest extends TestCase
{
    #[Test]
    public function itIsEqualWhenProviderTypeAndIdAllMatch(): void
    {
        self::assertTrue(
            $this->ref('stripe', 'charge', 'ch_1')->equals($this->ref('stripe', 'charge', 'ch_1')),
            'References with the same provider, type and id should be equal.',
        );
    }

    #[Test]
    public function itDiffersWhenAnyComponentDiffers(): void
    {
        $base = $this->ref('stripe', 'charge', 'ch_1');

        self::assertFalse($base->equals($this->ref('adyen', 'charge', 'ch_1')), 'A different provider should differ.');
        self::assertFalse($base->equals($this->ref('stripe', 'refund', 'ch_1')), 'A different type should differ.');
        self::assertFalse($base->equals($this->ref('stripe', 'charge', 'ch_2')), 'A different id should differ.');
    }

    #[Test]
    public function itRejectsAnEmptyType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->ref('stripe', '', 'ch_1');
    }

    #[Test]
    public function itRejectsAnEmptyId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->ref('stripe', 'charge', '');
    }

    private function ref(string $provider, string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), $type, $id);
    }
}
