<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\LineId;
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
    public function aCreditNoteIsNamedByItsOrderIdAndItsOwnCreditLine(): void
    {
        $document = RelievingDocument::creditNote(OrderId::fromString('note-1'), LineId::fromString('credit-2'));

        self::assertSame(RelievingDocumentType::CreditNote, $document->type);
        self::assertSame('note-1', $document->id);
        self::assertTrue($document->line->equals(LineId::fromString('credit-2')));
        self::assertSame('credit_note:note-1:credit-2', $document->key());
    }

    #[Test]
    public function aRefundIsNamedByItsRefundIdAndTheLineItRelieves(): void
    {
        $document = RelievingDocument::refund(RefundId::fromString('ref-1'), LineId::fromString('line-1'));

        self::assertSame(RelievingDocumentType::Refund, $document->type);
        self::assertSame('ref-1', $document->id);
        self::assertTrue($document->line->equals(LineId::fromString('line-1')));
        self::assertSame('refund:ref-1:line-1', $document->key());
    }

    #[Test]
    public function itNeedsAnId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A relieving document needs an id.');

        new RelievingDocument(RelievingDocumentType::Refund, '', self::line('line-1'));
    }

    #[Test]
    public function itIsEqualOnlyWhenTypeIdAndLineAllMatch(): void
    {
        $document = new RelievingDocument(RelievingDocumentType::Refund, 'doc-1', self::line('line-1'));

        self::assertTrue($document->equals(
            new RelievingDocument(RelievingDocumentType::Refund, 'doc-1', self::line('line-1')),
        ));
        self::assertFalse($document->equals(
            new RelievingDocument(RelievingDocumentType::CreditNote, 'doc-1', self::line('line-1')),
        ));
        self::assertFalse($document->equals(
            new RelievingDocument(RelievingDocumentType::Refund, 'doc-2', self::line('line-1')),
        ));
        self::assertFalse($document->equals(
            new RelievingDocument(RelievingDocumentType::Refund, 'doc-1', self::line('line-2')),
        ));
    }

    #[Test]
    public function reliefsOnTwoLinesOfOneDocumentAreTheSameDocument(): void
    {
        $document = new RelievingDocument(RelievingDocumentType::CreditNote, 'doc-1', self::line('credit-1'));

        self::assertTrue($document->isSameDocument(
            new RelievingDocument(RelievingDocumentType::CreditNote, 'doc-1', self::line('credit-2')),
        ));
        self::assertFalse($document->isSameDocument(
            new RelievingDocument(RelievingDocumentType::Refund, 'doc-1', self::line('credit-1')),
        ));
        self::assertFalse($document->isSameDocument(
            new RelievingDocument(RelievingDocumentType::CreditNote, 'doc-2', self::line('credit-1')),
        ));
    }

    private static function line(string $id): LineId
    {
        return LineId::fromString($id);
    }
}
