<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Tests\Contract\EventSauce\Checkout;
use JoelButcher\Billing\Tests\Contract\EventSauce\CheckoutId;

final class FeatureContext implements Context
{
    private ?CheckoutId $id = null;

    /** @var EventSourcedAggregateRootRepository<Checkout>|null */
    private ?EventSourcedAggregateRootRepository $repository = null;

    private ?Checkout $checkout = null;

    #[Given('a checkout aggregate with id :id')]
    public function aCheckoutAggregate(string $id): void
    {
        $this->id = CheckoutId::fromString($id);
        $this->repository = new EventSourcedAggregateRootRepository(Checkout::class, new InMemoryMessageRepository());
        $this->checkout = Checkout::begin($this->id);
    }

    #[When('I capture :amount GBP at epoch second :second')]
    public function iCapture(string $amount, string $second): void
    {
        $checkout = $this->checkout ?? throw new RuntimeException('The scenario has no checkout.');
        $repository = $this->repository ?? throw new RuntimeException('The scenario has no repository.');

        $checkout->capture(Money::of($amount, 'GBP'), Instant::of((int) $second));
        $repository->persist($checkout);
    }

    #[Then('the reconstituted checkout has captured :amount GBP')]
    public function theReconstitutedCheckoutHasCaptured(string $amount): void
    {
        $id = $this->id ?? throw new RuntimeException('The scenario has no checkout id.');
        $repository = $this->repository ?? throw new RuntimeException('The scenario has no repository.');

        $captured = $repository->retrieve($id)->captured();

        if ($captured === null || !$captured->isEqualTo(Money::of($amount, 'GBP'))) {
            throw new RuntimeException(
                "Expected GBP {$amount} captured, got " . ($captured?->__toString() ?? 'nothing') . '.',
            );
        }
    }
}
