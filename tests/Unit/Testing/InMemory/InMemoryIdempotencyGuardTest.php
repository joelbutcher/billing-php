<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\InMemory;

use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Testing\InMemory\InMemoryIdempotencyGuard;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class InMemoryIdempotencyGuardTest extends TestCase
{
    #[Test]
    public function theFirstClaimOfAKeyWins(): void
    {
        $guard = new InMemoryIdempotencyGuard();

        self::assertTrue($guard->claim(IdempotencyKey::fromString('evt-1')));
    }

    #[Test]
    public function reclaimingTheSameKeyLoses(): void
    {
        $guard = new InMemoryIdempotencyGuard();
        $guard->claim(IdempotencyKey::fromString('evt-1'));

        self::assertFalse($guard->claim(IdempotencyKey::fromString('evt-1')));
    }

    #[Test]
    public function distinctKeysEachWinTheirFirstClaim(): void
    {
        $guard = new InMemoryIdempotencyGuard();

        self::assertTrue($guard->claim(IdempotencyKey::fromString('evt-1')));
        self::assertTrue($guard->claim(IdempotencyKey::fromString('evt-2')));
    }

    #[Test]
    public function claimedKeysAreInspectable(): void
    {
        $guard = new InMemoryIdempotencyGuard();
        $guard->claim(IdempotencyKey::fromString('evt-1'));

        self::assertTrue($guard->hasClaimed(IdempotencyKey::fromString('evt-1')));
        self::assertFalse($guard->hasClaimed(IdempotencyKey::fromString('evt-2')));
    }

    #[Test]
    public function inspectingDoesNotClaim(): void
    {
        $guard = new InMemoryIdempotencyGuard();

        self::assertFalse($guard->hasClaimed(IdempotencyKey::fromString('evt-1')));
        self::assertTrue($guard->claim(IdempotencyKey::fromString('evt-1')));
    }
}
