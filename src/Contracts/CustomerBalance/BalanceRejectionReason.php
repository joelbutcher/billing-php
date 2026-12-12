<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

enum BalanceRejectionReason: string
{
    /** The requested application exceeds the available balance in that currency. */
    case InsufficientBalance = 'insufficient_balance';

    /** A withdrawal exceeds what can still be refunded on the top-up charge it is paid back through. */
    case ExceedsRefundable = 'exceeds_refundable';

    /**
     * A withdrawal named a charge that did not top this balance up in that currency, or
     * whose top-up credit did not name the charge.
     */
    case ChargeNotATopUp = 'charge_not_a_top_up';

    /** A withdrawal exceeds the cash its top-up charge put on this balance and has not yet been paid back. */
    case ExceedsTopUp = 'exceeds_top_up';

    /**
     * A withdrawal was requested while the balance is still settling money the customer owes
     * in that currency: a chargeback it could not cover, or an open claim on an order. What
     * is owed is settled before cash leaves.
     */
    case OwedOutstanding = 'owed_outstanding';

    /** A withdrawal id that already failed was requested again; a retry needs a new withdrawal id. */
    case WithdrawalAlreadyFailed = 'withdrawal_already_failed';
}
