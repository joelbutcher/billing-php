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
 * per-order aggregate directly, and reads what it recorded from releaseEvents.
 */
final class AllocationContext implements Context
{
    /** @var array<string, Allocation> keyed by order id */
    private array $allocations = [];

    private string $firstOrder = '';

    private bool $rejected = false;

    private ?string $refusal = null;

    private ?Transaction $waiver = null;

    /** @var list<object> */
    private array $lastEvents = [];

    /** The first order a scenario opens is the one its unnamed steps ("towards it") act on. */
    #[Given('order :order is for :amount GBP')]
    public function orderIsFor(string $order, string $amount): void
    {
        $this->allocations[$order] = Allocation::open(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($amount, 'GBP'),
        );
        $this->firstOrder = $this->firstOrder === '' ? $order : $this->firstOrder;
    }

    /** Each line of the order owes its own share, which caps what can be put towards that line. */
    #[Given('order :order is for :amount GBP: :amountA GBP of :lineA and :amountB GBP of :lineB')]
    public function orderIsForAcrossLines(
        string $order,
        string $amount,
        string $amountA,
        string $lineA,
        string $amountB,
        string $lineB,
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

    #[Given('payment :source has put :amount GBP towards it')]
    public function paymentHasPutTowardsIt(string $source, string $amount): void
    {
        $this->first()->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[When('payment :source puts :amount GBP towards it')]
    public function paymentPutsTowardsIt(string $source, string $amount): void
    {
        $allocation = $this->first();
        $allocation->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
        $this->lastEvents = $allocation->releaseEvents();
    }

    #[When('payment :source puts :amount GBP towards order :order')]
    public function paymentPutsTowardsOrder(string $source, string $amount, string $order): void
    {
        $this->allocation($order)->allocate(
            $this->payment($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[When('payment :source puts :offered GBP towards it, split :amountA GBP to :lineA and :amountB GBP to :lineB')]
    public function paymentPutsTowardsItSplitAcrossLines(
        string $source,
        string $offered,
        string $amountA,
        string $lineA,
        string $amountB,
        string $lineB,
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
     * The whole payment onto one line: a deposit, or a second payment taking up what
     * the first left. The split still adds up: one share for the whole payment.
     */
    #[When('payment :source puts :offered GBP towards line :line')]
    public function paymentPutsTowardsLine(string $source, string $offered, string $line): void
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

    #[When('payment :source tries to take back :amount GBP')]
    public function paymentTriesToTakeBack(string $source, string $amount): void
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

    #[When('payment :source takes back :amount GBP')]
    public function paymentTakesBack(string $source, string $amount): void
    {
        $allocation = $this->first();
        $allocation->reverse(
            $this->payment($source),
            ObligationRef::forOrder(OrderId::fromString($this->firstOrder)),
            Money::of($amount, 'GBP'),
        );
        $this->lastEvents = $allocation->releaseEvents();
    }

    #[Given('lender advance :source has put :amount GBP towards it')]
    public function lenderAdvanceHasPutTowardsIt(string $source, string $amount): void
    {
        $this->first()->allocate(
            FundingSourceRef::lenderAdvance($source),
            Money::of($amount, 'GBP'),
            FundingCapacity::exactly(Money::of($amount, 'GBP')),
        );
    }

    #[Given(':amount GBP of lender advance :source has been given back')]
    public function lenderAdvanceHasBeenGivenBack(string $amount, string $source): void
    {
        $this->first()->reverse(
            FundingSourceRef::lenderAdvance($source),
            ObligationRef::forOrder(OrderId::fromString($this->firstOrder)),
            Money::of($amount, 'GBP'),
        );
    }

    #[When('the business waives :amount GBP of what the order owes, under reference :reference')]
    #[Given('the business has waived :amount GBP of what the order owes, under reference :reference')]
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

    #[Then('the waiver is recorded as a :type transaction of :amount GBP')]
    public function theWaiverIsRecordedAsATransaction(string $type, string $amount): void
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

    #[Then('nothing new is recorded against the order')]
    public function nothingNewIsRecorded(): void
    {
        Assert::assertSame([], $this->lastEvents);
    }

    #[Then('the order has been paid :amount GBP')]
    public function theOrderHasBeenPaid(string $amount): void
    {
        $this->assertMoney($amount, $this->first()->totalAllocated(), 'total allocated');
    }

    #[Then('order :order has been paid :amount GBP')]
    public function orderHasBeenPaid(string $order, string $amount): void
    {
        $this->assertMoney($amount, $this->allocation($order)->totalAllocated(), "total allocated to {$order}");
    }

    #[Then('the order still owes :amount GBP')]
    public function theOrderStillOwes(string $amount): void
    {
        $this->assertMoney($amount, $this->first()->remaining(), 'remaining');
    }

    /**
     * Checks both the overpayment just reported, carrying the exact excess, and the
     * order's running total of excess.
     */
    #[Then(':amount GBP was overpaid')]
    public function wasOverpaid(string $amount): void
    {
        $this->assertRecorded('billing.allocation.overpayment_detected', $amount);
        $this->assertMoney($amount, $this->first()->overpaymentExcess(), 'overpayment excess');
    }

    #[Then('line :line has been paid :amount GBP')]
    public function lineHasBeenPaid(string $line, string $amount): void
    {
        $this->assertMoney($amount, $this->first()->allocatedToLine(LineId::fromString($line)), "line {$line}");
    }

    #[Then('the payment is recorded against the order')]
    public function thePaymentIsRecorded(): void
    {
        $this->assertRecorded('billing.allocation.recorded');
    }

    #[Then('the reversal is recorded against the order')]
    public function theReversalIsRecorded(): void
    {
        $this->assertRecorded('billing.allocation.reversed');
    }

    #[Then('taking the money back is refused')]
    #[Then('the split is refused')]
    public function theOperationIsRefused(): void
    {
        if (!$this->rejected) {
            throw new RuntimeException('Expected the operation to be refused.');
        }

        $this->rejected = false;
    }

    /** The event, by its stored name, among those the last step released; with an amount, its excess must match. */
    private function assertRecorded(string $name, ?string $amount = null): void
    {
        foreach ($this->lastEvents as $event) {
            if ((AllocationEventNames::MAP[$event::class] ?? null) !== $name) {
                continue;
            }

            if ($amount === null || $event->excess->isEqualTo(Money::of($amount, 'GBP'))) {
                return;
            }
        }

        throw new RuntimeException(
            $amount === null
                ? "Expected a {$name} event among those released."
                : "Expected a {$name} event carrying GBP {$amount}.",
        );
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

    private function payment(string $reference): FundingSourceRef
    {
        return new FundingSourceRef(FundingSourceKind::CapturedPayment, $reference);
    }

    private function first(): Allocation
    {
        return $this->allocation($this->firstOrder);
    }

    private function allocation(string $order): Allocation
    {
        return $this->allocations[$order] ?? throw new RuntimeException("The scenario has no order {$order}.");
    }

    private function assertMoney(string $expected, Money $actual, string $label): void
    {
        if (!$actual->isEqualTo(Money::of($expected, 'GBP'))) {
            throw new RuntimeException("Expected {$label} GBP {$expected}, got {$actual}.");
        }
    }
}
