<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\EndLenderAdvanceEarly;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\MutableVector;

#[CoversClass(LenderAdvanceId::class)]
#[CoversClass(FundLenderAdvance::class)]
#[CoversClass(RecordLenderCommission::class)]
#[CoversClass(RecordCommissionClawback::class)]
#[CoversClass(RecordAdvanceClawback::class)]
#[CoversClass(RefundAdvanceToLender::class)]
#[CoversClass(EndLenderAdvanceEarly::class)]
final class LenderAdvanceCommandsTest extends TestCase
{
    private static function ref(string $type): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), $type, "{$type}_1");
    }

    #[Test]
    public function anAdvanceIdIsAnAggregateRootIdEqualByValue(): void
    {
        $id = LenderAdvanceId::fromString('advance-1');

        self::assertInstanceOf(AggregateRootId::class, $id);
        self::assertSame('advance-1', $id->toString());
        self::assertTrue($id->equals(LenderAdvanceId::fromString('advance-1')));
        self::assertFalse($id->equals(LenderAdvanceId::fromString('advance-2')));
    }

    #[Test]
    public function fundingKeepsItsOwnCopyOfTheOrders(): void
    {
        $orders = new MutableVector([OrderId::fromString('order-1'), OrderId::fromString('order-2')]);

        $command = new FundLenderAdvance(
            LenderAdvanceId::fromString('advance-1'),
            Provider::fromString('acme_lender'),
            $orders,
            Money::of('900.00', 'GBP'),
            self::ref('advance'),
            TransactionId::fromString('txn-1'),
            Instant::of(1_000),
        );
        $orders->add(OrderId::fromString('order-3'));
        $orders->remove(0);

        self::assertCount(2, $command->orderIds);
        self::assertSame('order-1', $command->orderIds->at(0)->value);
        self::assertSame('order-2', $command->orderIds->at(1)->value);
        self::assertSame('advance-1', $command->advanceId->value);
        self::assertSame('acme_lender', $command->lender->value);
        self::assertTrue($command->amount->isEqualTo(Money::of('900.00', 'GBP')));
        self::assertTrue($command->advance->equals(self::ref('advance')));
        self::assertSame('txn-1', $command->transactionId->value);
        self::assertTrue($command->fundedAt->isEqualTo(Instant::of(1_000)));
    }

    #[Test]
    public function eachMoneyFactCarriesWhatItIsGiven(): void
    {
        $advance = LenderAdvanceId::fromString('advance-1');
        $id = TransactionId::fromString('txn-2');
        $amount = Money::of('50.00', 'GBP');
        $at = Instant::of(2_000);

        $commission = new RecordLenderCommission($advance, $id, $amount, self::ref('commission'), $at);
        $commissionClawback = new RecordCommissionClawback($advance, $id, $amount, self::ref('clawback'), $at);
        $clawback = new RecordAdvanceClawback($advance, $id, $amount, self::ref('clawback'), $at);
        $levy = new TaxTotal('LEVY', Money::of('5.00', 'GBP'));
        $refund = new RefundAdvanceToLender($advance, $id, $amount, [$levy], self::ref('refund'), $at);

        self::assertTrue($commission->commission->equals(self::ref('commission')));
        self::assertTrue($commissionClawback->clawback->equals(self::ref('clawback')));
        self::assertTrue($clawback->clawback->equals(self::ref('clawback')));
        self::assertTrue($refund->refund->equals(self::ref('refund')));
        self::assertSame([$levy], $refund->taxes);
        self::assertTrue($refund->gross->isEqualTo($amount));
        self::assertTrue($refund->refundedAt->isEqualTo($at));

        foreach ([$commission, $commissionClawback, $clawback] as $command) {
            self::assertTrue($command->advanceId->equals($advance));
            self::assertTrue($command->transactionId->equals($id));
            self::assertTrue($command->amount->isEqualTo($amount));
            self::assertTrue($command->recordedAt->isEqualTo($at));
        }
    }

    private static function ending(string $taken, string $undone, string $owedAgain): EndLenderAdvanceEarly
    {
        return new EndLenderAdvanceEarly(
            LenderAdvanceId::fromString('advance-1'),
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            Money::of($taken, 'GBP'),
            Money::of($undone, 'GBP'),
            Money::of($owedAgain, 'GBP'),
            [new TaxTotal('VAT', Money::of('50.00', 'GBP'))],
            self::ref('early_ending'),
            EndingReason::cancelled(),
            Instant::of(3_000),
        );
    }

    #[Test]
    public function anEarlyEndingCarriesBothPartsOfTheLendersFigure(): void
    {
        $command = self::ending('500.00', '300.00', '200.00');

        self::assertSame('advance-1', $command->advanceId->value);
        self::assertSame('txn-end-rtl', $command->refundTransactionId->value);
        self::assertSame('txn-end-clw', $command->clawbackTransactionId->value);
        self::assertTrue($command->taken->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertTrue($command->undone->isEqualTo(Money::of('300.00', 'GBP')));
        self::assertTrue($command->owedAgain->isEqualTo(Money::of('200.00', 'GBP')));
        self::assertCount(1, $command->undoneTaxes);
        self::assertTrue($command->ending->equals(self::ref('early_ending')));
        self::assertTrue($command->reason->equals(EndingReason::cancelled()));
        self::assertTrue($command->endedAt->isEqualTo(Instant::of(3_000)));
    }

    #[Test]
    public function anEarlyEndingNamingOneTransactionForBothPartsIsRefusedWhenItIsMade(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'An early ending needs two different transaction ids; txn-end was given for both.',
        );

        new EndLenderAdvanceEarly(
            LenderAdvanceId::fromString('advance-1'),
            TransactionId::fromString('txn-end'),
            TransactionId::fromString('txn-end'),
            Money::of('500.00', 'GBP'),
            Money::of('300.00', 'GBP'),
            Money::of('200.00', 'GBP'),
            [],
            self::ref('early_ending'),
            EndingReason::cancelled(),
            Instant::of(3_000),
        );
    }

    #[Test]
    public function anEarlyEndingWhosePartsDoNotAddUpIsRefusedWhenItIsMade(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('the parts add up to GBP 450.00, not the lender\'s GBP 500.00');

        self::ending('500.00', '300.00', '150.00');
    }
}
