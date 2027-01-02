<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalancePayout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecoveryReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PriceReduction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ShortfallWaiver;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

/**
 * The guarantee that stored transaction facts stay readable.
 *
 * Every wire name below is serialized into `billing.ledger.transaction_recorded` and the
 * Settlement fee/payout events. Each must survive byte-for-byte for the life of
 * the data, and replay must resolve each one back to the same type. Do not edit
 * a name here to make a change pass: a type that means something new gets a new
 * name, added alongside.
 *
 * Nothing here implements {@see TransactionType}: the only foreign type it needs
 * is {@see RegistryOnlyType}, which it constructs and never defines, so the
 * interface can change without this file having to.
 */
#[CoversNothing]
final class TransactionTypeWireNamesTest extends TestCase
{
    /**
     * @return iterable<non-empty-string, array{non-empty-string, TransactionType}>
     */
    public static function pinnedWireNames(): iterable
    {
        yield 'charge' => ['charge', new Charge()];
        yield 'refund' => ['refund', new Refund()];
        yield 'fee' => ['fee', new Fee()];
        yield 'payout' => ['payout', new Payout()];
        yield 'chargeback' => ['chargeback', new Chargeback()];
        yield 'chargeback_reversal' => ['chargeback_reversal', new ChargebackReversal()];
        yield 'additional_charge' => ['additional_charge', new AdditionalCharge()];
        yield 'balance_credit' => ['balance_credit', new BalanceCredit()];
        yield 'balance_debit' => ['balance_debit', new BalanceDebit()];
        yield 'lender_advance' => ['lender_advance', new LenderAdvance()];
        yield 'advance_clawback' => ['advance_clawback', new AdvanceClawback()];
        yield 'commission' => ['commission', new Commission()];
        yield 'principal_remittance' => ['principal_remittance', new PrincipalRemittance()];
        yield 'dispute_fee' => ['dispute_fee', new DisputeFee()];
        yield 'write_off' => ['write_off', new WriteOff()];
        yield 'goodwill_credit' => ['goodwill_credit', new GoodwillCredit()];
        yield 'credit_note' => ['credit_note', new CreditNote()];
        yield 'refund_to_balance' => ['refund_to_balance', new RefundToBalance()];
        yield 'refund_reversal' => ['refund_reversal', new RefundReversal()];
        yield 'fee_reversal' => ['fee_reversal', new FeeReversal()];
        yield 'payout_reversal' => ['payout_reversal', new PayoutReversal()];
        yield 'transfer_to_operating' => ['transfer_to_operating', new TransferToOperating()];
        yield 'transfer_from_operating' => ['transfer_from_operating', new TransferFromOperating()];
        yield 'balance_payout' => ['balance_payout', new BalancePayout()];
        yield 'chargeback_recovery' => ['chargeback_recovery', new ChargebackRecovery()];
        yield 'chargeback_recovery_reversal' => ['chargeback_recovery_reversal', new ChargebackRecoveryReversal()];
        yield 'principal_tax_remittance' => ['principal_tax_remittance', new PrincipalTaxRemittance()];
        yield 'write_off_reversal' => ['write_off_reversal', new WriteOffReversal()];
        yield 'lender_settlement' => ['lender_settlement', new LenderSettlement()];
        yield 'lender_payment' => ['lender_payment', new LenderPayment()];
        yield 'refund_to_lender' => ['refund_to_lender', new RefundToLender()];
        yield 'commission_clawback' => ['commission_clawback', new CommissionClawback()];
        yield 'price_reduction' => ['price_reduction', new PriceReduction()];
        yield 'shortfall_waiver' => ['shortfall_waiver', new ShortfallWaiver()];
    }

    #[Test]
    #[DataProvider('pinnedWireNames')]
    public function everyTypeDeclaresItsPinnedWireName(string $wireName, TransactionType $type): void
    {
        self::assertSame($wireName, $type->wireName());
    }

    #[Test]
    #[DataProvider('pinnedWireNames')]
    public function theDefaultRegistryResolvesEveryPinnedNameBackToItsType(
        string $wireName,
        TransactionType $type,
    ): void {
        $resolved = TransactionTypeNames::default()->named($wireName);

        self::assertInstanceOf($type::class, $resolved);
        self::assertSame($wireName, $resolved->wireName());
    }

    #[Test]
    public function anUnknownWireNameFailsFast(): void
    {
        $this->expectException(LedgerUnsupportedTransactionType::class);

        TransactionTypeNames::default()->named('not_a_type');
    }

    #[Test]
    public function twoTypesClaimingOneWireNameFailFast(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('"fee" is claimed by both');

        TransactionTypeNames::of(new Fee(), new RegistryOnlyType('fee'));
    }

    #[Test]
    public function oneTypeRegisteredTwiceFailsFast(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type ' . Fee::class . ' is listed more than once in the registration by joelbutcher/billing.',
        );

        TransactionTypeNames::of(new Fee(), new Fee());
    }
}
