<?php

declare(strict_types=1);

/*
 * Example 4: a saga decides, and that is all it does.
 *
 * OrderSettlementProcess is the process manager that collects payment for a placed order.
 * Here it is called directly, with hand-built messages, to show what that means in practice:
 *
 * - It reads only what it is given: the message (with its headers) and facts you resolved
 *   beforehand. It queries nothing, reads no clock and generates no ids.
 * - It returns a reaction: an ordered list of effects, each with a key. It applies none of
 *   them. Your runner does that (see example 5).
 * - Delivering the same message twice changes nothing the second time.
 * - A fresh instance fed the same messages produces byte-identical effect keys, which is
 *   what lets your outbox deduplicate after a crash.
 *
 *     php examples/04-a-saga-decides.php
 */

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\FactKind;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Contracts\Process\ProcessEffect;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use Psl\Vec;

use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

require_once __DIR__ . '/support/bootstrap.php';

$orderId = OrderId::fromString('order-1001');
$paymentId = PaymentId::fromString('pay-1');
$allocationId = AllocationId::fromString('alloc-order-1001');
$acme = Provider::fromString('acme');
$placedAt = Instant::of(InMemoryBilling::START);
$due = Money::of('60.00', 'GBP');

/**
 * A message exactly as your event store would hand it to a runner. Sagas depend on five
 * headers: the event id (for idempotency), the time of recording (to anchor deadlines),
 * the stream it was recorded on, and the tenant and correlation that partition saga state.
 */
$message = static fn(object $event, string $eventId, AggregateRootId $stream): Message => new Message($event, [
    Header::EVENT_ID => $eventId,
    Header::AGGREGATE_ROOT_ID => $stream,
    MessageHeaders::TENANT_ID => TenantId::single()->toString(),
    MessageHeaders::CORRELATION_ID => 'checkout-1',
])->withTimeOfRecording(Instants::toNative($placedAt));

$placed = $message(
    new OrderPlaced(new OrderTotals($due, [new TaxTotal('vat_standard', Money::of('10.00', 'GBP'))]), $placedAt),
    'evt-0001',
    $orderId,
);
$initiated = $message(
    new PaymentInitiated(MethodFamily::Instant, $due, $acme, Some($orderId), None()),
    'evt-0002',
    $paymentId,
);
$captured = $message(
    new PaymentCaptured($due, new ExternalRef($acme, 'charge', 'ch_1'), 'evt_acme_0001', $placedAt->plusMinutes(2)),
    'evt-0003',
    $paymentId,
);

// Saga state is keyed by process type, tenant and correlation — read from the headers, never
// from the payload — plus a scope when one workflow runs several instances. This saga runs
// one instance per order, so the order id is the scope.
$key = MessageCorrelation::keyFor(OrderSettlementProcess::type(), $placed)->withScope($orderId->value);

/**
 * The facts a runner would resolve from its read models before calling handle(). The saga
 * says what it needs through requires(); you answer exactly that question.
 */
$factsFor = static fn(ProcessManager $saga, Message $message): ProcessFacts => $saga->requires($message)->mapOrElse(
    static fn(): ProcessFacts => ProcessFacts::none(),
    static fn(FactRequest $request): ProcessFacts => match ($request->kind) {
        // How much stored credit can this order draw on? None, here — and an explicit
        // zero is an answer. Leaving the question unanswered would make the saga ask again.
        FactKind::AvailableBalance => ProcessFacts::forBalances(
            $request,
            new AvailableBalance($orderId, CustomerBalanceId::fromString('balance-cus-42'), Money::zero('GBP')),
        ),
        // Where does money for this order go, and how much can it still absorb?
        FactKind::Outstanding => ProcessFacts::forRequest(
            $request,
            new ObligationTarget($allocationId, $orderId, $due),
        ),
        FactKind::AllocatedBySource => ProcessFacts::none(),
    },
);

/**
 * Feed messages to a saga and describe each reaction's effects, in order.
 *
 * @return list<list<array{key: string, effect: string}>>
 */
$run = static function (ProcessManager $saga, ProcessStateKey $key, Message ...$messages) use ($factsFor): array {
    $reactions = [];

    foreach ($messages as $message) {
        $saga->handle(new ProcessInput($key, $message, $factsFor($saga, $message)));

        $reactions[] = $saga
            ->reaction()
            ->effects()
            ->map(static fn(ProcessEffect $effect): array => [
                'key' => $effect->key->value,
                'effect' => match (true) {
                    $effect->effect instanceof AddressedCommand => 'command '
                        . new ReflectionClass($effect->effect->command)->getShortName()
                        . ' -> '
                        . $effect->effect->target->toString(),
                    $effect->effect instanceof ScheduleDeadline => 'schedule deadline at ' . $effect->effect->at,
                    $effect->effect instanceof CancelDeadline => 'cancel deadline',
                    default => 'notify ' . new ReflectionClass($effect->effect)->getShortName(),
                },
            ])
            ->toArray();
    }

    return $reactions;
};

// The constructor takes configuration, never services: how long the customer has to pay.
$saga = new OrderSettlementProcess(Duration::ofDays(7));
[$onPlaced, $onInitiated, $onCaptured] = $run($saga, $key, $placed, $initiated, $captured);

// At-least-once delivery means the capture can arrive again. Nothing new is decided.
[$onRedelivery] = $run($saga, $key, $captured);

// A fresh instance replaying the same messages reaches the same decisions with the same keys,
// so an outbox that already committed them recognises them.
$replayed = $run(new OrderSettlementProcess(Duration::ofDays(7)), $key, $placed, $initiated, $captured);

$summary = [
    'process_type' => OrderSettlementProcess::type()->toString(),
    'state_key' => $key->key(),
    'on_order_placed' => Vec\map($onPlaced, static fn(array $effect): string => $effect['effect']),
    'on_payment_initiated' => Vec\map($onInitiated, static fn(array $effect): string => $effect['effect']),
    'on_payment_captured' => Vec\map($onCaptured, static fn(array $effect): string => $effect['effect']),
    'on_redelivered_capture' => Vec\map($onRedelivery, static fn(array $effect): string => $effect['effect']),
    'replay_keys_identical' => $replayed === [$onPlaced, $onInitiated, $onCaptured],
    // Not complete yet: the saga commanded an allocation and waits until the allocation
    // stream confirms it. A saga never finishes on money it has only asked for.
    'complete' => $saga->isComplete(),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
