<?php

declare(strict_types=1);

/**
 * Says whether a pull request description links the issue it was agreed in.
 *
 * `CONTRIBUTING.md#issue-first` asks for an issue before every pull request. The Linked issue
 * workflow pipes the pull request description into this script on stdin, and labels the pull
 * request `needs-issue` when it exits 1. A link is a closing keyword or `Refs` followed by an issue
 * number or URL, which is what GitHub itself understands:
 *
 *     Closes #12   Fixes #12   Resolves #12   Refs #12
 *     Closes https://github.com/{owner}/{repo}/issues/12
 *
 * The template's HTML comments are ignored, so the example in the template never counts as a link.
 *
 * Exit codes: 0 an issue is linked, 1 none is.
 */

$body = (string) \stream_get_contents(STDIN);
$body = (string) \preg_replace('/<!--.*?-->/s', '', $body);

$linked = \preg_match(
    '~\b(?:close[sd]?|fix(?:e[sd])?|resolve[sd]?|refs?)\b:?\s+(?:#\d+|https://github\.com/[\w.-]+/[\w.-]+/issues/\d+)\b~i',
    $body,
    $match,
);

if ($linked === 1) {
    \fwrite(STDOUT, "linked-issue: {$match[0]}\n");
    exit(0);
}

\fwrite(STDOUT, "linked-issue: the description links no issue (Closes #N, Fixes #N or Refs #N).\n");
exit(1);
