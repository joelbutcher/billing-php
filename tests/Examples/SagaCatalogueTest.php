<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\Filesystem;
use Psl\Str;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Pins `docs/reference/sagas.md` to the process managers the core ships.
 *
 * A process type is the key a consumer's state store partitions saga state by, so the
 * catalogue has to name every shipped saga under exactly the type it reports. It also has to
 * say which sagas need a window in their constructor, because a runner that builds sagas
 * from that page would otherwise fail on the first one it got wrong.
 */
#[CoversNothing]
final class SagaCatalogueTest extends TestCase
{
    private const string PAGE = 'docs/reference/sagas.md';

    /** A process type: lower_snake_case. */
    private const string IDENTIFIER = '[a-z]+(?:_[a-z]+)*';

    private const string PROCESS_NAMESPACE = 'JoelButcher\\Billing\\Core\\Process\\';

    #[Test]
    public function thePageListsEveryShippedSagaUnderItsProcessType(): void
    {
        $shipped = Dict\map(self::shipped(), static fn(ReflectionClass $saga): string => $saga->getShortName());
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
        self::assertSame($shipped, $documented, 'A process type is paired with the wrong class in ' . self::PAGE . '.');
    }

    #[Test]
    public function theConstructorColumnSaysExactlyWhichSagasTakeAWindow(): void
    {
        $shipped = self::shipped();

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            $saga = $shipped[$row['identifier']] ?? null;
            self::assertInstanceOf(ReflectionClass::class, $saga, "{$row['identifier']} is not a shipped saga.");

            $configuration = CatalogueTable::remainingCells($row)[0] ?? '';

            self::assertSame(
                self::takesAWindow($saga),
                Str\starts_with($configuration, '`Duration '),
                "The constructor column for {$row['identifier']} in " . self::PAGE . ' does not match the constructor.',
            );
        }
    }

    /**
     * @param ReflectionClass<ProcessManager> $saga
     */
    private static function takesAWindow(ReflectionClass $saga): bool
    {
        $first = $saga->getConstructor()?->getParameters()[0] ?? null;
        $type = $first?->getType();

        return $type instanceof ReflectionNamedType && $type->getName() === Duration::class;
    }

    /**
     * @return array<string, ReflectionClass<ProcessManager>> process type => saga, for every `*Process.php` that is one
     */
    private static function shipped(): array
    {
        $sagas = [];

        foreach (Filesystem\read_directory(CatalogueTable::root() . '/src/Core/Process') as $file) {
            if (!Str\ends_with($file, 'Process.php')) {
                continue;
            }

            $class = self::PROCESS_NAMESPACE . Filesystem\get_filename($file);

            if (!is_subclass_of($class, ProcessManager::class)) {
                continue;
            }

            $sagas[$class::type()->toString()] = new ReflectionClass($class);
        }

        self::assertNotSame([], $sagas, 'No sagas were found in src/Core/Process.');

        return Dict\sort_by_key($sagas);
    }

    /**
     * @return array<string, string> process type => short class name
     */
    private static function documented(): array
    {
        $byType = [];

        foreach (CatalogueTable::rows(self::PAGE, self::IDENTIFIER) as $row) {
            self::assertArrayNotHasKey(
                $row['identifier'],
                $byType,
                "{$row['identifier']} appears twice in " . self::PAGE . '.',
            );
            $byType[$row['identifier']] = $row['class'];
        }

        self::assertNotSame([], $byType, 'No catalogue rows were found in ' . self::PAGE . '.');

        return Dict\sort_by_key($byType);
    }
}
