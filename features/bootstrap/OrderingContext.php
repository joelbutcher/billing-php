<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Infra\Ordering\Order;
use Psl\Str;
use Psl\Vec;
use Superscript\Monads\Option\None;

/**
 * Acceptance steps for the Ordering context. Drives the aggregate directly;
 * saga wiring is exercised by the Process feature, and command-bus wiring
 * belongs to the consumer.
 */
final class OrderingContext implements Context
{
    private ?Order $order = null;

    private ?Throwable $rejection = null;

    /**
     * Every event released from the order so far. Releasing drains the buffer, so
     * the steps that read the stream share this rather than each draining it.
     *
     * @var list<object>
     */
    private array $released = [];

    private int $lineSequence = 0;

    #[Given('a draft :origin order in GBP')]
    public function aDraftedOrder(string $origin): void
    {
        $this->order = Order::draft(
            new DraftOrder(
                OrderId::fromString('order-1'),
                CustomerId::fromString('cus-1'),
                match ($origin) {
                    'checkout' => OrderOrigin::Checkout,
                    'recurring-invoice' => OrderOrigin::RecurringInvoice,
                    'quote-accepted' => OrderOrigin::QuoteAccepted,
                    'manual' => OrderOrigin::Manual,
                    'adjustment' => OrderOrigin::Adjustment,
                    'credit-note' => OrderOrigin::CreditNote,
                    default => throw new RuntimeException("Unknown order origin {$origin}."),
                },
                Currency::of('GBP'),
            ),
        );
        $this->rejection = null;
        $this->released = [];
        $this->lineSequence = 0;
    }

    #[Given('a placed checkout order for :amount GBP')]
    public function aPlacedCheckoutOrderFor(string $amount): void
    {
        $this->aDraftedOrder('checkout');
        $this->addLine('item', $amount);
        $this->placeTheOrder();
    }

    #[When('I add a line :description for :amount GBP')]
    public function addLine(string $description, string $amount): void
    {
        $this->requireOrder()->addLine($this->line($description, Money::of($amount, 'GBP')));
    }

