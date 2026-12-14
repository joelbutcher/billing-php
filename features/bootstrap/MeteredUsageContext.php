<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Ordering\Order;

use function Superscript\Monads\Option\None;

/**
 * Acceptance steps for metered API usage: rated usage windows billed as an order in
 * arrears, or debited from prepaid credit bought in packs.
 *
 * Every step drives the real Ordering and CustomerBalance aggregates. Where the core has
 * no operation for what a scenario describes, the step uses the nearest one it does have
 * and says so, and the scenario's assertions describe the outcome the missing operation
 * must produce.
 */
final class MeteredUsageContext implements Context
{
    private const string PROVIDER = 'stripe';

    private ?Order $invoice = null;

    private int $lines = 0;

    /** Why the core refused a usage line, when it did. */
    private ?string $lineRefusal = null;

    private ?CustomerBalance $balance = null;

    private ?Money $pack = null;

    /** @var array<string, Money> what each usage window was debited */
    private array $windows = [];

    private ?string $withdrawalRefusal = null;

    private bool $withdrawalRequested = false;

    #[Given('a usage invoice for the API customer')]
    public function aUsageInvoiceForTheApiCustomer(): void
    {
        $this->invoice = Order::draft(
            new DraftOrder(
                OrderId::fromString('usage-2026-11'),
                CustomerId::fromString('api-customer'),
                OrderOrigin::RecurringInvoice,
                Currency::of('GBP'),
            ),
        );
        $this->lines = 0;
        $this->lineRefusal = null;
    }

    #[When(':quantity :unit at :rate GBP each are billed on it')]
    public function unitsAreBilled(int $quantity, string $unit, string $rate): void
    {
        $unitAmount = Money::of($rate, 'GBP');

        $this->bill($quantity, $unit, $unitAmount, $unitAmount->multipliedBy($quantity));
    }

    #[When('the usage invoice is issued')]
    public function theUsageInvoiceIsPlaced(): void
    {
        if ($this->lineRefusal !== null) {
            return;
        }

        $this->requireInvoice()->place(Instant::of(1_780_000_000));
    }

    #[Then('the usage invoice comes to :amount GBP')]
    public function theUsageInvoiceAsksFor(string $amount): void
    {
        if ($this->lineRefusal !== null) {
            throw new RuntimeException(
                "Expected the usage line to be billed, but the core refused it: {$this->lineRefusal}",
            );
        }

        $due = $this->requireInvoice()->amountDue()->expect('a placed invoice has an amount due');

        self::assertMoney($amount, $due, 'the invoice to come to');
    }

    /** A pack bought by card is an ordinary top-up, naming the charge it can be paid back to. */
    #[Given('the API customer bought a :amount GBP credit pack by card')]
    public function theApiCustomerBoughtACreditPack(string $amount): void
    {
        $this->balance = CustomerBalance::open(CustomerBalanceId::fromString('balance-api-customer'));
        $this->pack = Money::of($amount, 'GBP');
        $this->windows = [];
        $this->withdrawalRefusal = null;
        $this->withdrawalRequested = false;

        $this->requireBalance()->credit(
            $this->pack,
            CreditOrigin::prepaymentFor(PaymentId::fromString('pack-payment-1'), self::packCharge()),
        );
    }

