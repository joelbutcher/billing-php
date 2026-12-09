<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use LogicException;
use Psl\Str\Byte;

/**
 * The stable identity of ONE effect a saga decided — the unit of at-least-once
 * safety at the edge where a decision becomes an action.
 *
 * ## Why per-effect keys exist
 *
 * A runner handles a message, saves the new process state, then applies the
 * effects. If it dies between those two steps — or two workers race the same
 * redelivery — the event is handled again. Process state alone cannot make that
 * safe: the state may already say "allocated", in which case the re-handle emits
 * nothing and the allocation is lost; or it may not, in which case the
 * allocation happens twice. Neither is acceptable for money.
 *
 * So effects are made individually recognisable. Because a key is derived
 * from (process, event id, ordinal) — all of which are inputs, never generated —
 * re-handling the same event produces byte-identical keys. The applier can then
 * treat application as an upsert keyed on this value: apply-once, no matter how
 * often it is handed the same effect.
 *
 * The core supplies the keys and their order; it cannot supply the transaction.
 * Your {@see ProcessStateStore} implementation must persist the new process state
 * and its keyed effects in one atomic write (a transactional outbox) and relay
 * them afterwards. That write, together with these keys, is what makes applying
 * an effect happen exactly once.
 *
 * @see ProcessStateStore for the compare-and-set half of the same contract
 */
final readonly class EffectKey
{
    /** @var non-empty-string */
    public string $value;

    /**
     * @param non-empty-string $value
     */
    private function __construct(string $value)
    {
        $this->value = $value;
    }

    /**
     * @param int $ordinal the effect's position in the reaction, assigned by
     *                     {@see ProcessReaction} so it cannot be forged or skipped
     */
    public static function of(ProcessStateKey $process, EventId $event, int $ordinal): self
    {
        if ($ordinal < 0) {
            throw new LogicException('An effect ordinal cannot be negative.');
        }

        // Length-prefixed for the same reason ProcessStateKey is: the components are
        // opaque strings, so no character may be assumed to be separator-safe.
        return new self(self::part($process->key()) . self::part($event->value) . self::part((string) $ordinal));
    }

    public function equals(self $other): bool
    {
        return $other->value === $this->value;
    }

    /**
     * @return non-empty-string
     */
    private static function part(string $value): string
    {
        return Byte\length($value) . ':' . $value;
    }
}
