<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WithdrawalState::class)]
final class WithdrawalStateTest extends TestCase
{
    #[Test]
    #[DataProvider('states')]
    public function eachStatePinsItsWireValueAndWhetherItIsFinal(
        WithdrawalState $state,
        string $wire,
        bool $terminal,
    ): void {
        self::assertSame($wire, $state->value);
        self::assertSame($terminal, $state->isTerminal());
    }

    /**
     * @return iterable<string, array{WithdrawalState, string, bool}>
     */
    public static function states(): iterable
    {
        yield 'requested' => [WithdrawalState::Requested, 'requested', false];
        yield 'submitted to the gateway' => [WithdrawalState::SubmittedToGateway, 'submitted_to_gateway', false];
        yield 'paid' => [WithdrawalState::Paid, 'paid', true];
        yield 'failed' => [WithdrawalState::Failed, 'failed', true];
    }

    #[Test]
    public function thereAreExactlyFourStates(): void
    {
        self::assertCount(4, WithdrawalState::cases());
    }
}
