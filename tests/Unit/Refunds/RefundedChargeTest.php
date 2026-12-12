<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\Some;

#[CoversClass(RefundedCharge::class)]
final class RefundedChargeTest extends TestCase
{
    private function payment(string $id = 'pay-1'): PaymentId
    {
        return PaymentId::fromString($id);
    }

    private function chargeTxn(string $id = 'txn-ch-1'): TransactionId
    {
        return TransactionId::fromString($id);
    }

    private function chargeRef(string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private function creditNote(string $id = 'cn_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'credit_note', $id);
    }

    private function linkage(): RefundedCharge
    {
        return RefundedCharge::of($this->payment(), $this->chargeTxn(), $this->chargeRef());
    }

    #[Test]
    public function itLinksTheOriginatingPaymentChargeFactAndGatewayReferenceWithNoCreditNoteByDefault(): void
    {
        $linkage = $this->linkage();

        self::assertTrue($linkage->payment->equals($this->payment()));
        self::assertTrue($linkage->chargeTransaction->equals($this->chargeTxn()));
        self::assertTrue($linkage->chargeReference->equals($this->chargeRef()));
        self::assertTrue($linkage->creditNote->isNone());
    }

    #[Test]
    public function itCanCarryAnOptionalGatewayCreditNoteReference(): void
    {
        $linkage = new RefundedCharge(
            $this->payment(),
            $this->chargeTxn(),
            $this->chargeRef(),
            Some($this->creditNote()),
        );

        self::assertTrue($linkage->creditNote->expect('a credit note was supplied')->equals($this->creditNote()));
    }

    #[Test]
    public function twoLinkagesAreEqualWhenEveryFieldMatches(): void
    {
        self::assertTrue($this->linkage()->equals($this->linkage()));

        $withNote = fn(): RefundedCharge => new RefundedCharge(
            $this->payment(),
            $this->chargeTxn(),
            $this->chargeRef(),
            Some($this->creditNote()),
        );
        self::assertTrue($withNote()->equals($withNote()));
    }

    #[Test]
    public function linkagesDifferWhenThePaymentDiffers(): void
    {
        $other = RefundedCharge::of(PaymentId::fromString('pay-2'), $this->chargeTxn(), $this->chargeRef());

        self::assertFalse($this->linkage()->equals($other));
    }

    #[Test]
    public function linkagesDifferWhenTheChargeTransactionDiffers(): void
    {
        $other = RefundedCharge::of($this->payment(), TransactionId::fromString('txn-ch-2'), $this->chargeRef());

        self::assertFalse($this->linkage()->equals($other));
    }

    #[Test]
    public function linkagesDifferWhenTheGatewayChargeReferenceDiffers(): void
    {
        $other = RefundedCharge::of($this->payment(), $this->chargeTxn(), $this->chargeRef('ch_2'));

        self::assertFalse($this->linkage()->equals($other));
    }

    #[Test]
    public function linkagesDifferWhenOnlyOneCarriesACreditNote(): void
    {
        $withNote = new RefundedCharge(
            $this->payment(),
            $this->chargeTxn(),
            $this->chargeRef(),
            Some($this->creditNote()),
        );

        self::assertFalse($this->linkage()->equals($withNote));
        self::assertFalse($withNote->equals($this->linkage()));
    }

    #[Test]
    public function linkagesDifferWhenTheCreditNoteDiffers(): void
    {
        $one = new RefundedCharge(
            $this->payment(),
            $this->chargeTxn(),
            $this->chargeRef(),
            Some($this->creditNote('cn_1')),
        );
        $two = new RefundedCharge(
            $this->payment(),
            $this->chargeTxn(),
            $this->chargeRef(),
            Some($this->creditNote('cn_2')),
        );

        self::assertFalse($one->equals($two));
    }

    #[Test]
    public function anAbsentCreditNoteIsExpressedAsNone(): void
    {
        self::assertTrue($this->linkage()->creditNote->isNone());
    }
}
