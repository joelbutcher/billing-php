<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Brick\DateTime\LocalDateTime;
use Brick\DateTime\TimeZone;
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

    #[Given('a new checkout :id')]
    public function aCheckoutAggregate(string $id): void
    {
        $this->id = CheckoutId::fromString($id);
        $this->repository = new EventSourcedAggregateRootRepository(Checkout::class, new InMemoryMessageRepository());
        $this->checkout = Checkout::begin($this->id);
    }

    #[When('the checkout captures :amount GBP on :date at :time UTC')]
    public function theCheckoutCaptures(string $amount, string $date, string $time): void
    {
        $checkout = $this->checkout ?? throw new RuntimeException('The scenario has no checkout.');

        $checkout->capture(
            Money::of($amount, 'GBP'),
            LocalDateTime::parse("{$date}T{$time}")->atTimeZone(TimeZone::utc())->getInstant(),
        );
    }

    #[When('the checkout is saved')]
    public function theCheckoutIsSaved(): void
    {
        $checkout = $this->checkout ?? throw new RuntimeException('The scenario has no checkout.');
        $repository = $this->repository ?? throw new RuntimeException('The scenario has no repository.');

        $repository->persist($checkout);
    }

    /**
     * Loads the checkout fresh from its stored events, so the check proves the
     * capture survived the save and the rebuild.
     */
    #[Then('loading the checkout again shows :amount GBP captured')]
    public function loadingTheCheckoutAgainShows(string $amount): void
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
