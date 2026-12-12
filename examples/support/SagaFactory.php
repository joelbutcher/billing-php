<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessType;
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
use LogicException;
use Psl\Vec;

final readonly class SagaFactory
{
    /**
     * @param array<string, SagaDefinition> $definitions keyed by ProcessType value
     */
    private function __construct(
        private array $definitions,
    ) {}

    /**
     * The shipped sagas, with the windows this application chose. Five of them take a window
     * as their first constructor argument and their saved state as the second; the others take
     * only their state.
     */
    public static function shipped(
        Duration $paymentWindow,
        Duration $authorizationWindow,
        Duration $confirmationWindow,
        Duration $evidenceWindow,
        Duration $refundGatewayWindow,
    ): self {
        return new self([
            OrderSettlementProcess::type()->value => new SagaDefinition(
                OrderSettlementProcess::class,
                static fn(?object $state): ProcessManager => new OrderSettlementProcess($paymentWindow, self::stateOf(
                    $state,
                    OrderSettlementState::class,
                )),
            ),
            AuthCaptureProcess::type()->value => new SagaDefinition(
                AuthCaptureProcess::class,
                static fn(?object $state): ProcessManager => new AuthCaptureProcess($authorizationWindow, self::stateOf(
                    $state,
                    PaymentCollectionState::class,
                )),
            ),
            DirectDebitCollectionProcess::type()->value => new SagaDefinition(
                DirectDebitCollectionProcess::class,
                static fn(
                    ?object $state,
                ): ProcessManager => new DirectDebitCollectionProcess($confirmationWindow, self::stateOf(
                    $state,
                    PaymentCollectionState::class,
                )),
            ),
            ChargebackProcess::type()->value => new SagaDefinition(
                ChargebackProcess::class,
                static fn(?object $state): ProcessManager => new ChargebackProcess($evidenceWindow, self::stateOf(
                    $state,
                    PaymentCompensationState::class,
                )),
            ),
            RefundProcess::type()->value => new SagaDefinition(
                RefundProcess::class,
                static fn(?object $state): ProcessManager => new RefundProcess($refundGatewayWindow, self::stateOf(
                    $state,
                    RefundCoordinationState::class,
                )),
            ),
            LenderAdvanceProcess::type()->value => new SagaDefinition(
                LenderAdvanceProcess::class,
                static fn(?object $state): ProcessManager => new LenderAdvanceProcess(self::stateOf(
                    $state,
                    LenderAdvanceState::class,
                )),
            ),
            LenderAdvanceReturnProcess::type()->value => new SagaDefinition(
                LenderAdvanceReturnProcess::class,
                static fn(?object $state): ProcessManager => new LenderAdvanceReturnProcess(self::stateOf(
                    $state,
                    LenderAdvanceReturnState::class,
                )),
            ),
            SettlementReconciliationProcess::type()->value => new SagaDefinition(
                SettlementReconciliationProcess::class,
                static fn(?object $state): ProcessManager => new SettlementReconciliationProcess(self::stateOf(
                    $state,
                    SettlementReconciliationState::class,
                )),
            ),
            PrepaymentChargebackProcess::type()->value => new SagaDefinition(
                PrepaymentChargebackProcess::class,
                static fn(?object $state): ProcessManager => new PrepaymentChargebackProcess(self::stateOf(
                    $state,
                    PrepaymentChargebackState::class,
                )),
            ),
        ]);
    }

    /** @return list<class-string<ProcessManager>> */
    public function classes(): array
    {
        return Vec\map($this->definitions, static fn(SagaDefinition $definition): string => $definition->class);
    }

    public function fresh(ProcessType $type): ProcessManager
    {
        return ($this->definition($type)->build)(null);
    }

    public function restore(ProcessType $type, object $state): ProcessManager
    {
        return ($this->definition($type)->build)($state);
    }

    private function definition(ProcessType $type): SagaDefinition
    {
        return (
            $this->definitions[$type->value] ?? throw new LogicException(
                "No saga is registered for process type \"{$type->value}\".",
            )
        );
    }

    /**
     * A saved state of the wrong class is a wiring fault, never a reason to start fresh:
     * silently starting over would forget money the saga had in flight.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private static function stateOf(?object $state, string $class): ?object
    {
        if ($state === null || $state instanceof $class) {
            return $state;
        }

        throw new LogicException('Expected saved state of type ' . $class . ', got ' . $state::class . '.');
    }
}
