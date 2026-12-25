<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Billing\Infra\Shared\AggregateRootNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Ledger\Core\LedgerIdentifierNames;
use JoelButcher\Ledger\Infra\LedgerAggregateRootNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Str;

/**
 * Pins `docs/reference/class-names.md` to the id-type and aggregate-root names the package ships.
 *
 * Those names are permanent storage identifiers, and that page is where a consumer looks them up.
 */
#[CoversNothing]
final class ClassNameCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/class-names.md';

    /** A stored class name: `billing.{name}`. */
    private const string IDENTIFIER = 'billing\.[a-z_]+';

    #[Test]
    public function thePageListsExactlyTheShippedNamesEachWithItsClassAndContext(): void
    {
        self::assertSame(self::shipped(), self::documented());
    }

    #[Test]
    public function noNameIsDocumentedTwice(): void
    {
        $rows = CatalogueTable::rows(self::PAGE, self::IDENTIFIER);

        self::assertCount(22, $rows, 'Expected one row per id type and aggregate root in ' . self::PAGE . '.');
        self::assertCount(22, self::documented(), 'A name appears twice in ' . self::PAGE . '.');
    }

    /**
     * The context is the namespace segment after `Contracts` for an id type, and after
     * `Infra` for an aggregate root.
     *
     * @return array<string, array{string, string}> stored name => [short class name, context]
     */
    private static function shipped(): array
    {
        $byName = [];

        foreach (IdentifierNames::MAP as $class => $name) {
            $byName[$name] = [
                CatalogueTable::shortName($class),
                self::contextOf($class, 'JoelButcher\\Billing\\Contracts\\'),
            ];
        }

        foreach (AggregateRootNames::MAP as $class => $name) {
            $byName[$name] = [
                CatalogueTable::shortName($class),
                self::contextOf($class, 'JoelButcher\\Billing\\Infra\\'),
            ];
        }

        // The ledger names its own id and root, under billing's prefix, and they belong to the
        // Ledger context.
        foreach ([
            ...LedgerIdentifierNames::under(BillingClassNames::PREFIX),
            ...LedgerAggregateRootNames::under(BillingClassNames::PREFIX),
        ] as $class => $name) {
            $byName[$name] = [CatalogueTable::shortName($class), 'Ledger'];
        }

        return Dict\sort_by_key($byName);
    }

    /**
     * @return array<string, array{string, string}> stored name => [short class name, context]
     */
    private static function documented(): array
    {
        $byName = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $byName[$row['identifier']] = [$row['class'], CatalogueTable::remainingCells($row)[0] ?? ''];
        }

        return Dict\sort_by_key($byName);
    }

    private static function contextOf(string $class, string $namespace): string
    {
        return Str\before(Str\strip_prefix($class, $namespace), '\\') ?? '';
    }
}
