<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * The refundable position of an originating charge at the moment a refund is
 * requested: how much was captured ({@see $capturedAmount}) and how much has
 * already been refunded against it ({@see $alreadyRefundedTotal}). You supply
 * both; the refund core queries no gateway and no projection. Together they bound
 * a new refund through {@see self::permits()}.
 *
 * {@see $alreadyRefundedTotal} must be the sum of every refund against this
 * charge that is not {@see RefundState::Failed}, in-flight ones included. An
 * unsettled gateway refund is money already committed: excluding it would let two
 * refunds requested one after the other, with no concurrency at all, together
 * exceed the capture before either has settled or failed.
 *
 * A withdrawal of stored balance is also a refund of the charge that topped the
 * balance up. When you build this for a refund, include every withdrawal against
 * the charge that has not failed. When you build it for a withdrawal, include
 * refunds only: the balance adds its own open and paid withdrawals against the
 * charge, and counting them here as well would refuse money the card can still
 * take back.
 *
 * This is request-time validation from the facts you pass in. It catches the
 * obvious client mistake; it is not an atomic reservation. A Refund aggregate is
 * one stream per refund and cannot see its siblings, so two concurrent requests
 * that read the same stale total can both be accepted, and nothing in the core
 * prevents that.
 *
 * **You are responsible for serialising refund requests against one charge.**
 * Read the already-refunded total under the same lock or transaction that records
 * the new refund, or funnel a charge's refunds through one queue partitioned on
 * the charge. A total read earlier, outside that boundary, can approve an
 * over-refund, and this class is right to approve it: it was told the charge had
 * room.
 *
 * Time is not bounded here either. Card schemes stop accepting refunds after their
 * own window (commonly 120 to 180 days from capture, varying by network, acquirer
 * and region), and the gateway is the only authority on it. The core cannot know a
 * capture's age or a provider's window, and any check it made could only be
 * advisory, so a time-barred refund is submitted and comes back as
 * {@see RefundState::Failed} carrying the provider's own error code. When the money
 * can no longer go back by that route, send it to stored credit instead with
 * {@see RefundRoute::toCustomerBalance()}.
 */
final readonly class ChargeRefundability
{
    public function __construct(
        public Money $capturedAmount,
        public Money $alreadyRefundedTotal,
    ) {
        if (
            $capturedAmount->getCurrency()->getCurrencyCode() !== $alreadyRefundedTotal->getCurrency()->getCurrencyCode()
        ) {
            throw new InvalidArgumentException('The captured amount and already-refunded total must share a currency.');
        }

        if ($alreadyRefundedTotal->isNegative()) {
            throw new InvalidArgumentException('An already-refunded total cannot be negative.');
        }

        // A refund position must sit within a real capture: the already-refunded
        // total may not exceed the captured amount. This guard also rejects a
        // negative captured amount — with a non-negative already-refunded total,
        // any negative capture necessarily fails it — so no separate check is
        // needed (and none can be observably distinct from this one).
        if ($alreadyRefundedTotal->isGreaterThan($capturedAmount)) {
            throw new InvalidArgumentException('The already-refunded total cannot exceed the captured amount.');
        }
    }

    /**
     * The amount still available to refund: captured less already refunded.
     */
    public function remaining(): Money
    {
        return $this->capturedAmount->minus($this->alreadyRefundedTotal);
    }

    /**
     * Whether a further refund of {@see $amount} is allowed: it must be in the
     * charge's currency, strictly positive, and no greater than {@see remaining()}.
     * Never throws: an amount in another currency is simply not permitted.
     */
    public function permits(Money $amount): bool
    {
        if ($amount->getCurrency()->getCurrencyCode() !== $this->capturedAmount->getCurrency()->getCurrencyCode()) {
            return false;
        }

        if (!$amount->isPositive()) {
            return false;
        }

        return $amount->isLessThanOrEqualTo($this->remaining());
    }
}
