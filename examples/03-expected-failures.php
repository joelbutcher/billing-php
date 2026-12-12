<?php

declare(strict_types=1);

/*
 * Example 3: expected failures are values, mistakes are exceptions.
 *
 * Three things go wrong here, and the package treats them differently on purpose:
 *
 * - A card is declined. That happens every day, so the gateway port returns
 *   Err(GatewayError) and you record it on the payment. A retry is a new payment.
 * - A customer tries to spend more stored credit than they hold. Also an everyday outcome,
 *   so the balance returns Err(BalanceRejection) — it refuses rather than applying less.
 * - Code builds a journal entry whose debits and credits do not match. No customer causes
 *   that; it is a bug, so it throws UnbalancedJournalEntry.
 *
 * The rule of thumb: if your caller should decide what to do next, you get a value in the
 * return type and the compiler-shaped reminder to handle it. If the only fix is to change the
 * code, you get an exception.
 *
 *     php examples/03-expected-failures.php
 */

use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\UnbalancedJournalEntry;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\Fakes\Gateway\FakeInstantChargeGateway;
use Psl\Collection\Vector;
use Superscript\Monads\Option\Some;

use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

require_once __DIR__ . '/support/bootstrap.php';

$billing = new InMemoryBilling();
$payments = $billing->payments();
$acme = Provider::fromString('acme');
$card = new ExternalRef($acme, 'payment_method', 'pm_card_declined');
$orderId = OrderId::fromString('order-2001');
$amount = Money::of('25.00', 'GBP');

// --- 1. A decline is a value ---------------------------------------------------------------

$gateway = new FakeInstantChargeGateway($acme, $billing->clock)->willDecline(
    new GatewayError($acme, 'card_declined', 'The card was declined.', false, new Some('do_not_honor')),
);

$firstAttempt = Payment::initiate(
    new InitiatePayment(PaymentId::fromString('pay-1'), MethodFamily::Instant, $amount, $acme, Some($orderId), None()),
);

$result = $gateway->charge(
    new ChargeRequest($amount, $card, None(), None(), IdempotencyKey::fromString('charge:pay-1')),
);

// Both outcomes are handled in the open. match() takes the Err branch first.
$declineCode = $result->match(
    static function (GatewayError $error) use ($firstAttempt): string {
        // The decline is recorded on this attempt, which is now finished. The id makes a
        // repeated report of the same decline harmless; a synchronous decline has no webhook
        // id, so derive one from the request.
        $firstAttempt->fail($error, 'decline:charge:pay-1');

        return $error->code;
    },
    static fn(GatewayAck $ack): string => 'unexpectedly accepted as ' . $ack->ref->id,
);
$payments->persist($firstAttempt);

// A retry is a new attempt, with its own id and its own history. The failed one stays failed.
$retry = Payment::initiate(
    new InitiatePayment(PaymentId::fromString('pay-2'), MethodFamily::Instant, $amount, $acme, Some($orderId), None()),
);
$payments->persist($retry);

// --- 2. Over-spending stored credit is a value ---------------------------------------------

$balances = $billing->customerBalances();
$balanceId = CustomerBalanceId::fromString('balance-cus-42');
$balance = CustomerBalance::open($balanceId);
$balance->credit(Money::of('25.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));

// Asking for 40.00 of a 25.00 balance does not quietly apply 25.00: a saga that planned on
// 40.00 arriving would under-collect the rest. It refuses, and records nothing.
$overSpend = $balance->applyToOrder($orderId, Money::of('40.00', 'GBP'))->match(
    static fn(BalanceRejection $rejection): string => $rejection->reason->value,
    static fn(): string => 'applied',
);

// Within the balance, the same call succeeds.
$withinBalance = $balance->applyToOrder($orderId, Money::of('20.00', 'GBP'))->match(
    static fn(BalanceRejection $rejection): string => $rejection->reason->value,
    static fn(): string => 'applied',
);
$balances->persist($balance);

// --- 3. An unbalanced journal entry is a bug -----------------------------------------------

$chart = new DefaultChartOfAccounts();
$unbalanced = null;

try {
    JournalEntry::of(JournalSource::fromEvent('manual:adjustment-1'), $billing->clock->instant(), new Vector([
        JournalLine::debit($chart->accountsReceivable(), Money::of('10.00', 'GBP')),
        JournalLine::credit($chart->revenue(), Money::of('9.99', 'GBP')),
    ]));
} catch (UnbalancedJournalEntry $exception) {
    $unbalanced = $exception->getMessage();
}

$summary = [
    'decline' => [
        'code' => $declineCode,
        'first_attempt' => $payments->retrieve(PaymentId::fromString('pay-1'))->state()->value,
        'retry' => $payments->retrieve(PaymentId::fromString('pay-2'))->state()->value,
    ],
    'balance' => [
        'over_spend' => $overSpend,
        'within_balance' => $withinBalance,
        'left' => (string) $balance->internalAvailableIn(Currency::of('GBP')),
    ],
    'unbalanced_entry' => $unbalanced,
];

print_when_run_directly(__FILE__, $summary);

return $summary;
