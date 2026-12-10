<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocumentType;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RelievingDocument::class)]
#[CoversClass(RelievingDocumentType::class)]
final class RelievingDocumentTest extends TestCase
{
    #[Test]
    public function theTypeValuesAreStoredNamesAndNeverChange(): void
    {
        self::assertSame('credit_note', RelievingDocumentType::CreditNote->value);
        self::assertSame('refund', RelievingDocumentType::Refund->value);
        self::assertCount(2, RelievingDocumentType::cases());
    }

    #[Test]
    public function aCreditNoteIsNamedByItsOrderId(): void
    {
        $document = RelievingDocument::creditNote(OrderId::fromString('note-1'));

        self::assertSame(RelievingDocumentType::CreditNote, $document->type);
        self::assertSame('note-1', $document->id);
    }

    #[Test]
    public function aRefundIsNamedByItsRefundId(): void
    {
        $document = RelievingDocument::refund(RefundId::fromString('ref-1'));

        self::assertSame(RelievingDocumentType::Refund, $document->type);
        self::assertSame('ref-1', $document->id);
    }

    #[Test]
    public function itNeedsAnId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A relieving document needs an id.');

        new RelievingDocument(RelievingDocumentType::Refund, '');
    }

    #[Test]
    public function itIsEqualOnlyWhenTypeAndIdBothMatch(): void
    {
        $document = new RelievingDocument(RelievingDocumentType::Refund, 'doc-1');

        self::assertTrue($document->equals(new RelievingDocument(RelievingDocumentType::Refund, 'doc-1')));
        self::assertFalse($document->equals(new RelievingDocument(RelievingDocumentType::CreditNote, 'doc-1')));
        self::assertFalse($document->equals(new RelievingDocument(RelievingDocumentType::Refund, 'doc-2')));
    }
}
