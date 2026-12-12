<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Examples\Support;

use Closure;
use JoelButcher\Billing\Contracts\Process\ProcessManager;

/**
 * How to build each saga: fresh, or from the state value a store saved. Keyed by the saga's
 * ProcessType value, which is the stable name to store state under — never the PHP class.
 *
 * Taking the state to save needs no definition: every saga hands it back from state().
 */
final readonly class SagaDefinition
{
    /**
     * @param class-string<ProcessManager>      $class
     * @param Closure(?object): ProcessManager $build rebuild from saved state, or fresh from null
     */
    public function __construct(
        public string $class,
        public Closure $build,
    ) {}
}
