<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Brick\Money\Currency;
use Brick\Money\Money;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;

/**
 * The read side the runner resolves facts from: a projection of allocation streams (what each
 * order can still absorb, and what each funding source put there) plus who each order belongs
 * to. Facts come from projections like this one, never from an aggregate repository.
 */
final class ReadModel implements MessageConsumer, ObligationTargetResolver
{
    /** @var array<string, array{allocation: AllocationId, total: Money, allocated: Money, bySource: array<string, Money>}> */
    private array $obligations = [];

    /** @var array<string, array{customer: CustomerId, currency: Currency}> */
    private array $orders = [];

    public function handle(Message $message): void
    {
        $event = $message->payload();
        $stream = $message->aggregateRootId();

        if ($event instanceof OrderDrafted && $stream instanceof OrderId) {
            $this->orders[$stream->value] = ['customer' => $event->customerId, 'currency' => $event->currency];
        }

        if ($event instanceof AllocationOpened && $stream instanceof AllocationId) {
            $this->obligations[$event->order->value] = [
                'allocation' => $stream,
                'total' => $event->obligationTotal,
                'allocated' => Money::zero($event->obligationTotal->getCurrency()),
                'bySource' => [],
            ];
        }

        if ($event instanceof AllocationRecorded) {
            $this->move($event->obligation->order, $event->source->key(), $event->amount);
        }

        if ($event instanceof AllocationReversed) {
            $this->move($event->obligation->order, $event->source->key(), $event->amount->negated());
        }
    }

    public function resolve(FactRequest $request): ProcessFacts
    {
        return match ($request->kind) {
            FactKind::Outstanding => ProcessFacts::forRequest($request, ...$this->outstanding(...$request->orders)),
            FactKind::AllocatedBySource => ProcessFacts::forRequest($request, ...$this->allocatedBy(
                $request->fundingSource->expect('a source-specific request names its source'),
                ...$request->orders,
            )),
            FactKind::AvailableBalance => ProcessFacts::forBalances(
                $request,
                ...$this->availableBalances(...$request->orders),
            ),
        };
    }

    /**
     * Answered in the order asked: that order is the priority a multi-order advance funds in.
     *
     * @return list<ObligationTarget>
     */
    public function outstanding(OrderId ...$orders): array
    {
        $targets = [];

        foreach ($orders as $order) {
            $row = $this->obligations[$order->value] ?? null;

            if ($row !== null) {
                $targets[] = new ObligationTarget($row['allocation'], $order, $row['total']->minus($row['allocated']));
            }
        }

        return $targets;
    }

    /** @return list<ObligationTarget> */
    public function allocatedBy(string $fundingSourceKey, OrderId ...$orders): array
    {
        $targets = [];

        foreach ($orders as $order) {
            $row = $this->obligations[$order->value] ?? null;

            if ($row !== null) {
                $targets[] = new ObligationTarget(
                    $row['allocation'],
                    $order,
                    $row['bySource'][$fundingSourceKey] ?? Money::zero($row['total']->getCurrency()),
                );
            }
        }

        return $targets;
    }

    /**
     * Stored credit each order's customer can draw on. The package has no port for this; you
     * answer it from your own customer-balance projection. The customers in these examples
     * hold no credit, and an explicit zero is a real answer: "unanswered" would make the
     * settlement saga ask again on every message instead of moving on.
     *
     * @return list<AvailableBalance>
     */
    public function availableBalances(OrderId ...$orders): array
    {
        $balances = [];

        foreach ($orders as $order) {
            $row = $this->orders[$order->value] ?? null;

            if ($row !== null) {
                $balances[] = new AvailableBalance(
                    $order,
                    CustomerBalanceId::fromString('balance-' . $row['customer']->value),
                    Money::zero($row['currency']),
                );
            }
        }

        return $balances;
    }

    private function move(OrderId $order, string $source, Money $amount): void
    {
        $row = $this->obligations[$order->value] ?? null;

        if ($row === null) {
            return;
        }

        $row['allocated'] = $row['allocated']->plus($amount);
        $row['bySource'][$source] = ($row['bySource'][$source] ?? Money::zero($amount->getCurrency()))->plus($amount);
        $this->obligations[$order->value] = $row;
    }
}
