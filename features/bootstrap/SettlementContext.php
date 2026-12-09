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
use JoelButcher\Billing\Infra\Settlement\Settlement;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;

/**
 * Acceptance steps for the Settlement context. Assembles a settlement
 * report line by line, ingests it through the production aggregate, and reads
 * the outcome — matched lines, recorded Fee/Payout Transactions and raised
 * discrepancies — off the aggregate's query surface. The declared payout
 * defaults to the lines' net (gross − fee) unless a scenario overrides it, which
 * is exactly how a genuine "the net disagrees" discrepancy is provoked.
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

    #[Given('a settlement report from provider :provider for payout :payout')]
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
    }

    #[Given('it settles a :gross GBP charge :charge with a :fee GBP fee')]
    public function itSettlesACharge(string $gross, string $charge, string $fee): void
    {
        $this->addLine($charge, $gross, $fee);
    }

    #[Given('it settles a :gross GBP charge :charge with a :fee GBP fee but declares a payout of :declared GBP')]
    public function itSettlesAChargeButDeclares(string $gross, string $charge, string $fee, string $declared): void
    {
        $this->addLine($charge, $gross, $fee);
        $this->declaredOverride = Money::of($declared, 'GBP');
    }

    #[Given('it settles a :gross GBP charge :charge with a :fee GBP fee, which the ledger recorded as :ledger GBP')]
    public function itSettlesAChargeTheLedgerRecordedDifferently(
        string $gross,
        string $charge,
        string $fee,
        string $ledger,
    ): void {
        $this->addLine($charge, $gross, $fee);
        $this->ledgerAmounts[$charge] = Money::of($ledger, 'GBP');
    }

    #[Given('it refunds :gross GBP against :reference, the gateway returning a :fee GBP fee')]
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

    #[Given('it refunds :gross GBP against :reference, the gateway keeping its fee')]
    public function itRefundsAgainstKeepingTheFee(string $gross, string $reference): void
    {
        $this->itRefundsAgainst($gross, $reference, '0.00');
    }

    #[Given('the ledger is still carrying an unsettled :amount GBP charge :charge')]
    public function theLedgerIsStillCarryingAnUnsettledCharge(string $amount, string $charge): void
    {
        $this->outstanding[$charge] = Money::of($amount, 'GBP');
    }

    #[When('the report is ingested')]
    public function theReportIsIngested(): void
    {
        $this->ingest();
    }

    #[When('the report is ingested with no matching transaction for :charge')]
    public function theReportIsIngestedWithNoMatchFor(string $charge): void
    {
        $this->known[$charge] = false;
        $this->ingest();
    }

    #[Then('settlement line :charge is matched')]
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

    /**
     * Posts the ledger facts the report settled and every fact the settlement
     * recorded through the production posting policy, then reads one account's
     * net: debits minus credits. It is what shows a reversed movement ran the
     * right way — posted forwards, it would leave the gateway's clearing short.
     */
    #[Then('posting the period nets :account to :amount GBP')]
    public function postingThePeriodNets(string $account, string $amount): void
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

        if (!$net->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected {$account} to net to GBP {$amount}, but it nets to {$net}.");
        }
    }

    #[Then('the settlement declares a payout of :amount GBP')]
    public function theSettlementDeclaresAPayoutOf(string $amount): void
    {
        if (!$this->settlement()->declaredPayout()->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException("Expected the settlement to declare a payout of GBP {$amount}.");
        }
    }

    #[Then('no settlement discrepancy is raised')]
    public function noDiscrepancyIsRaised(): void
    {
        if (!$this->settlement()->isReconciled()) {
            throw new RuntimeException('Expected the settlement to reconcile with no discrepancy.');
        }
    }

    #[Then('a :name fact is raised for line :charge')]
    public function aDiscrepancyFactIsRaisedForLine(string $name, string $charge): void
    {
        $this->assertDiscrepancyFactRaised($name);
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

        throw new RuntimeException("Expected a {$name} fact for the unmatched line {$charge}.");
    }

    #[Then('a :name fact is raised for the amount of line :charge')]
    public function anAmountMismatchFactIsRaisedForLine(string $name, string $charge): void
    {
        $this->assertDiscrepancyFactRaised($name);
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

        throw new RuntimeException("Expected a {$name} amount-mismatch fact for line {$charge}.");
    }

    #[Then('a :name fact is raised for unsettled charge :charge')]
    public function anUnsettledTransactionFactIsRaisedForCharge(string $name, string $charge): void
    {
        $this->assertDiscrepancyFactRaised($name);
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

        throw new RuntimeException("Expected a {$name} unsettled-transaction fact for charge {$charge}.");
    }

    #[Then('a :name fact is raised for payout :payout')]
    public function aDiscrepancyFactIsRaisedForPayout(string $name, string $payout): void
    {
        $this->assertDiscrepancyFactRaised($name);

        if (!$this->settlement()->payout()->equals($this->payoutRef($payout))) {
            throw new RuntimeException("The settlement under test is not for payout {$payout}.");
        }

        foreach ($this->settlement()->discrepancies() as $discrepancy) {
            if ($discrepancy->kind === SettlementDiscrepancyKind::PayoutMismatch) {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} payout-mismatch fact for payout {$payout}.");
    }

    private function addLine(string $charge, string $gross, string $fee): void
    {
        $this->lines[] = new SettlementLine(
            SettlementLineType::Charge,
            $this->charge($charge),
            Money::of($gross, 'GBP'),
            Money::of($fee, 'GBP'),
        );
        // A settled line is matchable by default; a scenario removes the match
        // explicitly via "…with no matching transaction for X".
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
    }

    private function netOfLines(): Money
    {
        $net = Money::of('0.00', 'GBP');

        foreach ($this->lines as $line) {
            $net = $net->plus($line->gross)->minus($line->fee);
        }

        return $net;
    }

    private function assertDiscrepancyFactRaised(string $name): void
    {
        foreach ($this->settlement()->discrepancies() as $_) {
            // The presence of any discrepancy proves the billing.settlement.discrepancy_detected
            // fact was raised (the aggregate records one fact per discrepancy); the
            // specific line/payout target is asserted by the caller.
            if ($name === 'billing.settlement.discrepancy_detected') {
                return;
            }
        }

        throw new RuntimeException("Expected a {$name} fact to be raised.");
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
