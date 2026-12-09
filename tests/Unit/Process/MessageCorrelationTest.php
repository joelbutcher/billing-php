<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(MessageCorrelation::class)]
final class MessageCorrelationTest extends TestCase
{
    private static function type(): ProcessType
    {
        return ProcessType::fromString('order_settlement');
    }

    /**
     * @param array<string, mixed> $headers
     */
    private static function message(array $headers): Message
    {
        return new Message(new stdClass(), $headers);
    }

    #[Test]
    public function itDerivesTheStateKeyFromTheTenantAndCorrelationHeaders(): void
    {
        $key = MessageCorrelation::keyFor(self::type(), self::message([
            MessageHeaders::TENANT_ID => 'acme',
            MessageHeaders::CORRELATION_ID => 'corr-1',
        ]));

        self::assertSame('16:order_settlement4:acme6:corr-10:', $key->key());
        self::assertSame('acme', $key->tenant->value);
        self::assertSame('corr-1', $key->correlation->value);
        self::assertTrue($key->type->equals(self::type()));
    }

    #[Test]
    public function itIgnoresEveryOtherHeaderIncludingThePayload(): void
    {
        $key = MessageCorrelation::keyFor(self::type(), self::message([
            MessageHeaders::TENANT_ID => 'acme',
            MessageHeaders::CORRELATION_ID => 'corr-1',
            MessageHeaders::CAUSATION_ID => 'cause-9',
            MessageHeaders::ACTOR => 'someone',
        ]));

        self::assertSame('16:order_settlement4:acme6:corr-10:', $key->key());
    }

    #[Test]
    public function aDifferentCorrelationHeaderCanBeNamed(): void
    {
        $key = MessageCorrelation::keyFor(
            self::type(),
            self::message([
                MessageHeaders::TENANT_ID => 'acme',
                MessageHeaders::CORRELATION_ID => 'corr-1',
                MessageHeaders::CAUSATION_ID => 'cause-9',
            ]),
            MessageHeaders::CAUSATION_ID,
        );

        self::assertSame('16:order_settlement4:acme7:cause-90:', $key->key());
    }

    /**
     * @return iterable<non-empty-string, array{mixed}>
     */
    public static function unusableHeaderValues(): iterable
    {
        yield 'absent' => [null];
        yield 'empty string' => [''];
        yield 'integer' => [42];
        yield 'float' => [1.5];
        yield 'boolean' => [true];
        yield 'array' => [['acme']];
    }

    #[Test]
    #[DataProvider('unusableHeaderValues')]
    public function aMessageWithoutAUsableTenantHeaderCannotBeCorrelated(mixed $value): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot be correlated: message header "tenant_id" must be a non-empty string.',
        );

        MessageCorrelation::keyFor(self::type(), self::message([
            MessageHeaders::TENANT_ID => $value,
            MessageHeaders::CORRELATION_ID => 'corr-1',
        ]));
    }

    #[Test]
    #[DataProvider('unusableHeaderValues')]
    public function aMessageWithoutAUsableCorrelationHeaderCannotBeCorrelated(mixed $value): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot be correlated: message header "correlation_id" must be a non-empty string.',
        );

        MessageCorrelation::keyFor(self::type(), self::message([
            MessageHeaders::TENANT_ID => 'acme',
            MessageHeaders::CORRELATION_ID => $value,
        ]));
    }

    #[Test]
    public function theTenantIsCheckedBeforeTheCorrelation(): void
    {
        // Both headers are missing: the tenant partition is the outer scope, so it
        // is the failure the operator is told about first.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A process cannot be correlated: message header "tenant_id" must be a non-empty string.',
        );

        MessageCorrelation::keyFor(self::type(), self::message([]));
    }
}
