<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Billing\Infra\Shared\AggregateRootNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Str;
use Psl\Vec;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Every aggregate-root id type and aggregate root the package ships has a stored name.
 *
 * Adding an aggregate root takes two registrations that nothing else forces: its id type in
 * {@see IdentifierNames::MAP} and the root itself in {@see AggregateRootNames::MAP}, each pinned in
 * {@see StoredClassNamesTest}. This test finds every id type and root by reading the source tree,
 * so a new one that skips a registration fails here rather than on its first persist. Comparing
 * the scan with the maps both ways also catches a scan that finds nothing.
 */
#[CoversNothing]
final class StoredClassNameRegistrationTest extends TestCase
{
    #[Test]
    public function everyShippedAggregateRootIdTypeHasAStoredName(): void
    {
        $shipped = Vec\filter(self::classesUnder('Contracts'), static fn(string $class): bool => self::isConcrete(
            $class,
            AggregateRootIdentifier::class,
        ));

        self::assertSame(Vec\sort($shipped), Vec\sort(Vec\keys(IdentifierNames::MAP)));
    }

    #[Test]
    public function everyShippedAggregateRootHasAStoredName(): void
    {
        $shipped = Vec\filter(self::classesUnder('Infra'), static fn(string $class): bool => self::isConcrete(
            $class,
            AggregateRoot::class,
        ));

        self::assertSame(Vec\sort($shipped), Vec\sort(Vec\keys(AggregateRootNames::MAP)));
    }

    /**
     * @param class-string $parent
     */
    private static function isConcrete(string $class, string $parent): bool
    {
        if (!class_exists($class) || !is_a($class, $parent, true)) {
            return false;
        }

        return !new ReflectionClass($class)->isAbstract();
    }

    /**
     * @param non-empty-string $directory relative to `src/`
     *
     * @return list<string> the class name each PHP file declares under PSR-4
     */
    private static function classesUnder(string $directory): array
    {
        $src = dirname(__DIR__, 3) . '/src/';
        $classes = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src . $directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = Str\strip_suffix(Str\strip_prefix($file->getPathname(), $src), '.php');
            $classes[] = 'JoelButcher\\Billing\\' . Str\replace($relative, '/', '\\');
        }

        return $classes;
    }
}
