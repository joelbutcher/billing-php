<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceAggregateRoot;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance as LenderAdvanceTransaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Vec;

#[CoversNothing]
final class LenderAdvanceTest extends TestCase
{
    /**
     * @return AggregateScenario<LenderAdvance>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(LenderAdvance::class, LenderAdvanceId::fromString('advance-1'));
    }

    private static function ref(string $type, string $provider = 'acme_lender', ?string $id = null): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), $type, $id ?? "{$type}_1");
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /**
     * @return Vector<OrderId>
     */
    private static function orders(): Vector
    {
        return new Vector([OrderId::fromString('order-1'), OrderId::fromString('order-2')]);
    }

    private static function funded(string $amount = '900.00'): LenderAdvanceFunded
    {
        return new LenderAdvanceFunded(
            Provider::fromString('acme_lender'),
            self::orders(),
            self::gbp($amount),
            self::ref('advance'),
            TransactionId::fromString('txn-adv'),
            Instant::of(1_000),
        );
    }

    private static function fund(string $amount = '900.00', string $provider = 'acme_lender'): LenderAdvance
    {
        return LenderAdvance::fund(
            new FundLenderAdvance(
                LenderAdvanceId::fromString('advance-1'),
                Provider::fromString('acme_lender'),
                self::orders(),
                self::gbp($amount),
                self::ref('advance', $provider),
                TransactionId::fromString('txn-adv'),
                Instant::of(1_000),
            ),
        );
    }

    private static function commission(string $amount, ?string $id = null): LenderAdvanceCommissionRecorded
    {
        return new LenderAdvanceCommissionRecorded(
            TransactionId::fromString('txn-com'),
            self::gbp($amount),
            self::ref('commission', id: $id),
            Instant::of(2_000),
        );
    }

    private static function clawback(string $amount, ?string $id = null): LenderAdvanceClawbackRecorded
    {
        return new LenderAdvanceClawbackRecorded(
            TransactionId::fromString('txn-clw'),
            self::gbp($amount),
            self::ref('clawback', id: $id),
            self::orders(),
            Instant::of(3_000),
        );
    }

    /**
     * @param int<0, max> $at
     */
    private static function single(LenderAdvance $advance, int $at): Transaction
    {
        return $advance->producedTransactions()->at($at);
    }

    // --- Funding ----------------------------------------------------------------

