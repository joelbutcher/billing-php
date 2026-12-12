<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/**
 * The charge a refund reverses: the {@see PaymentId} that took it, the ledger
 * transaction it recorded, and the gateway's own reference for it. Use
 * {@see self::of()} when there is no gateway credit note to attach.
 */
final readonly class RefundedCharge
{
    /**
     * @param Option<ExternalRef> $creditNote the gateway credit note, when one exists
     */
    public function __construct(
        public PaymentId $payment,
        public TransactionId $chargeTransaction,
        public ExternalRef $chargeReference,
        public Option $creditNote,
    ) {}

    public static function of(PaymentId $payment, TransactionId $chargeTransaction, ExternalRef $chargeReference): self
    {
        return new self($payment, $chargeTransaction, $chargeReference, None());
    }

    public function equals(self $other): bool
    {
        return (
            $this->payment->equals($other->payment)
            && $this->chargeTransaction->equals($other->chargeTransaction)
            && $this->chargeReference->equals($other->chargeReference)
            && $this->creditNotesEqual($other)
        );
    }

    private function creditNotesEqual(self $other): bool
    {
        return $this->creditNote->mapOrElse(
            static fn(): bool => $other->creditNote->isNone(),
            static fn(ExternalRef $ref): bool => $other->creditNote->isSomeAnd(
                static fn(ExternalRef $otherRef): bool => $ref->equals($otherRef),
            ),
        );
    }
}
