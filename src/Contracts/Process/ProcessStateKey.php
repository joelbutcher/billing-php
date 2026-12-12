<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use Psl\Str\Byte;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Identifies one process instance: its {@see ProcessType}, the tenant and workflow
 * correlation it runs under, and, when a workflow runs several instances, which one.
 *
 * Tenant and correlation come from message headers, never from a payload, and the
 * tenant lives only here, never in saga state. Build one from a message with
 * `Core\Process\MessageCorrelation::keyFor()`, which throws naming any missing header.
 */
final readonly class ProcessStateKey
{
    /** @var Option<non-empty-string> */
    public Option $scope;

    /**
     * @param string|null $scope omit for a workflow with a single process instance; an empty
     *                           string is rejected rather than silently meaning "absent"
     */
    public function __construct(
        public ProcessType $type,
        public TenantId $tenant,
        public CorrelationId $correlation,
        ?string $scope = null,
    ) {
        if ($scope === '') {
            throw new InvalidArgumentException('A process scope cannot be an empty string; omit it instead.');
        }

        $this->scope = $scope === null ? None() : Some($scope);
    }

    /**
     * An unambiguous storage key for this process state.
     *
     * @return non-empty-string
     */
    public function key(): string
    {
        return (
            self::part($this->type->value)
            . self::part($this->tenant->value)
            . self::part($this->correlation->value)
            . self::part($this->scope->unwrapOr(''))
        );
    }

    public function equals(self $other): bool
    {
        return $other->key() === $this->key();
    }

    /** The same key, narrowed to one instance within the workflow. */
    public function withScope(string $scope): self
    {
        return new self($this->type, $this->tenant, $this->correlation, $scope);
    }

    /**
     * @return non-empty-string
     */
    private static function part(string $value): string
    {
        return Byte\length($value) . ':' . $value;
    }
}
