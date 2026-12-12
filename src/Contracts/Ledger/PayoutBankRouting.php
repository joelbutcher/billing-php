<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Decides which bank account a payout lands in — and, for a
 * {@see TransactionTypes\PayoutReversal}, which account the gateway pulls the
 * money back out of, and for a {@see TransactionTypes\PrincipalRemittance}, which account
 * pays the principal. All are the same standing arrangement, so a routing answers
 * for the transaction it is handed whatever its type.
 *
 * It is a port, not a field on {@see Transaction}, because the bank is not a
 * fact about the payout — the provider does not tell you which of your accounts
 * it credited, and the answer is a standing arrangement of the business: this
 * currency to that account, this provider's balance to the reserve. A single
 * payout account fixed in the posting policy could not express a multi-currency
 * business at all: a GBP payout cannot land in a EUR bank account.
 *
 * The whole {@see Transaction} is passed so an implementation can route on
 * anything it carries — currency, provider, provenance — without the port
 * changing shape each time a new dimension turns out to matter.
 */
interface PayoutBankRouting
{
    /**
     * @return non-empty-string the `bank` reference {@see ChartOfAccounts::bank()} dimensions the account by
     *
     * @throws UnroutablePayout when no account is configured for this payout (programmer error)
     */
    public function bankFor(Transaction $payout): string;
}