    #[Given('the API customer was given :amount GBP of promotional credit')]
    public function theApiCustomerWasGivenPromotionalCredit(string $amount): void
    {
        $this->requireBalance()->credit(Money::of($amount, 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
    }

    /**
     * Expiry is the consumer's policy, and so is the choice to draw it from the pack's card
     * money. A debit cannot name the funds it draws on, so the nearest operation is the one
     * the balance documents for expiring credit under your own policy: a plain debit of the
     * pack's unused amount, which leaves the balance to choose.
     */
    #[When('the business expires the unused :amount GBP credit pack, using up the pack\'s card money')]
    public function theCreditPackExpiresUnused(string $amount): void
    {
        $this->requireBalance()->debit(Money::of($amount, 'GBP'));
    }

    #[When('usage window :window is paid :amount GBP from the API customer\'s credit')]
    public function aUsageWindowIsDebited(string $window, string $amount): void
    {
        $money = Money::of($amount, 'GBP');

        $this
            ->requireBalance()
            ->debitFor(self::windowCharge($window), $money)
            ->expect('the pack covers every window the scenario debits');
        $this->windows[$window] = $money;
    }

    /**
     * Nothing reverses a charge debit, so the nearest operation is a credit note for what the
     * window took.
     */
    #[When('usage window :window is credited back in full')]
    public function aUsageWindowIsCreditedBack(string $window): void
    {
        $debited = $this->windows[$window] ?? throw new RuntimeException("Usage window {$window} was never debited.");

        $this->requireBalance()->credit($debited, CreditOrigin::of(CreditSource::CreditNote));
    }

    #[Then('the API customer holds :amount GBP of credit')]
    public function theApiCustomerHoldsCredit(string $amount): void
    {
        self::assertMoney(
            $amount,
            $this->requireBalance()->internalAvailableIn(Currency::of('GBP')),
            'the customer to hold',
        );
    }

    /** The balance's refusal for paying back more card money than the pack has left. */
    #[Then('paying :amount GBP back to the card that bought the pack is refused, as more than the pack has left')]
    public function payingBackIsRefused(string $amount): void
    {
        $reason = 'exceeds_top_up';
        $this->requestWithdrawal($amount);

        if ($this->withdrawalRefusal !== $reason) {
            throw new RuntimeException(
                "Expected paying GBP {$amount} back to be refused as {$reason}, but it was "
                . ($this->withdrawalRefusal === null ? 'accepted.' : "refused as {$this->withdrawalRefusal}."),
            );
        }
    }

    #[Then('paying :amount GBP back to the card that bought the pack is accepted')]
    public function payingBackIsAccepted(string $amount): void
    {
        $this->requestWithdrawal($amount);

        if ($this->withdrawalRefusal !== null) {
            throw new RuntimeException(
                "Expected paying GBP {$amount} back to be accepted, but it was refused as {$this->withdrawalRefusal}.",
            );
        }
    }

    private function bill(int $quantity, string $unit, Money $unitAmount, Money $total): void
    {
        $this->lines++;

        try {
            $this->requireInvoice()->addLine(
                new OrderLine(
                    LineId::fromString('usage-line-' . $this->lines),
                    None(),
                    $unit,
                    $quantity,
                    $unitAmount,
                    [],
                    [],
                    $total,
                ),
            );
        } catch (InvalidArgumentException $refusal) {
            $this->lineRefusal = $refusal->getMessage();
        }
    }

    private function requestWithdrawal(string $amount): void
    {
        if ($this->withdrawalRequested) {
            throw new RuntimeException('This scenario has already asked to pay credit back.');
        }

        $this->withdrawalRequested = true;
        $pack = $this->pack ?? throw new RuntimeException('The API customer bought no credit pack.');

        $result = $this->requireBalance()->requestWithdrawal(
            WithdrawalId::fromString('withdrawal-1'),
            Money::of($amount, 'GBP'),
            self::packCharge(),
            new ChargeRefundability($pack, Money::zero('GBP')),
        );

        $this->withdrawalRefusal = $result->isErr() ? $result->unwrapErr()->reason->value : null;
    }

    private static function packCharge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString(self::PROVIDER), 'charge', 'ch_pack_1');
    }

    private static function windowCharge(string $window): ExternalRef
    {
        return new ExternalRef(Provider::fromString('internal'), 'usage_window', $window);
    }

    private static function assertMoney(string $expected, Money $actual, string $label): void
    {
        if (!$actual->isEqualTo(Money::of($expected, 'GBP'))) {
            throw new RuntimeException("Expected {$label} GBP {$expected}, got {$actual}.");
        }
    }

    private function requireInvoice(): Order
    {
        return $this->invoice ?? throw new RuntimeException('The scenario has no usage invoice.');
    }

    private function requireBalance(): CustomerBalance
    {
        return $this->balance ?? throw new RuntimeException('The API customer has no credit.');
    }
}
