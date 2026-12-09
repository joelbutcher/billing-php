<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * How widely one message must be delivered within a workflow.
 */
enum ProcessRouteKind: string
{
    /** This process does not react to the message at all. */
    case None = 'none';

    /** The workflow has a single process instance, and this message is for it. */
    case Unscoped = 'unscoped';

    /** The message names the instances it is for (one per scope). */
    case Scoped = 'scoped';

    /** The message is for every instance under the correlation; which ones cannot be known from it. */
    case Workflow = 'workflow';
}
