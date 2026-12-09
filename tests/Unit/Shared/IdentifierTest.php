<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Identifier::class)]
#[CoversClass(IdempotencyKey::class)]
#[CoversClass(TenantId::class)]
#[CoversClass(Provider::class)]
final class IdentifierTest extends TestCase
{
    #[Test]
    public function itExposesItsValue(): void
    {
        self::assertSame(
            'abc',
            IdempotencyKey::fromString('abc')->toString(),
            'The identifier should expose the string it was built from.',
        );
    }

    #[Test]
    public function itIsEqualToTheSameTypeAndValue(): void
    {
        self::assertTrue(
            IdempotencyKey::fromString('abc')->equals(IdempotencyKey::fromString('abc')),
            'Identifiers of the same concrete type and value should be equal.',
        );
    }

    #[Test]
    public function itDiffersByValue(): void
    {
        self::assertFalse(
            IdempotencyKey::fromString('abc')->equals(IdempotencyKey::fromString('xyz')),
            'Identifiers with different values should not be equal.',
        );
    }

    #[Test]
    public function itDiffersByConcreteTypeEvenWithTheSameValue(): void
    {
        self::assertFalse(
            TenantId::fromString('shared')->equals(Provider::fromString('shared')),
            'Identifiers of different concrete types must never be equal, even sharing a value.',
        );
    }

    #[Test]
    public function itIsSymmetricAcrossDifferentIdentifierTypes(): void
    {
        $tenant = TenantId::fromString('shared');
        $provider = Provider::fromString('shared');

        self::assertSame(
            $tenant->equals($provider),
            $provider->equals($tenant),
            'Identifier equality must answer the same in both directions.',
        );
    }

    #[Test]
    public function itRejectsAnEmptyValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        IdempotencyKey::fromString('');
    }

    #[Test]
    public function theSingleTenantNullObjectIsStable(): void
    {
        self::assertSame(
            'single-tenant',
            TenantId::single()->toString(),
            'The single-tenant null object must keep a stable wire value.',
        );
        self::assertTrue(TenantId::single()->equals(TenantId::single()), 'Two single-tenant ids should be equal.');
    }
}
