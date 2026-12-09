<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecoveryReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Builds the ledger transactions for a top-up's chargeback recovery and for its
 * restoration when the dispute is won.
 *
 * The chargeback itself is posted as usual from `billing.payment.disputed`
 * ({@see \JoelButcher\Billing\Core\Payments\PaymentTransactionFactory::fromDisputed()}):
 * Dr `chargebacks` / Cr `gateway_clearing:{provider}`. A top-up's chargeback takes
 * back the customer's own prepayment, so a recovery moves it on to the customer:
 *
 *     chargeback_recovery   Dr accounts_receivable      / Cr chargebacks          the whole claim
 *     balance_debit         Dr customer_balance:internal / Cr accounts_receivable  what the balance gave up
 *
 * which leaves `chargebacks` where it was before the dispute and `accounts_receivable`
 * holding exactly what the customer still owes. A restoration posts the mirror image:
 * `chargeback_recovery_reversal` for the whole claim and `balance_credit` for what goes
 * back onto the balance. Post it beside the `chargeback_reversal` for the money the
 * scheme returns.
 *
 * Debt you write off posts `write_off` (Dr `bad_debt` / Cr `accounts_receivable`). When the
 * dispute is then won, the whole-claim reversal takes that part off `accounts_receivable`
 * a second time, so the restoration posts `write_off_reversal` for it as well, and both
 * accounts end where they were before the dispute. Debt the customer paid you elsewhere is
 * left on `accounts_receivable` as what you owe them back.
 *
 * The balance part is left out when it is zero, because a transaction amount is always
 * positive. Nothing here generates an id: you supply one for each transaction, and
 * the second is used only when there is a balance part.
 */
final class ChargebackRecoveryTransactionFactory
{
    /**
     * @param ExternalRef $reference the reference you hold the dispute under; the posting does not read its provider
     * @param TransactionId $raised the id for the claim raised against the customer
     * @param TransactionId $applied the id for the balance applied against it
     *
     * @return non-empty-list<Transaction> the claim first, then the balance part when there is one
     */
    public static function forRecovery(
        BalanceChargebackRecovered $recovered,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $raised,
        TransactionId $applied,
        Instant $occurredAt,
    ): array {
        return self::pair(
            new ChargebackRecovery(),
            $recovered->claim(),
            new BalanceDebit(),
            $recovered->recovered,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $reference,
            $raised,
            $applied,
            $occurredAt,
        );
    }

    /**
     * @param ExternalRef $reference the reference you hold the dispute under; the posting does not read its provider
     * @param TransactionId $cleared the id for the claim no longer owed
     * @param TransactionId $credited the id for the balance given back
     *
     * @return non-empty-list<Transaction> the claim first, then the balance part when there is one
     */
    public static function forRestoration(
        BalanceChargebackRecoveryRestored $restored,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $cleared,
        TransactionId $credited,
        Instant $occurredAt,
    ): array {
        return self::pair(
            new ChargebackRecoveryReversal(),
            $restored->claim(),
            new BalanceCredit(),
            $restored->restored,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $reference,
            $cleared,
            $credited,
            $occurredAt,
        );
    }

    /**
     * The `balance_debit` for later credit paying what a recovery left owed:
     * Dr `customer_balance:internal` / Cr `accounts_receivable`, exactly as the balance part
     * of the recovery itself posts.
     *
     * @param ExternalRef $reference the reference you hold the dispute under; the posting does not read its provider
     */
    public static function forOwedSettlement(
        BalanceChargebackOwedSettled $settled,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $id,
        Instant $occurredAt,
    ): Transaction {
        return new Transaction(
            $id,
            new BalanceDebit(),
            $settled->amount,
            $reference,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $occurredAt,
        );
    }

    /**
     * The `write_off` for debt a recovery left owed that you gave up on:
     * Dr `bad_debt` / Cr `accounts_receivable`.
     *
     * @param ExternalRef $reference the reference you hold the dispute under; the posting does not read its provider
     */
    public static function forOwedWriteOff(
        BalanceChargebackOwedWrittenOff $writtenOff,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $id,
        Instant $occurredAt,
    ): Transaction {
        return new Transaction(
            $id,
            new WriteOff(),
            $writtenOff->amount,
            $reference,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $occurredAt,
        );
    }

    /**
     * The `write_off_reversal` a restoration posts beside {@see self::forRestoration()} for
     * what was written off of the recovery's debt: Dr `accounts_receivable` / Cr `bad_debt`.
     * None when nothing was written off.
     *
     * @param ExternalRef $reference the reference you hold the dispute under; the posting does not read its provider
     *
     * @return Option<Transaction>
     */
    public static function forRestoredWriteOff(
        BalanceChargebackRecoveryRestored $restored,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $id,
        Instant $occurredAt,
    ): Option {
        if (!$restored->writtenOff->isPositive()) {
            return None();
        }

        return Some(
            new Transaction(
                $id,
                new WriteOffReversal(),
                $restored->writtenOff,
                $reference,
                new Provenance(ProvenanceType::CustomerBalance, $balance->value),
                $occurredAt,
            ),
        );
    }

    /**
     * @return non-empty-list<Transaction>
     */
    private static function pair(
        TransactionType $claimType,
        Money $claim,
        TransactionType $balanceType,
        Money $balancePart,
        Provenance $provenance,
        ExternalRef $reference,
        TransactionId $claimId,
        TransactionId $balanceId,
        Instant $occurredAt,
    ): array {
        $transactions = [new Transaction($claimId, $claimType, $claim, $reference, $provenance, $occurredAt)];

        if ($balancePart->isPositive()) {
            $transactions[] = new Transaction(
                $balanceId,
                $balanceType,
                $balancePart,
                $reference,
                $provenance,
                $occurredAt,
            );
        }

        return $transactions;
    }
}
