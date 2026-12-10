<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * The document that relieves part of an order line: the credit note that credits
 * it, or the refund that gives part of it back. The original order records it
 * with each relief ({@see OrderAggregateRoot::recordLineCredit()}), so a line's
 * history says which document took which part of its net and tax.
 */
final readonly class RelievingDocument
{
    /** @var non-empty-string the credit note's order id, or the refund id */
    public string $id;

    public function __construct(
        public RelievingDocumentType $type,
        string $id,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('A relieving document needs an id.');
        }

        $this->id = $id;
    }

    public static function creditNote(OrderId $creditNote): self
    {
        return new self(RelievingDocumentType::CreditNote, $creditNote->value);
    }

    public static function refund(RefundId $refund): self
    {
        return new self(RelievingDocumentType::Refund, $refund->value);
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->id === $this->id;
    }
}
