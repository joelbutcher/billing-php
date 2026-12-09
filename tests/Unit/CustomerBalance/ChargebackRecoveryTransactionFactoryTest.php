<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecoveryReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(ChargebackRecoveryTransactionFactory::class)]
final class ChargebackRecoveryTransactionFactoryTest extends TestCase
{
    #[Test]
    public function aRecoveryRaisesTheWholeClaimAndAppliesWhatTheBalanceGaveUp(): void
    {
        $transactions = ChargebackRecoveryTransactionFactory::forRecovery(
            self::recovered('4.00', '16.00'),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-raised'),
            TransactionId::fromString('txn-applied'),
            self::at(),
        );

        self::assertCount(2, $transactions);
        self::assertTransaction($transactions[0], 'txn-raised', ChargebackRecovery::class, '20.00');
        self::assertTransaction($transactions[1], 'txn-applied', BalanceDebit::class, '4.00');
    }

    #[Test]
    public function aRecoveryFromAnEmptyBalanceOnlyRaisesTheClaim(): void
    {
        $transactions = ChargebackRecoveryTransactionFactory::forRecovery(
            self::recovered('0.00', '20.00'),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-raised'),
            TransactionId::fromString('txn-applied'),
            self::at(),
        );

        self::assertCount(1, $transactions);
        self::assertTransaction($transactions[0], 'txn-raised', ChargebackRecovery::class, '20.00');
    }

    #[Test]
    public function aRestorationClearsTheWholeClaimAndGivesBackWhatWasRecovered(): void
    {
        $transactions = ChargebackRecoveryTransactionFactory::forRestoration(
            self::restored('4.00', '16.00'),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-cleared'),
            TransactionId::fromString('txn-credited'),
            self::at(),
        );

        self::assertCount(2, $transactions);
        self::assertTransaction($transactions[0], 'txn-cleared', ChargebackRecoveryReversal::class, '20.00');
        self::assertTransaction($transactions[1], 'txn-credited', BalanceCredit::class, '4.00');
    }

    #[Test]
    public function aRestorationOfNothingRecoveredOnlyClearsTheClaim(): void
    {
        $transactions = ChargebackRecoveryTransactionFactory::forRestoration(
            self::restored('0.00', '20.00'),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-cleared'),
            TransactionId::fromString('txn-credited'),
            self::at(),
        );

        self::assertCount(1, $transactions);
        self::assertTransaction($transactions[0], 'txn-cleared', ChargebackRecoveryReversal::class, '20.00');
    }

    #[Test]
    public function aSettlementOfWhatWasOwedAppliesTheBalanceAgainstIt(): void
    {
        $transaction = ChargebackRecoveryTransactionFactory::forOwedSettlement(
            new BalanceChargebackOwedSettled(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('16.00', 'GBP'),
            ),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-settled'),
            self::at(),
        );

        self::assertTransaction($transaction, 'txn-settled', BalanceDebit::class, '16.00');
    }

    #[Test]
    public function debtWrittenOffPostsAWriteOff(): void
    {
        $transaction = ChargebackRecoveryTransactionFactory::forOwedWriteOff(
            new BalanceChargebackOwedWrittenOff(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('6.00', 'GBP'),
                'wo-1',
            ),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-written-off'),
            self::at(),
        );

        self::assertTransaction($transaction, 'txn-written-off', WriteOff::class, '6.00');
    }

    #[Test]
    public function aRestorationReversesWhatWasWrittenOff(): void
    {
        $transaction = ChargebackRecoveryTransactionFactory::forRestoredWriteOff(
            self::restored('4.00', '10.00', writtenOff: '6.00'),
            self::balance(),
            self::reference(),
            TransactionId::fromString('txn-write-off-reversed'),
            self::at(),
        )->expect('something was written off');

        self::assertTransaction($transaction, 'txn-write-off-reversed', WriteOffReversal::class, '6.00');
    }

    #[Test]
    public function aRestorationWithNothingWrittenOffReversesNothing(): void
    {
        self::assertTrue(
            ChargebackRecoveryTransactionFactory::forRestoredWriteOff(
                self::restored('4.00', '16.00'),
                self::balance(),
                self::reference(),
                TransactionId::fromString('txn-write-off-reversed'),
                self::at(),
            )->isNone(),
        );
    }

