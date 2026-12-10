<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Ordering\OrderLifecycle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Iter;

#[CoversClass(OrderLifecycle::class)]
final class OrderLifecycleTest extends TestCase
{
    /**
     * @return list<array{OrderState, OrderState}>
     */
    private static function allowedEdges(): array
    {
        return [
            [OrderState::Drafted,           OrderState::Placed],
            [OrderState::Drafted,           OrderState::Cancelled],
            [OrderState::Placed,            OrderState::PartiallyPaid],
            [OrderState::Placed,            OrderState::Paid],
            [OrderState::Placed,            OrderState::Cancelled],
            [OrderState::Placed,            OrderState::Expired],
            [OrderState::PartiallyPaid,     OrderState::PartiallyPaid],
            [OrderState::PartiallyPaid,     OrderState::Paid],
            [OrderState::PartiallyPaid,     OrderState::Expired],
            [OrderState::Paid,              OrderState::PartiallyPaid],
            [OrderState::Paid,              OrderState::PartiallyRefunded],
            [OrderState::Paid,              OrderState::Refunded],
            [OrderState::Paid,              OrderState::Completed],
            [OrderState::PartiallyRefunded, OrderState::PartiallyPaid],
            [OrderState::PartiallyRefunded, OrderState::PartiallyRefunded],
            [OrderState::PartiallyRefunded, OrderState::Refunded],
            [OrderState::PartiallyRefunded, OrderState::Paid],
            [OrderState::Refunded,          OrderState::Paid],
            [OrderState::Refunded,          OrderState::PartiallyPaid],
            [OrderState::Completed,         OrderState::PartiallyRefunded],
            [OrderState::Completed,         OrderState::Refunded],
        ];
    }

    /**
     * @return iterable<string, array{OrderState, OrderState, bool}>
     */
    public static function everyPossibleTransition(): iterable
    {
        $allowed = [];
        foreach (self::allowedEdges() as [$from, $to]) {
            $allowed["{$from->value}=>{$to->value}"] = true;
        }

        foreach (OrderState::cases() as $from) {
            foreach (OrderState::cases() as $to) {
                $key = "{$from->value}=>{$to->value}";
                yield $key => [$from, $to, $allowed[$key] ?? false];
            }
        }
    }

    #[Test]
    #[DataProvider('everyPossibleTransition')]
    public function transitionToEnforcesTheLifecycleTableForEveryPair(
        OrderState $from,
        OrderState $to,
        bool $allowed,
    ): void {
        if (!$allowed) {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage("Cannot move an order in the {$from->value} state.");

            OrderLifecycle::transitionTo($from, $to, 'move');

            return;
        }

        OrderLifecycle::transitionTo($from, $to, 'move');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function terminalStatesRejectEveryOutgoingTransition(): void
    {
        foreach ([
            OrderState::Cancelled,
            OrderState::Expired,
        ] as $terminal) {
            foreach (OrderState::cases() as $to) {
                try {
                    OrderLifecycle::transitionTo($terminal, $to, 'move');
                    self::fail("{$terminal->value} must be terminal but allowed a move to {$to->value}.");
                } catch (DomainException $e) {
                    self::assertSame("Cannot move an order in the {$terminal->value} state.", $e->getMessage());
                }
            }
        }
    }

    /**
     * The reversal edge is verb-aware and lives outside {@see everyPossibleTransition()}'s
     * shared table — see the class docblock for why `Paid|PartiallyPaid -> Placed` must not
     * be a `(from, to)` edge reachable from `transitionTo()`.
     */
    #[Test]
    #[DataProvider('fundedStates')]
    public function assertCanReverseAllocationAllowsEveryFundedState(OrderState $from): void
    {
        OrderLifecycle::assertCanReverseAllocation($from);
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{OrderState}> */
    public static function fundedStates(): iterable
    {
        yield 'partially paid' => [OrderState::PartiallyPaid];
        yield 'paid' => [OrderState::Paid];
        yield 'partially refunded' => [OrderState::PartiallyRefunded];
    }

    #[Test]
    #[DataProvider('unfundedStates')]
    public function assertCanReverseAllocationRejectsEveryOtherState(OrderState $from): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Cannot mark unpaid an order in the {$from->value} state.");

        OrderLifecycle::assertCanReverseAllocation($from);
    }

    /** @return iterable<string, array{OrderState}> */
    public static function unfundedStates(): iterable
    {
        foreach (OrderState::cases() as $state) {
            if (Iter\contains([OrderState::PartiallyPaid, OrderState::Paid, OrderState::PartiallyRefunded], $state)) {
                continue;
            }

            yield $state->value => [$state];
        }
    }
}
