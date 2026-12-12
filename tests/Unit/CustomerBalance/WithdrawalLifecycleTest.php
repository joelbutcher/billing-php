<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Core\CustomerBalance\WithdrawalLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Iter;

#[CoversClass(WithdrawalLifecycle::class)]
final class WithdrawalLifecycleTest extends TestCase
{
    #[Test]
    #[DataProvider('everyMove')]
    public function onlyTheDocumentedMovesAreAllowed(WithdrawalState $from, WithdrawalState $to, bool $allowed): void
    {
        self::assertSame($allowed, WithdrawalLifecycle::canTransition($from, $to));
    }

    /**
     * @return iterable<string, array{WithdrawalState, WithdrawalState, bool}>
     */
    public static function everyMove(): iterable
    {
        $allowed = [
            'requested>submitted_to_gateway',
            'requested>failed',
            'submitted_to_gateway>paid',
            'submitted_to_gateway>failed',
        ];

        foreach (WithdrawalState::cases() as $from) {
            foreach (WithdrawalState::cases() as $to) {
                $move = "{$from->value}>{$to->value}";

                yield $move => [$from, $to, Iter\contains($allowed, $move)];
            }
        }
    }
}
