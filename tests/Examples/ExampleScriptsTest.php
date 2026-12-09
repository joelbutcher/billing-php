<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Filesystem;
use Psl\Regex;
use Psl\Str;
use Psl\Vec;

/**
 * Runs every script in examples/ and pins what it demonstrates, so an example cannot quietly
 * stop working, or start showing something other than what its documentation says.
 *
 * Each script returns a summary array and prints it only when run directly, so requiring it
 * here produces no output. These tests cover nothing: the examples are documentation, and the
 * coverage and mutation gates measure the package's own suites.
 */
#[CoversNothing]
final class ExampleScriptsTest extends TestCase
{
    /**
     * Every example script must appear here. A new script without a test fails
     * {@see self::everyExampleScriptHasATest()}.
     */
    private const array TESTED = [
        '01-place-an-order.php',
        '02-pay-an-order.php',
        '03-expected-failures.php',
        '04-a-saga-decides.php',
        '05-process-runner.php',
        '06-webhook-translation.php',
        '07-refund.php',
        '08-failure-handling.php',
    ];

    #[Test]
    public function everyExampleScriptHasATest(): void
    {
        $scripts = Vec\sort(Vec\filter(
            Vec\map(Filesystem\read_directory(self::examplesDirectory()), Filesystem\get_basename(...)),
            static fn(string $file): bool => Regex\matches($file, '/^\d{2}-[a-z0-9-]+\.php$/'),
        ));

        self::assertSame(
            self::TESTED,
            $scripts,
            'Every examples/NN-name.php needs a test in ExampleScriptsTest and an entry in examples/README.md.',
        );
    }

    #[Test]
    public function placingAnOrderFreezesTheAmountDueAndRefusesAmendment(): void
    {
        self::assertSame(
            [
                'order_state' => 'placed',
                'amount_due' => 'GBP 90.00',
                'tax_total' => 'GBP 16.00',
                'net_of_tax' => 'GBP 74.00',
                'replayed_amount_due' => 'GBP 90.00',
                'events' => [
                    'billing.order.drafted',
                    'billing.order.line_added',
                    'billing.order.discount_applied',
                    'billing.order.placed',
                ],
                'amend_after_placing' => 'Cannot add a line to an order in the placed state; lines are frozen once placed.',
            ],
            self::runExample('01-place-an-order.php'),
        );
    }

    #[Test]
    public function payingAnOrderAllocatesTheCaptureAndPostsBothJournalEntries(): void
    {
        self::assertSame(
            [
                'order_state' => 'paid',
                'payment_state' => 'captured',
                'amount_due' => 'GBP 60.00',
                'allocated' => 'GBP 60.00',
                'remaining' => 'GBP 0.00',
                'gateway_reference' => 'charge_1',
                'placement_entry' => [
                    ['side' => 'debit', 'account' => 'accounts_receivable', 'amount' => 'GBP 60.00'],
                    ['side' => 'credit', 'account' => 'revenue', 'amount' => 'GBP 50.00'],
                    ['side' => 'credit', 'account' => 'tax_liability:vat_standard', 'amount' => 'GBP 10.00'],
                ],
                'charge_entry' => [
                    ['side' => 'debit', 'account' => 'gateway_clearing:acme', 'amount' => 'GBP 60.00'],
                    ['side' => 'credit', 'account' => 'accounts_receivable', 'amount' => 'GBP 60.00'],
                ],
            ],
            self::runExample('02-pay-an-order.php'),
        );
    }

    #[Test]
    public function expectedFailuresAreValuesAndAnUnbalancedEntryThrows(): void
    {
        self::assertSame(
            [
                'decline' => [
                    'code' => 'card_declined',
                    'first_attempt' => 'failed',
                    'retry' => 'initiated',
                ],
                'balance' => [
                    'over_spend' => 'insufficient_balance',
                    'within_balance' => 'applied',
                    'left' => 'GBP 5.00',
                ],
                'unbalanced_entry' => 'Journal entry does not balance to zero for currency GBP: debits minus credits is GBP 0.01.',
            ],
            self::runExample('03-expected-failures.php'),
        );
    }

