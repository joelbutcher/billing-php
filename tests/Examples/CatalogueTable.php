<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use Psl\File;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;
use ReflectionClass;

/**
 * Reads the catalogue tables in `docs/reference/*.md`, so a test can pin a page to the
 * code it describes.
 *
 * A catalogue row starts with two back-ticked cells — the identifier, then the short class
 * name — and may carry more columns after them:
 *
 *     | `billing.order.placed` | `OrderPlaced` | When it is recorded |
 *
 * Only rows whose first cell matches the caller's identifier pattern are read. That is what
 * lets a page hold other tables (the notifications table on the sagas page starts with a
 * class name, not a process type) without them being mistaken for catalogue rows.
 */
final class CatalogueTable
{
    /**
     * @param non-empty-string $page path relative to the repository root, e.g. `docs/reference/sagas.md`
     * @param non-empty-string $identifier a regex fragment, without delimiters or anchors, for the first cell
     *
     * @return list<array{identifier: string, class: string, rest: string}>
     */
    public static function rows(string $page, string $identifier): array
    {
        $pattern = '/^\|\s*`(?<identifier>' . $identifier . ')`\s*\|\s*`(?<class>[A-Za-z]+)`\s*\|(?<rest>.*)$/m';

        $rows = [];

        // Every named group is mandatory in the pattern, so a match always carries all three.
        foreach (Regex\every_match(File\read(self::root() . '/' . $page), $pattern) ?? [] as $match) {
            $rows[] = [
                'identifier' => $match['identifier'] ?? '',
                'class' => $match['class'] ?? '',
                'rest' => $match['rest'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * The row's columns after the first two, trimmed. The trailing pipe yields an empty last
     * column, which is dropped.
     *
     * @param array{identifier: string, class: string, rest: string} $row
     *
     * @return list<string>
     */
    public static function remainingCells(array $row): array
    {
        $cells = Vec\map(Str\split($row['rest'], '|'), static fn(string $cell): string => Str\trim($cell));

        return Vec\filter($cells, static fn(string $cell): bool => $cell !== '');
    }

    /**
     * @param class-string $class
     */
    public static function shortName(string $class): string
    {
        return new ReflectionClass($class)->getShortName();
    }

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
