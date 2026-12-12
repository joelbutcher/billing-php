<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Option\Option;

/**
 * Expected-failure value of a gateway operation: a decline, insufficient funds, a
 * revoked mandate, a provider timeout. It is returned in the error half of a
 * `Result`. Your adapter should catch its own exceptions at its boundary and turn them
 * into one of these rather than let them escape into the core.
 *
 * The {@see $message} is written as given into `billing.payment.failed`, which cannot be edited
 * later. Use the provider's decline text or your own wording, never text built from the
 * request you sent, so that no card or bank details reach event history.
 */
final readonly class GatewayError
{
    /** @var non-empty-string stable, provider-neutral error code (adapter-translated) */
    public string $code;

    /**
     * @param string $code stable, provider-neutral error code (adapter-translated); must not be empty
     * @param Option<non-empty-string> $providerCode the provider's own raw code, when one exists
     */
    public function __construct(
        public Provider $provider,
        string $code,
        public string $message,
        public bool $retryable,
        public Option $providerCode,
    ) {
        // An empty code encodes successfully and then makes the event unreadable: every
        // decoder coerces this field to non-empty-string, so a `billing.payment.failed` written
        // with `''` cannot be replayed. Refuse at construction, where it is still cheap.
        if ($code === '') {
            throw new InvalidArgumentException('A gateway error code cannot be empty.');
        }

        $this->code = $code;
    }
}
