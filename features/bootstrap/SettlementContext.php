<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineStatus;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use Psl\Iter;

/**
 * Acceptance steps for the Settlement context. Assembles a settlement
 * report line by line, ingests it through the production aggregate, and reads
 * the outcome (matched lines, recorded fee and payout transactions and raised
 * discrepancies) off the aggregate's query surface and the events it recorded.
 * The declared payout defaults to the lines' net (gross less fee) unless a
 * scenario overrides it, which is how a genuine "the payout doesn't match its
 * lines" discrepancy is provoked.
 */
final class SettlementContext implements Context
{
    private string $provider = 'stripe';

    private string $payout = '';

    /** @var list<SettlementLine> */
    private array $lines = [];

    /** @var array<string, bool> keyed by charge id — true when a matching Transaction is known */
    private array $known = [];

    /**
     * The amount the ledger recorded for a charge, keyed by charge id. Defaults to
     * the line's own gross — a scenario overrides it to provoke a genuine amount
     * divergence on a line that still matches by reference.
     *
     * @var array<string, Money>
     */
    private array $ledgerAmounts = [];

    /**
     * Charges the ledger has been carrying unsettled long enough that the consumer
     * wants them chased, keyed by charge id. Deciding what "long enough" means is
     * the consumer's, never the core's.
     *
     * @var array<string, Money>
     */
    private array $outstanding = [];

    private ?Money $declaredOverride = null;

    /**
     * The ledger facts this report's lines settle, as handed to the reconciler —
     * what posting the period starts from before adding what the settlement
     * recorded.
     *
     * @var list<Transaction>
     */
    private array $settled = [];

    private ?Settlement $settlement = null;

    /** @var list<non-empty-string> the names of the events ingesting the report recorded */
    private array $recordedEventNames = [];

    #[Given(':provider sends a report for payout :payout')]
    public function aSettlementReport(string $provider, string $payout): void
    {
        $this->provider = $provider;
        $this->payout = $payout;
        $this->lines = [];
        $this->known = [];
        $this->ledgerAmounts = [];
        $this->outstanding = [];
        $this->declaredOverride = null;
        $this->settled = [];
        $this->settlement = null;
        $this->recordedEventNames = [];
    }

    #[Given('it includes a :gross GBP charge :charge, less a :fee GBP fee')]
    public function itSettlesACharge(string $gross, string $charge, string $fee): void
    {
        $this->addLine($charge, $gross, $fee);
    }

    #[Given('it includes a :gross GBP charge :charge, less a :fee GBP fee, but says the payout is :declared GBP')]
    public function itSettlesAChargeButDeclares(string $gross, string $charge, string $fee, string $declared): void
    {
        $this->addLine($charge, $gross, $fee);
        $this->declaredOverride = Money::of($declared, 'GBP');
    }

    #[Given('it includes a :gross GBP charge :charge, less a :fee GBP fee, which the books recorded as :ledger GBP')]
    public function itSettlesAChargeTheLedgerRecordedDifferently(
        string $gross,
        string $charge,
        string $fee,
        string $ledger,
    ): void {
        $this->addLine($charge, $gross, $fee);
        $this->ledgerAmounts[$charge] = Money::of($ledger, 'GBP');
    }

    #[Given('it includes a :gross GBP refund :reference, with :fee GBP of fees handed back')]
    public function itRefundsAgainst(string $gross, string $reference, string $fee): void
    {
        // Signed as the payout file states it: a refund debits the merchant, and the
        // fee handed back with it debits the merchant's fee total too.
        $this->lines[] = new SettlementLine(
            SettlementLineType::Refund,
            new ExternalRef(Provider::fromString($this->provider), 'refund', $reference),
            Money::of($gross, 'GBP')->negated(),
            Money::of($fee, 'GBP')->negated(),
        );
        $this->known[$reference] ??= true;
    }

    #[Given('it includes a :gross GBP refund :reference, with the provider keeping its fee')]
    public function itRefundsAgainstKeepingTheFee(string $gross, string $reference): void
    {
        $this->itRefundsAgainst($gross, $reference, '0.00');
    }

    #[Given('the books have no record of charge :charge')]
    public function theBooksHaveNoRecordOf(string $charge): void
    {
        $this->known[$charge] = false;
    }

    #[Given('the books are still waiting on a :amount GBP charge :charge to be paid out')]
    public function theLedgerIsStillCarryingAnUnsettledCharge(string $amount, string $charge): void
    {
        $this->outstanding[$charge] = Money::of($amount, 'GBP');
    }

    #[When('the merchant reconciles the report')]
    public function theMerchantReconcilesTheReport(): void
    {
        $this->ingest();
    }

    #[Then('charge :charge is matched to the books')]
    public function settlementLineIsMatched(string $charge): void
    {
        $matched = $this
            ->settlement()
            ->lineStatus($this->charge($charge))
            ->isSomeAnd(static fn(SettlementLineStatus $status): bool => $status === SettlementLineStatus::Matched);

        if (!$matched) {
            throw new RuntimeException("Expected settlement line {$charge} to be matched.");
        }
    }

