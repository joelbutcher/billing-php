<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The acceptance-bar tie between Refunds and the Ledger: a succeeded gateway
 * refund's Transaction, posted through the default policy, lands as Dr refunds /
 * Cr gateway_clearing:{provider}; the same refund settled onto stored balance
 * lands as Dr refunds / Cr customer_balance:internal, because no money left the
 * bank; a failed refund posts nothing at all.
 */
#[CoversNothing]
final class RefundLedgerPostingTest extends TestCase
{
    private const int AT = 1_750_000_000;

    private function provider(): Provider
    {
        return Provider::fromString('stripe');
    }

    private function charge(): ExternalRef
    {
        return new ExternalRef($this->provider(), 'charge', 'ch_1');
    }

    private function linkage(): RefundedCharge
    {
        return RefundedCharge::of(
            PaymentId::fromString('pay-1'),
            TransactionId::fromString('txn-ch-1'),
            $this->charge(),
        );
    }

    private function ack(): GatewayAck
    {
        return new GatewayAck(new ExternalRef($this->provider(), 'refund', 're_1'), Instant::of(1_000));
    }

    private function requestedRefund(string $amount, ?RefundRoute $route = null): Refund
    {
        return Refund::request(
            new RequestRefund(
                RefundId::fromString('refund-1'),
                $this->linkage(),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of($amount, 'GBP'), Money::of('0.00', 'GBP')),
                $route ?? RefundRoute::toGateway(),
            ),
        )->expect('the refund request is valid');
    }

    /**
     * @return array{JournalLine, JournalLine} the entry's debit and credit line
     */
    private function postedPair(Refund $refund, string $ledger): array
    {
        $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
        self::assertInstanceOf(Transaction::class, $transaction);

        $ledgerId = LedgerId::fromString($ledger);
        $stream = Ledger::open($ledgerId);
        $stream
            ->recordTransaction($transaction, new DefaultPostingPolicy()->post(
                $transaction,
                new DefaultChartOfAccounts(),
            ))
            ->expect('the period is open');

        $events = $this->persistedLedgerEvents($stream, $ledgerId);
        $facts = Vec\filter($events, static fn(object $e): bool => $e instanceof TransactionRecorded);
        $postings = Vec\filter($events, static fn(object $e): bool => $e instanceof JournalEntryPosted);
        self::assertCount(1, $facts, 'A succeeded refund records exactly one Transaction fact.');
        self::assertCount(1, $postings, 'A succeeded refund posts exactly one journal entry.');

        $posting = $postings[0];
        self::assertInstanceOf(JournalEntryPosted::class, $posting);

        $debit = null;
        $credit = null;
        foreach ($posting->entry->lines as $line) {
            if ($line->isDebit()) {
                $debit = $line;
            } else {
                $credit = $line;
            }
        }

        self::assertInstanceOf(JournalLine::class, $debit);
        self::assertInstanceOf(JournalLine::class, $credit);

        return [$debit, $credit];
    }

    /**
     * @return list<object>
     */
    private function persistedLedgerEvents(Ledger $ledger, LedgerId $id): array
    {
        $messages = new InMemoryMessageRepository();
        $repository = new EventSourcedAggregateRootRepository(Ledger::class, $messages);
        $repository->persist($ledger);

        $events = [];
        foreach ($messages->retrieveAll($id) as $message) {
            $events[] = $message->payload();
        }

        return $events;
    }

    #[Test]
    public function aSucceededRefundPostsRefundsAgainstGatewayClearingIntoTheLedgerStream(): void
    {
        $refund = $this->requestedRefund('42.00');
        $refund->submitToGateway($this->ack());
        $refund->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(self::AT));

        [$debit, $credit] = $this->postedPair($refund, 'ledger-1');
        $chart = new DefaultChartOfAccounts();

        self::assertTrue(
            $debit->account->equals($chart->refunds()),
            'The refund debits the refunds contra-income account.',
        );
        self::assertTrue(
            $credit->account->equals($chart->gatewayClearing($this->provider())),
            'The refund credits gateway_clearing:{provider}.',
        );
        self::assertTrue($debit->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($credit->amount->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function aRefundSettledOntoBalancePostsAgainstTheCustomerBalanceLiabilityInstead(): void
    {
        $refund = $this->requestedRefund(
            '42.00',
            RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );
        // No submission: nothing was instructed, so nothing acknowledges it.
        $refund->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(self::AT));

        [$debit, $credit] = $this->postedPair($refund, 'ledger-3');
        $chart = new DefaultChartOfAccounts();

        self::assertTrue($debit->account->equals($chart->refunds()), 'Income is reversed on either route.');
        // The difference that matters: crediting gateway clearing here would take
        // money out of an account that never paid it.
        self::assertTrue(
            $credit->account->equals($chart->customerBalance('internal')),
            'A refund to balance credits the customer-balance liability.',
        );
        self::assertTrue($debit->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($credit->amount->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function aFailedRefundRecordsNeitherATransactionNorAJournalEntry(): void
    {
        $refund = $this->requestedRefund('42.00');
        $refund->submitToGateway($this->ack());
        $refund->fail(
            new GatewayError($this->provider(), 'refund_failed', 'Refund failed.', false, None()),
            Instant::of(self::AT),
        );

        // A failed refund yields no Transaction, so there is nothing to post.
        self::assertTrue($refund->producedTransaction()->isNone());

        $ledgerId = LedgerId::fromString('ledger-2');
        $events = $this->persistedLedgerEvents(Ledger::open($ledgerId), $ledgerId);

        self::assertSame([], $events, 'A failed refund drives no ledger events — no fact, no journal entry.');
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private function taxedRefund(string $amount, array $taxes, ?RefundRoute $route = null): Refund
    {
        return Refund::request(
            new RequestRefund(
                RefundId::fromString('refund-1'),
                $this->linkage(),
                Money::of($amount, 'GBP'),
                RefundReason::CustomerRequest,
                new ChargeRefundability(Money::of('120.00', 'GBP'), Money::of('0.00', 'GBP')),
                $route ?? RefundRoute::toGateway(),
                Some(LineId::fromString('line-1')),
                $taxes,
                Some(new CreditableLine(
                    new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(500)),
                    Money::of('100.00', 'GBP'),
                    Money::of('0.00', 'GBP'),
                    [new CreditableTax('VAT', Money::of('20.00', 'GBP'), Money::of('0.00', 'GBP'))],
                )),
            ),
        )->expect('the stated tax fits the line');
    }

    /**
     * @return array<string, string> each account's signed movement, debits positive
     */
    private function postedMovements(Refund $refund, string $ledger): array
    {
        $transaction = $refund->producedTransaction()->expect('a succeeded refund produces a transaction');
        $entry = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts());
        $ledgerId = LedgerId::fromString($ledger);
        $stream = Ledger::open($ledgerId);
        $stream->recordTransaction($transaction, $entry)->expect('the period is open');

        $postings = Vec\filter(
            $this->persistedLedgerEvents($stream, $ledgerId),
            static fn(object $e): bool => $e instanceof JournalEntryPosted,
        );
        self::assertCount(1, $postings);
        $posting = $postings[0];
        self::assertInstanceOf(JournalEntryPosted::class, $posting);

        $movements = [];
        foreach ($posting->entry->lines as $line) {
            $movements[$line->account->code] = (string) ($line->isDebit()
                ? $line->amount
                : $line->amount->negated())->getAmount();
        }

        return $movements;
    }

    #[Test]
    public function aTaxedGatewayRefundRelievesTheTaxItStates(): void
    {
        $refund = $this->taxedRefund('12.00', [new TaxTotal('VAT', Money::of('2.00', 'GBP'))]);
        $refund->submitToGateway($this->ack());
        $refund->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(self::AT));

        $chart = new DefaultChartOfAccounts();
        self::assertSame(
            [
                $chart->refunds()->code => '10.00',
                $chart->taxLiability('VAT')->code => '2.00',
                $chart->gatewayClearing($this->provider())->code => '-12.00',
            ],
            $this->postedMovements($refund, 'ledger-4'),
        );
    }

    #[Test]
    public function aTaxedRefundToBalanceRelievesTheTaxItStates(): void
    {
        $refund = $this->taxedRefund(
            '12.00',
            [new TaxTotal('VAT', Money::of('2.00', 'GBP'))],
            RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );
        $refund->succeed(TransactionId::fromString('txn-refund-1'), Instant::of(self::AT));

        $chart = new DefaultChartOfAccounts();
        self::assertSame(
            [
                $chart->refunds()->code => '10.00',
                $chart->taxLiability('VAT')->code => '2.00',
                $chart->customerBalance('internal')->code => '-12.00',
            ],
            $this->postedMovements($refund, 'ledger-5'),
        );
    }
}
