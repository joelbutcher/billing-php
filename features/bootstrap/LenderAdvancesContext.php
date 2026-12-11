<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\RecordAdvanceClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordCommissionClawback;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use PHPUnit\Framework\Assert;
use Psl\Collection\Vector;
use Psl\Iter;
use Psl\Str;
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

    private int $sequence = 0;

    #[Given('lender :lender advances :amount GBP for order :order')]
    public function theLenderAdvances(string $lender, string $amount, string $order): void
    {
        $this->fund($lender, $amount, $order, $lender);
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

    #[Given("the lender's clawback of :amount GBP of the advance is handled as a command")]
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

    #[Given("the lender's clawback of :amount GBP under reference :ref is recorded")]
    public function theLendersClawbackIsRecordedUnderAReference(string $amount, string $ref): void
    {
        $this->clawBack($amount, $ref);
    }

    #[When("the lender's clawback of :amount GBP under reference :ref is recorded again")]
    public function theLendersClawbackIsRecordedAgain(string $amount, string $ref): void
    {
        $this->clawBack($amount, $ref);
    }

    #[When(':amount GBP of the advance is refunded to the lender under reference :ref')]
    public function theAdvanceIsRefundedUnderAReference(string $amount, string $ref): void
    {
        $this->refund($amount, [], $ref);
    }

    #[When(':amount GBP of the advance, :tax GBP of it :code, is refunded to the lender')]
    public function theAdvanceIsRefundedToTheLender(string $amount, string $tax, string $code): void
    {
        $this->refund($amount, [new TaxTotal(self::code($code), self::gbp($tax))]);
    }

    #[When(':amount GBP more of the advance is refunded to the lender')]
    public function moreOfTheAdvanceIsRefundedToTheLender(string $amount): void
    {
        $this->refund($amount, []);
    }

    #[Given('the lender pays :amount GBP of commission on the advance')]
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

    #[When('the lender takes back :amount GBP of its commission on the advance')]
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

    #[Then('the advance has produced a :type transaction of :amount GBP')]
    public function theAdvanceHasProduced(string $type, string $amount): void
    {
        $last = $this->transactions()[Iter\count($this->transactions()) - 1] ?? null;

        Assert::assertInstanceOf(Transaction::class, $last, 'The advance has produced nothing.');
        Assert::assertSame($type, $last->type->wireName());
        Assert::assertTrue(
            $last->money->isEqualTo(self::gbp($amount)),
            "Expected {$amount} GBP, the advance produced {$last->money}.",
        );
    }

    #[Then('the advance has produced :count transaction(s)')]
    public function theAdvanceHasProducedCount(int $count): void
    {
        Assert::assertCount($count, $this->transactions());
    }

    #[Then('every transaction the advance produced is provenanced to it')]
    public function everyTransactionIsProvenancedToTheAdvance(): void
    {
        Assert::assertNotEmpty($this->transactions());

        foreach ($this->transactions() as $transaction) {
            Assert::assertSame(ProvenanceType::LenderAdvance, $transaction->provenance->type);
            Assert::assertSame(self::ADVANCE, $transaction->provenance->reference);
        }
    }

    #[Then('the advance posts to :account')]
    public function theAdvancePostsTo(string $account): void
    {
        $entry = new DefaultPostingPolicy()->post($this->transactions()[0], new DefaultChartOfAccounts());
        $debited = Vec\map(
            Vec\filter($entry->lines->toArray(), static fn($line): bool => $line->isDebit()),
            static fn($line): string => $line->account->code,
        );

        Assert::assertSame([$account], $debited);
    }

    #[Then('the refund to the lender relieves :amount GBP of :code')]
    public function theRefundRelieves(string $amount, string $code): void
    {
        $refund = $this->transactions()[Iter\count($this->transactions()) - 1];
        $entry = new DefaultPostingPolicy()->post($refund, new DefaultChartOfAccounts());
        $relieved = Vec\filter(
            $entry->lines->toArray(),
            static fn($line): bool => $line->isDebit() && $line->account->code === "tax_liability:{$code}",
        );

        Assert::assertCount(1, $relieved);
        Assert::assertTrue(Vec\values($relieved)[0]->amount->isEqualTo(self::gbp($amount)));
    }

    #[Then('the advance is refused because :reason')]
    public function theAdvanceIsRefused(string $reason): void
    {
        Assert::assertNotNull($this->refusal, 'Nothing was refused.');
        Assert::assertTrue(
            Str\contains($this->refusal->getMessage(), $reason),
            "Refused, but because: {$this->refusal->getMessage()}",
        );
    }

    #[Then('no advance has been opened')]
    public function noAdvanceHasBeenOpened(): void
    {
        Assert::assertNull($this->advance);
    }

    #[Then('the advance records :eventName')]
    public function theAdvanceRecords(string $eventName): void
    {
        Assert::assertContains($eventName, $this->recordedEventNames);
    }

    private function fund(string $lender, string $amount, string $order, string $provider): void
    {
        $this->refusal = null;

        try {
            $this->advance = LenderAdvance::fund(
                new FundLenderAdvance(
                    self::advanceId(),
                    Provider::fromString($lender),
                    new Vector([OrderId::fromString($order)]),
                    self::gbp($amount),
                    new ExternalRef(Provider::fromString($provider), 'advance', 'adv_1'),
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
                default => throw new LogicException('No handler for ' . $command::class . '.'),
            };
        } catch (DomainException $refused) {
            $this->refusal = $refused;
        }

        $this->release();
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
