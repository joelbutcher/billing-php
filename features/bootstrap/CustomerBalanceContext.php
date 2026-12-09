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
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use Psl\Iter;
use Psl\Type;
use Psl\Vec;

use function Superscript\Monads\Option\None;

final class CustomerBalanceContext implements Context
{
    private ?CustomerBalance $balance = null;

    private ?string $debitRejection = null;

    private ?string $withdrawalRejection = null;

    private string $alreadyRefunded = '0.00';

    private bool $rejected = false;

    private bool $refused = false;

    /** @var list<object> */
    private array $events = [];

    #[Given('a customer with no balance')]
    public function aCustomerWithNoBalance(): void
    {
        $this->balance = CustomerBalance::open(CustomerBalanceId::fromString('cust-1'));
        $this->rejected = false;
        $this->refused = false;
        $this->events = [];
        $this->alreadyRefunded = '0.00';
    }

    /** A card top-up names its payment and the charge that captured it, which is what makes it withdrawable. */
    #[Given('a customer who topped up :amount GBP by card')]
    public function aCustomerWhoToppedUpByCard(string $amount): void
    {
        $this->aCustomerWithNoBalance();
        $this->require()->credit(
            Money::of($amount, 'GBP'),
            CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), $this->ref('charge', 'ch_1')),
        );
    }

    #[Given('a customer whose top-up of :amount GBP named no charge')]
    public function aCustomerWhoseTopUpNamedNoCharge(string $amount): void
    {
        $this->aCustomerWithNoBalance();
        $this->require()->credit(
            Money::of($amount, 'GBP'),
            CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')),
        );
    }

    #[Given(':amount GBP of that top-up was already refunded to the card')]
    public function ofThatTopUpWasAlreadyRefunded(string $amount): void
    {
        $this->alreadyRefunded = $amount;
    }

    #[Given('a customer with a :amount GBP internal balance')]
    public function aCustomerWithInternalBalance(string $amount): void
    {
        $this->aCustomerWithNoBalance();
        $this->require()->credit(Money::of($amount, 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
    }

    #[Given('a customer with a gateway-held mirror of :amount GBP')]
    public function aCustomerWithGatewayMirror(string $amount): void
    {
        $this->aCustomerWithNoBalance();
        $this->require()->pushGatewayCredit(
            Money::of($amount, 'GBP'),
            CreditOrigin::of(CreditSource::CreditNote),
            $this->ref('customer', 'cust-1'),
        );
    }

    #[When(':amount GBP is credited as :source')]
    public function gbpIsCredited(string $amount, string $source): void
    {
        $this->require()->credit(Money::of($amount, 'GBP'), $this->creditOrigin($source));
    }

    #[When(':amount EUR is credited as :source')]
    public function eurIsCredited(string $amount, string $source): void
    {
        $this->require()->credit(Money::of($amount, 'EUR'), $this->creditOrigin($source));
    }

    #[When(':amount GBP is credited as the refund :refund')]
    public function gbpIsCreditedAsARefund(string $amount, string $refund): void
    {
        $this->require()->credit(
            Money::of($amount, 'GBP'),
            CreditOrigin::refundToBalance(RefundId::fromString($refund)),
        );
    }

    /** The webhook handler for a top-up's billing.payment.captured, naming the payment and the gateway event. */
    #[When(':amount GBP is credited for the top-up payment :payment captured by gateway event :capture')]
    public function gbpIsCreditedForACapturedTopUp(string $amount, string $payment, string $capture): void
    {
        $this->require()->credit(
            Money::of($amount, 'GBP'),
            CreditOrigin::prepaymentFor(
                PaymentId::fromString($payment),
                null,
                Type\non_empty_string()->coerce($capture),
            ),
        );
    }

    #[When(':amount GBP is credited as a refund naming nothing')]
    public function gbpIsCreditedAsARefundNamingNothing(string $amount): void
    {
        // There is no aggregate call to make: the origin cannot be built, so the
        // credit never reaches the balance at all.
        try {
            CreditOrigin::of(CreditSource::RefundToBalance);
        } catch (InvalidArgumentException) {
            $this->refused = true;
        }
    }

    #[When(':amount GBP is applied to order :order')]
    public function isAppliedToOrder(string $amount, string $order): void
    {
        $result = $this->require()->applyToOrder(OrderId::fromString($order), Money::of($amount, 'GBP'));
        $this->rejected = $result->isErr();
    }

    /** An application named by the message that asked for it, so a redelivery is recognised. */
    #[When(':amount GBP is applied to order :order as application :application')]
    public function isAppliedToOrderAsApplication(string $amount, string $order, string $application): void
    {
        $result = $this->require()->applyToOrder(
            OrderId::fromString($order),
            Money::of($amount, 'GBP'),
            Type\non_empty_string()->coerce($application),
        );

        if (!$result->isOk()) {
            throw new RuntimeException("Expected the application {$application} to be answered Ok.");
        }
    }

    /** A charge your own billing system raised, settled from the balance by its reference. */
    #[When(':amount GBP is debited for the charge :charge')]
    public function isDebitedForTheCharge(string $amount, string $charge): void
    {
        $result = $this->require()->debitFor($this->ref('charge', $charge), Money::of($amount, 'GBP'));
        $this->debitRejection = $result->isErr() ? $result->unwrapErr()->reason->value : null;
    }

    #[When('the gateway reports it auto-applied :amount GBP to an invoice')]
    public function theGatewayAutoApplied(string $amount): void
    {
        $this->require()->ingestGatewayApplication(Money::of($amount, 'GBP'), $this->ref('invoice', 'inv-1'), 'evt-1');
    }

    #[When('reconciliation fetches a gateway balance of :amount GBP')]
    public function reconciliationFetches(string $amount): void
    {
        $this->require()->reconcileMirror(Money::of($amount, 'GBP'));
    }

    #[Then('the internal GBP balance is :amount GBP')]
    public function theInternalGbpBalanceIs(string $amount): void
    {
        $this->assertMoney($amount, 'GBP', $this->require()->internalAvailableIn(Currency::of('GBP')), 'internal GBP');
    }

    #[Then('the internal EUR balance is :amount EUR')]
    public function theInternalEurBalanceIs(string $amount): void
    {
        $this->assertMoney($amount, 'EUR', $this->require()->internalAvailableIn(Currency::of('EUR')), 'internal EUR');
    }

    #[Then('the mirrored GBP balance is :amount GBP')]
    public function theMirroredGbpBalanceIs(string $amount): void
    {
        $this->assertMoney(
            $amount,
            'GBP',
            $this->require()->gatewayMirrorIn(Currency::of('GBP')),
            'gateway mirror GBP',
        );
    }

    #[Then('that credit names the refund :refund')]
    public function thatCreditNamesTheRefund(string $refund): void
    {
        foreach ($this->released() as $event) {
            if (
                $event instanceof BalanceCredited
                && $event->origin->refund->isSomeAnd(static fn(RefundId $named): bool => $named->equals(RefundId::fromString(
                    $refund,
                )))
            ) {
                return;
            }
        }

        throw new RuntimeException("Expected the emitted credit to name refund {$refund}.");
    }

    #[Then('raising the credit is refused as a programmer error')]
    public function raisingTheCreditIsRefused(): void
    {
        if (!$this->refused) {
            throw new RuntimeException('Expected building a refund credit with no refund to be refused.');
        }

        $this->refused = false;
    }

    #[Then('applying is rejected as :reason')]
    public function applyingIsRejected(string $reason): void
    {
        if (!$this->rejected) {
            throw new RuntimeException("Expected the application to be rejected as {$reason}.");
        }

        $this->rejected = false;
    }

    #[Then('debiting the charge is rejected as :reason')]
    public function debitingTheChargeIsRejected(string $reason): void
    {
        if ($this->debitRejection !== $reason) {
            throw new RuntimeException("Expected the charge debit to be rejected as {$reason}.");
        }
    }

    #[Then('the charge :charge is debited exactly once')]
    public function theChargeIsDebitedExactlyOnce(string $charge): void
    {
        $ref = $this->ref('charge', $charge);
        $debits = Vec\filter(
            $this->released(),
            static fn(object $event): bool => $event instanceof BalanceDebited
            && $event->charge->isSomeAnd(static fn(ExternalRef $named): bool => $named->equals($ref)),
        );

        if (Iter\count($debits) !== 1) {
            throw new RuntimeException(
                'Expected exactly one billing.balance.debited fact naming the charge, found '
                . Iter\count($debits)
                . '.',
            );
        }
    }

    #[Then('order :order received :count balance application(s)')]
    public function orderReceivedBalanceApplications(string $order, int $count): void
    {
        $id = OrderId::fromString($order);
        $applications = Vec\filter(
            $this->released(),
            static fn(object $event): bool => $event instanceof BalanceAppliedToOrder && $event->orderId->equals($id),
        );

        if (Iter\count($applications) !== $count) {
            throw new RuntimeException(
                "Expected {$count} billing.balance.applied_to_order facts for {$order}, found "
                . Iter\count($applications)
                . '.',
            );
        }
    }

    #[Then('a :name fact is emitted')]
    public function aFactIsEmitted(string $name): void
    {
        foreach ($this->released() as $event) {
            if ((CustomerBalanceEventNames::MAP[$event::class] ?? null) === $name) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} fact among the emitted events.");
    }

    #[Then('a :name fact for :amount GBP is emitted')]
    public function aFactForAmountIsEmitted(string $name, string $amount): void
    {
        $money = Money::of($amount, 'GBP');

        foreach ($this->released() as $event) {
            if (
                (CustomerBalanceEventNames::MAP[$event::class] ?? null) === $name
                && $event->amount->isEqualTo($money)
            ) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} fact carrying GBP {$amount}.");
    }

    /** The top-up's captured amount bounds what its card can take back. */
    #[When(':amount GBP of it is withdrawn back to the card that topped it up with :captured GBP')]
    public function isWithdrawnBackToTheCard(string $amount, string $captured): void
    {
        $result = $this->require()->requestWithdrawal(
            self::withdrawal(),
            Money::of($amount, 'GBP'),
            $this->ref('charge', 'ch_1'),
            new ChargeRefundability(Money::of($captured, 'GBP'), Money::of($this->alreadyRefunded, 'GBP')),
        );
        $this->withdrawalRejection = $result->isErr() ? $result->unwrapErr()->reason->value : null;
    }

    /** A charge this balance never saw, such as another customer's top-up. */
    #[When(':amount GBP of it is withdrawn back to the card behind charge :charge, which captured :captured GBP')]
    public function isWithdrawnBackToAnotherCard(string $amount, string $charge, string $captured): void
    {
        $result = $this->require()->requestWithdrawal(
            self::withdrawal(),
            Money::of($amount, 'GBP'),
            $this->ref('charge', $charge),
            new ChargeRefundability(Money::of($captured, 'GBP'), Money::zero('GBP')),
        );
        $this->withdrawalRejection = $result->isErr() ? $result->unwrapErr()->reason->value : null;
    }

    #[When('the gateway accepts the refund for the withdrawal')]
    public function theGatewayAcceptsTheRefund(): void
    {
        $this->require()->submitWithdrawal(
            self::withdrawal(),
            new GatewayAck($this->ref('refund', 're_1'), Instant::of(1_750_000_000)),
        );
    }

    #[When('the gateway confirms the refund for the withdrawal')]
    public function theGatewayConfirmsTheRefund(): void
    {
        $this->require()->markWithdrawalPaid(self::withdrawal(), Instant::of(1_750_000_100));
    }

    #[When('the gateway declines the refund for the withdrawal')]
    public function theGatewayDeclinesTheRefund(): void
    {
        $this->require()->failWithdrawal(
            self::withdrawal(),
            new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined', false, None()),
            Instant::of(1_750_000_200),
        );
    }

    #[Then('the withdrawal is refused as :reason')]
    public function theWithdrawalIsRefused(string $reason): void
    {
        if ($this->withdrawalRejection !== $reason) {
            throw new RuntimeException("Expected the withdrawal to be refused as {$reason}.");
        }

        if ($this->require()->withdrawalState(self::withdrawal())->isSome()) {
            throw new RuntimeException('A refused withdrawal must record nothing.');
        }
    }

    #[Then('the withdrawal produces a :type of :amount GBP')]
    public function theWithdrawalProduces(string $type, string $amount): void
    {
        $payout = $this
            ->require()
            ->producedWithdrawalTransaction(self::withdrawal())
            ->expect('a paid withdrawal produces its payout');

        if ($payout->type->wireName() !== $type) {
            throw new RuntimeException("Expected a {$type}, got {$payout->type->wireName()}.");
        }

        $this->assertMoney($amount, 'GBP', $payout->money, 'a payout of');
    }

    #[Then('the withdrawal produces no payout')]
    public function theWithdrawalProducesNoPayout(): void
    {
        if ($this->require()->producedWithdrawalTransaction(self::withdrawal())->isSome()) {
            throw new RuntimeException('A withdrawal that was not paid must post nothing.');
        }
    }

    private static function withdrawal(): WithdrawalId
    {
        return WithdrawalId::fromString('wd-1');
    }

    /**
     * Every emitted fact this scenario has seen.
     *
     * `releaseEvents()` drains the buffer, so accumulating here is what lets more
     * than one Then step assert on the same fact, in any order.
     *
     * @return list<object>
     */
    private function released(): array
    {
        foreach ($this->require()->releaseEvents() as $event) {
            $this->events[] = $event;
        }

        return $this->events;
    }

    /**
     * The refund source is deliberately absent: it needs a refund to name, so it
     * has its own step rather than a bare source string.
     */
    private function creditOrigin(string $source): CreditOrigin
    {
        return CreditOrigin::of(match ($source) {
            'goodwill' => CreditSource::Goodwill,
            'overpayment' => CreditSource::Overpayment,
            'credit_note' => CreditSource::CreditNote,
            default => throw new RuntimeException("Unknown credit source {$source}."),
        });
    }

    private function ref(string $type, string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    private function require(): CustomerBalance
    {
        return $this->balance ?? throw new RuntimeException('The scenario has no customer balance.');
    }

    private function assertMoney(string $expected, string $currency, Money $actual, string $label): void
    {
        if (!$actual->isEqualTo(Money::of($expected, $currency))) {
            throw new RuntimeException("Expected {$label} {$currency} {$expected}, got {$actual}.");
        }
    }
}
