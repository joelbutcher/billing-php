<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderStatementEventNames;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\ClassNameMaps;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Ledger\Core\LedgerEventNames as LedgerOwnEventNames;
use JoelButcher\Ledger\Core\LedgerIdentifierNames;
use JoelButcher\Ledger\Infra\LedgerAggregateRootNames;

/**
 * The one class-name inflector for everything the package writes into stored messages.
 *
 * Three kinds of class name reach an event store, and every one is a permanent identifier:
 *
 * - **events**, as the event type (`billing.order.placed`), from the per-context event-name maps;
 * - **aggregate-root id types**, which a message serializer writes next to each id
 *   ({@see IdentifierNames});
 * - **aggregate roots**, which the repository writes as the aggregate type ({@see AggregateRootNames}).
 *
 * Build the inflector once and pass the same instance everywhere a class is named: to
 * `DefaultHeadersDecorator`, to your message serializer and to every aggregate repository.
 * Left out anywhere, EventSauce derives the name from the PHP class instead, and stored data
 * becomes keyed to namespaces that may later move.
 *
 * ```php
 * $inflector = BillingClassNames::inflector();
 * $serializer = new ConstructingMessageSerializer($inflector);
 * ```
 *
 * The ledger's own names (`billing.ledger.*`, `billing.ledger_id`, `billing.ledger`) come from
 * joelbutcher/ledger, which owns their format and takes the prefix: billing passes {@see PREFIX}.
 *
 * Building it validates the whole catalogue and throws `InvalidArgumentException` on a malformed
 * event name, a class mapped twice or a name claimed twice. To add classes of your own, merge
 * {@see self::map()} with yours through {@see ClassNameMaps::merge()}.
 */
final class BillingClassNames
{
    /**
     * The prefix billing hands the ledger for its stored names. Frozen: every ledger stream billing has
     * written is stored under it.
     */
    public const string PREFIX = 'billing';

    /**
     * Every class the package stores, mapped to its permanent name.
     *
     * @return array<class-string, non-empty-string>
     */
    public static function map(): array
    {
        return ClassNameMaps::merge(
            EventNames::merge(
                OrderingEventNames::MAP,
                PaymentsEventNames::MAP,
                RefundsEventNames::MAP,
                AllocationEventNames::MAP,
                CustomerBalanceEventNames::MAP,
                LedgerOwnEventNames::under(self::PREFIX),
                LedgerEventNames::MAP,
                LenderAdvanceEventNames::MAP,
                LenderStatementEventNames::MAP,
                SettlementEventNames::MAP,
            ),
            IdentifierNames::MAP,
            LedgerIdentifierNames::under(self::PREFIX),
            AggregateRootNames::MAP,
            LedgerAggregateRootNames::under(self::PREFIX),
        );
    }

    public static function inflector(): ClassNameInflector
    {
        return new ExplicitlyMappedClassNameInflector(self::map());
    }
}
