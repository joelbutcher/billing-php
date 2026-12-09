<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use EventSauce\EventSourcing\AggregateRootId;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * One command, together with the aggregate stream it is for.
 *
 * The core's command DTOs are the *input* an aggregate method takes once it has
 * been retrieved — several of them (`SuspendSettlement`, `ResumeSettlement`,
 * `SetPaymentDeadline`) therefore carry no aggregate id at all, which is correct
 * for a handler holding the aggregate and useless for a saga that has to say
 * *which* order it means. This envelope is the routing contract: the runner
 * retrieves {@see $target} and applies {@see $command} to it.
 *
 * Every command a saga decides is addressed this way, so a runner has exactly one
 * code path. Where a command also carries its own id (the Allocation commands do),
 * the two agree by construction — the envelope routes, the payload instructs.
 */
final readonly class AddressedCommand
{
    /**
     * @param Option<non-empty-string> $causation the identity the facts produced by applying this
     *                                            command must carry back — see {@see self::causedBy()}
     */
    private function __construct(
        public AggregateRootId $target,
        public object $command,
        public Option $causation,
    ) {}

    public static function of(AggregateRootId $target, object $command): self
    {
        return new self($target, $command, None());
    }

    /**
     * The same command, naming the causation identity its resulting facts must carry.
     *
     * ## Why a saga sometimes has to demand this
     *
     * It is tempting to think an acknowledgement can always be recognised from its content: a reversal
     * names an obligation and an amount, so a saga that commanded exactly that pair can claim the fact.
     * That reasoning fails wherever two flows can command the *same* movement, and around a single
     * payment they routinely can:
     *
     * - Reversals. A chargeback and a refund of the same charge both reverse the same funding
     *   source, against the same obligation, on the same Allocation stream. Whenever their amounts
     *   agree, one `billing.allocation.reversed` fits both — so a single physical movement would acknowledge
     *   two sagas and be compensated twice. Two equal refunds of one charge are indistinguishable from
     *   each other for exactly the same reason.
     * - Re-allocations. When a chargeback is resolved in the merchant's favour the saga puts back
     *   exactly what the reversal took out — which is exactly what the original capture allocated, from
     *   the same source, on the same stream. A concurrent capture, or a set of overpayment spills that
     *   happen to sum to the offer, is then indistinguishable from the saga's own re-allocation, and
     *   accepting one would close a dispute episode on money that never came back.
     *
     * No amount of cleverness in the saga can separate these, because the difference is not in the
     * facts — it is in what caused them. So the saga states the causation when it decides, and
     * refuses any fact that does not carry it back.
     *
     * ## Who does what
     *
     * The core owns both ends: it mints a deterministic identity (derived from the event being
     * handled, so a replay reproduces it) and validates it on the returning message. It cannot own
     * the middle: a saga does not dispatch, so it cannot stamp the events an aggregate records.
     * **The framework adapter must carry this value onto every message produced by applying the
     * command**, as {@see \JoelButcher\Billing\Contracts\Shared\MessageHeaders::CAUSATION_ID}. That
     * covers both cases above: the reversal commands a chargeback and a refund issue, and the
     * re-allocation a resolved chargeback issues.
     *
     * If the adapter does not, a saga demanding causation never sees a fact it can accept, and stalls
     * with its money-moving command already issued. That is deliberate: stalling is recoverable and
     * visible, whereas guessing closes a dispute on unattributable money.
     *
     * @param non-empty-string $causation
     */
    public static function causedBy(AggregateRootId $target, object $command, string $causation): self
    {
        return new self($target, $command, Some($causation));
    }
}
