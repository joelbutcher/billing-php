<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\EndLenderAdvanceEarly;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory;
use JoelButcher\Billing\Core\Ledger\LenderStatementNet;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Assert;
use Psl\Collection\Vector;
use Psl\Dict;
use Psl\Iter;
use Psl\Str;
use Psl\Type;
use Psl\Vec;

/**
 * Acceptance steps for lender advances. Every money fact goes through a command and the
 * handler a consumer writes for it, into the production aggregate, and the transactions it
 * produces are posted by the default posting policy.
 *
 * A refused command is caught as the consumer's handler would catch it and kept, so a
 * scenario can assert both the refusal and that nothing was recorded.
 */
final class LenderAdvancesContext implements Context
{
    private const string ADVANCE = 'advance-1';

    private const string LENDER = 'acme_lender';

    private ?LenderAdvance $advance = null;

    private ?DomainException $refusal = null;

    /** @var list<non-empty-string> */
    private array $recordedEventNames = [];

    /**
     * What the business and a lender moved outside any one advance: settlements, payments and a
     * statement's net. Kept apart from the advance's own transactions, as a consumer keeps them.
     *
     * @var list<Transaction>
     */
    private array $lenderTransactions = [];

    private ?LenderStatementNet $statement = null;

    private ?LenderStatement $ingested = null;

    /**
     * The reference ids of the lines the taken-in statement stated, in order, so a step can
     * name which lines matched rather than only how many.
     *
     * @var list<string>
     */
    private array $statedReferences = [];

    /**
     * The discrepancies the scenario's "flags" steps have named so far, so `nothing else is
     * flagged` can assert the statement flags exactly those, not merely as many.
     *
     * @var list<LenderStatementDiscrepancy>
     */
    private array $namedDiscrepancies = [];

    private int $sequence = 0;

    /**
     * How many transactions the advance had produced before the latest step, so a step that
     * records two facts at once can be asserted on everything it produced, and only that.
     */
    private int $producedBefore = 0;

    #[Given('lender :lender advances :amount GBP for order :order')]
    public function theLenderAdvances(string $lender, string $amount, string $order): void
    {
        $this->fund($lender, $amount, $order, $lender);
    }

    #[Given('lender :lender advances :amount GBP for order :order under reference :ref')]
    public function theLenderAdvancesUnderReference(string $lender, string $amount, string $order, string $ref): void
    {
        $this->fund($lender, $amount, $order, $lender, $ref);
    }

    #[When('lender :lender advances :amount GBP for order :order under a reference from :provider')]
    public function theLenderAdvancesUnderAnotherReference(
        string $lender,
        string $amount,
        string $order,
        string $provider,
    ): void {
        $this->fund($lender, $amount, $order, $provider);
    }

    #[Given('the lender claws back :amount GBP of the advance')]
    public function theLendersClawbackIsHandled(string $amount): void
    {
        $this->handle(
            new RecordAdvanceClawback(
                self::advanceId(),
                $this->nextTransactionId(),
                self::gbp($amount),
                $this->ref('advance_clawback'),
                $this->nextInstant(),
            ),
        );
    }

    #[Given('the lender claws back :amount GBP under reference :ref')]
    public function theLendersClawbackIsRecordedUnderAReference(string $amount, string $ref): void
    {
        $this->clawBack($amount, $ref);
    }

    #[When('the lender sends a clawback of :amount GBP under reference :ref again')]
    public function theLendersClawbackIsRecordedAgain(string $amount, string $ref): void
    {
        $this->clawBack($amount, $ref);
    }

    #[When('the lender is refunded :amount GBP under reference :ref')]
    public function theAdvanceIsRefundedUnderAReference(string $amount, string $ref): void
    {
        $this->refund($amount, [], $ref);
    }

    #[When(':amount GBP is refunded to the lender, including :tax GBP of :code')]
    public function theAdvanceIsRefundedToTheLender(string $amount, string $tax, string $code): void
    {
        $this->refund($amount, [new TaxTotal(self::code($code), self::gbp($tax))]);
    }

    #[When(':amount GBP is refunded to the lender')]
    #[When('another :amount GBP is refunded to the lender')]
    public function moreOfTheAdvanceIsRefundedToTheLender(string $amount): void
    {
        $this->refund($amount, []);
    }

