<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MessageHeaders::class)]
final class MessageHeadersTest extends TestCase
{
    #[Test]
    public function theWireHeaderNamesAreStable(): void
    {
        self::assertSame(
            'tenant_id',
            MessageHeaders::TENANT_ID,
            'The tenant header name is persisted — never change it.',
        );
        self::assertSame(
            'correlation_id',
            MessageHeaders::CORRELATION_ID,
            'The correlation header name is persisted — never change it.',
        );
        self::assertSame(
            'causation_id',
            MessageHeaders::CAUSATION_ID,
            'The causation header name is persisted — never change it.',
        );
        self::assertSame(
            'provider',
            MessageHeaders::PROVIDER,
            'The provider header name is persisted — never change it.',
        );
        self::assertSame('actor', MessageHeaders::ACTOR, 'The actor header name is persisted — never change it.');
    }
}
