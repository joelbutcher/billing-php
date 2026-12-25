<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\TransactionType as LedgerTransactionType;

/**
 * What a {@see Transaction} records — a charge, a fee, a payout — as an object
 * that declares its own money movement, so the movement is *asked* rather than
 * implied by a name.
 *
 * It is the same rule as capability routing one level down: domain code must
 * not `match` over a closed set of names to learn what each one does. Each type
 * answers for itself, so posting asks the type and adding a type touches one
 * class rather than every place that would otherwise switch on the name.
 *
 * The ledger's own contract gives every type its permanent
 * {@see LedgerTransactionType::wireName()} and its
 * {@see LedgerTransactionType::direction()}. Billing adds the one thing its
 * posting step needs: which two accounts the type moves money between.
 *
 * A type is stateless: two instances of one class are the same type.
 *
 * The ledger records only the types registered in
 * {@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::default()}: the ones the
 * core ships, and any you add at boot with
 * {@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::register()}, whose wire
 * names must start with `x_`.
 */
interface TransactionType extends LedgerTransactionType
{
    /**
     * The two accounts this type moves money between, in their forward
     * orientation; {@see direction()} decides which way round they post. A
     * reversed type therefore returns the pair of the type it reverses, unchanged
     * — never a pre-swapped one, which its direction would swap back.
     *
     * This is the *declared* pair, not the posted one: for a Reverse type its
     * `debit` is the account credited. Posting reads
     * {@see PostingContext::postingPair()}, never this. An implementation must
     * not call that from here — it calls this.
     *
     * @throws UnsupportedTransactionType when the type cannot be posted in this version (programmer error)
     * @throws UnroutablePayout when the type pays out and no bank account is routed for it (programmer error)
     */
    public function forwardPair(PostingContext $context): AccountPair;
}
