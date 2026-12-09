<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * The applications to orders a balance has already made under an identity: which order
 * each went to, and what it was first applied for.
 *
 * Messages arrive at least once, so a balance asks this before it applies. An identity
 * it has already applied to the same order is a redelivery: it records nothing and
 * answers with the amount first applied, rather than spending the balance twice or
 * refusing and wedging the consumer. The same identity for another order is never a
 * redelivery, so it throws. An application that names no identity is never recognised,
 * so two of them are two applications.
 */
final class BalanceApplications
{
    /**
     * @param array<non-empty-string, array{order: OrderId, amount: Money}> $applied identity => what it first applied
     */
    private function __construct(
        private array $applied,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * What the application named `$application` was first applied for, or `null` when
     * nothing has been applied under it or it names nothing.
     *
     * @param non-empty-string|null $application
     *
     * @throws DomainException when the identity was already applied to another order
     */
    public function firstApplied(?string $application, OrderId $order): ?Money
    {
        $first = $application === null ? null : $this->applied[$application] ?? null;

        if ($first !== null && !$first['order']->equals($order)) {
            throw new DomainException(
                "The application \"{$application}\" was already made to order {$first['order']->value}; "
                . "it cannot be made to order {$order->value}.",
            );
        }

        return $first['amount'] ?? null;
    }

    /**
     * Record an application to `$order` under `$application`. The first application
     * recorded under an identity is the one kept, and an application that names nothing
     * changes nothing.
     *
     * This updates the record in place rather than returning a copy, so replaying a
     * balance's applications costs one write each, however many it has made.
     *
     * @param non-empty-string|null $application
     */
    public function record(?string $application, OrderId $order, Money $amount): void
    {
        if ($application !== null) {
            $this->applied[$application] ??= ['order' => $order, 'amount' => $amount];
        }
    }
}
