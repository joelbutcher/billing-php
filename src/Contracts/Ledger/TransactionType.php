<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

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
 * A type is stateless: two instances of one class are the same type.
 *
 * The ledger records only the types registered in
 * {@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::default()}: the ones the
 * core ships, and any you add at boot with
 * {@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::register()}, whose wire
 * names must start with `x_`.
 */
interface TransactionType
{
    /**
     * The type's stable serialized name, e.g. `charge`. A permanent wire
     * identifier: it is stored in every transaction fact ever recorded, and
     * replay resolves it back to the type. Renaming the class must never change
     * it; a type that means something new gets a new name.
     *
     * @return non-empty-string lower_snake_case
     */
    public function wireName(): string;

    /** Which way this type moves money across its {@see forwardPair()}. */
    public function direction(): Direction;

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
