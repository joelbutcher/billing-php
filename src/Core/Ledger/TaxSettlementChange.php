<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;

/**
 * One change to a principal's terms: from {@see $effectiveFrom} on, tax code
 * {@see $code} is settled as {@see $settlement} says. An election is a change to
 * {@see TaxSettlement::Principal}, a revocation a change back to
 * {@see TaxSettlement::Agent}.
 *
 * {@see PrincipalTermsPolicy} decides whether a change may be recorded, and which
 * recorded change answers for an instant.
 */
final readonly class TaxSettlementChange
{
    /** @var non-empty-string */
    public string $code;

    /**
     * @throws InvalidArgumentException when the code is empty (programmer error)
     */
    public function __construct(
        string $code,
        public TaxSettlement $settlement,
        public Instant $effectiveFrom,
    ) {
        if ($code === '') {
            throw new InvalidArgumentException('A tax settlement change must name a tax code.');
        }

        $this->code = $code;
    }

    /** Whether the other change is this one: the same code, settlement and instant. */
    public function equals(self $other): bool
    {
        return (
            $other->code === $this->code
            && $other->settlement === $this->settlement
            && $other->effectiveFrom->isEqualTo($this->effectiveFrom)
        );
    }
}