    #[Test]
    public function aSagaDecidesTheSameEffectsWithTheSameKeysAndIgnoresRedelivery(): void
    {
        self::assertSame(
            [
                'process_type' => 'order_settlement',
                'state_key' => '16:order_settlement13:single-tenant10:checkout-110:order-1001',
                'on_order_placed' => [
                    'command SetPaymentDeadline -> order-1001',
                    'schedule deadline at 2026-01-08T00:00Z',
                ],
                'on_payment_initiated' => [],
                'on_payment_captured' => ['command AllocateFunding -> alloc-order-1001'],
                'on_redelivered_capture' => [],
                'replay_keys_identical' => true,
                'complete' => false,
            ],
            self::runExample('04-a-saga-decides.php'),
        );
    }

    #[Test]
    public function theRunnerAppliesTheSagasEffectsSoACaptureSettlesTheOrder(): void
    {
        $deadline = '00000000000000000000000003#payment-deadline';

        self::assertSame(
            [
                'order_state' => 'paid',
                'settlement_saga_open_while_paid' => true,
                'order_state_after_fulfilment' => 'completed',
                'allocated' => 'GBP 60.00',
                'effects_applied' => [
                    'command SetPaymentDeadline -> order-1001',
                    "schedule deadline {$deadline}",
                    'command AllocateFunding -> alloc-order-1001',
                    "cancel deadline {$deadline}",
                ],
                'settlement_saga_complete' => true,
                'settlement_saga_version' => 6,
                'pending_deadlines' => [],
                'notifications' => 0,
                'events' => [
                    'billing.order.drafted',
                    'billing.order.line_added',
                    'billing.order.placed',
                    'billing.allocation.opened',
                    'billing.order.payment_deadline_set',
                    'billing.payment.initiated',
                    'billing.payment.captured',
                    'billing.allocation.recorded',
                    'billing.order.marked_paid',
                    'billing.order.completed',
                ],
            ],
            self::runExample('05-process-runner.php'),
        );
    }

    #[Test]
    public function aRedeliveredWebhookChangesNothing(): void
    {
        self::assertSame(
            [
                'first_delivery_commands' => 1,
                'redelivery_commands' => 0,
                'unmodelled_type_commands' => 0,
                'past_a_forgetful_guard_commands' => 1,
                'events_recorded_by_that_command' => 0,
                'payment_state' => 'captured',
                'captured_total' => 'GBP 60.00',
                'events' => ['billing.payment.initiated', 'billing.payment.captured'],
            ],
            self::runExample('06-webhook-translation.php'),
        );
    }

    #[Test]
    public function aPartialRefundReversesIncomeAndAllocationAndAnOverCapRequestIsRejected(): void
    {
        self::assertSame(
            [
                'refund_state' => 'succeeded',
                'transaction_type' => 'refund',
                'refund_entry' => [
                    ['side' => 'debit', 'account' => 'refunds', 'amount' => 'GBP 20.00'],
                    ['side' => 'credit', 'account' => 'gateway_clearing:acme', 'amount' => 'GBP 20.00'],
                ],
                'allocated_after_refund' => 'GBP 40.00',
                'order_state' => 'partially_refunded',
                'over_cap_request' => 'exceeds_refundable',
                'gateway_refunds' => 1,
            ],
            self::runExample('07-refund.php'),
        );
    }

    #[Test]
    public function aFailingEffectIsParkedHoldsBackOnlyItsOwnProcessAndReleasesInOrderOnRetry(): void
    {
        self::assertSame(
            [
                'while_parked' => [
                    'parked' => [
                        [
                            'effect' => 'schedule deadline 00000000000000000000000003#payment-deadline',
                            'attempts' => 3,
                            'error' => 'deadline scheduler unreachable',
                        ],
                    ],
                    'held_back_behind_it' => 1,
                    'order_a_state' => 'placed',
                    'order_b_state' => 'paid',
                ],
                'retry_succeeded' => true,
                'applied_on_retry' => [
                    'schedule deadline 00000000000000000000000003#payment-deadline',
                    'command AllocateFunding -> alloc-order-a',
                    'cancel deadline 00000000000000000000000003#payment-deadline',
                ],
                'order_a_state' => 'paid',
                'order_b_state' => 'paid',
                'still_parked' => 0,
                'pending_deadlines' => [],
            ],
            self::runExample('08-failure-handling.php'),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function runExample(string $script): array
    {
        $summary = require Str\format('%s/%s', self::examplesDirectory(), $script);

        self::assertIsArray($summary, "{$script} must return its summary array.");

        return $summary;
    }

    /** @return non-empty-string */
    private static function examplesDirectory(): string
    {
        return Filesystem\canonicalize(__DIR__ . '/../../examples') ?? __DIR__ . '/../../examples';
    }
}
