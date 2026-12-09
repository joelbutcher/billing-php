<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The scheme context a card-on-file transaction has to carry: who initiated it, and
 * which earlier transaction the credential was agreed in.
 *
 * Neither is decoration. Under the schemes' stored-credential framework a
 * merchant-initiated transaction that does not identify itself as one, or cannot name
 * the initial transaction, is declined outright or loses its liability shift. A
 * {@see MethodFamily::Recurring} charge without this context is not a recurring charge;
 * it is a charge that will fail or be charged back.
 *
 * Build one with {@see self::initial()} for the transaction that stores the credential,
 * then {@see self::merchantInitiated()} or {@see self::customerInitiated()} for every
 * later use, passing the network transaction id the initial one was issued.
 *
 * The reference is an opaque gateway/network token like every other
 * {@see ExternalRef} here — the core never holds a PAN, and never parses a scheme's id
 * format.
 */
final readonly class StoredCredential
{
    /**
     * @param Option<ExternalRef> $initialNetworkTransaction the network's id for the transaction that
     *                                                      stored the credential — `None` only on that
     *                                                      transaction itself
     */
    public function __construct(
        public StoredCredentialInitiator $initiator,
        public Option $initialNetworkTransaction,
    ) {
        if ($initiator === StoredCredentialInitiator::Merchant && $initialNetworkTransaction->isNone()) {
            throw new InvalidArgumentException(
                'A merchant-initiated transaction must reference the initial transaction it was agreed in.',
            );
        }
    }

    /**
     * The transaction that stores the credential. Customer-initiated by definition — the
     * cardholder has to be there to agree to it — and referencing nothing, because the
     * network id it is about to be issued is what everything after it will reference.
     */
    public static function initial(): self
    {
        return new self(StoredCredentialInitiator::Customer, None());
    }

    /** A subsequent charge with nobody present: renewal, instalment, unscheduled top-up. */
    public static function merchantInitiated(ExternalRef $initialNetworkTransaction): self
    {
        return new self(StoredCredentialInitiator::Merchant, Some($initialNetworkTransaction));
    }

    /** A later checkout the cardholder came back to make against a credential already stored. */
    public static function customerInitiated(ExternalRef $initialNetworkTransaction): self
    {
        return new self(StoredCredentialInitiator::Customer, Some($initialNetworkTransaction));
    }
}
