<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\File;
use Psl\Filesystem;
use Psl\Iter;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;

/**
 * Keeps the published documentation internally consistent: every relative link points at a
 * file that exists, every `#anchor` into a Markdown page names a heading on it, and no internal
 * tracking id leaks into text written for package users.
 *
 * The published set is README.md, CHANGELOG.md, examples/README.md and every Markdown file
 * under docs/, minus local, uncommitted working files: dated notes (`docs/YYYY-MM-DD-*.md`),
 * plans (`docs/*-plan.md`) and a local planning directory, `docs/superpowers/`.
 */
#[CoversNothing]
final class DocumentationLinksTest extends TestCase
{
    /**
     * Spec, audit and planning identifiers that mean nothing to a reader of the package:
     * decision and gap ids (D13, G12, Q7, R14, F2, P1), lane names and references to the
     * internal audit documents.
     */
    private const array INTERNAL_IDS = [
        '/\b[DGQRFP][0-9]{1,2}\b/',
        '/\bLane [A-Z]\b/',
        '/audit-remediation|audit-domain-coverage/',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function publishedDocuments(): iterable
    {
        foreach (self::documents() as $document) {
            yield $document => [$document];
        }
    }

    #[Test]
    public function thePublishedSetIncludesTheFrontDoorAndTheGuides(): void
    {
        $documents = self::documents();

        foreach (['README.md', 'CHANGELOG.md', 'docs/README.md', 'examples/README.md'] as $required) {
            self::assertContains($required, $documents, "{$required} is part of the published documentation.");
        }
    }

    #[Test]
    #[DataProvider('publishedDocuments')]
    public function everyRelativeLinkResolves(string $document): void
    {
        $broken = [];

        foreach (self::links(self::prose($document)) as $target) {
            if (Regex\matches($target, '/^(?:[a-z][a-z0-9+.-]*:|\/\/)/i')) {
                continue; // an absolute URL, mailto: and the like
            }

            [$path, $fragment] = self::split($target);
            $resolved = $path === '' ? self::root() . '/' . $document : self::resolve($document, $path);

            if (!Filesystem\exists($resolved)) {
                $broken[] = "{$target} (no such file)";

                continue;
            }

            if ($fragment === '' || !Str\ends_with($resolved, '.md') || !Filesystem\is_file($resolved)) {
                continue;
            }

            if (!Iter\contains(self::anchors($resolved), $fragment)) {
                $broken[] = "{$target} (no heading with that anchor)";
            }
        }

        self::assertSame([], $broken, "{$document} has broken links.");
    }

    #[Test]
    #[DataProvider('publishedDocuments')]
    public function noInternalTrackingIdsAppear(string $document): void
    {
        $found = [];
        $lines = Str\split(File\read(self::root() . '/' . $document), "\n");

        foreach ($lines as $number => $line) {
            foreach (self::INTERNAL_IDS as $pattern) {
                foreach (Regex\every_match($line, $pattern) ?? [] as $match) {
                    $found[] = Str\format('line %d: %s', $number + 1, $match[0]);
                }
            }
        }

        self::assertSame([], $found, "{$document} mentions internal tracking ids a package user cannot look up.");
    }

    /**
     * Repository-relative paths of every published Markdown document, sorted.
     *
     * @return list<string>
     */
    private static function documents(): array
    {
        $documents = [];

        foreach (['README.md', 'CHANGELOG.md', 'examples/README.md'] as $file) {
            if (!Filesystem\is_file(self::root() . '/' . $file)) {
                continue;
            }

            $documents[] = $file;
        }

        foreach (self::markdownUnder('docs') as $file) {
            $documents[] = $file;
        }

        return Vec\sort($documents);
    }

    /**
     * @return list<string>
     */
    private static function markdownUnder(string $directory): array
    {
        $found = [];

        foreach (Filesystem\read_directory(self::root() . '/' . $directory) as $entry) {
            $relative = $directory . '/' . Filesystem\get_basename($entry);

            if (Filesystem\is_directory($entry)) {
                if ($relative !== 'docs/superpowers') {
                    $found = Vec\concat($found, self::markdownUnder($relative));
                }

                continue;
            }

            if (!Str\ends_with($relative, '.md') || self::isWorkingNote($relative)) {
                continue;
            }

            $found[] = $relative;
        }

        return $found;
    }

    private static function isWorkingNote(string $relative): bool
    {
        $name = Filesystem\get_basename($relative);

        return Regex\matches($name, '/^\d{4}-\d{2}-\d{2}-/') || Str\ends_with($name, '-plan.md');
    }

    /** The document with fenced code blocks and inline code removed, so code is not read as links. */
    private static function prose(string $document): string
    {
        $text = File\read(self::root() . '/' . $document);
        $text = Regex\replace($text, '/^(```|~~~).*?^\1[^\n]*$/ms', '');

        return Regex\replace($text, '/`[^`\n]*`/', '');
    }

    /**
     * Inline link and image targets, plus reference-style definitions.
     *
     * @return list<string>
     */
    private static function links(string $prose): array
    {
        $targets = [];

        foreach (Regex\every_match($prose, '/!?\[[^\]]*\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/') ?? [] as $match) {
            $targets[] = $match[1];
        }

        foreach (Regex\every_match($prose, '/^\s{0,3}\[[^\]]+\]:\s*<?(\S+?)>?(?:\s+"[^"]*")?\s*$/m') ?? [] as $match) {
            $targets[] = $match[1];
        }

        return $targets;
    }

    /**
     * @return array{string, string} the path and the fragment, either possibly empty
     */
    private static function split(string $target): array
    {
        $hash = Str\search($target, '#');

        if ($hash === null) {
            return [$target, ''];
        }

        return [Str\slice($target, 0, $hash), Str\slice($target, $hash + 1)];
    }

    /** @return non-empty-string */
    private static function resolve(string $document, string $path): string
    {
        $base = Filesystem\get_directory(self::root() . '/' . $document);

        return $base . '/' . Str\replace(urldecode($path), '\\', '/');
    }

    /**
     * The anchors GitHub generates for a page's headings (lower-cased, punctuation dropped,
     * spaces to hyphens, repeats suffixed -1, -2, ...), plus explicit `<a id>`/`<a name>` tags.
     *
     * @param non-empty-string $file
     *
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        $text = File\read($file);
        $withoutCode = Regex\replace($text, '/^(```|~~~).*?^\1[^\n]*$/ms', '');
        $anchors = [];
        $seen = [];

        foreach (Regex\every_match($withoutCode, '/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/m') ?? [] as $heading) {
            $slug = self::slug($heading[1]);
            $count = $seen[$slug] ?? 0;
            $seen[$slug] = $count + 1;
            $anchors[] = $count === 0 ? $slug : "{$slug}-{$count}";
        }

        foreach (Regex\every_match($text, '/<a\s+(?:id|name)="([^"]+)"/') ?? [] as $explicit) {
            $anchors[] = $explicit[1];
        }

        return Vec\values(Dict\unique($anchors));
    }

    private static function slug(string $heading): string
    {
        // A heading's link text counts, its URL does not.
        $text = Regex\replace($heading, '/\[([^\]]*)\]\([^)]*\)/', '$1');
        $text = Str\lowercase($text);
        $text = Regex\replace($text, '/[^\p{L}\p{M}\p{N}\s_-]/u', '');

        return Str\replace($text, ' ', '-');
    }

    /** @return non-empty-string */
    private static function root(): string
    {
        return Filesystem\canonicalize(__DIR__ . '/../..') ?? __DIR__ . '/../..';
    }
}
