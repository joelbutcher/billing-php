<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderStatementEventNames;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Ledger\Core\LedgerEventNames as LedgerOwnEventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Str;

/**
 * Pins `docs/reference/event-names.md` to the event names the core actually registers.
 *
 * Serialized event names are permanent storage identifiers, and that page is where a
 * consumer looks them up. A page that lists a name the core does not register, misses one
 * it does, or pairs a name with the wrong class is worse than no page at all.
 */
#[CoversNothing]
final class EventNameCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/event-names.md';

    /** A serialized event name: `billing.{aggregate}.{event}`. */
    private const string IDENTIFIER = 'billing\.[a-z_]+\.[a-z_]+';

    #[Test]
    public function thePageListsExactlyTheRegisteredEventNames(): void
    {
        $registered = self::registered();
        $documented = self::documented();

        $missing = Dict\diff_by_key($registered, $documented);
        $extra = Dict\diff_by_key($documented, $registered);

        self::assertSame(
            [],
            $missing,
            'Registered but not documented in ' . self::PAGE . ': ' . self::describe($missing),
        );
        self::assertSame([], $extra, 'Documented in ' . self::PAGE . ' but not registered: ' . self::describe($extra));
    }

    #[Test]
    public function everyDocumentedNameIsPairedWithTheClassItIsRegisteredFor(): void
    {
        $registered = self::registered();

        foreach (self::documented() as $name => $class) {
            self::assertSame(
                $registered[$name] ?? null,
                $class,
                "{$name} is documented as {$class} in " . self::PAGE . '.',
            );
        }
    }

    #[Test]
    public function noNameIsDocumentedTwice(): void
    {
        $names = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            self::assertNotContains(
                $row['identifier'],
                $names,
                "{$row['identifier']} appears twice in " . self::PAGE . '.',
            );
            $names[] = $row['identifier'];
        }

        self::assertNotSame([], $names, 'No catalogue rows were found in ' . self::PAGE . '.');
    }

    /**
     * @return array<string, string> serialized name => short class name
     */
    private static function registered(): array
    {
        $merged = EventNames::merge(
            OrderingEventNames::MAP,
            PaymentsEventNames::MAP,
            RefundsEventNames::MAP,
            AllocationEventNames::MAP,
            CustomerBalanceEventNames::MAP,
            LedgerOwnEventNames::under(BillingClassNames::PREFIX),
            LedgerEventNames::MAP,
            LenderAdvanceEventNames::MAP,
            LenderStatementEventNames::MAP,
            SettlementEventNames::MAP,
        );

        $byName = [];

        foreach ($merged as $class => $name) {
            $byName[$name] = CatalogueTable::shortName($class);
        }

        return Dict\sort_by_key($byName);
    }

    /**
     * @return array<string, string> serialized name => short class name
     */
    private static function documented(): array
    {
        $byName = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $byName[$row['identifier']] = $row['class'];
        }

        return Dict\sort_by_key($byName);
    }

    /**
     * @param array<string, string> $rows
     */
    private static function describe(array $rows): string
    {
        $pairs = [];

        foreach ($rows as $name => $class) {
            $pairs[] = "{$name} ({$class})";
        }

        return Str\join($pairs, ', ');
    }
}
