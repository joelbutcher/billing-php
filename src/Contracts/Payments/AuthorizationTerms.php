<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * What a card programme permits to be done with one authorization hold.
 *
 * Your gateway adapter supplies these when it records an authorization, because they
 * are a property of the acquirer, the scheme and the MCC, not of the domain. The adapter
 * knows the provider and the programme; the domain must not, or it would be matching on
 * a provider name to decide whether a second capture is legal. The gateway reports what
 * its hold allows, and the aggregate enforces it.
 *
 * Do not assume multiple partial captures are available. In most card programmes a
 * partial capture **releases the unused hold**, so a second capture needs an incremental
 * authorization rather than a second draw on the first. There is deliberately no
 * default: either assumption would be wrong for a large share of real programmes.
 */
final readonly class AuthorizationTerms
{
    /**
     * @param bool $holdSurvivesPartialCapture whether the residual hold remains drawable after a
     *                                         partial capture; when false, the first capture ends
     *                                         the hold and any further capture needs an increment
     * @param Money $overcaptureAllowance how far above the authorized amount captures may total —
     *                                    the tip/fuel tolerance, zero when the programme allows none
     */
    public function __construct(
        public bool $holdSurvivesPartialCapture,
        public Money $overcaptureAllowance,
    ) {
        if ($overcaptureAllowance->isNegative()) {
            throw new InvalidArgumentException('An overcapture allowance cannot be negative.');
        }
    }

    /**
     * One capture, no tolerance: the conservative shape most card programmes impose. Takes
     * the authorized amount so the allowance is denominated in the hold's own currency.
     */
    public static function singleCapture(Money $authorizedAmount): self
    {
        return new self(false, Money::zero($authorizedAmount->getCurrency()));
    }

    /** Multiple draws on one hold, no overcapture tolerance. */
    public static function survivingPartialCapture(Money $authorizedAmount): self
    {
        return new self(true, Money::zero($authorizedAmount->getCurrency()));
    }

    /**
     * The most captures may cumulatively total. Currency agreement is the authorizing
     * policy's job ({@see \JoelButcher\Billing\Core\Payments\PaymentPolicy::assertCanAuthorize()}),
     * which refuses a mismatch as a `DomainException` before this is ever reached.
     */
    public function ceilingFor(Money $authorizedAmount): Money
    {
        return $authorizedAmount->plus($this->overcaptureAllowance);
    }
}