    #[Given('the lender pays :amount GBP of commission')]
    public function theLenderPaysCommission(string $amount): void
    {
        $this->handle(
            new RecordLenderCommission(
                self::advanceId(),
                $this->nextTransactionId(),
                self::gbp($amount),
                $this->ref('commission'),
                $this->nextInstant(),
            ),
        );
    }

    #[When('the lender takes back :amount GBP of that commission')]
    public function theLenderTakesBackCommission(string $amount): void
    {
        $this->handle(
            new RecordCommissionClawback(
                self::advanceId(),
                $this->nextTransactionId(),
                self::gbp($amount),
                $this->ref('commission_clawback'),
                $this->nextInstant(),
            ),
        );
    }

    #[When(
        'the lender ends the agreement early and takes back :taken GBP under reference :ref because it was :reason:',
    )]
    public function theLenderEndsTheAgreementEarly(string $taken, string $ref, string $reason, TableNode $parts): void
    {
        $undone = self::gbp('0.00');
        $owedAgain = self::gbp('0.00');
        $taxes = [];

        foreach ($parts->getHash() as $row) {
            $amount = self::gbp(Type\string()->coerce($row['amount'] ?? null));

            match ($row['part'] ?? null) {
                'undoes the sale' => $undone = $amount,
                'owed again' => $owedAgain = $amount,
                default => throw new RuntimeException('A part is "undoes the sale" or "owed again".'),
            };

            // Every other column is a tax code, with the tax inside that part.
            foreach (Dict\drop($row, 2) as $code => $tax) {
                if ($tax === '') {
                    continue;
                }

                $taxes[] = new TaxTotal(
                    self::code(Type\string()->coerce($code)),
                    self::gbp(Type\string()->coerce($tax)),
                );
            }
        }

        $this->endEarly($taken, $undone, $owedAgain, $taxes, $ref, EndingReason::fromString($reason));
    }

    #[When(
        'the lender ends the agreement early and takes back :taken GBP: :undone GBP to undo the sale and :owedAgain GBP owed again',
    )]
    public function theLenderEndsTheAgreementEarlyInParts(string $taken, string $undone, string $owedAgain): void
    {
        $this->endEarly($taken, self::gbp($undone), self::gbp($owedAgain), [], null, EndingReason::cancelled());
    }

    #[Given('the lender ends the agreement early under reference :ref, taking back :taken GBP with :undone undone')]
    public function theLenderEndsTheAgreementEarlyUnderAReference(string $ref, string $taken, string $undone): void
    {
        // The lender states what it took back and how much of that undoes the sale; the rest is owed again.
        $owedAgain = self::gbp($taken)->minus(self::gbp($undone));

        $this->endEarly($taken, self::gbp($undone), $owedAgain, [], $ref, EndingReason::cancelled());
    }

    #[Then('the advance has produced a/an :type transaction of :amount GBP')]
    public function theAdvanceHasProduced(string $type, string $amount): void
    {
        $produced = $this->latestOfType($type);

        Assert::assertInstanceOf(Transaction::class, $produced, "The latest step produced no {$type} transaction.");
        Assert::assertTrue(
            $produced->money->isEqualTo(self::gbp($amount)),
            "Expected {$amount} GBP, the advance produced {$produced->money}.",
        );
    }

    #[Then('the advance has produced :count transaction(s)')]
    public function theAdvanceHasProducedCount(int $count): void
    {
        Assert::assertCount($count, $this->transactions());
    }

    #[Then('every transaction the advance produced points back to it')]
    public function everyTransactionIsProvenancedToTheAdvance(): void
    {
        Assert::assertNotEmpty($this->transactions());

        foreach ($this->transactions() as $transaction) {
            Assert::assertSame(ProvenanceType::LenderAdvance->value, $transaction->provenance->type);
            Assert::assertSame(self::ADVANCE, $transaction->provenance->reference);
        }
    }

    #[Then('the advance is booked to :account')]
    public function theAdvancePostsTo(string $account): void
    {
        $entry = new DefaultPostingPolicy()->post($this->transactions()[0], new DefaultChartOfAccounts());
        $debited = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isDebit()),
            static fn($line): string => $line->account->code,
        );

        Assert::assertSame([$account], $debited);
    }

    #[Then('the refund to the lender takes :amount GBP off the :code owed')]
    public function theRefundRelieves(string $amount, string $code): void
    {
        $refund = $this->latestOfType('refund_to_lender');

        Assert::assertInstanceOf(Transaction::class, $refund, 'The latest step refunded nothing to the lender.');

        $entry = new DefaultPostingPolicy()->post($refund, new DefaultChartOfAccounts());
        $relieved = Vec\filter(
            $entry->lines->toArray(),
            static fn($line): bool => $line->isDebit() && $line->account->code === "tax_liability:{$code}",
        );

        Assert::assertCount(1, $relieved);
        Assert::assertTrue(Vec\values($relieved)[0]->amount->isEqualTo(self::gbp($amount)));
    }

    #[Then('the advance is refused because :reason')]
    #[Then('the refund is refused because :reason')]
    #[Then('the clawback is refused because :reason')]
    #[Then('the early ending is refused because :reason')]
    public function theAdvanceIsRefused(string $reason): void
    {
        Assert::assertNotNull($this->refusal, 'Nothing was refused.');
        Assert::assertTrue(
            Str\contains($this->refusal->getMessage(), $reason),
            "Refused, but because: {$this->refusal->getMessage()}",
        );
    }

    #[Then('no advance is opened')]
    public function noAdvanceHasBeenOpened(): void
    {
        Assert::assertNull($this->advance);
    }

    #[Then('the clawback is recorded on the advance')]
    public function theClawbackIsRecorded(): void
    {
        Assert::assertContains('billing.lender_advance.clawback_recorded', $this->recordedEventNames);
    }

    #[Given('lender :lender settles :amount GBP into the bank under statement :statement')]
    public function theLenderSettlesIntoTheBank(string $lender, string $amount, string $statement): void
    {
        $this->lenderTransactions[] = LenderSettlementTransactionFactory::forSettlement(
            $this->nextTransactionId(),
            Provider::fromString($lender),
            self::gbp($amount),
            $statement,
            $this->nextInstant(),
        );
    }

    #[When('the business pays lender :lender :amount GBP under statement :statement')]
    public function theBusinessPaysTheLender(string $lender, string $amount, string $statement): void
    {
        $this->lenderTransactions[] = LenderSettlementTransactionFactory::forPayment(
            $this->nextTransactionId(),
            Provider::fromString($lender),
            self::gbp($amount),
            $statement,
            $this->nextInstant(),
        );
    }

    #[When("lender :lender's statement :statement nets to :net GBP")]
    public function theStatementNetsTo(string $lender, string $statement, string $net): void
    {
        $this->statement = LenderStatementNet::of(
            $this->nextTransactionId(),
            Provider::fromString($lender),
            self::gbp($net),
            $statement,
            $this->nextInstant(),
        );

        if ($this->statement->transaction()->isSome()) {
            $this->lenderTransactions[] = $this->statement
                ->transaction()
                ->expect('a non-zero net records a transaction');
        }
    }

    #[Then('the business owes lender :lender :amount GBP')]
    public function theBusinessOwesTheLender(string $lender, string $amount): void
    {
        $owed = self::gbp('0.00');
        $account = "lender_clearing:{$lender}";

        foreach ([...$this->transactions(), ...$this->lenderTransactions] as $transaction) {
            $entry = self::policy()->post($transaction, new DefaultChartOfAccounts());

            foreach ($entry->lines as $line) {
                if ($line->account->code !== $account) {
                    continue;
                }

                $owed = $line->isCredit() ? $owed->plus($line->amount) : $owed->minus($line->amount);
            }
        }

        Assert::assertTrue(
            $owed->isEqualTo(self::gbp($amount)),
            "The business owes the lender {$owed}, not {$amount} GBP.",
        );
    }

    #[Then('the ledger has a :type transaction of :amount GBP')]
    public function theLedgerHasALenderTransaction(string $type, string $amount): void
    {
        $last = $this->lenderTransactions[Iter\count($this->lenderTransactions) - 1] ?? null;

        Assert::assertInstanceOf(Transaction::class, $last, 'No lender transaction was recorded.');
        Assert::assertSame($type, $last->type->wireName());
        Assert::assertTrue(
            $last->money->isEqualTo(self::gbp($amount)),
            "Expected {$amount} GBP, recorded {$last->money}.",
        );
    }

    #[Then('it posts :posting')]
    public function itPosts(string $posting): void
    {
        $last = $this->lenderTransactions[Iter\count($this->lenderTransactions) - 1] ?? null;

        Assert::assertInstanceOf(Transaction::class, $last, 'No lender transaction was recorded.');

        $entry = self::policy()->post($last, new DefaultChartOfAccounts());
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

    #[Then('no transaction is recorded and the statement is flagged as netting to zero')]
    public function noTransactionIsRecordedForAZeroNet(): void
    {
        Assert::assertNotNull($this->statement, 'No statement was netted.');
        Assert::assertTrue($this->statement->transaction()->isNone());
        Assert::assertTrue($this->statement->nettedToZero());
        Assert::assertSame([], $this->lenderTransactions);
    }

    /**
     * The statement is taken in as a consumer's handler would: the lines come from the lender's
     * file, the facts are the lender's transactions the ledger already holds, and the net it
     * books is kept beside the settlements and payments recorded outside any one advance.
     */
    #[When("lender :lender's statement :statement nets to :net GBP with lines:")]
    public function theStatementIsTakenIn(string $lender, string $statement, string $net, TableNode $lines): void
    {
        $provider = Provider::fromString($lender);
        $this->namedDiscrepancies = [];
        $this->statedReferences = Vec\map($lines->getHash(), static fn(
            array $row,
        ): string => Type\non_empty_string()->coerce($row['reference'] ?? null));

        $this->ingested = LenderStatement::ingest(
            new IngestLenderStatement(
                LenderStatementId::fromString("{$lender}-{$statement}"),
                new LenderStatementReport(
                    $provider,
                    $statement,
                    self::gbp($net),
                    $this->nextInstant(),
                    ...Vec\map(
                        $lines->getHash(),
                        static fn(array $row): LenderStatementLine => new LenderStatementLine(
                            new ExternalRef(
                                $provider,
                                'statement_line',
                                Type\non_empty_string()->coerce($row['reference'] ?? null),
                            ),
                            self::gbp(Type\string()->coerce($row['amount'] ?? null)),
                        ),
                    ),
                ),
                $this->nextTransactionId(),
                LenderStatementFacts::of(...$this->transactions()),
            ),
        );

        $net = $this->ingested->recordedTransaction();

        if ($net->isSome()) {
            $this->lenderTransactions[] = $net->expect('a non-zero net records a transaction');
        }
    }

    #[Then('both lines are matched')]
    public function bothLinesAreMatched(): void
    {
        Assert::assertCount(2, $this->statedReferences, 'The statement did not state two lines.');
        Assert::assertSame($this->statedReferences, $this->matchedReferences());
    }

    #[Then('no line is matched')]
    public function noLineIsMatched(): void
    {
        Assert::assertSame([], $this->matchedReferences());
    }

    #[Then('that transaction points back to the statement')]
    public function theTransactionIsProvenancedToTheStatement(): void
    {
        $net = $this->ingestedStatement()->recordedTransaction()->expect('The statement recorded no transaction.');

        Assert::assertSame(ProvenanceType::LenderStatement->value, $net->provenance->type);
        Assert::assertSame($this->ingestedStatement()->aggregateRootId()->value, $net->provenance->reference);
    }

    #[Then('the statement has no discrepancies')]
    public function theStatementHasNoDiscrepancies(): void
    {
        Assert::assertSame([], $this->ingestedStatement()->discrepancies());
        Assert::assertTrue($this->ingestedStatement()->isReconciled());
    }

    #[Then('nothing else is flagged')]
    public function nothingElseIsFlagged(): void
    {
        $discrepancies = $this->ingestedStatement()->discrepancies();

        Assert::assertCount(Iter\count($this->namedDiscrepancies), $discrepancies);
        Assert::assertSame(
            [],
            Vec\filter(
                $discrepancies,
                fn(LenderStatementDiscrepancy $discrepancy): bool => !Iter\contains(
                    $this->namedDiscrepancies,
                    $discrepancy,
                ),
            ),
            'The statement flags a discrepancy no step named.',
        );
    }

    #[Then('the statement flags :ref as an unmatched line')]
    public function theStatementFlagsAnUnmatchedLine(string $ref): void
    {
        $flagged = $this->flagged(LenderStatementDiscrepancyKind::UnmatchedLine, $ref);

        Assert::assertTrue($flagged->against->isNone(), 'An unmatched line has no ledger figure to set beside.');
    }

    #[Then('the statement flags :ref as an amount mismatch of :stated GBP against :ledger GBP')]
    public function theStatementFlagsAnAmountMismatch(string $ref, string $stated, string $ledger): void
    {
        $flagged = $this->flagged(LenderStatementDiscrepancyKind::AmountMismatch, $ref);

        Assert::assertTrue($flagged->stated->isEqualTo(self::gbp($stated)), "The line states {$flagged->stated}.");
        Assert::assertTrue(
            $flagged->against->isSomeAnd(static fn(Money $against): bool => $against->isEqualTo(self::gbp($ledger))),
            "The ledger figure is not {$ledger} GBP.",
        );
    }

    #[Then('the statement flags a net mismatch of :net GBP against :total GBP')]
    public function theStatementFlagsANetMismatch(string $net, string $total): void
    {
        $flagged = $this->flagged(LenderStatementDiscrepancyKind::NetMismatch, null);

        Assert::assertTrue($flagged->stated->isEqualTo(self::gbp($net)), "The statement nets to {$flagged->stated}.");
        Assert::assertTrue(
            $flagged->against->isSomeAnd(static fn(Money $against): bool => $against->isEqualTo(self::gbp($total))),
            "The lines do not add up to {$total} GBP.",
        );
    }

    #[Then('the statement nets to zero and records no transaction')]
    public function theStatementNetsToZero(): void
    {
        Assert::assertTrue($this->ingestedStatement()->nettedToZero());
        Assert::assertTrue($this->ingestedStatement()->recordedTransaction()->isNone());
        Assert::assertSame([], $this->lenderTransactions);
    }

    /**
     * The reference ids of the lines the statement matched, in statement order.
     *
     * @return list<string>
     */
    private function matchedReferences(): array
    {
        return Vec\map(
            $this->ingestedStatement()->matchedLines(),
            static fn(LenderStatementLine $line): string => $line->reference->id,
        );
    }

    private function ingestedStatement(): LenderStatement
    {
        return $this->ingested ?? throw new RuntimeException('No statement has been taken in.');
    }

    /** The one discrepancy of this kind the statement flags, for the reference when it names one. */
    private function flagged(LenderStatementDiscrepancyKind $kind, ?string $ref): LenderStatementDiscrepancy
    {
        $flagged = Vec\filter(
            $this->ingestedStatement()->discrepancies(),
            static fn(LenderStatementDiscrepancy $discrepancy): bool => (
                $discrepancy->kind === $kind
                && (
                    $ref === null
                    || $discrepancy->reference->isSomeAnd(static fn(ExternalRef $line): bool => $line->id === $ref)
                )
            ),
        );

        Assert::assertCount(1, $flagged, "The statement does not flag exactly one {$kind->value}.");

        $discrepancy = Vec\values($flagged)[0];

        if (!Iter\contains($this->namedDiscrepancies, $discrepancy)) {
            $this->namedDiscrepancies[] = $discrepancy;
        }

        return $discrepancy;
    }

    private static function policy(): DefaultPostingPolicy
    {
        return new DefaultPostingPolicy(new SingleBank('main'));
    }

    private function fund(
        string $lender,
        string $amount,
        string $order,
        string $provider,
        string $reference = 'adv_1',
    ): void {
        $this->refusal = null;
        $this->producedBefore = 0;

        try {
            $this->advance = LenderAdvance::fund(
                new FundLenderAdvance(
                    self::advanceId(),
                    Provider::fromString($lender),
                    new Vector([OrderId::fromString($order)]),
                    self::gbp($amount),
                    new ExternalRef(Provider::fromString($provider), 'advance', $reference),
                    $this->nextTransactionId(),
                    $this->nextInstant(),
                ),
            );
        } catch (DomainException $refused) {
            $this->refusal = $refused;
        }

        $this->release();
    }

    private function clawBack(string $amount, string $ref): void
    {
        $this->handle(
            new RecordAdvanceClawback(
                self::advanceId(),
                $this->nextTransactionId(),
                self::gbp($amount),
                $this->ref('advance_clawback', $ref),
                $this->nextInstant(),
            ),
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private function refund(string $amount, array $taxes, ?string $ref = null): void
    {
        $this->handle(
            new RefundAdvanceToLender(
                self::advanceId(),
                $this->nextTransactionId(),
                self::gbp($amount),
                $taxes,
                $this->ref('refund_to_lender', $ref),
                $this->nextInstant(),
            ),
        );
    }

    /**
     * The handler a consumer writes: load the advance the command names, call the matching
     * method, and turn a refusal into an answer rather than a crash.
     */
    private function handle(object $command): void
    {
        $advance = $this->advance ?? throw new RuntimeException('No advance has been funded.');
        $this->refusal = null;
        $this->producedBefore = Iter\count($this->transactions());

        try {
            match (true) {
                $command instanceof RecordLenderCommission => $advance->recordCommission(
                    $command->transactionId,
                    $command->amount,
                    $command->commission,
                    $command->recordedAt,
                ),
                $command instanceof RecordCommissionClawback => $advance->recordCommissionClawback(
                    $command->transactionId,
                    $command->amount,
                    $command->clawback,
                    $command->recordedAt,
                ),
                $command instanceof RecordAdvanceClawback => $advance->recordClawback(
                    $command->transactionId,
                    $command->amount,
                    $command->clawback,
                    $command->recordedAt,
                ),
                $command instanceof RefundAdvanceToLender => $advance->refundToLender(
                    $command->transactionId,
                    $command->gross,
                    $command->taxes,
                    $command->refund,
                    $command->refundedAt,
                ),
                $command instanceof EndLenderAdvanceEarly => $advance->endEarly(
                    $command->refundTransactionId,
                    $command->clawbackTransactionId,
                    $command->taken,
                    $command->undone,
                    $command->undoneTaxes,
                    $command->ending,
                    $command->reason,
                    $command->endedAt,
                ),
                default => throw new LogicException('No handler for ' . $command::class . '.'),
            };
        } catch (DomainException $refused) {
            $this->refusal = $refused;
        }

        $this->release();
    }

    /**
     * The consumer builds the command from the lender's three figures, and the command refuses
     * parts that do not add up, so building it is part of what the handler catches.
     *
     * @param list<TaxTotal> $taxes
     */
    private function endEarly(
        string $taken,
        Money $undone,
        Money $owedAgain,
        array $taxes,
        ?string $ref,
        EndingReason $reason,
    ): void {
        try {
            $command = new EndLenderAdvanceEarly(
                self::advanceId(),
                $this->nextTransactionId(),
                $this->nextTransactionId(),
                self::gbp($taken),
                $undone,
                $owedAgain,
                $taxes,
                $this->ref('early_ending', $ref),
                $reason,
                $this->nextInstant(),
            );
        } catch (DomainException $refused) {
            $this->refusal = $refused;
            $this->producedBefore = Iter\count($this->transactions());

            return;
        }

        $this->handle($command);
    }

    /** The transaction of this type that the latest step produced, if it produced one. */
    private function latestOfType(string $type): ?Transaction
    {
        $produced = Vec\filter(
            Vec\slice($this->transactions(), $this->producedBefore),
            static fn(Transaction $transaction): bool => $transaction->type->wireName() === $type,
        );

        Assert::assertLessThanOrEqual(1, Iter\count($produced), "The latest step produced more than one {$type}.");

        return Iter\first($produced);
    }

    /** Keep the names of what the advance recorded, as the event store would write them. */
    private function release(): void
    {
        foreach ($this->advance?->releaseEvents() ?? [] as $event) {
            $this->recordedEventNames[] = LenderAdvanceEventNames::MAP[$event::class];
        }
    }

    /**
     * @return list<Transaction>
     */
    private function transactions(): array
    {
        return Vec\values($this->advance?->producedTransactions()->toArray() ?? []);
    }

    private static function advanceId(): LenderAdvanceId
    {
        return LenderAdvanceId::fromString(self::ADVANCE);
    }

    private function ref(string $type, ?string $id = null): ExternalRef
    {
        return new ExternalRef(Provider::fromString(self::LENDER), $type, $id ?? "{$type}_{$this->sequence}");
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /** @return non-empty-string */
    private static function code(string $code): string
    {
        return $code !== '' ? $code : throw new RuntimeException('A tax needs a code.');
    }

    private function nextTransactionId(): TransactionId
    {
        $this->sequence++;

        return TransactionId::fromString("txn-{$this->sequence}");
    }

    private function nextInstant(): Instant
    {
        return Instant::of(1_750_000_000 + $this->sequence);
    }
}
