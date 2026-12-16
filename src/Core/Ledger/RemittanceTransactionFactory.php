<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Builds the {@see Transaction} for paying a principal what you collected on its
 * behalf. Post it with the agency chart: it debits
 * `principal_creditor:{principal}` and credits the bank your posting policy
 * routes it to.
 *
 * Pass the bank payment's own reference as `$paymentReference`. It becomes the
 * transaction's external reference, so a remittance that settles a whole period
 * can be matched to the payment that left the bank, and it is recorded as the
 * provenance, since a remittance is something you decide to make rather than an
 * event the core observed.
 *
 * The amount is recorded as given. Paying more than is owed shows as a debit on
 * the principal's account; nothing here refuses it.
 *
 * When the principal settles some tax itself, the tax you collected for it is owed
 * on `principal_tax_creditor:{principal}`, apart from its share. One bank payment
 * that covers both is recorded as two facts with the same payment reference: the
 * share with {@see forPrincipal()} and the tax with {@see forPassedThroughTax()}.
 * Each has its own external reference; group them by their provenance.
 *
 * {@see forPayment()} builds both from the one payment:
 *
 * ```php
 * $facts = RemittanceTransactionFactory::forPayment(
 *     $shareId, $taxId, $acme, Money::of('7.50', 'GBP'), Money::of('0.90', 'GBP'), 'PAY-0042', $paidAt,
 * );
 * ```
 */
final class RemittanceTransactionFactory
{
    /**
     * Builds the facts for one bank payment to a principal that covers both its
     * share and the tax it settles itself: a `remittance` of the payment less the
     * tax, then a `principal_tax_remittance` of the tax, each under its own external
     * reference and both with the payment reference as their provenance.
     *
     * A half that comes to zero is left out, since a fact must move money: a payment
     * with no tax is the share alone, and a payment of nothing but tax is the tax
     * alone. Record every fact returned, in order.
     *
     * The tax is one amount, because the principal's tax account is one account
     * whatever the code: sum the codes you owe it first. Whatever the payment holds
     * beyond the tax is the share, as given, so an overpayment shows as a debit on
     * `principal_creditor:{principal}`.
     *
     * @return non-empty-list<Transaction>
     *
     * @throws \InvalidArgumentException when the two ids are the same, the payment is not positive, the tax is
     *     negative, more than the payment, or in another currency or money context than the payment, or the
     *     payment reference is empty (programmer error)
     */
    public static function forPayment(
        TransactionId $shareId,
        TransactionId $taxId,
        Provider $principal,
        Money $paid,
        Money $passedThroughTax,
        string $paymentReference,
        Instant $paidAt,
    ): array {
        // Refused even when one half comes to zero, so a key scheme that collides is
        // caught on the first payment rather than the first taxed one.
        if ($shareId->equals($taxId)) {
            throw new InvalidArgumentException(
                "The share and the tax of one payment need different transaction ids; both are {$shareId->value}.",
            );
        }

        if (!$paid->isPositive()) {
            throw new InvalidArgumentException("A payment to a principal must be positive; got {$paid}.");
        }

        if ($passedThroughTax->getCurrency()->getCurrencyCode() !== $paid->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException(
                'The tax in a payment to a principal must be in the payment\'s currency.',
            );
        }

        if ($passedThroughTax->isNegative()) {
            throw new InvalidArgumentException(
                "The tax in a payment to a principal cannot be negative; got {$passedThroughTax}.",
            );
        }

        // The currencies match by now, so a mismatch here is the money context: Money
        // decides whether two contexts agree, and is asked rather than second-guessed.
        try {
            $share = $paid->minus($passedThroughTax);
        } catch (MoneyMismatchException $mismatch) {
            throw new InvalidArgumentException(
                'The tax in a payment to a principal must be in the payment\'s money context, so the two can be split.',
                previous: $mismatch,
            );
        }

        if ($share->isNegative()) {
            throw new InvalidArgumentException("A payment of {$paid} cannot carry {$passedThroughTax} of tax.");
        }

        // The payment is positive, so at least one half is too.
        if ($passedThroughTax->isZero()) {
            return [self::forPrincipal($shareId, $principal, $share, $paymentReference, $paidAt)];
        }

        $tax = self::forPassedThroughTax($taxId, $principal, $passedThroughTax, $paymentReference, $paidAt);

        if ($share->isZero()) {
            return [$tax];
        }

        return [self::forPrincipal($shareId, $principal, $share, $paymentReference, $paidAt), $tax];
    }

    /**
     * @throws \InvalidArgumentException when the amount is not positive or the payment reference is empty
     */
    public static function forPrincipal(
        TransactionId $transactionId,
        Provider $principal,
        Money $amount,
        string $paymentReference,
        Instant $paidAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new PrincipalRemittance(),
            $amount,
            new ExternalRef($principal, 'principal_remittance', $paymentReference),
            new Provenance(ProvenanceType::Manual, $paymentReference),
            $paidAt,
        );
    }

    /**
     * Builds the {@see Transaction} for paying a principal the tax it settles with
     * the authority itself. It debits `principal_tax_creditor:{principal}` and
     * credits the bank your posting policy routes it to.
     *
     * Its external reference is the payment reference under its own type,
     * `{principal}/tax_remittance/{payment reference}`, so it never collides with the
     * share's `{principal}/remittance/{payment reference}`: reconciliation takes one
     * fact per external reference. Both halves carry the payment reference as their
     * provenance, which is what groups them back into the one bank payment.
     *
     * @throws \InvalidArgumentException when the amount is not positive or the payment reference is empty
     */
    public static function forPassedThroughTax(
        TransactionId $transactionId,
        Provider $principal,
        Money $amount,
        string $paymentReference,
        Instant $paidAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new PrincipalTaxRemittance(),
            $amount,
            new ExternalRef($principal, 'principal_tax_remittance', $paymentReference),
            new Provenance(ProvenanceType::Manual, $paymentReference),
            $paidAt,
        );
    }
}
