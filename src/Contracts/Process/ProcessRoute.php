<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Psl\Vec;

/**
 * Which process instances one message has to reach.
 *
 * A workflow is not always a single process. A lender advance may pay for several
 * orders, and each order runs its own settlement process — its own suspension, its
 * own deadline — under the one correlation id. Routing therefore has to fan out, and
 * a message that names its orders (`billing.lender_advance.funded` carries a Vector of them)
 * routes to exactly those {@see self::scopes()}.
 *
 * Some events name nothing: `billing.payment.captured` carries no order. The runner cannot
 * know the scopes from such a message without querying a projection, so those route
 * to {@see self::everyScopeInWorkflow()} and **each process verifies for itself**
 * that the event concerns the payment it is following. Fan-out plus local identity
 * checks is what stops one payment's capture funding an unrelated order whose
 * process happens to share a correlation id.
 */
final readonly class ProcessRoute
{
    /**
     * @param list<non-empty-string> $scopes
     */
    private function __construct(
        public ProcessRouteKind $kind,
        public array $scopes,
    ) {}

    /** Not this process's concern. */
    public static function none(): self
    {
        return new self(ProcessRouteKind::None, []);
    }

    /** The one process instance of this workflow. */
    public static function workflowItself(): self
    {
        return new self(ProcessRouteKind::Unscoped, []);
    }

    /**
     * The named instances within this workflow. Naming none is the same as not
     * routing at all — a fact that names no orders reaches nothing.
     *
     * @param non-empty-string ...$scopes
     */
    public static function scopes(string ...$scopes): self
    {
        $values = Vec\values($scopes);

        if ($values === []) {
            return self::none();
        }

        return new self(ProcessRouteKind::Scoped, $values);
    }

    /**
     * Every instance under the correlation, because the message cannot say which.
     * The receiving processes are responsible for ignoring what is not theirs.
     */
    public static function everyScopeInWorkflow(): self
    {
        return new self(ProcessRouteKind::Workflow, []);
    }
}
