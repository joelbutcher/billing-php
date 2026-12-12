<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use Psl\Iter;

/**
 * The credits a balance has already received that name something durable enough to
 * recognise again: a refund credit by its refund, and a top-up by its payment and the
 * gateway event that captured it.
 *
 * Messages arrive at least once, so a balance asks this before it credits. A credit it
 * has already received is a redelivery and records nothing, rather than crediting twice
 * or refusing and wedging the consumer. A credit that names neither, such as goodwill or
 * a prepayment credited without its capture, is never recognised: two of them are two
 * credits.
 */
final class CreditsReceived
{
    /**
     * @param array<non-empty-string, non-empty-string> $refunds refund id => itself
     * @param array<non-empty-string, array<non-empty-string, non-empty-string>> $captures payment id => capture => itself
     */
    private function __construct(
        private array $refunds,
        private array $captures,
    ) {}

    public static function none(): self
    {
        return new self([], []);
    }

    public function contains(CreditOrigin $origin): bool
    {
        if ($origin->refund->isSomeAnd(fn(RefundId $refund): bool => Iter\contains_key(
            $this->refunds,
            $refund->value,
        ))) {
            return true;
        }

        return $origin->payment->isSomeAnd(fn(
            PaymentId $payment,
        ): bool => $origin->capture->isSomeAnd(fn(string $capture): bool => Iter\contains_key(
            $this->captures[$payment->value] ?? [],
            $capture,
        )));
    }

    /**
     * Record `$origin` as received. A credit that names nothing durable changes nothing.
     *
     * This updates the record in place rather than returning a copy, so replaying a
     * balance's credits costs one write each, however many it has received.
     */
    public function record(CreditOrigin $origin): void
    {
        $origin->refund->inspect(function (RefundId $refund): void {
            $this->refunds[$refund->value] = $refund->value;
        });

        $origin->payment->inspect(function (PaymentId $payment) use ($origin): void {
            $origin->capture->inspect(function (string $capture) use ($payment): void {
                $this->captures[$payment->value][$capture] = $capture;
            });
        });
    }
}
