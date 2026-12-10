<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Runs `tools/check-linked-issue.php` against pull request descriptions, so the issue-first
 * check cannot be loosened without a failing test.
 *
 * The script is a gate, not package code, so these tests cover nothing.
 */
#[CoversNothing]
final class CheckLinkedIssueTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function linked(): iterable
    {
        yield 'closes' => ["## Related issue\n\nCloses #12\n", 'Closes #12'];
        yield 'fixes' => ['Fixes #7', 'Fixes #7'];
        yield 'fixed, lower case' => ['this fixed #7 for good', 'fixed #7'];
        yield 'resolves' => ['Resolves #3', 'Resolves #3'];
        yield 'refs' => ['Refs #40', 'Refs #40'];
        yield 'ref with a colon' => ['Ref: #40', 'Ref: #40'];
        yield 'an issue URL' => [
            'Closes https://github.com/acme/billing/issues/9',
            'Closes https://github.com/acme/billing/issues/9',
        ];
    }

    #[Test]
    #[DataProvider('linked')]
    public function aDescriptionThatLinksAnIssuePasses(string $body, string $expected): void
    {
        [$exit, $output] = $this->check($body);

        self::assertSame(0, $exit, $output);
        self::assertSame("linked-issue: {$expected}\n", $output);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unlinked(): iterable
    {
        yield 'empty' => [''];
        yield 'the template, untouched' => [
            "## Related issue\n\n<!-- The issue this was discussed in, e.g. \"Closes #12\". -->\n\n## What and why\n",
        ];
        yield 'a bare number' => ['See #12 for context'];
        yield 'a keyword with no number' => ['Fixes the rounding bug'];
        yield 'a pull request URL' => ['Closes https://github.com/acme/billing/pull/9'];
        yield 'a keyword inside a word' => ['prefixes #12'];
    }

    #[Test]
    #[DataProvider('unlinked')]
    public function aDescriptionWithNoLinkedIssueFails(string $body): void
    {
        [$exit, $output] = $this->check($body);

        self::assertSame(1, $exit);
        self::assertStringContainsString('the description links no issue', $output);
    }

    /**
     * @return array{int, string}
     */
    private function check(string $body): array
    {
        $process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/../../tools/check-linked-issue.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not run the checker.');
        }

        \fwrite($pipes[0], $body);
        \fclose($pipes[0]);
        $output = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [\proc_close($process), $output];
    }
}
