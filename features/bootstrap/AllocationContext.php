<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\ShortfallWaiverTransactionFactory;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use PHPUnit\Framework\Assert;
use Psl\Str;
use Psl\Vec;

/**
 * Acceptance steps for the Allocation context. Drives the production
 * per-obligation aggregate directly; emitted facts are read from releaseEvents.
 */
final class AllocationContext implements Context
{
    /** @var array<string, Allocation> keyed by order id */
    private array $allocations = [];

    private string $firstOrder = '';

    private string $secondOrder = '';

    private bool $rejected = false;

    private ?string $refusal = null;

    private ?Transaction $waiver = null;

    /** @var list<object> */
    private array $lastEvents = [];

    #[Given('an obligation of :amount GBP for order :order')]
    public function anObligation(string $amount, string $order): void
    {
        $this->openObligation($order, $amount);
        $this->firstOrder = $order;
    }

    #[Given('a second obligation of :amount GBP for order :order')]
    public function aSecondObligation(string $amount, string $order): void
    {
        $this->openObligation($order, $amount);
        $this->secondOrder = $order;
    }

    #[Given('an obligation of :amount GBP for order :order with line caps :lineA :amountA GBP and :lineB :amountB GBP')]
    public function anObligationWithLineCaps(
        string $amount,
        string $order,
        string $lineA,
        string $amountA,
        string $lineB,
        string $amountB,
    ): void {
        $orderId = OrderId::fromString($order);
        $this->allocations[$order] = Allocation::open(
            AllocationId::fromString("alloc-{$order}"),
            $orderId,
            Money::of($amount, 'GBP'),
            new AllocatedAmount(
                ObligationRef::forLine($orderId, LineId::fromString($lineA)),
                Money::of($amountA, 'GBP'),
            ),
            new AllocatedAmount(
                ObligationRef::forLine($orderId, LineId::fromString($lineB)),
                Money::of($amountB, 'GBP'),
            ),
        );
        $this->firstOrder = $order;
    }

