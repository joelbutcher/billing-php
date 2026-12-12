<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\PostingPolicy;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostingPolicies::class)]
final class PostingPoliciesTest extends TestCase
{
    private DefaultChartOfAccounts $chart;

    protected function setUp(): void
    {
        $this->chart = new DefaultChartOfAccounts();
    }

    #[Test]
    public function theDefaultRegistryFallsBackToTheDefaultPostingPolicy(): void
    {
        $entry = PostingPolicies::default()->post($this->transaction(new Charge()), $this->chart);

        self::assertSame('gateway_clearing:stripe', $entry->lines->at(0)->account->code);
        self::assertSame('accounts_receivable', $entry->lines->at(1)->account->code);
    }

    #[Test]
    public function anOverrideReplacesThePolicyForOneTypeOnly(): void
    {
        $registry = PostingPolicies::default()->override(new AdditionalCharge(), $this->fixedPolicy());

        $overridden = $registry->post($this->transaction(new AdditionalCharge()), $this->chart);
        self::assertSame('suspense', $overridden->lines->at(0)->account->code);

        // A type that was not overridden still uses the default fallback.
        $untouched = $registry->post($this->transaction(new Charge()), $this->chart);
        self::assertSame('gateway_clearing:stripe', $untouched->lines->at(0)->account->code);
    }

    #[Test]
    public function overridesAccumulateAcrossChainedCalls(): void
    {
        $charge = $this->fixedPolicy();
        $adjustment = $this->fixedPolicy();

        $registry = PostingPolicies::default()
            ->override(new Charge(), $charge)
            ->override(new AdditionalCharge(), $adjustment);

        // The second override must preserve the first (the earlier overrides are spread in).
        self::assertSame($charge, $registry->policyFor(new Charge()));
        self::assertSame($adjustment, $registry->policyFor(new AdditionalCharge()));
    }

    #[Test]
    public function overrideDoesNotMutateTheOriginalRegistry(): void
    {
        $original = PostingPolicies::default();
        $original->override(new AdditionalCharge(), $this->fixedPolicy());

        self::assertInstanceOf(
            DefaultPostingPolicy::class,
            $original->policyFor(new AdditionalCharge()),
            'override() must return a new registry and leave the original untouched.',
        );
    }

    #[Test]
    public function policyForReturnsTheOverrideWhenPresentOtherwiseTheFallback(): void
    {
        $custom = $this->fixedPolicy();
        $registry = PostingPolicies::default()->override(new AdditionalCharge(), $custom);

        self::assertSame($custom, $registry->policyFor(new AdditionalCharge()));
        self::assertInstanceOf(DefaultPostingPolicy::class, $registry->policyFor(new Charge()));
    }

    #[Test]
    public function aCustomFallbackAppliesToEveryTypeWithoutAnOverride(): void
    {
        $registry = PostingPolicies::withFallback($this->fixedPolicy());

        self::assertSame(
            'suspense',
            $registry->post($this->transaction(new Charge()), $this->chart)->lines->at(0)->account->code,
        );
    }

    private function fixedPolicy(): PostingPolicy
    {
        return new class implements PostingPolicy {
            public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry
            {
                $suspense = $accounts->accountsReceivable();
                $line = JournalLine::debit(
                    new \JoelButcher\Billing\Contracts\Ledger\AccountReference($suspense->type, 'suspense'),
                    $transaction->money,
                );

                return JournalEntry::of(
                    \JoelButcher\Billing\Contracts\Ledger\JournalSource::fromTransaction($transaction->id),
                    $transaction->occurredAt,
                    new \Psl\Collection\Vector([$line, JournalLine::credit($suspense, $transaction->money)]),
                );
            }
        };
    }

    private function transaction(TransactionType $type): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'ref', 'r_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }
}
