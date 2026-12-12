<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\EffectKey;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\Ordering\Command\ExpireOrder;
use JoelButcher\Billing\Core\Ordering\Command\ResumeSettlement;
use JoelButcher\Billing\Core\Ordering\Command\SetPaymentDeadline;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Ordering\Order;
use LogicException;

/**
 * Turns an addressed command into an aggregate call. These are the commands
 * OrderSettlementProcess issues; a full application handles every command its sagas can emit.
 */
final readonly class CommandHandler
{
    /**
     * @param EventSourcedAggregateRootRepository<Order>           $orders
     * @param EventSourcedAggregateRootRepository<Allocation>      $allocations
     * @param EventSourcedAggregateRootRepository<CustomerBalance> $balances
     */
    public function __construct(
        private EventSourcedAggregateRootRepository $orders,
        private EventSourcedAggregateRootRepository $allocations,
        private EventSourcedAggregateRootRepository $balances,
    ) {}

    /**
     * `$key` is the effect's own key. A balance draw is applied under it, so applying the
     * same effect again after a crash spends nothing more.
     */
    public function handle(AddressedCommand $addressed, EffectKey $key): void
    {
        $command = $addressed->command;
        $target = $addressed->target;

        if ($target instanceof OrderId) {
            $order = $this->orders->retrieve($target);

            match (true) {
                $command instanceof SetPaymentDeadline => $order->setPaymentDeadline(
                    $command->deadlineId,
                    $command->deadlineAt,
                ),
                $command instanceof ExpireOrder => $order->expire($command->expiredAt),
                $command instanceof SuspendSettlement => $order->suspendSettlement(),
                $command instanceof ResumeSettlement => $order->resumeSettlement(),
                default => throw self::unhandled($command),
            };

            $this->orders->persist($order);

            return;
        }

        if ($target instanceof AllocationId) {
            $allocation = $this->allocations->retrieve($target);

            match (true) {
                $command instanceof AllocateFunding => $allocation->allocate(
                    $command->source,
                    $command->offered,
                    $command->capacity,
                ),
                // The order ended: money that still arrives becomes an overpayment.
                $command instanceof CloseAllocation => $allocation->close(),
                default => throw self::unhandled($command),
            };

            $this->allocations->persist($allocation);

            return;
        }

        if ($target instanceof CustomerBalanceId && $command instanceof ApplyBalanceToOrder) {
            $balance = $this->balances->retrieve($target);

            // A rejected draw records nothing, so there is nothing to persist. The saga's payment
            // deadline is what eventually acts on an order nobody paid; log the rejection.
            if ($balance->applyToOrder($command->orderId, $command->amount, $key->value)->isOk()) {
                $this->balances->persist($balance);
            }

            return;
        }

        throw self::unhandled($command);
    }

    private static function unhandled(object $command): LogicException
    {
        return new LogicException('This example does not handle ' . $command::class . '.');
    }
}