    #[Then('a :type transaction of :amount GBP is recorded')]
    public function aTransactionIsRecorded(string $type, string $amount): void
    {
        $expected = TransactionTypeNames::default()->named($type);
        $money = Money::of($amount, 'GBP');

        foreach ($this->settlement()->recordedTransactions() as $transaction) {
            if ($transaction->type->wireName() === $expected->wireName() && $transaction->money->isEqualTo($money)) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$type} transaction of GBP {$amount} to be recorded.");
    }

    #[Then('no :type transaction of :amount GBP is recorded')]
    public function noTransactionIsRecorded(string $type, string $amount): void
    {
        $unexpected = TransactionTypeNames::default()->named($type);
        $money = Money::of($amount, 'GBP');

        foreach ($this->settlement()->recordedTransactions() as $transaction) {
            if ($transaction->type->wireName() === $unexpected->wireName() && $transaction->money->isEqualTo($money)) {
                throw new RuntimeException("Expected no {$type} transaction of GBP {$amount} to be recorded.");
            }
        }
    }

    #[Then('posting the period clears :account')]
    public function postingThePeriodClears(string $account): void
    {
        $this->assertPostedNet($account, Money::of('0.00', 'GBP'));
    }

    /** Fees are an expense, so they sit as a debit. */
    #[Then('posting the period books :amount GBP of fees to :account')]
    public function postingThePeriodBooksFees(string $amount, string $account): void
    {
        $this->assertPostedNet($account, Money::of($amount, 'GBP'));
    }

    /** Money out of a bank account is a credit to it. */
    #[Then('posting the period takes :amount GBP out of :account')]
    public function postingThePeriodTakesOut(string $amount, string $account): void
    {
        $this->assertPostedNet($account, Money::of($amount, 'GBP')->negated());
    }

    /** A negative payout: the provider takes money from the merchant's bank. */
    #[Then('the provider takes :amount GBP back from the merchant instead of paying out')]
    public function theProviderTakesMoneyBack(string $amount): void
    {
        $declared = $this->settlement()->declaredPayout();

        if (!$declared->isEqualTo(Money::of($amount, 'GBP')->negated())) {
            throw new RuntimeException(
                "Expected the settlement to declare a payout of GBP -{$amount}, but it declares {$declared}.",
            );
        }
    }

    #[Then('no discrepancy is flagged')]
    public function noDiscrepancyIsFlagged(): void
    {
        if (!$this->settlement()->isReconciled()) {
            throw new RuntimeException('Expected the settlement to reconcile with no discrepancy.');
        }
    }

    #[Then('charge :charge is flagged as unknown to the books')]
    public function theChargeIsFlaggedAsUnknown(string $charge): void
    {
        $this->assertDiscrepancyRecorded();
        $target = $this->charge($charge);

        foreach ($this->settlement()->discrepancies() as $discrepancy) {
            if ($discrepancy->kind !== SettlementDiscrepancyKind::UnmatchedLine) {
                continue;
            }

            $matchesLine = $discrepancy->line->isSomeAnd(
                static fn(SettlementLine $line): bool => $line->reference->equals($target),
            );

            if ($matchesLine) {
                return;
            }
        }

        throw new RuntimeException("Expected a discrepancy for the unmatched line {$charge}.");
    }

    #[Then('charge :charge is flagged because its amount differs from the books')]
    public function theChargeIsFlaggedForItsAmount(string $charge): void
    {
        $this->assertDiscrepancyRecorded();
        $target = $this->charge($charge);

        foreach ($this->settlement()->discrepancies() as $discrepancy) {
            if ($discrepancy->kind !== SettlementDiscrepancyKind::AmountMismatch) {
                continue;
            }

            $matchesLine = $discrepancy->line->isSomeAnd(
                static fn(SettlementLine $line): bool => $line->reference->equals($target),
            );

            if ($matchesLine) {
                return;
            }
        }

        throw new RuntimeException("Expected an amount-mismatch discrepancy for line {$charge}.");
    }

    #[Then('charge :charge is flagged as never paid out')]
    public function theChargeIsFlaggedAsNeverPaidOut(string $charge): void
    {
        $this->assertDiscrepancyRecorded();
        $target = $this->charge($charge);

        foreach ($this->settlement()->discrepancies() as $discrepancy) {
            if ($discrepancy->kind !== SettlementDiscrepancyKind::UnsettledTransaction) {
                continue;
            }

            $matchesCharge = $discrepancy->transaction->isSomeAnd(
                static fn(Transaction $transaction): bool => $transaction->externalRef->equals($target),
            );

            if ($matchesCharge) {
                return;
            }
        }

        throw new RuntimeException("Expected an unsettled-transaction discrepancy for charge {$charge}.");
    }