    #[Given('a captured payment :source has allocated :amount GBP')]
    public function aCapturedPaymentHasAllocated(string $source, string $amount): void
    {
        $this->first()->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[When('a captured payment :source allocates :amount GBP')]
    public function aCapturedPaymentAllocates(string $source, string $amount): void
    {
        $allocation = $this->first();
        $allocation->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
        $this->lastEvents = $allocation->releaseEvents();
    }

    #[When('captured payment :source allocates :amount GBP to the first')]
    public function allocatesToTheFirst(string $source, string $amount): void
    {
        $this->allocations[$this->firstOrder]->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[When('captured payment :source allocates :amount GBP to the second')]
    public function allocatesToTheSecond(string $source, string $amount): void
    {
        $this->allocations[$this->secondOrder]->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[When('captured payment :source allocates :offered GBP line-level :lineA :amountA GBP and :lineB :amountB GBP')]
    public function allocatesLineLevel(
        string $source,
        string $offered,
        string $lineA,
        string $amountA,
        string $lineB,
        string $amountB,
    ): void {
        $order = OrderId::fromString($this->firstOrder);

        $this->allocateAcrossLines(
            $source,
            $offered,
            new AllocatedAmount(ObligationRef::forLine($order, LineId::fromString($lineA)), Money::of($amountA, 'GBP')),
            new AllocatedAmount(ObligationRef::forLine($order, LineId::fromString($lineB)), Money::of($amountB, 'GBP')),
        );
    }

    /**
     * The whole offer onto one line — a deposit, or a second source taking up what
     * the first left. The split still reconciles: one slice for the whole offer.
     */
    #[When('captured payment :source allocates :offered GBP line-level to :line')]
    public function allocatesLineLevelToOneLine(string $source, string $offered, string $line): void
    {
        $this->allocateAcrossLines(
            $source,
            $offered,
            new AllocatedAmount(
                ObligationRef::forLine(OrderId::fromString($this->firstOrder), LineId::fromString($line)),
                Money::of($offered, 'GBP'),
            ),
        );
    }

    #[When('captured payment :source attempts to reverse :amount GBP')]
    public function attemptsToReverse(string $source, string $amount): void
    {
        try {
            $this->first()->reverse(
                $this->payment($source),
                ObligationRef::forOrder(OrderId::fromString($this->firstOrder)),
                Money::of($amount, 'GBP'),
            );
        } catch (Throwable) {
            $this->rejected = true;
        }
    }

    #[When('captured payment :source reverses :amount GBP')]
    public function reverses(string $source, string $amount): void
    {
        $allocation = $this->first();
        $allocation->reverse(
            $this->payment($source),
            ObligationRef::forOrder(OrderId::fromString($this->firstOrder)),
            Money::of($amount, 'GBP'),
        );
        $this->lastEvents = $allocation->releaseEvents();
    }

    #[Given('a lender advance :source has allocated :amount GBP')]
    public function aLenderAdvanceHasAllocated(string $source, string $amount): void
    {
        $this->first()->allocate(
            FundingSourceRef::lenderAdvance($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[Given('lender advance :source has given back :amount GBP')]
    public function aLenderAdvanceHasGivenBack(string $source, string $amount): void
    {
        $this->first()->reverse(
            FundingSourceRef::lenderAdvance($source),
            ObligationRef::forOrder(OrderId::fromString($this->firstOrder)),
            Money::of($amount, 'GBP'),
        );
    }

    #[When('the business waives :amount GBP on the order under reference :reference')]
    #[Given('the business has waived :amount GBP on the order under reference :reference')]
    public function theBusinessWaives(string $amount, string $reference): void
    {
        $money = Money::of($amount, 'GBP');
        $allocation = $this->first();
        $this->refusal = null;

        try {
            $allocation->allocate(FundingSourceRef::waiver($reference), $money, FundingCapacity::exactly($money));
            $this->lastEvents = $allocation->releaseEvents();
            $this->waiver = ShortfallWaiverTransactionFactory::forWaiver(
                TransactionId::fromString("txn-{$reference}"),
                OrderId::fromString($this->firstOrder),
                $money,
                $reference,
                Instant::of(1_750_000_000),
            );
        } catch (DomainException $refused) {
            $this->refusal = $refused->getMessage();
        }
    }

    #[Then('the waiver is a :type transaction of :amount GBP')]
    public function theWaiverIsATransaction(string $type, string $amount): void
    {
        $waiver = $this->waiver ?? throw new RuntimeException('No waiver was recorded.');

        Assert::assertSame($type, $waiver->type->wireName());
        Assert::assertTrue($waiver->money->isEqualTo(Money::of($amount, 'GBP')), "Recorded {$waiver->money}.");
    }

    #[Then('the waiver posts :posting')]
    public function theWaiverPosts(string $posting): void
    {
        $waiver = $this->waiver ?? throw new RuntimeException('No waiver was recorded.');
        $entry = new DefaultPostingPolicy(new SingleBank('main'))->post($waiver, new DefaultChartOfAccounts());
        $debits = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isDebit()),
            static fn($line): string => "Dr {$line->account->code}",
        );
        $credits = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isCredit()),
            static fn($line): string => "Cr {$line->account->code}",
        );

        Assert::assertSame($posting, Str\join([...$debits, ...$credits], ' / '));
    }

    #[Then('the waiver is refused because :reason')]
    public function theWaiverIsRefused(string $reason): void
    {
        Assert::assertNotNull($this->refusal, 'The waiver was not refused.');
        Assert::assertStringContainsString($reason, $this->refusal);
    }

    #[Then('no allocation fact is emitted')]
    public function noAllocationFactIsEmitted(): void
    {
        Assert::assertSame([], $this->lastEvents);
    }

    #[Then('the total allocated is :amount GBP')]
    public function theTotalAllocatedIs(string $amount): void
    {
        $this->assertMoney($amount, $this->first()->totalAllocated(), 'total allocated');
    }

    #[Then('the total allocated is :amount GBP on the first')]
    public function theTotalAllocatedIsOnTheFirst(string $amount): void
    {
        $this->assertMoney($amount, $this->allocations[$this->firstOrder]->totalAllocated(), 'first total');
    }

    #[Then('the total allocated is :amount GBP on the second')]
    public function theTotalAllocatedIsOnTheSecond(string $amount): void
    {
        $this->assertMoney($amount, $this->allocations[$this->secondOrder]->totalAllocated(), 'second total');
    }

    #[Then('the remaining is :amount GBP')]
    public function theRemainingIs(string $amount): void
    {
        $this->assertMoney($amount, $this->first()->remaining(), 'remaining');
    }

    #[Then('the cumulative overpayment excess is :amount GBP')]
    public function theCumulativeOverpaymentExcessIs(string $amount): void
    {
        $this->assertMoney($amount, $this->first()->overpaymentExcess(), 'overpayment excess');
    }

    #[Then('the allocation to line :line is :amount GBP')]
    public function theAllocationToLineIs(string $line, string $amount): void
    {
        $this->assertMoney($amount, $this->first()->allocatedToLine(LineId::fromString($line)), "line {$line}");
    }

    #[Then('an :name fact is emitted')]
    public function aFactIsEmitted(string $name): void
    {
        foreach ($this->lastEvents as $event) {
            if ((AllocationEventNames::MAP[$event::class] ?? null) === $name) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} fact among the emitted events.");
    }

    #[Then('an :name fact for :amount GBP is emitted')]
    public function aFactForAmountIsEmitted(string $name, string $amount): void
    {
        $this->aFactIsEmitted($name);
        $money = Money::of($amount, 'GBP');

        foreach ($this->lastEvents as $event) {
            if ((AllocationEventNames::MAP[$event::class] ?? null) === $name && $event->excess->isEqualTo($money)) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} fact carrying GBP {$amount}.");
    }

    #[Then('the reversal is rejected')]
    #[Then('the line allocation is rejected')]
    public function theOperationIsRejected(): void
    {
        if (!$this->rejected) {
            throw new RuntimeException('Expected the operation to be rejected.');
        }

        $this->rejected = false;
    }

    private function allocateAcrossLines(string $source, string $offered, AllocatedAmount ...$lines): void
    {
        $allocation = $this->first();

        try {
            $allocation->allocateAcrossLines(
                $this->payment($source),
                Money::of($offered, 'GBP'),
                FundingCapacity::exactly(Money::of($offered, 'GBP')),
                ...$lines,
            );
            $this->lastEvents = $allocation->releaseEvents();
        } catch (Throwable) {
            $this->rejected = true;
        }
    }

    private function openObligation(string $order, string $amount): void
    {
        $this->allocations[$order] = Allocation::open(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($amount, 'GBP'),
        );
    }

    private function payment(string $reference): FundingSourceRef
    {
        return new FundingSourceRef(FundingSourceKind::CapturedPayment, $reference);
    }

    private function first(): Allocation
    {
        return (
            $this->allocations[$this->firstOrder] ?? throw new RuntimeException(
                'The scenario has no primary obligation.',
            )
        );
    }

    private function assertMoney(string $expected, Money $actual, string $label): void
    {
        if (!$actual->isEqualTo(Money::of($expected, 'GBP'))) {
            throw new RuntimeException("Expected {$label} GBP {$expected}, got {$actual}.");
        }
    }
}
