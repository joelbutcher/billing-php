<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\PaymentGateway;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\Instants;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * Shared behaviour for the capability fakes: reports a provider, stamps acks with
 * a controllable PSR-20 clock and monotonically distinct {@see ExternalRef}s, and
 * carries a single configurable outcome — ack (default) or decline. Subclasses add
 * the capability methods and record the requests they receive.
 */
abstract class RecordingGateway implements PaymentGateway
{
    private readonly ClockInterface $clock;

    private int $sequence = 0;

    /** @var Option<GatewayError> */
    private Option $error;

    public function __construct(
        private readonly Provider $provider,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new FrozenClock();
        $this->error = None();
    }

    public function provider(): Provider
    {
        return $this->provider;
    }

    /**
     * Make every subsequent operation return this error as a `Result::err`.
     */
    public function willDecline(GatewayError $error): static
    {
        $this->error = Some($error);

        return $this;
    }

    /**
     * Clear a configured decline so operations ack again.
     */
    public function willAck(): static
    {
        $this->error = None();

        return $this;
    }

    /**
     * Resolve the configured outcome for an operation that produces a reference of
     * the given type: a decline when one is set, otherwise a fresh ack.
     *
     * @param non-empty-string $type
     *
     * @return Result<GatewayAck, GatewayError>
     */
    protected function settle(string $type): Result
    {
        return $this->error->mapOrElse(
            fn(): Result => Ok(new GatewayAck($this->reference($type), $this->acknowledgedAt())),
            static fn(GatewayError $error): Result => Err($error),
        );
    }

    /**
     * The configured decline, as an {@see Option} — for capability methods whose
     * success value is not a {@see GatewayAck} (e.g. a balance read), which resolve
     * their own {@see Result} around it.
     *
     * @return Option<GatewayError>
     */
    protected function configuredError(): Option
    {
        return $this->error;
    }

    /**
     * @param non-empty-string $type
     */
    protected function reference(string $type): ExternalRef
    {
        return new ExternalRef($this->provider, $type, $type . '_' . ++$this->sequence);
    }

    /**
     * The instant the controllable clock currently reports — the stamp for acks
     * built outside {@see self::settle()}.
     *
     * It is read through PSR-20, so it carries microseconds: a {@see FrozenClock}
     * holding finer nanoseconds stamps them truncated. Compare an ack with
     * `Instants::now($clock)`, not `$clock->instant()`.
     */
    protected function acknowledgedAt(): Instant
    {
        return Instants::now($this->clock);
    }
}
