<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderAdvanceTransactionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderAdvanceTransactionFactory::class)]
final class LenderAdvanceTransactionFactoryTest extends TestCase
{
    private static function advance(): LenderAdvanceId
    {
        return LenderAdvanceId::fromString('advance-1');
    }

    private static function ref(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), 'statement_line', 'line_1');
    }

    /**
     * Built in the test rather than in the provider, so the factory runs while coverage is
     * being collected.
     *
     * @return iterable<string, array{Closure(Money, TransactionId, Instant): Transaction, class-string}>
     */
    public static function facts(): iterable
    {
        yield 'advance' => [
            static fn(
                Money $amount,
                TransactionId $id,
                Instant $at,
            ): Transaction => LenderAdvanceTransactionFactory::forAdvance(
                self::advance(),
                self::ref(),
                $amount,
                $id,
                $at,
            ),
            LenderAdvance::class,
        ];
        yield 'commission' => [
            static fn(
                Money $amount,
                TransactionId $id,
                Instant $at,
            ): Transaction => LenderAdvanceTransactionFactory::forCommission(
                self::advance(),
                self::ref(),
                $amount,
                $id,
                $at,
            ),
            Commission::class,
        ];
        yield 'commission clawback' => [
            static fn(
                Money $amount,
                TransactionId $id,
                Instant $at,
            ): Transaction => LenderAdvanceTransactionFactory::forCommissionClawback(
                self::advance(),
                self::ref(),
                $amount,
                $id,
                $at,
            ),
            CommissionClawback::class,
        ];
        yield 'clawback' => [
            static fn(
                Money $amount,
                TransactionId $id,
                Instant $at,
            ): Transaction => LenderAdvanceTransactionFactory::forClawback(
                self::advance(),
                self::ref(),
                $amount,
                $id,
                $at,
            ),
            AdvanceClawback::class,
        ];
        yield 'refund to the lender' => [
            static fn(
                Money $amount,
                TransactionId $id,
                Instant $at,
            ): Transaction => LenderAdvanceTransactionFactory::forRefundToLender(
                self::advance(),
                self::ref(),
                $amount,
                [],
                $id,
                $at,
            ),
            RefundToLender::class,
        ];
    }

    /**
     * @param Closure(Money, TransactionId, Instant): Transaction $build
     * @param class-string $type
     */
    #[Test]
    #[DataProvider('facts')]
    public function eachFactIsProvenancedToTheAdvanceUnderItsOwnType(Closure $build, string $type): void
    {
        $transaction = $build(Money::of('120.00', 'GBP'), TransactionId::fromString('txn-1'), Instant::of(1_000));

        self::assertInstanceOf($type, $transaction->type);
        self::assertSame('txn-1', $transaction->id->value);
        self::assertTrue($transaction->money->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals(self::ref()));
        self::assertSame(ProvenanceType::LenderAdvance, $transaction->provenance->type);
        self::assertSame('advance-1', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_000)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function aRefundToTheLenderCarriesTheTaxYouStated(): void
    {
        $levy = new TaxTotal('LEVY', Money::of('20.00', 'GBP'));

        $transaction = LenderAdvanceTransactionFactory::forRefundToLender(
            self::advance(),
            self::ref(),
            Money::of('120.00', 'GBP'),
            [$levy],
            TransactionId::fromString('txn-1'),
            Instant::of(1_000),
        );

        self::assertSame([$levy], $transaction->taxes);
        self::assertTrue($transaction->netOfTax()->isEqualTo(Money::of('100.00', 'GBP')));
    }
}