    /**
     * A £20 top-up chargeback recovers £4 from the balance, £6 of the debt is written off, the
     * customer pays £3 by invoice, and the dispute is won. The recovery's postings leave
     * `bad_debt`, `chargebacks` and `accounts_receivable` where they started, so the £3 receipt
     * you post yourself (Dr bank / Cr `accounts_receivable`) is what you owe the customer back.
     */
    #[Test]
    public function aWonDisputeAfterAWriteOffLeavesNoLossAndOwesBackOnlyWhatWasPaid(): void
    {
        $restored = new BalanceChargebackRecoveryRestored(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('4.00', 'GBP'),
            Money::of('7.00', 'GBP'),
            Money::of('3.00', 'GBP'),
            Money::of('6.00', 'GBP'),
        );
        $transactions = [
            ...ChargebackRecoveryTransactionFactory::forRecovery(
                self::recovered('4.00', '16.00'),
                self::balance(),
                self::reference(),
                TransactionId::fromString('txn-raised'),
                TransactionId::fromString('txn-applied'),
                self::at(),
            ),
            ChargebackRecoveryTransactionFactory::forOwedWriteOff(
                new BalanceChargebackOwedWrittenOff(
                    PaymentId::fromString('payment-1'),
                    'gw-dispute-1',
                    Money::of('6.00', 'GBP'),
                    'wo-1',
                ),
                self::balance(),
                self::reference(),
                TransactionId::fromString('txn-written-off'),
                self::at(),
            ),
            ...ChargebackRecoveryTransactionFactory::forRestoration(
                $restored,
                self::balance(),
                self::reference(),
                TransactionId::fromString('txn-cleared'),
                TransactionId::fromString('txn-credited'),
                self::at(),
            ),
            ChargebackRecoveryTransactionFactory::forRestoredWriteOff(
                $restored,
                self::balance(),
                self::reference(),
                TransactionId::fromString('txn-write-off-reversed'),
                self::at(),
            )->expect('something was written off'),
        ];

        $net = [];

        foreach ($transactions as $transaction) {
            foreach (PostingPolicies::default()->post($transaction, new DefaultChartOfAccounts())->lines as $line) {
                $signed = $line->isDebit() ? $line->amount : $line->amount->negated();
                $net[$line->account->code] = ($net[$line->account->code] ?? Money::zero('GBP'))->plus($signed);
            }
        }

        self::assertSame(
            ['accounts_receivable', 'chargebacks', 'customer_balance:internal', 'bad_debt'],
            Vec\keys($net),
        );

        foreach ($net as $account => $balance) {
            self::assertTrue($balance->isZero(), "{$account} ends at {$balance}");
        }
    }

    /**
     * @param class-string $type
     */
    private static function assertTransaction(Transaction $transaction, string $id, string $type, string $amount): void
    {
        self::assertTrue($transaction->id->equals(TransactionId::fromString($id)));
        self::assertInstanceOf($type, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of($amount, 'GBP')));
        self::assertTrue($transaction->externalRef->equals(self::reference()));
        self::assertTrue($transaction->provenance->equals(new Provenance(ProvenanceType::CustomerBalance, 'cbal-1')));
        self::assertTrue($transaction->occurredAt->isEqualTo(self::at()));
        self::assertSame([], $transaction->taxes);
    }

    private static function recovered(string $recovered, string $outstanding): BalanceChargebackRecovered
    {
        return new BalanceChargebackRecovered(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of($recovered, 'GBP'),
            Money::of($outstanding, 'GBP'),
        );
    }

    private static function restored(
        string $restored,
        string $cleared,
        string $writtenOff = '0.00',
    ): BalanceChargebackRecoveryRestored {
        return new BalanceChargebackRecoveryRestored(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of($restored, 'GBP'),
            Money::of($cleared, 'GBP'),
            Money::zero('GBP'),
            Money::of($writtenOff, 'GBP'),
        );
    }

    private static function balance(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString('cbal-1');
    }

    private static function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'dispute', 'dp_1');
    }

    private static function at(): Instant
    {
        return Instant::of(1_750_000_000);
    }
}
