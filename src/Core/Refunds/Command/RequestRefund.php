<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use Superscript\Monads\Option\None;
use Superscript\Monads\Option\Option;

/**
 * Command to open a new refund: refund {@see $amount} of the charge linked by
 * {@see $charge}, for {@see $reason}, bounded by {@see $refundability}.
 *
 * {@see $refundability} carries the charge's captured amount and already-refunded
 * total, which you supply. The cumulative-refund cap is checked against them at
 * request time. That catches the obvious client mistake but is not an atomic
 * reservation, so two concurrent requests against the same charge can both be
 * accepted. Serialising them is your job; {@see ChargeRefundability} explains how.
 *
 * {@see $route} is stated, never defaulted. The gateway route sends the money back
 * the way it came; the balance route settles it onto stored credit and names the
 * balance. Both go through this one command, so both are bounded by the same
 * cumulative cap — which is the point: a caller cannot reach stored credit by a
 * path that skips it.
 *
 * {@see $line} names the order line the refund reverses, for a single-item return
 * out of a multi-line basket; absent for a refund against the charge as a whole.
 * See {@see \JoelButcher\Billing\Core\Refunds\Event\RefundRequested} for why it
 * is one line rather than a list, and why the order is not repeated here.
 *
 * {@see $taxes} is the tax inside {@see $amount}, one entry per code, when the
 * refund gives back part of a taxed supply. It is yours to state, worked out by the
 * rules that applied to the original sale; the core never derives it. The
 * transaction the refund produces carries it, so the ledger relieves
 * `tax_liability:{code}` instead of reversing the whole amount as income.
 *
 * {@see $position} is the credit position of the line in {@see $line}: what it was
 * charged, net and per tax code, and what has already been credited or refunded
 * against it. When you pass one, the refund must fit it by the rules a credit note
 * must, so the refund's net (its amount less its tax) and each tax are bounded by
 * what the line has left. Tax stated without a position is refused.
 *
 * Read the position from the original order's `creditPosition()`. The refund
 * checks only the position it is handed, so record the same relief on the
 * original order with `recordLineCredit()`, naming this refund, before you
 * persist the refund: the original counts every credit note and refund against
 * the line, and refuses a relief it cannot bear.
 *
 * Tax or a position with no {@see $line} is a malformed command and throws, since
 * there is no line for either to belong to, and so is a position for another line.
 */
final readonly class RequestRefund
{
    public function __construct(
        public RefundId $refundId,
        public RefundedCharge $charge,
        public Money $amount,
        public RefundReason $reason,
        public ChargeRefundability $refundability,
        public RefundRoute $route,
        /** @var Option<LineId> */
        public Option $line = new None(),
        /** @var list<TaxTotal> */
        public array $taxes = [],
        /** @var Option<CreditableLine> */
        public Option $position = new None(),
    ) {
        if ($line->isNone()) {
            if ($taxes !== []) {
                throw new InvalidArgumentException('A refund that states tax must name the line it reverses.');
            }

            if ($position->isSome()) {
                throw new InvalidArgumentException(
                    'A refund that passes a line position must name the line it reverses.',
                );
            }

            return;
        }

        $reversed = $line->unwrap();

        if ($position->isSomeAnd(static fn(CreditableLine $p): bool => !$p->credits->line->equals($reversed))) {
            $other = $position->unwrap()->credits->line->value;

            throw new InvalidArgumentException(
                "The position passed is for line {$other}, but the refund reverses line {$reversed->value}.",
            );
        }
    }
}