    #[Then("payout :payout is flagged because its lines don't add up to it")]
    public function thePayoutIsFlagged(string $payout): void
    {
        $this->assertDiscrepancyRecorded();

        if (!$this->settlement()->payout()->equals($this->payoutRef($payout))) {
            throw new RuntimeException("The settlement under test is not for payout {$payout}.");
        }

        foreach ($this->settlement()->discrepancies() as $discrepancy) {
            if ($discrepancy->kind === SettlementDiscrepancyKind::PayoutMismatch) {
                return;
            }
        }

        throw new RuntimeException("Expected a payout-mismatch discrepancy for payout {$payout}.");
    }

    /**
     * Posts the ledger facts the report settled and every fact the settlement
     * recorded through the production posting policy, then checks one account's
     * net: debits less credits. It is what shows a reversed movement ran the
     * right way. Posted forwards, it would leave the gateway's clearing short.
     */
    private function assertPostedNet(string $account, Money $expected): void
    {
        $policy = new DefaultPostingPolicy();
        $chart = new DefaultChartOfAccounts();
        $net = Money::of('0.00', 'GBP');

        foreach ([...$this->settled, ...$this->settlement()->recordedTransactions()] as $transaction) {
            foreach ($policy->post($transaction, $chart)->lines as $line) {
                if ($line->account->code !== $account) {
                    continue;
                }

                $net = $line->side === JournalSide::Debit ? $net->plus($line->amount) : $net->minus($line->amount);
            }
        }

        if (!$net->isEqualTo($expected)) {
            throw new RuntimeException("Expected {$account} to net to {$expected}, but it nets to {$net}.");
        }
    }

    private function addLine(string $charge, string $gross, string $fee): void
    {
        $this->lines[] = new SettlementLine(
            SettlementLineType::Charge,
            $this->charge($charge),
            Money::of($gross, 'GBP'),
            Money::of($fee, 'GBP'),
        );
        // A settled line is matchable by default. A scenario removes the match
        // explicitly with "the books have no record of charge X".
        $this->known[$charge] ??= true;
    }

    private function ingest(): void
    {
        $declared = $this->declaredOverride ?? $this->netOfLines();

        $known = [];

        foreach ($this->lines as $line) {
            $chargeId = $line->reference->id;

            if (($this->known[$chargeId] ?? false) === true) {
                // A ledger Transaction is a magnitude with its direction in the
                // type, so a refund line's negative gross is matched against a
                // positive Refund transaction.
                $isRefund = $line->type === SettlementLineType::Refund;

                $known[] = new Transaction(
                    TransactionId::fromString('txn-' . $chargeId),
                    $isRefund ? new Refund() : new Charge(),
                    ($this->ledgerAmounts[$chargeId] ?? $line->gross)->abs(),
                    $line->reference,
                    new Provenance($isRefund ? ProvenanceType::Refund : ProvenanceType::Payment, 'pay-' . $chargeId),
                    Instant::of(1_750_000_000),
                );
            }
        }

        $this->settled = $known;
        $outstanding = [];

        foreach ($this->outstanding as $chargeId => $amount) {
            $transaction = new Transaction(
                TransactionId::fromString('txn-' . $chargeId),
                new Charge(),
                $amount,
                $this->charge($chargeId),
                new Provenance(ProvenanceType::Payment, 'pay-' . $chargeId),
                Instant::of(1_750_000_000),
            );

            // An outstanding transaction is by definition one the ledger accounts
            // for, so it joins the known set too.
            $known[] = $transaction;
            $outstanding[] = $transaction;
        }

        $this->settlement = Settlement::ingest(
            SettlementId::fromString('settle-1'),
            new SettlementReport(
                Provider::fromString($this->provider),
                $this->payoutRef($this->payout),
                $declared,
                Instant::of(1_750_000_000),
                ...$this->lines,
            ),
            new SequentialIdGenerator(),
            ReconciliationFacts::of(...$known)->outstanding(...$outstanding),
        );

        foreach ($this->settlement->releaseEvents() as $event) {
            $this->recordedEventNames[] = SettlementEventNames::MAP[$event::class];
        }
    }

    private function netOfLines(): Money
    {
        $net = Money::of('0.00', 'GBP');

        foreach ($this->lines as $line) {
            $net = $net->plus($line->gross)->minus($line->fee);
        }

        return $net;
    }

    /** Ingesting the report recorded at least one discrepancy event. */
    private function assertDiscrepancyRecorded(): void
    {
        if (!Iter\contains($this->recordedEventNames, 'billing.settlement.discrepancy_detected')) {
            throw new RuntimeException('Expected billing.settlement.discrepancy_detected to be recorded.');
        }
    }

    private function charge(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString($this->provider), 'charge', $id);
    }

    private function payoutRef(string $id): ExternalRef
    {
        return new ExternalRef(Provider::fromString($this->provider), 'payout', $id);
    }

    private function settlement(): Settlement
    {
        return $this->settlement ?? throw new RuntimeException('The scenario has not ingested a settlement report.');
    }
}
