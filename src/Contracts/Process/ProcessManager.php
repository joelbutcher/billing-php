<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use EventSauce\EventSourcing\Message;
use Superscript\Monads\Option\Option;

/**
 * A saga: an event-driven state machine that coordinates a cross-aggregate,
 * long-running flow. Aggregates guard local invariants; a process manager
 * sequences several of them.
 *
 * The contract is public on purpose: you can register your own processes
 * (activate a service once an order is paid, bind a policy) beside the shipped ones.
 * Every process, yours included, must keep these guarantees:
 *
 * - Correlated from message headers. {@see self::correlateBy()} names, per event
 *   type, the header the workflow identity is read from — never a payload field, and
 *   always alongside the mandatory `tenant_id` partition. A tenant appears only in a
 *   {@see ProcessStateKey}, never in process state.
 * - Routed, possibly to many instances. {@see self::route()} says which instances
 *   of the workflow a message reaches, because one workflow can run several
 *   processes (a lender advance paying for three orders reaches three settlement
 *   processes). A process must additionally verify, from its own state, that a
 *   delivered message really concerns it.
 * - A pure function of message, state and facts. The runner resolves read-side
 *   facts *before* calling {@see self::handle()} — the handler queries nothing and
 *   generates nothing, deriving any identity it needs from the event id. That is what
 *   makes replay sound and behaviour testable without a live read model.
 * - It decides; it does not act. {@see self::handle()} folds one message into
 *   state and leaves a {@see ProcessReaction} of keyed effects for the runner to
 *   apply. A saga holds no repository, dispatches nothing and touches no aggregate,
 *   which is what keeps the core bus-agnostic.
 * - Compensation, never rollback. Undoing means emitting a reversing command;
 *   nothing is deleted and no recorded fact is rewritten.
 * - Idempotent, and it does not finish early. Dispatch is at-least-once, so every
 *   handler tolerates redelivery: a message that changes nothing leaves an empty
 *   reaction. A saga that has emitted money-moving commands stays live until the
 *   facts acknowledging them arrive — completing on emission would discard the state
 *   needed to notice that an aggregate capped, rejected or never received them.
 */
interface ProcessManager
{
    /** The stable type this process's state is stored under. */
    public static function type(): ProcessType;

    /**
     * The event types this process reacts to, each mapped to the message header its
     * workflow identity is read from — normally
     * {@see \JoelButcher\Billing\Contracts\Shared\MessageHeaders::CORRELATION_ID}.
     *
     * @return array<class-string, non-empty-string>
     */
    public static function correlateBy(): array;

    /**
     * Which instances within the correlated workflow this message must reach.
     */
    public static function route(Message $message): ProcessRoute;

    /**
     * The typed read-side question that must be answered before this message can be handled.
     * `None` means the handler needs no facts.
     *
     * Typed rather than a bare list of orders, because the *bound* matters: an
     * outstanding balance and a per-source allocation are different numbers on any order
     * funded by more than one source, and a runner handed only order ids would have to
     * guess which one a saga meant. See {@see FactRequest}.
     *
     * Instance-level because it may depend on state: a payment's capture needs facts for the
     * order *this* process is following, which is only known once the order has been placed.
     *
     * @return Option<FactRequest>
     */
    public function requires(Message $message): Option;

    /**
     * Fold one dispatched message into this process. Messages it does not subscribe
     * to, messages that do not concern this instance, and messages that change
     * nothing are no-ops that leave an empty {@see self::reaction()}.
     */
    public function handle(ProcessInput $input): void;

    /**
     * What the message just handled decided. Scoped to the last {@see self::handle()}
     * call, so a redelivery cannot replay an earlier message's reaction.
     */
    public function reaction(): ProcessReaction;

    /**
     * True once the flow has run out *and* everything it set in motion has been
     * acknowledged: the runner hands it no further message.
     *
     * **Keep a completed process's state, or a marker that its key completed.** A saga is
     * started by the first message that reaches a fresh instance, so a runner that forgot a
     * completed one would start it again on a redelivery: a redelivered `billing.order.placed` would
     * arm a new deadline and draw on the balance again, and a redelivered
     * `billing.lender_advance.funded` would share the advance out a second time. Completion is what
     * stops that, and only while it is remembered.
     */
    public function isComplete(): bool;

    /**
     * Everything this process remembers, as the one value your {@see ProcessStateStore}
     * persists after {@see self::handle()}. To rebuild the process later, your saga factory
     * passes the loaded state back to the process's constructor.
     *
     * A process that has handled nothing returns its initial state, never null, so a store
     * can save a freshly started process the same way as one mid-flow. Configuration such
     * as a time window is not state: you pass it to the constructor again on every rebuild.
     *
     * Return an immutable value. A store may keep the very object you return, and a state
     * that changed underneath it would rewrite a decision that was already saved. Every
     * field must survive the store's round trip, because a field it drops is something the
     * process silently forgets after a restart.
     */
    public function state(): object;
}
