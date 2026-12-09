<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Why money arrived on account: a {@see CreditSource}, and, when that source is a
 * refund, the {@see RefundId} it came from.
 *
 * The refund link is what keeps a balance refund inside its limit. A refund onto
 * stored credit is bounded by the original charge's cumulative-refund cap, which
 * lives on the Refund aggregate, and a credit that names no refund has passed no
 * cap. So {@see self::of()} refuses the `refund_to_balance` source and
 * {@see self::refundToBalance()} is the only way to build it. The converse holds
 * too: no other source can name a refund, so a goodwill credit cannot pose as one.
 *
 * This class can require a refund to be named, but not that it exists.
 * `RefundId::fromString()` accepts any non-empty string, and an aggregate cannot
 * read another aggregate's stream, so nothing here checks the name against a real
 * refund on the balance route that covers this amount. The core does not drive a
 * balance refund's settlement either: your handler issues this credit and then
 * calls `succeed()` on the refund. Issue the credit only from a `billing.refund.requested`
 * you have actually received, with the amount and {@see RefundId} read off it, and
 * reconcile `refund_to_balance` credits against their refunds in your own
 * projection. {@see \JoelButcher\Billing\Core\Process\RefundProcess} arms a
 * deadline on the balance route that raises the alarm if a refund is never
 * settled, but that is a safety net, not a check on the amount.
 */
final readonly class CreditOrigin
{
    /**
     * @param Option<RefundId> $refund the refund this credit settles, on that source only
     * @param Option<PaymentId> $payment the top-up payment a prepayment came from, when you named it
     * @param Option<ExternalRef> $charge the gateway charge that captured a top-up, when you named it
     * @param Option<non-empty-string> $capture the gateway event id that captured that payment, when you named it
     */
    private function __construct(
        public CreditSource $source,
        public Option $refund,
        public Option $payment,
        public Option $charge,
        public Option $capture,
    ) {}

    /**
     * A credit that stands on its own: an overpayment, goodwill, a credit note or a
     * prepayment.
     *
     * Passing {@see CreditSource::RefundToBalance} throws rather than returning a
     * {@see BalanceRejection}: a caller reaching for it has no refund to name, and no
     * runtime input can turn that into a valid credit. Use
     * {@see self::refundToBalance()}.
     */
    public static function of(CreditSource $source): self
    {
        if ($source === CreditSource::RefundToBalance) {
            throw new InvalidArgumentException(
                'A refund-to-balance credit must name the refund it settles; use refundToBalance().',
            );
        }

        return new self($source, None(), None(), None(), None());
    }

    public static function refundToBalance(RefundId $refund): self
    {
        return new self(CreditSource::RefundToBalance, Some($refund), None(), None(), None());
    }

    /**
     * A prepayment that names the top-up payment it came from and, for a card top-up,
     * the gateway charge that captured it.
     *
     * Credit a top-up this way rather than with `of(CreditSource::Prepayment)`. The
     * named payment is what lets {@see \JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess}
     * find the balance to recover from when that payment is charged back; a prepayment
     * that names no payment cannot be recovered automatically.
     * The saga follows internal credits only: a prepayment pushed to a provider-held balance
     * records the payment, but recovering that credit is the provider's to do.
     *
     * The named charge is what makes the credit withdrawable. A balance pays money back
     * only by refunding a charge that topped it up, and only up to what that charge
     * funded, so an internal prepayment that names no charge can never be withdrawn.
     * Pass the same reference you will later give
     * {@see CustomerBalanceAggregateRoot::requestWithdrawal()}: the provider's own
     * reference for the capture.
     *
     * Name the capture too: the provider's id for the `billing.payment.captured` event that brought
     * the money in. A balance credits each capture once, so a redelivered webhook records
     * nothing instead of crediting the customer twice. A prepayment that names no capture
     * is never recognised as a redelivery, and each one is credited.
     *
     * @param string|null $capture the gateway event id of the capture, never empty
     *
     * @throws InvalidArgumentException when the capture is an empty string
     */
    public static function prepaymentFor(PaymentId $payment, ?ExternalRef $charge = null, ?string $capture = null): self
    {
        if ($capture === '') {
            throw new InvalidArgumentException('A capture must be named by a non-empty gateway event id.');
        }

        return new self(
            CreditSource::Prepayment,
            None(),
            Some($payment),
            Option::from($charge),
            Option::from($capture),
        );
    }
}