    #[Test]
    public function fundingRecordsTheAdvanceAndPostsItToTheLendersClearingAccount(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderAdvance => self::fund())
            ->then(self::funded())
            ->andState(static function (LenderAdvance $advance): void {
                self::assertInstanceOf(LenderAdvanceAggregateRoot::class, $advance);
                self::assertCount(1, $advance->producedTransactions());

                $transaction = self::single($advance, 0);

                self::assertInstanceOf(LenderAdvanceTransaction::class, $transaction->type);
                self::assertTrue($transaction->money->isEqualTo(self::gbp('900.00')));
                self::assertSame(ProvenanceType::LenderAdvance, $transaction->provenance->type);
                self::assertSame('advance-1', $transaction->provenance->reference);
                self::assertSame('txn-adv', $transaction->id->value);

                $entry = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts());
                self::assertSame('lender_clearing:acme_lender', $entry->lines->at(0)->account->code);
                self::assertSame('accounts_receivable', $entry->lines->at(1)->account->code);
            });
    }

    #[Test]
    public function anAdvanceUnderAnotherLendersReferenceIsRefused(): void
    {
        // Left unchecked, the advance would post to lender_clearing:other_lender.
        self::scenario()
            ->whenCreating(static fn(): LenderAdvance => self::fund('900.00', 'other_lender'))
            ->thenFailsWith(DomainException::class, 'The advance reference names other_lender');
    }

    #[Test]
    public function aNonPositiveAdvanceIsRefused(): void
    {
        self::scenario()
            ->whenCreating(static fn(): LenderAdvance => self::fund('0.00'))
            ->thenFailsWith(DomainException::class, 'An advance must be strictly positive.');
    }

    // --- A fact recorded twice --------------------------------------------------

    #[Test]
    public function aRepeatedClawbackRecordsNothing(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('400.00', 'CLW-1'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw-again'),
                self::gbp('400.00'),
                self::ref('clawback', id: 'CLW-1'),
                Instant::of(4_000),
            ))
            ->thenNothingHappened()
            ->andState(static function (LenderAdvance $advance): void {
                self::assertCount(2, $advance->producedTransactions());
            });
    }

    #[Test]
    public function aRepeatedCommissionClawbackAndRefundToTheLenderRecordNothing(): void
    {
        self::scenario()
            ->given(
                self::funded(),
                self::commission('90.00'),
                new LenderAdvanceCommissionClawbackRecorded(
                    TransactionId::fromString('txn-ccb'),
                    self::gbp('10.00'),
                    self::ref('commission_clawback'),
                    Instant::of(3_000),
                ),
                new LenderAdvanceRefundedToLender(
                    TransactionId::fromString('txn-ref'),
                    self::gbp('100.00'),
                    [],
                    self::ref('refund'),
                    self::orders(),
                    Instant::of(3_500),
                ),
            )
            ->when(static function (LenderAdvance $advance): void {
                $advance->recordCommission(
                    TransactionId::fromString('txn-again-1'),
                    self::gbp('90.00'),
                    self::ref('commission'),
                    Instant::of(4_000),
                );
                $advance->recordCommissionClawback(
                    TransactionId::fromString('txn-again-2'),
                    self::gbp('10.00'),
                    self::ref('commission_clawback'),
                    Instant::of(4_001),
                );
                $advance->refundToLender(
                    TransactionId::fromString('txn-again-3'),
                    self::gbp('100.00'),
                    [],
                    self::ref('refund'),
                    Instant::of(4_002),
                );
            })
            ->thenNothingHappened()
            ->andState(static function (LenderAdvance $advance): void {
                self::assertCount(4, $advance->producedTransactions());
            });
    }

    #[Test]
    public function aClawbackReferenceReusedForAnotherAmountIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('400.00', 'CLW-1'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw-2'),
                self::gbp('450.00'),
                self::ref('clawback', id: 'CLW-1'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'CLW-1 was already recorded as GBP 400.00');
    }

    #[Test]
    public function aClawbackReferenceReusedInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('400.00', 'CLW-1'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw-2'),
                Money::of('400.00', 'EUR'),
                self::ref('clawback', id: 'CLW-1'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'CLW-1 was already recorded as GBP 400.00');
    }

    #[Test]
    public function aClawbackReferenceReusedForARefundIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('400.00', 'CLW-1'))
            ->when(static fn(LenderAdvance $advance) => $advance->refundToLender(
                TransactionId::fromString('txn-ref'),
                self::gbp('400.00'),
                [],
                self::ref('refund', id: 'CLW-1'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'CLW-1 was already recorded as a clawback');
    }

    #[Test]
    public function aRepeatUnderAnotherLendersReferenceIsRefusedNotDropped(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('400.00', 'CLW-1'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw-again'),
                self::gbp('400.00'),
                self::ref('clawback', 'other_lender', 'CLW-1'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'The clawback reference names other_lender');
    }

    #[Test]
    public function aCommissionCommissionClawbackOrRefundRepeatUnderAnotherLendersReferenceIsRefused(): void
    {
        $given = [
            self::funded(),
            self::commission('90.00', 'CMS-1'),
            new LenderAdvanceCommissionClawbackRecorded(
                TransactionId::fromString('txn-ccb'),
                self::gbp('10.00'),
                self::ref('commission_clawback', id: 'CCB-1'),
                Instant::of(3_100),
            ),
            new LenderAdvanceRefundedToLender(
                TransactionId::fromString('txn-ref'),
                self::gbp('100.00'),
                [],
                self::ref('refund', id: 'RTL-1'),
                self::orders(),
                Instant::of(3_500),
            ),
        ];

        self::scenario()
            ->given(...$given)
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommission(
                TransactionId::fromString('txn-again-1'),
                self::gbp('90.00'),
                self::ref('commission', 'other_lender', 'CMS-1'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'The commission reference names other_lender');

        self::scenario()
            ->given(...$given)
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommissionClawback(
                TransactionId::fromString('txn-again-2'),
                self::gbp('10.00'),
                self::ref('commission_clawback', 'other_lender', 'CCB-1'),
                Instant::of(4_001),
            ))
            ->thenFailsWith(DomainException::class, 'The commission clawback reference names other_lender');

        self::scenario()
            ->given(...$given)
            ->when(static fn(LenderAdvance $advance) => $advance->refundToLender(
                TransactionId::fromString('txn-again-3'),
                self::gbp('100.00'),
                [],
                self::ref('refund', 'other_lender', 'RTL-1'),
                Instant::of(4_002),
            ))
            ->thenFailsWith(DomainException::class, 'The refund to the lender reference names other_lender');
    }

    #[Test]
    public function theFundingReferenceCannotBeReusedByALaterFact(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommission(
                TransactionId::fromString('txn-com'),
                self::gbp('90.00'),
                self::ref('commission', id: 'advance_1'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class, 'advance_1 was already recorded as an advance');
    }

    // --- Commission -------------------------------------------------------------

    #[Test]
    public function commissionIsRecordedAsTheLenderStatesIt(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommission(
                TransactionId::fromString('txn-com'),
                self::gbp('90.00'),
                self::ref('commission'),
                Instant::of(2_000),
            ))
            ->then(self::commission('90.00'))
            ->andState(static function (LenderAdvance $advance): void {
                self::assertInstanceOf(Commission::class, self::single($advance, 1)->type);
                self::assertTrue(self::single($advance, 1)->money->isEqualTo(self::gbp('90.00')));
            });
    }

    #[Test]
    public function commissionUnderAnotherLendersReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommission(
                TransactionId::fromString('txn-com'),
                self::gbp('90.00'),
                self::ref('commission', 'other_lender'),
                Instant::of(2_000),
            ))
            ->thenFailsWith(DomainException::class, 'The commission reference names other_lender');
    }

    #[Test]
    public function commissionTakenBackIsCappedAtEveryCommissionRecorded(): void
    {
        self::scenario()
            ->given(
                self::funded(),
                self::commission('60.00'),
                self::commission('40.00'),
                new LenderAdvanceCommissionClawbackRecorded(
                    TransactionId::fromString('txn-ccb-1'),
                    self::gbp('70.00'),
                    self::ref('clawback'),
                    Instant::of(2_500),
                ),
            )
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommissionClawback(
                TransactionId::fromString('txn-ccb-2'),
                self::gbp('30.01'),
                self::ref('clawback', id: 'clawback_2'),
                Instant::of(3_000),
            ))
            ->thenFailsWith(DomainException::class, 'Commission taken back cannot exceed the GBP 100.00');
    }

    #[Test]
    public function commissionCanBeTakenBackUpToWhatWasRecorded(): void
    {
        $clawback = new LenderAdvanceCommissionClawbackRecorded(
            TransactionId::fromString('txn-ccb'),
            self::gbp('100.00'),
            self::ref('clawback'),
            Instant::of(3_000),
        );

        self::scenario()
            ->given(self::funded(), self::commission('100.00'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordCommissionClawback(
                TransactionId::fromString('txn-ccb'),
                self::gbp('100.00'),
                self::ref('clawback'),
                Instant::of(3_000),
            ))
            ->then($clawback)
            ->andState(static function (LenderAdvance $advance): void {
                self::assertInstanceOf(CommissionClawback::class, self::single($advance, 2)->type);
            });
    }

    // --- Returns ----------------------------------------------------------------

    #[Test]
    public function aClawbackCarriesTheAdvancesOrders(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw'),
                self::gbp('400.00'),
                self::ref('clawback'),
                Instant::of(3_000),
            ))
            ->then(self::clawback('400.00'))
            ->andState(static function (LenderAdvance $advance): void {
                self::assertInstanceOf(AdvanceClawback::class, self::single($advance, 1)->type);
            });
    }

    #[Test]
    public function aRefundToTheLenderCarriesTheTaxYouStated(): void
    {
        $levy = new TaxTotal('LEVY', self::gbp('102.56'));

        self::scenario()
            ->given(self::funded('1000.00'))
            ->when(static fn(LenderAdvance $advance) => $advance->refundToLender(
                TransactionId::fromString('txn-rtl'),
                self::gbp('1000.00'),
                [$levy],
                self::ref('refund'),
                Instant::of(4_000),
            ))
            ->then(
                new LenderAdvanceRefundedToLender(
                    TransactionId::fromString('txn-rtl'),
                    self::gbp('1000.00'),
                    [$levy],
                    self::ref('refund'),
                    self::orders(),
                    Instant::of(4_000),
                ),
            )
            ->andState(static function (LenderAdvance $advance) use ($levy): void {
                $refund = self::single($advance, 1);

                self::assertInstanceOf(RefundToLender::class, $refund->type);
                self::assertSame([$levy], $refund->taxes);
            });
    }

    #[Test]
    public function aRefundWhoseTaxExceedsItIsRefusedBeforeAnythingIsRecorded(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->refundToLender(
                TransactionId::fromString('txn-rtl'),
                self::gbp('100.00'),
                [new TaxTotal('LEVY', self::gbp('100.01'))],
                self::ref('refund'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'cannot exceed its amount');
    }

    #[Test]
    public function everyKindOfReturnCountsTowardsOneCapAtTheAdvance(): void
    {
        $refunded = new LenderAdvanceRefundedToLender(
            TransactionId::fromString('txn-rtl'),
            self::gbp('500.00'),
            [],
            self::ref('refund'),
            self::orders(),
            Instant::of(3_600),
        );

        self::scenario()
            ->given(self::funded(), self::clawback('400.00'), $refunded)
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw-2'),
                self::gbp('0.01'),
                self::ref('clawback', id: 'clawback_2'),
                Instant::of(5_000),
            ))
            ->thenFailsWith(DomainException::class, 'GBP 900.00 has gone back already');
    }

    #[Test]
    public function aRefundToTheLenderBeyondWhatRemainsIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::clawback('900.00'))
            ->when(static fn(LenderAdvance $advance) => $advance->refundToLender(
                TransactionId::fromString('txn-rtl'),
                self::gbp('0.01'),
                [],
                self::ref('refund'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'A refund to the lender of GBP 0.01 would give back more');
    }

    #[Test]
    public function aReturnUnderAnotherLendersReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw'),
                self::gbp('10.00'),
                self::ref('clawback', 'other_lender'),
                Instant::of(4_000),
            ))
            ->thenFailsWith(DomainException::class, 'The clawback reference names other_lender');
    }

    // --- An early ending -------------------------------------------------------

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function endedEarly(
        string $taken,
        string $undone,
        array $taxes = [],
        string $id = 'END-1',
    ): LenderAdvanceEndedEarly {
        return new LenderAdvanceEndedEarly(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            self::gbp($taken),
            self::gbp($undone),
            $taxes,
            self::ref('early_ending', id: $id),
            EndingReason::cancelled(),
            self::orders(),
            Instant::of(5_000),
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     *
     * @return \Closure(LenderAdvance): void
     */
    private static function endEarly(
        string $taken,
        string $undone,
        array $taxes = [],
        string $provider = 'acme_lender',
        string $id = 'END-1',
    ): \Closure {
        return static fn(LenderAdvance $advance) => $advance->endEarly(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            self::gbp($taken),
            self::gbp($undone),
            $taxes,
            self::ref('early_ending', $provider, $id),
            EndingReason::cancelled(),
            Instant::of(5_000),
        );
    }

    /**
     * @return list<string>
     */
    private static function relieved(Transaction $transaction): array
    {
        $entry = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts());

        return Vec\map(
            Vec\filter(
                $entry->lines->toArray(),
                static fn($line): bool => $line->isDebit() && $line->account->code === 'tax_liability:VAT',
            ),
            static fn($line): string => $line->amount->getAmount()->__toString(),
        );
    }

    #[Test]
    public function anEarlyEndingProducesARefundAndAClawback(): void
    {
        $vat = new TaxTotal('VAT', self::gbp('50.00'));

        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '300.00', [$vat]))
            ->then(self::endedEarly('500.00', '300.00', [$vat]))
            ->andState(static function (LenderAdvance $advance) use ($vat): void {
                self::assertCount(3, $advance->producedTransactions());

                $refund = self::single($advance, 1);
                self::assertInstanceOf(RefundToLender::class, $refund->type);
                self::assertTrue($refund->money->isEqualTo(self::gbp('300.00')));
                self::assertSame([$vat], $refund->taxes);
                self::assertSame(['50.00'], self::relieved($refund));
                self::assertSame('txn-end-rtl', $refund->id->value);
                self::assertSame('END-1', $refund->externalRef->id);

                $clawback = self::single($advance, 2);
                self::assertInstanceOf(AdvanceClawback::class, $clawback->type);
                self::assertTrue($clawback->money->isEqualTo(self::gbp('200.00')));
                self::assertSame([], $clawback->taxes);
                self::assertSame('txn-end-clw', $clawback->id->value);
                self::assertSame('END-1', $clawback->externalRef->id);
            });
    }

    #[Test]
    public function anEarlyEndingWithNothingOwedAgainProducesOnlyARefund(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '500.00'))
            ->then(self::endedEarly('500.00', '500.00'))
            ->andState(static function (LenderAdvance $advance): void {
                self::assertCount(2, $advance->producedTransactions());
                self::assertInstanceOf(RefundToLender::class, self::single($advance, 1)->type);
                self::assertTrue(self::single($advance, 1)->money->isEqualTo(self::gbp('500.00')));
            });
    }

    #[Test]
    public function anEarlyEndingWithNothingUndoneProducesOnlyAClawback(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '0.00'))
            ->then(self::endedEarly('500.00', '0.00'))
            ->andState(static function (LenderAdvance $advance): void {
                self::assertCount(2, $advance->producedTransactions());
                self::assertInstanceOf(AdvanceClawback::class, self::single($advance, 1)->type);
                self::assertTrue(self::single($advance, 1)->money->isEqualTo(self::gbp('500.00')));
            });
    }

    #[Test]
    public function anEarlyEndingIsCappedAtWhatRemains(): void
    {
        // The cap applies to the lender's whole figure, never to each part on its own.
        $refunded = new LenderAdvanceRefundedToLender(
            TransactionId::fromString('txn-rtl'),
            self::gbp('600.00'),
            [],
            self::ref('refund'),
            self::orders(),
            Instant::of(3_600),
        );

        self::scenario()
            ->given(self::funded(), $refunded)
            ->when(self::endEarly('500.00', '300.00'))
            ->thenFailsWith(DomainException::class, 'would give back more than the GBP 900.00 advanced');
    }

    #[Test]
    public function anEarlyEndingCountsTowardsWhatHasGoneBack(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw'),
                self::gbp('400.01'),
                self::ref('clawback'),
                Instant::of(6_000),
            ))
            ->thenFailsWith(DomainException::class, 'GBP 500.00 has gone back already');
    }

    #[Test]
    public function anEarlyEndingReferenceReusedIsARepeat(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(self::endEarly('500.00', '300.00'))
            ->thenNothingHappened()
            ->andState(static function (LenderAdvance $advance): void {
                self::assertCount(3, $advance->producedTransactions());
            });
    }

    #[Test]
    public function anEarlyEndingReferenceCannotBeReusedForAnotherKindOfFact(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(static fn(LenderAdvance $advance) => $advance->recordClawback(
                TransactionId::fromString('txn-clw'),
                self::gbp('500.00'),
                self::ref('clawback', id: 'END-1'),
                Instant::of(6_000),
            ))
            ->thenFailsWith(DomainException::class, 'END-1 was already recorded as an early ending');
    }

    #[Test]
    public function anEarlyEndingUnderAnotherLendersReferenceIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(self::endEarly('500.00', '300.00', provider: 'other_lender'))
            ->thenFailsWith(DomainException::class, "The lender's early ending reference names other_lender");
    }

    #[Test]
    public function anEarlyEndingUndoingMoreThanTheLenderTookIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '500.01'))
            ->thenFailsWith(DomainException::class, 'Neither part of an early ending can be negative.');
    }

    #[Test]
    public function anEarlyEndingThatTakesNothingIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('0.00', '0.00'))
            ->thenFailsWith(DomainException::class, 'An early ending must take back a strictly positive amount.');
    }

    #[Test]
    public function anEarlyEndingWithTaxButNothingUndoneIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '0.00', [new TaxTotal('VAT', self::gbp('50.00'))]))
            ->thenFailsWith(DomainException::class, 'undoes none of the sale has no tax to relieve');
    }

    #[Test]
    public function anEarlyEndingWhoseTaxExceedsTheUndonePartIsRefusedBeforeAnythingIsRecorded(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarly('500.00', '300.00', [new TaxTotal('VAT', self::gbp('300.01'))]))
            ->thenFailsWith(InvalidArgumentException::class, 'cannot exceed its amount');
    }

    #[Test]
    public function anEarlyEndingNamingOneTransactionForBothPartsIsRefused(): void
    {
        // Two transactions under one id: the ledger keeps the first and the second part never posts.
        self::scenario()
            ->given(self::funded())
            ->when(static fn(LenderAdvance $advance) => $advance->endEarly(
                TransactionId::fromString('txn-end'),
                TransactionId::fromString('txn-end'),
                self::gbp('500.00'),
                self::gbp('300.00'),
                [],
                self::ref('early_ending', id: 'END-1'),
                EndingReason::cancelled(),
                Instant::of(5_000),
            ))
            ->thenFailsWith(DomainException::class, 'An early ending needs two different transaction ids');
    }

    #[Test]
    public function anEarlyEndingReferenceReusedForAnotherSplitIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(self::endEarly('500.00', '100.00'))
            ->thenFailsWith(DomainException::class, 'END-1 was already recorded as GBP 500.00 with GBP 300.00 undone');
    }

    #[Test]
    public function anEarlyEndingReferenceReusedForAnotherFigureIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(self::endEarly('450.00', '300.00'))
            ->thenFailsWith(DomainException::class, 'END-1 was already recorded as GBP 500.00.');
    }

    #[Test]
    public function anEarlyEndingUndoingAPartInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->given(self::funded())
            ->when(self::endEarlyUndoingEuros())
            ->thenFailsWith(DomainException::class, "Both parts of an early ending must be in the lender's currency.");
    }

    #[Test]
    public function anEarlyEndingRepeatedWithItsUndonePartInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->given(self::funded(), self::endedEarly('500.00', '300.00'))
            ->when(self::endEarlyUndoingEuros())
            ->thenFailsWith(DomainException::class, "Both parts of an early ending must be in the lender's currency.");
    }

    private static function endEarlyUndoingEuros(): \Closure
    {
        return static fn(LenderAdvance $advance) => $advance->endEarly(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
            self::gbp('500.00'),
            Money::of('300.00', 'EUR'),
            [],
            self::ref('early_ending', id: 'END-1'),
            EndingReason::cancelled(),
            Instant::of(5_000),
        );
    }
}
