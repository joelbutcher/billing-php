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

    #[Given('a drafted :origin order in GBP')]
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

    #[Given('a placed :origin order worth :amount GBP')]
    public function aPlacedOrderWorth(string $origin, string $amount): void
    {
        $this->aDraftedOrder($origin);
        $this->addLine('item', '1', $amount);
        $this->placeTheOrder();
    }

    #[When('I add a line :description of :quantity x :amount GBP')]
    public function addLine(string $description, string $quantity, string $amount): void
    {
        $this->requireOrder()->addLine($this->line($description, (int) $quantity, $amount));
    }

    #[When('I try to add a line :description of :quantity x :amount GBP')]
    public function tryToAddLine(string $description, string $quantity, string $amount): void
    {
        try {
            $this->addLine($description, $quantity, $amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('I add a line :description of :amount GBP including :tax GBP of :code tax')]
    public function addTaxedLine(string $description, string $amount, string $tax, string $code): void
    {
        ++$this->lineSequence;

        $this->requireOrder()->addLine(
            new OrderLine(
                LineId::fromString("line-{$this->lineSequence}"),
                new None(),
                $description,
                1,
                Money::of($amount, 'GBP'),
                [],
                [new TaxLine($code, $code, TaxTreatment::Inclusive, Money::of($tax, 'GBP'))],
                Money::of($amount, 'GBP'),
            ),
        );
    }

    #[When('I apply a :amount GBP fixed discount labelled :label')]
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

    #[When('the order is marked partially paid with :amount GBP')]
    public function markPartiallyPaid(string $amount): void
    {
        $this->requireOrder()->markPartiallyPaid(Money::of($amount, 'GBP'));
    }

    #[When('I try to mark the order partially paid with :amount GBP')]
    public function tryToMarkPartiallyPaid(string $amount): void
    {
        try {
            $this->markPartiallyPaid($amount);
        } catch (Throwable $rejection) {
            $this->rejection = $rejection;
        }
    }

    #[When('the order is marked unpaid')]
    public function markUnpaid(): void
    {
        $this->requireOrder()->markUnpaid();
    }

    #[When('the order is marked paid with :amount GBP')]
    public function markPaid(string $amount): void
    {
        $this->requireOrder()->markPaid(Money::of($amount, 'GBP'));
    }

    #[When('the order is marked partially refunded with :amount GBP')]
    public function markPartiallyRefunded(string $amount): void
    {
        $this->requireOrder()->markPartiallyRefunded(Money::of($amount, 'GBP'));
    }

    #[When('I try to mark the order partially refunded with :amount GBP')]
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

    #[When('the order is marked refunded with :amount GBP')]
    public function markRefunded(string $amount): void
    {
        $this->requireOrder()->markRefunded(Money::of($amount, 'GBP'));
    }

    #[When('a payment deadline is reset on the order')]
    public function resetPaymentDeadline(): void
    {
        $this->requireOrder()->setPaymentDeadline(DeadlineId::fromString('deadline-1'), Instant::of(1_750_600_000));
    }

    #[When('the order expires')]
    public function expireTheOrder(): void
    {
        $this->requireOrder()->expire(Instant::of(1_750_600_001));
    }

    #[Then('the order state is :state')]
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

    #[Then('the order raises customer credit of :amount GBP')]
    public function theOrderRaisesCustomerCredit(string $amount): void
    {
        $credit = $this->requireOrder()->netCredit()->expect('The order netted below zero.')->amountDue;

        if (!$credit->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected customer credit GBP {$amount}, got {$credit}.");
        }
    }

    #[Then('the customer credit carries :amount GBP of :code tax')]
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

    #[Then('the customer credit carries no tax')]
    public function theCustomerCreditCarriesNoTax(): void
    {
        $credit = $this->requireOrder()->netCredit()->expect('The order netted below zero.');

        if ($credit->taxes !== []) {
            throw new RuntimeException('Expected an untaxed customer credit, but it carries tax codes.');
        }
    }

    #[Then('the placement carries :amount GBP of :code tax')]
    public function thePlacementCarriesTax(string $amount, string $code): void
    {
        foreach ($this->released() as $event) {
            if (!$event instanceof OrderPlaced) {
                continue;
            }

            foreach ($event->totals->taxes as $tax) {
                if ($tax->code === $code && $tax->amount->isEqualTo(Money::of($amount, 'GBP'))) {
                    return;
                }
            }
        }

        throw new RuntimeException("Expected billing.order.placed to carry GBP {$amount} of {$code} tax.");
    }

    #[Then('the change is rejected')]
    public function theChangeIsRejected(): void
    {
        if ($this->rejection === null) {
            throw new RuntimeException('Expected the change to be rejected, but it was accepted.');
        }

        $this->rejection = null;
    }

    #[Then('the order stream records :names')]
    public function theOrderStreamRecords(string $names): void
    {
        $recorded = [];

        foreach ($this->released() as $event) {
            $recorded[] = OrderingEventNames::MAP[$event::class] ?? throw new RuntimeException(
                'Unmapped event class ' . $event::class . '.',
            );
        }

        $expected = Vec\map(Str\split($names, ','), Str\trim(...));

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

    private function line(string $description, int $quantity, string $amount): OrderLine
    {
        ++$this->lineSequence;

        return new OrderLine(
            LineId::fromString("line-{$this->lineSequence}"),
            new None(),
            $description,
            $quantity,
            Money::of($amount, 'GBP'),
            [],
            [],
            Money::of($amount, 'GBP')->multipliedBy($quantity),
        );
    }

    private function requireOrder(): Order
    {
        return $this->order ?? throw new RuntimeException('The scenario has no order.');
    }
}
