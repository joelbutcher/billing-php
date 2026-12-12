<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\InMemory;

use Brick\DateTime\Duration;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\ProcessEffect;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\StoredProcess;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Testing\InMemory\InMemoryProcessStateStore;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\RecordingProcess;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\RecordingState;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Iter;
use Psl\Vec;
use stdClass;

/**
 * The at-least-once safety contract of {@see ProcessStateStore}, exercised against the shipped
 * in-memory store.
 *
 * Handling the same message twice on one live instance proves almost nothing — the interesting
 * failures are the ones a distributed runner actually suffers: a crash between saving state and
 * relaying effects, and two workers racing the same redelivery.
 */
#[CoversClass(ConcurrentProcessModification::class)]
final class InMemoryProcessStateStoreTest extends TestCase
{
    private static function store(): InMemoryProcessStateStore
    {
        return new InMemoryProcessStateStore(RecordingProcess::restore(...));
    }

    private static function key(?string $scope = null, string $tenant = 'acme'): ProcessStateKey
    {
        return new ProcessStateKey(
            ProcessType::fromString('recording'),
            TenantId::fromString($tenant),
            CorrelationId::fromString('corr-1'),
            $scope,
        );
    }

    private static function input(string $eventId): ProcessInput
    {
        return new ProcessInput(self::key(), new Message(new stdClass(), [
            MessageHeaders::TENANT_ID => 'acme',
            MessageHeaders::CORRELATION_ID => 'corr-1',
            Header::EVENT_ID => $eventId,
        ]), ProcessFacts::none());
    }

    private static function handled(string ...$eventIds): RecordingProcess
    {
        $process = new RecordingProcess();

        foreach ($eventIds as $eventId) {
            $process->handle(self::input($eventId));
        }

        return $process;
    }

    private static function versionOf(InMemoryProcessStateStore $store, ProcessStateKey $key): int
    {
        return $store->load($key)->mapOr(
            ProcessStateStore::NEW_PROCESS,
            static fn(StoredProcess $s): int => $s->version,
        );
    }

    private static function loaded(InMemoryProcessStateStore $store, ProcessStateKey $key): RecordingProcess
    {
        $process = $store->load($key)->expect('it was saved')->process;

        self::assertInstanceOf(RecordingProcess::class, $process);

        return $process;
    }

    /** @return list<non-empty-string> */
    private static function committedKeys(InMemoryProcessStateStore $store): array
    {
        return Vec\map($store->outbox(), static fn(ProcessEffect $effect): string => $effect->key->value);
    }

    #[Test]
    public function aProcessThatWasNeverSavedIsAbsentAtVersionZero(): void
    {
        $store = self::store();

        self::assertTrue($store->load(self::key())->isNone());
        self::assertSame(0, ProcessStateStore::NEW_PROCESS);
        self::assertSame([], $store->outbox());
    }

    #[Test]
    public function savingAdvancesTheVersionAndCommitsTheEffectsTogether(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');

        $saved = $store
            ->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction())
            ->expect('nothing is stored yet');

