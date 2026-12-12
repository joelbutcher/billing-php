<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ShortfallWaiver;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * Builds the {@see Transaction} for a shortfall the business chose not to collect:
 * Dr `waivers` / Cr `accounts_receivable`.
 *
 * Record it beside the allocation that closes the order's obligation, which you
 * allocate with {@see \JoelButcher\Billing\Contracts\Allocation\FundingSourceRef::waiver()}
 * under the same `$reference`. The allocation refuses a waiver of more than the order
 * owes; this factory only builds what the business has already decided.
 *
 * The waiver comes from you rather than from a provider, so its external reference is
 * under the `internal` provider, as for a `write_off`. Pass your own reference for the
 * decision as `$reference`: it becomes the external reference and the provenance, since
 * a person or a policy of yours made the choice, not an event the core observed.
 *
 * ```php
 * $waiver = ShortfallWaiverTransactionFactory::forWaiver(
 *     $transactionId, OrderId::fromString('order-1'), Money::of('200.00', 'GBP'), 'WVR-1', $waivedAt,
 * );
 * ```
 */
final class ShortfallWaiverTransactionFactory
{
    /**
     * @param OrderId $order accepted so the call reads against an order; it is not recorded. The ledger posts
     *                       against `accounts_receivable` as a whole and holds no order, so `$reference` is
     *                       the only link back to the waiver
     *
     * @throws \InvalidArgumentException when the amount is not positive or the reference is empty
     */
    public static function forWaiver(
        TransactionId $transactionId,
        OrderId $order,
        Money $amount,
        string $reference,
        Instant $waivedAt,
    ): Transaction {
        return new Transaction(
            $transactionId,
            new ShortfallWaiver(),
            $amount,
            new ExternalRef(Provider::fromString('internal'), 'shortfall_waiver', $reference),
            new Provenance(ProvenanceType::Manual, $reference),
            $waivedAt,
        );
    }
}
