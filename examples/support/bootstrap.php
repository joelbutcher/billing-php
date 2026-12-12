<?php

declare(strict_types=1);

/*
 * Shared wiring for the runnable examples.
 *
 * Everything here is in memory: one EventSauce InMemoryMessageRepository shared by every
 * aggregate, a frozen clock, a sequential id generator and a message queue that delivers
 * each recorded event to whoever subscribed. It is the smallest honest stand-in for the
 * infrastructure a real application supplies, and it is deliberately not a production
 * adapter: nothing survives the process, and nothing is concurrent.
 *
 * The examples require this file directly; nothing under examples/ is autoloaded by Composer.
 * InMemoryBilling.php is the wiring itself; the other files here are its small collaborators.
 */

namespace JoelButcher\Billing\Examples\Support;

use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use Psl\IO;
use Psl\Json;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/CorrelationDecorator.php';
require_once __DIR__ . '/QueuedDispatcher.php';
require_once __DIR__ . '/MessageLog.php';
require_once __DIR__ . '/OnEvent.php';
require_once __DIR__ . '/InMemoryBilling.php';

/**
 * A journal entry as plain rows, for printing and asserting.
 *
 * @return list<array{side: string, account: string, amount: string}>
 */
function journal_rows(JournalEntry $entry): array
{
    $rows = [];

    foreach ($entry->lines as $line) {
        $rows[] = [
            'side' => $line->side->value,
            'account' => $line->account->code,
            'amount' => (string) $line->amount,
        ];
    }

    return $rows;
}

/**
 * Print an example's summary when the example is the script PHP was asked to run, and stay
 * silent when it is being required (by the test suite, for instance).
 *
 * @param array<string, mixed> $summary
 */
function print_when_run_directly(string $script, array $summary): void
{
    $entry = $_SERVER['SCRIPT_FILENAME'] ?? null;

    if (PHP_SAPI !== 'cli' || !is_string($entry) || realpath($entry) !== realpath($script)) {
        return;
    }

    IO\write_line(Json\encode($summary, pretty: true));
}
