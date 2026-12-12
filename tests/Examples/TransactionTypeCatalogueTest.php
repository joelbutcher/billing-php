<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Filesystem;
use Psl\Str;
use Psl\Vec;

/**
 * Pins `docs/reference/transaction-types.md` to the transaction types the core ships.
 *
 * The registered set is discovered from the class files in
 * `src/Contracts/Ledger/TransactionTypes`, not from the registry, so a type class that was
 * added but never registered fails here too: {@see TransactionTypeNames::wireNameOf()}
 * refuses it.
 */
#[CoversNothing]
final class TransactionTypeCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/transaction-types.md';

    /** A transaction-type wire name: lower_snake_case. */
    private const string IDENTIFIER = '[a-z]+(?:_[a-z]+)*';

    private const string TYPES_NAMESPACE = 'JoelButcher\\Billing\\Contracts\\Ledger\\TransactionTypes\\';

    #[Test]
    public function thePageListsExactlyTheShippedTypes(): void
    {
        $shipped = Dict\map(self::shipped(), static fn(TransactionType $type): string => CatalogueTable::shortName(
            $type::class,
        ));
        $documented = self::documented();

        self::assertSame(
            [],
            Dict\diff_by_key($shipped, $documented),
            'Shipped but not documented in ' . self::PAGE . '.',
        );
        self::assertSame(
            [],
            Dict\diff_by_key($documented, $shipped),
            'Documented in ' . self::PAGE . ' but not shipped.',
        );
        self::assertSame($shipped, $documented, 'A wire name is paired with the wrong class in ' . self::PAGE . '.');
    }

    #[Test]
    public function everyDocumentedNameResolvesToTheDocumentedClass(): void
    {
        $registry = TransactionTypeNames::default();

        foreach (self::documented() as $wireName => $class) {
            self::assertSame($class, CatalogueTable::shortName($registry->named($wireName)::class));
        }
    }

    #[Test]
    public function theDirectionColumnMatchesEachType(): void
    {
        $shipped = self::shipped();

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $type = $shipped[$row['identifier']] ?? null;
            self::assertInstanceOf(TransactionType::class, $type, "{$row['identifier']} is not a shipped type.");

            $direction = CatalogueTable::remainingCells($row)[0] ?? '';
            self::assertSame(
                $type->direction()->name,
                $direction,
                "Direction of {$row['identifier']} in " . self::PAGE . '.',
            );
        }
    }

    #[Test]
    public function exactlyTheTypesThatRecordOrReverseASupplyAreMarkedAsCarryingTax(): void
    {
        $shipped = self::shipped();

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $type = $shipped[$row['identifier']] ?? null;

            self::assertSame(
                $type instanceof ReversesSupply || $type instanceof RecordsSupply,
                Str\contains($row['rest'], 'may carry tax'),
                "{$row['identifier']} must say \"may carry tax\" in "
                . self::PAGE
                . ' if and only if it records or reverses a supply.',
            );
        }
    }

    #[Test]
    public function remittanceNamesItsBuilder(): void
    {
        $rows = Vec\filter(
            CatalogueTable::rows(self::PAGE, self::IDENTIFIER),
            static fn(array $row): bool => $row['identifier'] === 'principal_remittance',
        );

        self::assertCount(1, $rows);
        self::assertTrue(Str\contains(Vec\values($rows)[0]['rest'], 'RemittanceTransactionFactory::forPrincipal()'));
    }

    /**
     * @return array<string, TransactionType> wire name => type, for every class file in the types directory
     */
    private static function shipped(): array
    {
        $registry = TransactionTypeNames::default();
        $types = [];

        foreach (Filesystem\read_directory(
            CatalogueTable::root() . '/src/Contracts/Ledger/TransactionTypes',
        ) as $file) {
            $class = self::TYPES_NAMESPACE . Filesystem\get_filename($file);
            $type = new $class();
            self::assertInstanceOf(TransactionType::class, $type);

            $types[$registry->wireNameOf($type)] = $type;
        }

        return Dict\sort_by_key($types);
    }

    /**
     * @return array<string, string> wire name => short class name
     */
    private static function documented(): array
    {
        $byName = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            self::assertArrayNotHasKey(
                $row['identifier'],
                $byName,
                "{$row['identifier']} appears twice in " . self::PAGE . '.',
            );
            $byName[$row['identifier']] = $row['class'];
        }

        self::assertNotSame([], $byName, 'No catalogue rows were found in ' . self::PAGE . '.');

        return Dict\sort_by_key($byName);
    }
}