        self::assertSame(1, $saved->version);
        self::assertSame(self::key()->key(), $saved->key->key());
        self::assertSame(1, self::versionOf($store, self::key()));
        self::assertSame(['27:9:recording4:acme6:corr-10:5:evt-11:0'], self::committedKeys($store));
        self::assertSame($process->reaction()->effects()->at(0), $store->outbox()[0]);
    }

    #[Test]
    public function eachSaveAdvancesTheVersionByOneSoARunnerCanChainWrites(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        $process->handle(self::input('evt-2'));
        $saved = $store->save(self::key(), $process, 1, $process->reaction())->expect('version 1 is current');

        self::assertSame(2, $saved->version);
        self::assertSame(2, self::versionOf($store, self::key()));
    }

    #[Test]
    public function aLoadedProcessIsRebuiltFromItsSavedStateNotHandedBackAsTheSavedObject(): void
    {
        // Rehydration: the process that comes back is a different object rebuilt from state(),
        // which is what a durable store does across a restart.
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        $stored = $store->load(self::key())->expect('it was just saved');

        self::assertNotSame($process, $stored->process);
        self::assertInstanceOf(RecordingProcess::class, $stored->process);
        self::assertSame(['evt-1'], $stored->process->handled);
        self::assertSame(1, $stored->version);
    }

    #[Test]
    public function theRestoreClosureReceivesTheKeysTypeAndTheStateThatWasSaved(): void
    {
        $calls = [];
        $store = new InMemoryProcessStateStore(static function (ProcessType $type, object $state) use (
            &$calls,
        ): ProcessManager {
            $calls[] = [$type->value, $state];

            return RecordingProcess::restore($type, $state);
        });
        $process = self::handled('evt-1', 'evt-2');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        self::assertSame([], $calls, 'saving rebuilds nothing');

        $store->load(self::key());

        self::assertEquals([['recording', new RecordingState(['evt-1', 'evt-2'])]], $calls);
    }

    #[Test]
    public function aShippedSagaSurvivesTheRoundTripThroughItsState(): void
    {
        $key = new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('acme'),
            CorrelationId::fromString('corr-1'),
        );
        $window = Duration::ofDays(7);
        $store = new InMemoryProcessStateStore(
            static fn(ProcessType $type, object $state): ProcessManager => new OrderSettlementProcess(
                $window,
                $state instanceof OrderSettlementState ? $state : null,
            ),
        );
        $process = new OrderSettlementProcess($window);
        $store->save(
            $key,
            $process,
            ProcessStateStore::NEW_PROCESS,
            ProcessReaction::forEvent($key, EventId::fromString('evt-1')),
        );

        $restored = $store->load($key)->expect('it was just saved')->process;

        self::assertInstanceOf(OrderSettlementProcess::class, $restored);
        self::assertSame($process->state(), $restored->state());
    }

    #[Test]
    public function advancingALoadedCopyDoesNotDisturbTheStoredOne(): void
    {
        // A worker that decides and then loses the compare-and-set race cannot have corrupted
        // what won.
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        self::loaded($store, self::key())->handle(self::input('evt-2'));

        self::assertSame(['evt-1'], self::loaded($store, self::key())->handled);
    }

    #[Test]
    public function advancingTheSavedObjectAfterwardsDoesNotDisturbTheStoredState(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        $process->handle(self::input('evt-2'));

        self::assertSame(['evt-1'], self::loaded($store, self::key())->handled);
    }

    #[Test]
    public function aStaleExpectedVersionIsRejectedRatherThanOverwriting(): void
    {
        $store = self::store();
        $first = self::handled('evt-1');
        $store->save(self::key(), $first, ProcessStateStore::NEW_PROCESS, $first->reaction());

        // Losing the race is an EXPECTED outcome, so it comes back as a value the caller has
        // to handle — not an exception that hides retry policy from the call site.
        $second = self::handled('evt-1', 'evt-2');
        $conflict = $store->save(self::key(), $second, ProcessStateStore::NEW_PROCESS, $second->reaction());

        self::assertTrue($conflict->isErr());

        $reason = $conflict->unwrapErr();

        self::assertInstanceOf(ConcurrentProcessModification::class, $reason);
        self::assertSame(self::key()->key(), $reason->key->key());
        self::assertSame(0, $reason->expectedVersion);
        self::assertSame(1, $reason->actualVersion);
        self::assertSame(
            'Process "9:recording4:acme6:corr-10:" was modified concurrently: expected version 0, found 1.',
            $reason->message(),
        );
        self::assertSame(1, self::versionOf($store, self::key()), 'the winning version stands');
        self::assertSame(['evt-1'], self::loaded($store, self::key())->handled, 'the winning state stands');
        self::assertCount(1, $store->outbox(), 'the losing decision commits no effect');
    }

    #[Test]
    public function aVersionAheadOfTheStoreIsRejectedToo(): void
    {
        // Quoting a version the store never reached is as stale as quoting an old one: the
        // write is refused against the version actually held, not just against NEW_PROCESS.
        $store = self::store();
        $process = self::handled('evt-1');

        $unsaved = $store->save(self::key(), $process, 3, $process->reaction())->expectErr('nothing is stored');

        self::assertSame(3, $unsaved->expectedVersion);
        self::assertSame(0, $unsaved->actualVersion);
        self::assertTrue($store->load(self::key())->isNone(), 'a refused create stores nothing');

        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
        $ahead = $store->save(self::key(), $process, 2, $process->reaction())->expectErr('version 1 is current');

        self::assertSame(2, $ahead->expectedVersion);
        self::assertSame(1, $ahead->actualVersion);
    }

    #[Test]
    public function twoWorkersRacingTheSameRedeliveryProduceExactlyOneCommit(): void
    {
        // Both workers load version 1, both decide the same effects, both try to write. CAS
        // lets exactly one through; the loser must discard its decision, so the effect is
        // committed once.
        $store = self::store();
        $seed = self::handled('evt-1');
        $store->save(self::key(), $seed, ProcessStateStore::NEW_PROCESS, $seed->reaction());
        $committedAfterSeed = Iter\count($store->outbox());

        $a = $store->load(self::key())->expect('seeded');
        $b = $store->load(self::key())->expect('seeded');

        $a->process->handle(self::input('evt-2'));
        $b->process->handle(self::input('evt-2'));

        self::assertTrue($store->save(self::key(), $a->process, $a->version, $a->process->reaction())->isOk());
        self::assertTrue(
            $store->save(self::key(), $b->process, $b->version, $b->process->reaction())->isErr(),
            'The second writer must lose the compare-and-set race.',
        );
        self::assertCount($committedAfterSeed + 1, $store->outbox());
        self::assertSame(2, self::versionOf($store, self::key()));
    }

    #[Test]
    public function reHandlingAfterACrashBeforeTheWriteCommitsTheEffectExactlyOnce(): void
    {
        // The first attempt dies having written nothing; the retry loads the SAME state,
        // re-decides, and commits. Because an effect key derives from (process, event, ordinal),
        // the retry's key is byte-identical.
        $store = self::store();
        $seed = self::handled('evt-1');
        $store->save(self::key(), $seed, ProcessStateStore::NEW_PROCESS, $seed->reaction());

        $crashed = $store->load(self::key())->expect('seeded');
        $crashed->process->handle(self::input('evt-2'));

        $retried = $store->load(self::key())->expect('seeded');

        self::assertSame($crashed->version, $retried->version);

        $retried->process->handle(self::input('evt-2'));

        self::assertTrue(
            $store->save(self::key(), $retried->process, $retried->version, $retried->process->reaction())->isOk(),
        );
        self::assertCount(2, $store->outbox());
    }

    #[Test]
    public function committingAnEffectKeyTwiceLeavesOneEffectInTheOutbox(): void
    {
        // The keyed-upsert half of the contract, and the crash-AFTER-save case: re-committing
        // what is already held must not turn one decision into two actions.
        $store = self::store();
        $process = self::handled('evt-1');
        $reaction = $process->reaction();

        self::assertTrue($store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $reaction)->isOk());
        self::assertTrue($store->save(self::key(), $process, 1, $reaction)->isOk());

        self::assertSame([$reaction->effects()->at(0)->key->value], self::committedKeys($store));
    }

    #[Test]
    public function theOutboxKeepsEffectsInFirstCommitOrderAcrossProcesses(): void
    {
        $store = self::store();
        $first = self::handled('evt-1');
        $store->save(self::key('b'), $first, ProcessStateStore::NEW_PROCESS, $first->reaction());
        $second = self::handled('evt-2');
        $store->save(self::key('a'), $second, ProcessStateStore::NEW_PROCESS, $second->reaction());
        $store->save(self::key('b'), $first, 1, $first->reaction());

        self::assertSame(
            [$first->reaction()->effects()->at(0), $second->reaction()->effects()->at(0)],
            $store->outbox(),
        );
    }

    #[Test]
    public function anotherTenantsProcessIsAWhollySeparateRecord(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        self::assertTrue($store->load(self::key(tenant: 'globex'))->isNone());
        self::assertTrue(
            $store
                ->save(self::key(tenant: 'globex'), $process, ProcessStateStore::NEW_PROCESS, $process->reaction())
                ->isOk(),
            'the same workflow under another tenant starts at NEW_PROCESS',
        );
    }

    #[Test]
    public function eachScopeIsASeparateInstanceFromTheUnscopedOne(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');
        $store->save(self::key('order-1'), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());

        self::assertTrue($store->load(self::key())->isNone());
        self::assertTrue($store->load(self::key('order-2'))->isNone());
        self::assertSame(1, self::versionOf($store, self::key('order-1')));
    }

    #[Test]
    public function aProcessOfAnotherTypeCannotBeSavedUnderTheKey(): void
    {
        $store = self::store();
        $key = new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('acme'),
            CorrelationId::fromString('corr-1'),
        );
        $process = self::handled('evt-1');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A "recording" process cannot be saved under a "order_settlement" key.');

        $store->save($key, $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
    }

    #[Test]
    public function aRefusedTypeMismatchStoresNothing(): void
    {
        $store = self::store();
        $key = new ProcessStateKey(
            OrderSettlementProcess::type(),
            TenantId::fromString('acme'),
            CorrelationId::fromString('corr-1'),
        );
        $process = self::handled('evt-1');

        try {
            $store->save($key, $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
            self::fail('the mismatch must be refused');
        } catch (LogicException) {
            self::assertTrue($store->load($key)->isNone());
            self::assertSame([], $store->outbox());
        }
    }

    #[Test]
    public function scopesInListsTheStoredScopesOfOneWorkflowInFirstSaveOrder(): void
    {
        $store = self::store();
        $process = self::handled('evt-1');

        $store->save(self::key('order-2'), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
        $store->save(self::key('order-1'), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
        $store->save(self::key('order-2'), $process, 1, $process->reaction());
        // Not this workflow's instances: the unscoped one, another tenant's, another
        // correlation's, and another process type's.
        $store->save(self::key(), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
        $store->save(self::key('order-9', 'globex'), $process, ProcessStateStore::NEW_PROCESS, $process->reaction());
        $store->save(
            new ProcessStateKey(
                ProcessType::fromString('recording'),
                TenantId::fromString('acme'),
                CorrelationId::fromString('corr-2'),
                'order-8',
            ),
            $process,
            ProcessStateStore::NEW_PROCESS,
            $process->reaction(),
        );

        self::assertSame(['order-2', 'order-1'], $store->scopesIn(self::key()));
        self::assertSame(
            ['order-2', 'order-1'],
            $store->scopesIn(self::key('order-1')),
            'the scope of $like is ignored',
        );
        self::assertSame(['order-9'], $store->scopesIn(self::key(tenant: 'globex')));
        self::assertSame(
            [],
            $store->scopesIn(
                new ProcessStateKey(
                    OrderSettlementProcess::type(),
                    TenantId::fromString('acme'),
                    CorrelationId::fromString('corr-1'),
                ),
            ),
        );
    }
}
