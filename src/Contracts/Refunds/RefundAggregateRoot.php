<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

/**
 * The command surface of a Refund, as your handlers see it after loading one from
 * {@see RefundRepository}. Open a new refund with the concrete root's `request()`
 * factory, which checks the amount against the charge's {@see ChargeRefundability}
 * and answers with a {@see RefundRejection} rather than throwing when it does not
 * fit.
 *
 * Methods take domain value types, never Core command DTOs, because a contract may
 * not depend on Core.
 *
 * @extends AggregateRoot<RefundId>
 */
interface RefundAggregateRoot extends AggregateRoot
{
    /**
     * Record that the gateway acknowledged the refund instruction (Requested →
     * SubmittedToGateway). An acknowledgement is not settlement.
     *
     * Only on the gateway route: a refund settling onto stored balance instructs no
     * provider, so there is nothing to acknowledge and this is refused.
     */
    public function submitToGateway(GatewayAck $ack): void;

    /**
     * Record that the refund settled. The refund then yields exactly one
     * {@see Transaction} fact identified by {@see $transactionId}: a `Refund` on the
     * gateway route, a `RefundToBalance` on the balance one.
     *
     * Valid from SubmittedToGateway on the gateway route (the provider has to have
     * taken the instruction first) and from Requested on the balance route, where no
     * provider is involved and the core is authoritative. The core does not call this
     * for you on the balance route: credit the balance, then call `succeed()`. If you
     * never do, {@see \JoelButcher\Billing\Core\Process\RefundProcess} escalates the
     * refund when its balance-route window runs out.
     */
    public function succeed(TransactionId $transactionId, Instant $occurredAt): void;

    /**
     * Records the provider's report that a gateway refund settled, naming the
     * provider's refund reference. Webhook translators settle a gateway refund this
     * way, because the provider's success can arrive before its acknowledgement was
     * recorded: from Requested, the refund records the submission and the success
     * together under `$providerRef`, both at `$occurredAt`, so the recorded
     * acknowledgement carries the success's time. A report repeating a success already recorded
     * under the same reference changes nothing. A report naming a different
     * reference from the one acknowledged, or made for a refund to the customer's
     * balance, is refused.
     */
    public function succeedFromGateway(
        ExternalRef $providerRef,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): void;

    /**
     * Record that the refund failed, carrying the provider-neutral
     * {@see GatewayError}. Reachable from Requested (a synchronous decline) or
     * SubmittedToGateway (a later rejection) — on the gateway route only. A
     * balance refund instructs no provider, so there is no decline to receive:
     * see {@see \JoelButcher\Billing\Core\Refunds\RefundLifecycle::allowedFrom()}.
     * A failed refund produces no Transaction.
     */
    public function fail(GatewayError $error, Instant $failedAt): void;

    /**
     * Record that the provider failed this refund after reporting it succeeded, for
     * example because the card it went to was closed. The money is back with the
     * merchant and still owed to the customer. Only a succeeded gateway refund can be
     * reversed; anything else is refused and nothing is recorded.
     *
     * `$transactionId` names the `refund_reversal` transaction
     * {@see self::reversalTransaction()} then produces.
     */
    public function reverse(GatewayError $error, TransactionId $transactionId, Instant $reversedAt): void;

    public function state(): RefundState;

    /**
     * The immutable Transaction this refund produced, present once the refund has
     * succeeded, and still present after it is reversed; {@see None} otherwise.
     *
     * @return Option<Transaction>
     */
    public function producedTransaction(): Option;

    /**
     * The `refund_reversal` Transaction that takes this refund back out of the books,
     * carrying the tax the refund relieved. Present once the refund is reversed;
     * {@see None} otherwise.
     *
     * @return Option<Transaction>
     */
    public function reversalTransaction(): Option;
}
