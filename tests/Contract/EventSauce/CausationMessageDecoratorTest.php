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
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Infra\Shared\CausationMessageDecorator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

// Infra classes sit outside the Contracts/Core coverage + mutation scope, so
// this contract test targets no coverage class; it pins runtime behavior only.
#[CoversNothing]
final class CausationMessageDecoratorTest extends TestCase
{
    #[Test]
    public function itStampsTheCurrentCauseOntoAnUncausedMessage(): void
    {
        $context = new CausationContext();
        $decorator = new CausationMessageDecorator($context);

        $decorated = $context->within('reversal#ch-1', static fn(): Message => $decorator->decorate(new Message(
            new stdClass(),
        )));

        self::assertSame('reversal#ch-1', $decorated->header(MessageHeaders::CAUSATION_ID));
    }

    #[Test]
    public function itLeavesAMessageUntouchedOutsideAnyCause(): void
    {
        $decorated = new CausationMessageDecorator(new CausationContext())->decorate(new Message(new stdClass()));

        self::assertNull(
            $decorated->header(MessageHeaders::CAUSATION_ID),
            'A message recorded outside any cause carries no causation — most facts are caused by nothing.',
        );
    }

    #[Test]
    public function itNeverOverridesACausationAMessageAlreadyCarries(): void
    {
        $context = new CausationContext();
        $decorator = new CausationMessageDecorator($context);
        $already = new Message(new stdClass())->withHeader(MessageHeaders::CAUSATION_ID, 'original-cause');

        $decorated = $context->within('a-different-cause', static fn(): Message => $decorator->decorate($already));

        self::assertSame(
            'original-cause',
            $decorated->header(MessageHeaders::CAUSATION_ID),
            'The header is added exactly once, by whoever first has a cause.',
        );
    }

    #[Test]
    public function withinReturnsTheResultAndRestoresThePreviousCauseAfterwards(): void
    {
        $context = new CausationContext();

        $result = $context->within('outer', static fn(): string => 'work-result');

        self::assertSame('work-result', $result);
        self::assertTrue($context->current()->isNone(), 'The cause is cleared once the work completes.');
    }

    #[Test]
    public function withinRestoresThePreviousCauseEvenWhenTheWorkThrows(): void
    {
        $context = new CausationContext();

        try {
            $context->within('doomed', static function (): void {
                throw new RuntimeException('the command handler blew up');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('the command handler blew up', $exception->getMessage());
        }

        self::assertTrue($context->current()->isNone(), 'A thrown handler must not leak its cause.');
    }

    #[Test]
    public function nestedCausesRestoreToTheEnclosingOneNotToNothing(): void
    {
        $context = new CausationContext();
        $decorator = new CausationMessageDecorator($context);

        $outerAfterInner = $context->within('outer', static function () use ($context, $decorator): mixed {
            $context->within('inner', static fn(): null => null);

            // Back in the outer cause: a message stamped here must carry "outer".
            return $decorator->decorate(new Message(new stdClass()))->header(MessageHeaders::CAUSATION_ID);
        });

        self::assertSame('outer', $outerAfterInner);
        self::assertTrue($context->current()->isNone());
    }

    #[Test]
    public function everyMessageRecordedWithinACauseCarriesItThroughTheRepositoryChain(): void
    {
        $id = CheckoutId::fromString('checkout-caused');
        $messages = new InMemoryMessageRepository();
        $context = new CausationContext();

        /** @var EventSourcedAggregateRootRepository<Checkout> $repository */
        $repository = new EventSourcedAggregateRootRepository(
            Checkout::class,
            $messages,
            decorator: new MessageDecoratorChain(
                new DefaultHeadersDecorator(),
                new CausationMessageDecorator($context),
            ),
        );

        $checkout = Checkout::begin($id);
        $checkout->capture(Money::of('42.00', 'GBP'), Instant::of(1_750_000_000));
        $checkout->capture(Money::of('8.00', 'GBP'), Instant::of(1_750_000_100));

        $context->within('advance#adv-1', static function () use ($repository, $checkout): void {
            $repository->persist($checkout);
        });

        $causations = [];

        foreach ($messages->retrieveAll($id) as $message) {
            $causations[] = $message->header(MessageHeaders::CAUSATION_ID);
        }

        self::assertSame(
            ['advance#adv-1', 'advance#adv-1'],
            $causations,
            'Every message persisted while within a cause carries that cause.',
        );
    }
}
