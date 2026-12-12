<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * The document, and the line within it, that relieves part of an order line: a
 * credit note's credit line, or a refund. The original order records it with
 * each relief ({@see OrderAggregateRoot::recordLineCredit()}), so a line's history
 * says which document took which part of its net and tax.
 *
 * It also identifies the relief. One credit note can carry two credit lines
 * against the same original line, so the document alone cannot tell them apart:
 * {@see $line} names the credit line. A refund relieves one line, so its
 * {@see $line} is the original line it is for. The original order records one
 * relief per identity, so a redelivered relief records nothing.
 */
final readonly class RelievingDocument
{
    /** @var non-empty-string the credit note's order id, or the refund id */
    public string $id;

    public function __construct(
        public RelievingDocumentType $type,
        string $id,
        public LineId $line,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('A relieving document needs an id.');
        }

        $this->id = $id;
    }

    /**
     * @param LineId $creditLine the credit note's own credit line, not the line it credits
     */
    public static function creditNote(OrderId $creditNote, LineId $creditLine): self
    {
        return new self(RelievingDocumentType::CreditNote, $creditNote->value, $creditLine);
    }

    /**
     * @param LineId $line the original line the refund relieves
     */
    public static function refund(RefundId $refund, LineId $line): self
    {
        return new self(RelievingDocumentType::Refund, $refund->value, $line);
    }

    public function equals(self $other): bool
    {
        return $other->type === $this->type && $other->id === $this->id && $other->line->equals($this->line);
    }

    /** Whether `$other` is a relief carried by the same document, whatever its line. */
    public function isSameDocument(self $other): bool
    {
        return $other->type === $this->type && $other->id === $this->id;
    }

    /**
     * The identity the original order records one relief under.
     *
     * @return non-empty-string
     */
    public function key(): string
    {
        return "{$this->type->value}:{$this->id}:{$this->line->value}";
    }
}
