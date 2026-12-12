<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Where a refund sends the money: back out through the gateway that took it, or
 * onto the customer's stored balance.
 *
 * The two are not interchangeable facts. A gateway refund is an instruction to a
 * provider whose outcome arrives later; a refund to balance moves no money out of
 * the bank at all — income is reversed and a liability to the customer takes its
 * place ({@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance}).
 *
 * This pairs the wire discriminator ({@see RefundDestination}) with the identity a
 * balance route needs, so the two can never disagree: there is no way to name a
 * balance destination without naming the balance, and no way to attach a balance
 * to a gateway refund. Both are constructed through the named factories; the
 * constructor is private precisely so that invariant has one gate.
 *
 * The balance identity is carried by the **refund**, not resolved later, because
 * `billing.refund.requested` is the fact a consumer reacts to when it credits the balance
 * — and a saga may query nothing.
 */
final readonly class RefundRoute
{
    /**
     * @param Option<CustomerBalanceId> $customerBalance the balance a refund settles onto, on that route only
     */
    private function __construct(
        public RefundDestination $destination,
        public Option $customerBalance,
    ) {}

    public static function toGateway(): self
    {
        return new self(RefundDestination::Gateway, None());
    }

    public static function toCustomerBalance(CustomerBalanceId $customerBalance): self
    {
        return new self(RefundDestination::CustomerBalance, Some($customerBalance));
    }
}