    #[When('I try to add a line :description for :amount GBP')]
    public function tryToAddLine(string $description, string $amount): void
    {
        try {
            $this->addLine($description, $amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    /**
     * A credit line takes money off the order. The feature states it as a positive
     * amount, the way a person reads it, and the line is stored negative.
     */
    #[When('I add a credit line :description for :amount GBP')]
    public function addCreditLine(string $description, string $amount): void
    {
        $this->requireOrder()->addLine($this->line($description, Money::of($amount, 'GBP')->negated()));
    }

    #[When('I try to add a credit line :description for :amount GBP')]
    public function tryToAddCreditLine(string $description, string $amount): void
    {
        try {
            $this->addCreditLine($description, $amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('I add a line :description for :amount GBP including :tax GBP of :code')]
    public function addTaxedLine(string $description, string $amount, string $tax, string $code): void
    {
        $this->addLineWithTax($description, Money::of($amount, 'GBP'), Money::of($tax, 'GBP'), $code);
    }

    #[When('I add a credit line :description for :amount GBP including :tax GBP of :code')]
    public function addTaxedCreditLine(string $description, string $amount, string $tax, string $code): void
    {
        $this->addLineWithTax(
            $description,
            Money::of($amount, 'GBP')->negated(),
            Money::of($tax, 'GBP')->negated(),
            $code,
        );
    }

    #[When('I apply a :amount GBP discount with the code :label')]
    public function applyFixedDiscount(string $amount, string $label): void
    {
        $this->requireOrder()->applyDiscount(
            new DiscountSnapshot(new None(), $label, DiscountKind::Fixed, Money::of($amount, 'GBP')),
        );
    }

    #[When('I place the order')]
    public function placeTheOrder(): void
    {
        $this->requireOrder()->place(Instant::of(1_750_000_000));
    }

    #[When('I try to place the order')]
    public function tryToPlaceTheOrder(): void
    {
        try {
            $this->placeTheOrder();
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('I cancel the order')]
    public function cancelTheOrder(): void
    {
        $this->requireOrder()->cancel();
    }

    #[When('the order is now partly paid, with :amount GBP allocated to it')]
    public function markPartiallyPaid(string $amount): void
    {
        $this->requireOrder()->markPartiallyPaid(Money::of($amount, 'GBP'));
    }

    #[When('I try to mark the order partly paid, with :amount GBP allocated to it')]
    public function tryToMarkPartiallyPaid(string $amount): void
    {
        try {
            $this->markPartiallyPaid($amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('nothing is allocated to the order any more')]
    public function markUnpaid(): void
    {
        $this->requireOrder()->markUnpaid();
    }

    #[When('the order is now fully paid, with :amount GBP allocated to it')]
    public function markPaid(string $amount): void
    {
        $this->requireOrder()->markPaid(Money::of($amount, 'GBP'));
    }

    #[When('the order is now partly refunded, with :amount GBP refunded so far')]
    public function markPartiallyRefunded(string $amount): void
    {
        $this->requireOrder()->markPartiallyRefunded(Money::of($amount, 'GBP'));
    }

    #[When('I try to mark the order partly refunded, with :amount GBP refunded so far')]
    public function tryToMarkPartiallyRefunded(string $amount): void
    {
        try {
            $this->markPartiallyRefunded($amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('the order is marked complete')]
    public function completeTheOrder(): void
    {
        $this->requireOrder()->complete();
    }

    #[When('the order is now fully refunded, with :amount GBP refunded in all')]
    public function markRefunded(string $amount): void
    {
        $this->requireOrder()->markRefunded(Money::of($amount, 'GBP'));
    }

    #[When('a new payment deadline is set on the order')]
    public function resetPaymentDeadline(): void
    {
        $this->requireOrder()->setPaymentDeadline(DeadlineId::fromString('deadline-1'), Instant::of(1_750_600_000));
    }

    #[When('the order expires')]
    public function expireTheOrder(): void
    {
        $this->requireOrder()->expire(Instant::of(1_750_600_001));
    }

    #[Then("the order's status is :state")]
    public function orderStateIs(string $state): void
    {
        $actual = $this->requireOrder()->state()->value;

        if ($actual !== $state) {
            throw new RuntimeException("Expected order state {$state}, got {$actual}.");
        }
    }

    #[Then('the amount due is :amount GBP')]
    public function amountDueIs(string $amount): void
    {
        $due = $this->requireOrder()->amountDue()->expect('A placed order always has an amount due.');

        if (!$due->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected amount due GBP {$amount}, got {$due}.");
        }
    }

    #[Then('the customer is given :amount GBP of credit')]
    public function theOrderRaisesCustomerCredit(string $amount): void
    {
        $credit = $this->requireOrder()->netCredit()->expect('The order netted below zero.')->amountDue;

        if (!$credit->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected customer credit GBP {$amount}, got {$credit}.");
        }
    }

    #[Then('that credit includes :amount GBP of :code')]
    public function theCustomerCreditCarriesTax(string $amount, string $code): void
    {
        $credit = $this->requireOrder()->netCredit()->expect('The order netted below zero.');

        foreach ($credit->taxes as $tax) {
            if ($tax->code !== $code) {
                continue;
            }

            if (!$tax->amount->isEqualTo(Money::of($amount, 'GBP'))) {
                throw new RuntimeException("Expected GBP {$amount} of {$code} on the credit, got {$tax->amount}.");
            }

            return;
        }

        throw new RuntimeException("The customer credit carries no {$code} tax.");
    }

    #[Then('that credit includes no tax')]
    public function theCustomerCreditCarriesNoTax(): void
    {
        $credit = $this->requireOrder()->netCredit()->expect('The order netted below zero.');

        if ($credit->taxes !== []) {
            throw new RuntimeException('Expected an untaxed customer credit, but it carries tax codes.');
        }
    }

    /**
     * The feature says how much tax the placement takes off, as a positive amount.
     * On the placed event that relief is a negative tax total.
     */
    #[Then('the placed order takes :amount GBP off the :code owed')]
    public function thePlacedOrderTakesTaxOff(string $amount, string $code): void
    {
        $expected = Money::of($amount, 'GBP')->negated();

        foreach ($this->released() as $event) {
            if (!$event instanceof OrderPlaced) {
                continue;
            }

            foreach ($event->totals->taxes as $tax) {
                if ($tax->code === $code && $tax->amount->isEqualTo($expected)) {
                    return;
                }
            }
        }

        throw new RuntimeException("Expected billing.order.placed to carry GBP {$expected} of {$code} tax.");
    }

    #[Then('the change is refused')]
    public function theChangeIsRejected(): void
    {
        if ($this->rejection === null) {
            throw new RuntimeException('Expected the change to be rejected, but it was accepted.');
        }

        $this->rejection = null;
    }

    /**
     * The feature lists the order's events in words ("line added"), and each maps to
     * its stored name ("billing.order.line_added").
     */
    #[Then("the order's history is :names")]
    public function theOrdersHistoryIs(string $names): void
    {
        $recorded = [];

        foreach ($this->released() as $event) {
            $recorded[] = OrderingEventNames::MAP[$event::class] ?? throw new RuntimeException(
                'Unmapped event class ' . $event::class . '.',
            );
        }

        $expected = Vec\map(
            Str\split($names, ','),
            static fn(string $name): string => 'billing.order.' . Str\replace(Str\trim($name), ' ', '_'),
        );

        if ($recorded !== $expected) {
            throw new RuntimeException(
                'Expected stream [' . Str\join($expected, ', ') . '], got [' . Str\join($recorded, ', ') . '].',
            );
        }
    }

    /**
     * @return list<object>
     */
    private function released(): array
    {
        foreach ($this->requireOrder()->releaseEvents() as $event) {
            $this->released[] = $event;
        }

        return $this->released;
    }

    private function line(string $description, Money $amount): OrderLine
    {
        ++$this->lineSequence;

        return new OrderLine(
            LineId::fromString("line-{$this->lineSequence}"),
            new None(),
            $description,
            1,
            $amount,
            [],
            [],
            $amount,
        );
    }

    private function addLineWithTax(string $description, Money $amount, Money $tax, string $code): void
    {
        ++$this->lineSequence;

        $this->requireOrder()->addLine(
            new OrderLine(
                LineId::fromString("line-{$this->lineSequence}"),
                new None(),
                $description,
                1,
                $amount,
                [],
                [new TaxLine($code, $code, TaxTreatment::Inclusive, $tax)],
                $amount,
            ),
        );
    }

    private function requireOrder(): Order
    {
        return $this->order ?? throw new RuntimeException('The scenario has no order.');
    }
}
