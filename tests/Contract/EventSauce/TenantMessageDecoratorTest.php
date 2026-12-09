<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecoratorChain;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Infra\Shared\TenantMessageDecorator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

// Infra classes sit outside the Contracts/Core coverage + mutation scope, so
// this contract test targets no coverage class; it pins runtime behavior only.
#[CoversNothing]
final class TenantMessageDecoratorTest extends TestCase
{
    #[Test]
    public function itAttachesTheTenantHeaderAsAPlainString(): void
    {
        $decorated = $this->decorator('tenant-a')->decorate(new Message(new stdClass()));

        self::assertSame(
            'tenant-a',
            $decorated->header(MessageHeaders::TENANT_ID),
            'The decorator must attach the tenant wire value to unscoped messages.',
        );
    }

    #[Test]
    public function itLeavesAMessageAlreadyScopedToTheSameTenantUntouched(): void
    {
        $scoped = new Message(new stdClass())->withHeader(MessageHeaders::TENANT_ID, 'tenant-a');

        $decorated = $this->decorator('tenant-a')->decorate($scoped);

        self::assertSame(
            'tenant-a',
            $decorated->header(MessageHeaders::TENANT_ID),
            'A message already carrying the same tenant must pass through unchanged.',
        );
    }

    #[Test]
    public function itRejectsAMessageScopedToAnotherTenant(): void
    {
        $foreign = new Message(new stdClass())->withHeader(MessageHeaders::TENANT_ID, 'tenant-b');

        $this->expectException(LogicException::class);

        $this->decorator('tenant-a')->decorate($foreign);
    }

    #[Test]
    public function everyPersistedMessageOfAStreamCarriesTheTenantHeader(): void
    {
        $id = CheckoutId::fromString('checkout-tenanted');
        $messages = new InMemoryMessageRepository();

        /** @var EventSourcedAggregateRootRepository<Checkout> $repository */
        $repository = new EventSourcedAggregateRootRepository(
            Checkout::class,
            $messages,
            decorator: new MessageDecoratorChain(new DefaultHeadersDecorator(), $this->decorator('single-tenant')),
        );

        $checkout = Checkout::begin($id);
        $checkout->capture(Money::of('42.00', 'GBP'), Instant::of(1_750_000_000));
        $checkout->capture(Money::of('8.00', 'GBP'), Instant::of(1_750_000_100));
        $repository->persist($checkout);

        $headers = [];
        foreach ($messages->retrieveAll($id) as $message) {
            $headers[] = $message->header(MessageHeaders::TENANT_ID);
        }

        self::assertSame(
            ['single-tenant', 'single-tenant'],
            $headers,
            'Every message in the persisted stream must carry the same tenant header.',
        );
    }

    private function decorator(string $tenant): TenantMessageDecorator
    {
        return new TenantMessageDecorator(
            $tenant === 'single-tenant' ? TenantId::single() : TenantId::fromString($tenant),
        );
    }
}
