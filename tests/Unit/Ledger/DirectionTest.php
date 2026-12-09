<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Direction::class)]
final class DirectionTest extends TestCase
{
    #[Test]
    public function forwardPostsThePairAsDeclared(): void
    {
        $pair = $this->pair();

        self::assertSame($pair, Direction::Forward->orient($pair));
    }

    #[Test]
    public function reversePostsTheSameTwoAccountsWithTheSidesSwapped(): void
    {
        $oriented = Direction::Reverse->orient($this->pair());

        self::assertSame('gateway_clearing:stripe', $oriented->debit->code);
        self::assertSame('gateway_fees:stripe', $oriented->credit->code);
    }

    private function pair(): AccountPair
    {
        return new AccountPair(
            new AccountReference(AccountType::Expense, 'gateway_fees:stripe'),
            new AccountReference(AccountType::Asset, 'gateway_clearing:stripe'),
        );
    }
}
