<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * One bank payment to a principal, split into the share and the tax the
 * principal settles itself.
 */
#[CoversClass(RemittanceTransactionFactory::class)]
final class RemittancePaymentTest extends TestCase
{
    /**
     * @return list<Transaction>
     */
    private static function pay(string $paid, string $tax, string $taxCurrency = 'GBP'): array
    {
        return RemittanceTransactionFactory::forPayment(
            TransactionId::fromString('txn-share'),
            TransactionId::fromString('txn-tax'),
            Provider::fromString('acme'),
            Money::of($paid, 'GBP'),
            Money::of($tax, $taxCurrency),
            'PAY-0001',
            Instant::of(1_750_000_000),
        );
    }

    /**
     * @param list<Transaction> $facts
     *
     * @return list<string>
     */
    private static function describe(array $facts): array
    {
        $described = [];

        foreach ($facts as $fact) {
            $described[] =
                "{$fact->id->value} {$fact->type->wireName()} {$fact->money->getAmount()} "
                . "{$fact->externalRef->type}/{$fact->externalRef->id} {$fact->provenance->reference}";
        }

        return $described;
    }

    #[Test]
    public function onePaymentBecomesTheShareAndTheTaxWithTheirOwnReferences(): void
    {
        $facts = self::pay('7.50', '0.90');

        self::assertSame(
            [
                'txn-share principal_remittance 6.60 principal_remittance/PAY-0001 PAY-0001',
                'txn-tax principal_tax_remittance 0.90 principal_tax_remittance/PAY-0001 PAY-0001',
            ],
            self::describe($facts),
        );
        self::assertInstanceOf(PrincipalRemittance::class, $facts[0]->type);
        self::assertInstanceOf(PrincipalTaxRemittance::class, $facts[1]->type);
        self::assertEquals($facts[0]->provenance, $facts[1]->provenance);
        self::assertSame('acme', $facts[1]->externalRef->provider->value);
        self::assertTrue($facts[1]->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function aPaymentCarryingNoTaxIsTheShareAlone(): void
    {
        self::assertSame(
            ['txn-share principal_remittance 6.60 principal_remittance/PAY-0001 PAY-0001'],
            self::describe(self::pay('6.60', '0.00')),
        );
    }

    #[Test]
    public function aPaymentOfTaxAloneIsTheTaxAlone(): void
    {
        self::assertSame(
            ['txn-tax principal_tax_remittance 0.90 principal_tax_remittance/PAY-0001 PAY-0001'],
            self::describe(self::pay('0.90', '0.90')),
        );
    }

    #[Test]
    public function anOverpaymentIsRecordedAsGivenOnTheShare(): void
    {
        self::assertSame(
            [
                'txn-share principal_remittance 7.00 principal_remittance/PAY-0001 PAY-0001',
                'txn-tax principal_tax_remittance 0.90 principal_tax_remittance/PAY-0001 PAY-0001',
            ],
            self::describe(self::pay('7.90', '0.90')),
        );
    }

    #[Test]
    public function negativeTaxIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The tax in a payment to a principal cannot be negative; got GBP -0.90.');

        self::pay('7.50', '-0.90');
    }

    #[Test]
    public function taxAboveThePaymentIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payment of GBP 0.85 cannot carry GBP 0.90 of tax.');

        self::pay('0.85', '0.90');
    }

    #[Test]
    public function aPaymentMustMoveMoney(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payment to a principal must be positive; got GBP 0.00.');

        self::pay('0.00', '0.00');
    }

    #[Test]
    public function theTaxMustBeInThePaymentsCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The tax in a payment to a principal must be in the payment\'s currency.');

        self::pay('7.50', '0.90', 'EUR');
    }

    #[Test]
    public function aPaymentNeedsItsBankReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An external reference id cannot be empty.');

        RemittanceTransactionFactory::forPayment(
            TransactionId::fromString('txn-share'),
            TransactionId::fromString('txn-tax'),
            Provider::fromString('acme'),
            Money::of('7.50', 'GBP'),
            Money::of('0.90', 'GBP'),
            '',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function theTaxMustBeInThePaymentsContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The tax in a payment to a principal must be in the payment\'s money context, so the two can be split.',
        );

        RemittanceTransactionFactory::forPayment(
            TransactionId::fromString('txn-share'),
            TransactionId::fromString('txn-tax'),
            Provider::fromString('acme'),
            Money::of('7.50', 'GBP'),
            Money::of('0.90', 'GBP', new CustomContext(4)),
            'PAY-0001',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function theShareAndTheTaxNeedTheirOwnIds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'The share and the tax of one payment need different transaction ids; both are txn-pay.',
        );

        RemittanceTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay'),
            TransactionId::fromString('txn-pay'),
            Provider::fromString('acme'),
            Money::of('7.50', 'GBP'),
            Money::of('0.90', 'GBP'),
            'PAY-0001',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function theSameIdIsRefusedEvenWhenOneHalfWouldBeLeftOut(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('need different transaction ids');

        RemittanceTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay'),
            TransactionId::fromString('txn-pay'),
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            'PAY-0001',
            Instant::of(1_750_000_000),
        );
    }
}
