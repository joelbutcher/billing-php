<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Infra\Shared\CausationMessageDecorator;
use JoelButcher\Billing\Infra\Shared\EventIdMessageDecorator;
use JoelButcher\Billing\Infra\Shared\TenantMessageDecorator;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;

/**
 * The in-memory application every example runs against.
 *
 * Construct one per script. The repositories it hands out all share one message store, one
 * decorator chain and one dispatcher, which is the property that matters in production too:
 * every aggregate's events must carry the same headers and reach the same subscribers.
 */
final class InMemoryBilling
{
    /** The instant every example starts at: 2026-01-01T00:00:00Z. */
    public const int START = 1_767_225_600;

    public readonly FrozenClock $clock;

    public readonly SequentialIdGenerator $ids;

    public readonly CausationContext $causation;

    public readonly InMemoryMessageRepository $messages;

    public readonly MessageLog $log;

    public readonly QueuedDispatcher $dispatcher;

    /**
     * The one class-name inflector for everything the package writes into stored messages:
     * event types, aggregate-root id types and aggregate types, each under the package's
     * permanent name rather than the PHP class name. Built once and shared, so the decorator
     * chain and every repository name classes the same way.
     */
    private readonly ClassNameInflector $inflector;

    private readonly MessageDecorator $decorator;

    /**
     * @param non-empty-string $correlationId the workflow every message recorded here belongs to.
     *                                        A real application stamps one per business flow — a
     *                                        checkout, a subscription cycle — from its own context.
     */
    public function __construct(string $correlationId = 'checkout-1')
    {
        $this->clock = new FrozenClock(Instant::of(self::START));
        $this->ids = new SequentialIdGenerator();
        $this->causation = new CausationContext();
        $this->messages = new InMemoryMessageRepository();
        $this->log = new MessageLog();
        $this->dispatcher = new QueuedDispatcher($this->log);
        $this->inflector = BillingClassNames::inflector();

        // The order matters only in that each decorator adds a header the others do not
        // touch. Every saga needs all five: event id, recording time, event type, tenant
        // and correlation. Causation is stamped only while a caused command is applied.
        $this->decorator = new MessageDecoratorChain(
            // Event type (from the package's stable names, never the PHP class name) and
            // the time of recording.
            new DefaultHeadersDecorator($this->inflector, $this->clock),
            // EventSauce's DefaultHeadersDecorator does not stamp an event id, and sagas
            // refuse a message without one.
            new EventIdMessageDecorator($this->ids),
            new TenantMessageDecorator(TenantId::single()),
            new CausationMessageDecorator($this->causation),
            new CorrelationDecorator($correlationId),
        );
    }

    /** @return EventSourcedAggregateRootRepository<Order> */
    public function orders(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(Order::class);
    }

    /** @return EventSourcedAggregateRootRepository<Payment> */
    public function payments(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(Payment::class);
    }

    /** @return EventSourcedAggregateRootRepository<Refund> */
    public function refunds(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(Refund::class);
    }

    /** @return EventSourcedAggregateRootRepository<Allocation> */
    public function allocations(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(Allocation::class);
    }

    /** @return EventSourcedAggregateRootRepository<CustomerBalance> */
    public function customerBalances(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(CustomerBalance::class);
    }

    /** @return EventSourcedAggregateRootRepository<Ledger> */
    public function ledgers(): EventSourcedAggregateRootRepository
    {
        return $this->repositoryFor(Ledger::class);
    }

    /**
     * The fifth constructor argument is the class-name inflector EventSauce uses to name the
     * aggregate type in each message's headers. Left at its default it would store a name
     * derived from the PHP class, so it gets the same explicit inflector as everything else.
     *
     * @template T of AggregateRoot
     *
     * @param class-string<T> $aggregateRoot
     *
     * @return EventSourcedAggregateRootRepository<T>
     */
    private function repositoryFor(string $aggregateRoot): EventSourcedAggregateRootRepository
    {
        return new EventSourcedAggregateRootRepository(
            $aggregateRoot,
            $this->messages,
            $this->dispatcher,
            $this->decorator,
            $this->inflector,
        );
    }
}
