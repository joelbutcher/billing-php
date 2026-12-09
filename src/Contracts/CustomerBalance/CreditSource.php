<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ports\Gateway\BalanceReason;

/**
 * Why credit was put on a customer's balance. The value is stored on
 * `billing.balance.credited` and `billing.balance.gateway_credit_pushed`, so a case may be added
 * but never renamed.
 */
enum CreditSource: string
{
    /** Payment beyond what an order owed, credited to the balance instead of refunded. */
    case Overpayment = 'overpayment';

    /** A refund routed to credit-on-account instead of back to the payer's instrument. */
    case RefundToBalance = 'refund_to_balance';

    /** Goodwill credit granted by the merchant. */
    case Goodwill = 'goodwill';

    /** The value of a credit note, ingested from a gateway or raised by an order that netted to credit. */
    case CreditNote = 'credit_note';

    case Prepayment = 'prepayment';

    /**
     * The ledger transaction type this credit is recorded as, which is to say who
     * paid for it. The stored balance is a liability to the customer either way, so
     * the source decides the debit side and nothing else does:
     *
     * - overpayment and prepayment are the customer's own money, so they contra
     *   `accounts_receivable`;
     * - goodwill is the business's money, so it is an expense;
     * - a credit note says an earlier sale was overstated, so it is
     *   contra-income;
     * - a refund routed to balance reverses income the same way a paid-out
     *   refund does, without any money leaving the bank.
     *
     * Posting every credit against receivables instead would leave the business's
     * own costs, such as goodwill, sitting in what customers owe.
     *
     * This chooses the type and nothing else, so it says nothing about tax.
     * {@see CreditNote} and {@see RefundToBalance} both reverse a supply, and the
     * tax they relieve rides on the transaction built with them: given its
     * per-code breakdown the ledger debits `tax_liability:{code}` for it, and
     * without one the gross posts whole, which is right only for an untaxed or
     * already-relieved credit. Whoever builds the fact supplies the tax it knows;
     * for the credit a netted corrective document raises, that is
     * {@see \JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory}.
     */
    public function toLedgerTransactionType(): TransactionType
    {
        return match ($this) {
            self::Overpayment, self::Prepayment => new BalanceCredit(),
            self::RefundToBalance => new RefundToBalance(),
            self::Goodwill => new GoodwillCredit(),
            self::CreditNote => new CreditNote(),
        };
    }

    /**
     * The gateway-neutral balance reason for this source, used when a credit is
     * pushed to a gateway-held balance ({@see BalanceReason}).
     */
    public function toBalanceReason(): BalanceReason
    {
        return match ($this) {
            self::Overpayment => BalanceReason::Overpayment,
            self::RefundToBalance => BalanceReason::RefundToBalance,
            self::Goodwill => BalanceReason::Goodwill,
            self::CreditNote => BalanceReason::CreditNote,
            self::Prepayment => BalanceReason::Other,
        };
    }
}
