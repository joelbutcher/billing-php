<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Closure;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Core\Process\AuthCaptureProcess;
use JoelButcher\Billing\Core\Process\ChargebackProcess;
use JoelButcher\Billing\Core\Process\DirectDebitCollectionProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Process\SettlementReconciliationProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every shipped saga, through the {@see ProcessManager} contract alone, hands back the state a
 * store must persist and rebuilds around it — the round trip a store makes without knowing which
 * saga it holds. Each saga's own test pins how messages fold into that state.
 */
#[CoversClass(OrderSettlementProcess::class)]
#[CoversClass(AuthCaptureProcess::class)]
#[CoversClass(DirectDebitCollectionProcess::class)]
#[CoversClass(ChargebackProcess::class)]
#[CoversClass(RefundProcess::class)]
#[CoversClass(LenderAdvanceProcess::class)]
#[CoversClass(LenderAdvanceReturnProcess::class)]
#[CoversClass(SettlementReconciliationProcess::class)]
#[CoversClass(PrepaymentChargebackProcess::class)]
final class ProcessManagerStateTest extends TestCase
{
    /**
     * Each saga's constructor, with any window filled in, and a factory for that saga's initial state.
     *
     * @return iterable<string, array{Closure(?object): ProcessManager, Closure(): object}>
     */
    public static function sagas(): iterable
    {
        $window = Duration::ofDays(7);

        yield 'order settlement' => [
            static fn(?object $s): ProcessManager => new OrderSettlementProcess($window, self::as(
                $s,
                OrderSettlementState::class,
            )),
            OrderSettlementState::fresh(...),
        ];
        yield 'auth capture' => [
            static fn(?object $s): ProcessManager => new AuthCaptureProcess($window, self::as(
                $s,
                PaymentCollectionState::class,
            )),
            PaymentCollectionState::fresh(...),
        ];
        yield 'direct debit collection' => [
            static fn(?object $s): ProcessManager => new DirectDebitCollectionProcess($window, self::as(
                $s,
                PaymentCollectionState::class,
            )),
            PaymentCollectionState::fresh(...),
        ];
        yield 'chargeback' => [
            static fn(?object $s): ProcessManager => new ChargebackProcess($window, self::as(
                $s,
                PaymentCompensationState::class,
            )),
            PaymentCompensationState::fresh(...),
        ];
        yield 'refund' => [
            static fn(?object $s): ProcessManager => new RefundProcess($window, self::as(
                $s,
                RefundCoordinationState::class,
            )),
            RefundCoordinationState::fresh(...),
        ];
        yield 'lender advance' => [
            static fn(?object $s): ProcessManager => new LenderAdvanceProcess(self::as($s, LenderAdvanceState::class)),
            LenderAdvanceState::fresh(...),
        ];
        yield 'lender advance return' => [
            static fn(?object $s): ProcessManager => new LenderAdvanceReturnProcess(self::as(
                $s,
                LenderAdvanceReturnState::class,
            )),
            LenderAdvanceReturnState::fresh(...),
        ];
        yield 'settlement reconciliation' => [
            static fn(?object $s): ProcessManager => new SettlementReconciliationProcess(self::as(
                $s,
                SettlementReconciliationState::class,
            )),
            SettlementReconciliationState::fresh(...),
        ];
        yield 'top-up chargeback' => [
            static fn(?object $s): ProcessManager => new PrepaymentChargebackProcess(self::as(
                $s,
                PrepaymentChargebackState::class,
            )),
            PrepaymentChargebackState::fresh(...),
        ];
    }

    /**
     * @param Closure(?object): ProcessManager $build
     * @param Closure(): object                $fresh
     */
    #[Test]
    #[DataProvider('sagas')]
    public function aSagaThatHasHandledNothingReturnsItsInitialStateRatherThanNull(Closure $build, Closure $fresh): void
    {
        self::assertEquals($fresh(), $build(null)->state());
    }

    /**
     * @param Closure(?object): ProcessManager $build
     * @param Closure(): object                $fresh
     */
    #[Test]
    #[DataProvider('sagas')]
    public function aSagaRebuiltAroundSavedStateHandsBackThatVeryState(Closure $build, Closure $fresh): void
    {
        $saved = $fresh();

        self::assertSame($saved, $build($saved)->state());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private static function as(?object $state, string $class): ?object
    {
        return $state instanceof $class ? $state : null;
    }
}
