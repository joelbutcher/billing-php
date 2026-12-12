<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;

/**
 * Builds the ledger transaction for crediting a netted corrective document's
 * excess to the customer's stored balance, tax included.
 *
 * A corrective document that nets below zero places at zero and reports the
 * excess on `billing.order.netted_to_credit`, with the per-code tax inside it
 * ({@see OrderNettedToCredit}). That event is the one place the core knows the tax
 * a customer credit relieves, so this factory carries it onto the transaction as
 * its tax breakdown. The default posting policy then debits `tax_liability:{code}`
 * for each code and leaves only the net in `credit_notes`. If the event's `taxes`
 * is empty (the document was untaxed, or its placement already relieved the tax),
 * the transaction is untaxed and posts its gross whole.
 *
 * The transaction type is whatever {@see CreditSource::CreditNote} maps to, so the
 * choice of contra account stays in one place.
 *
 * Nothing in the core calls this, because what to do with the credit (credit the
 * balance, refund it, or nothing) is your decision. If you credit the balance in
 * response to `billing.order.netted_to_credit`, call this, record the transaction on the
 * ledger, and credit the {@see CustomerBalanceId} under
 * {@see CreditSource::CreditNote}.
 */
final class CreditNoteTransactionFactory
{
    /**
     * @param ExternalRef $reference the reference the consumer holds the credit under — on a gateway-held
     *                               balance, the provider's own; the posting does not read its provider
     */
    public static function forNettedCredit(
        OrderNettedToCredit $netted,
        CustomerBalanceId $balance,
        ExternalRef $reference,
        TransactionId $transactionId,
        Instant $occurredAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            CreditSource::CreditNote->toLedgerTransactionType(),
            $netted->credit->amountDue,
            $reference,
            new Provenance(ProvenanceType::CustomerBalance, $balance->value),
            $occurredAt,
            $netted->credit->taxes,
        );
    }
}
