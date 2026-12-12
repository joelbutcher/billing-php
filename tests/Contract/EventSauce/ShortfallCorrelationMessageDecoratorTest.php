<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;
use RuntimeException;
use stdClass;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

// Infra classes sit outside the Contracts/Core coverage + mutation scope, so
// this contract test targets no coverage class; it pins runtime behavior only.
#[CoversNothing]
final class ShortfallCorrelationMessageDecoratorTest extends TestCase
{
    #[Test]
    public function aSettlementRecordedInsideACreditIsStampedWithItsOrdersCorrelation(): void
    {
        $decorated = self::decorator()
            ->decorate(self::inTopUp(
                new BalanceAppliedToOrder(
                    OrderId::fromString('order-1'),
                    Money::of('4.00', 'GBP'),
                    'shortfall:order-1:1',
                    true,
                ),
            ));

        self::assertSame('checkout-order-1', $decorated->header(MessageHeaders::CORRELATION_ID));
    }

    #[Test]
    public function theClaimAndItsReleaseAreStampedWithTheOrdersCorrelation(): void
    {
        $recorded = self::decorator()
            ->decorate(self::inTopUp(
                new BalanceShortfallRecorded(OrderId::fromString('order-1'), Money::of('4.00', 'GBP'), 1),
            ));
        $released = self::decorator()
            ->decorate(self::inTopUp(
                new BalanceShortfallReleased(
                    OrderId::fromString('order-1'),
                    Money::of('4.00', 'GBP'),
                    Money::zero('GBP'),
                    ShortfallReleaseReason::OrderFinal,
                ),
            ));
        $writtenOff = self::decorator()
            ->decorate(self::inTopUp(
                new BalanceShortfallWrittenOff(
                    OrderId::fromString('order-1'),
                    Money::of('4.00', 'GBP'),
                    Money::zero('GBP'),
                    'wo-1',
                ),
            ));

        self::assertSame('checkout-order-1', $recorded->header(MessageHeaders::CORRELATION_ID));
        self::assertSame('checkout-order-1', $released->header(MessageHeaders::CORRELATION_ID));
        self::assertSame('checkout-order-1', $writtenOff->header(MessageHeaders::CORRELATION_ID));
    }

    #[Test]
    public function aFactForAnOrderTheLookupDoesNotKnowKeepsItsCorrelation(): void
    {
        $message = self::inTopUp(
            new BalanceAppliedToOrder(
                OrderId::fromString('order-unknown'),
                Money::of('4.00', 'GBP'),
                'shortfall:order-unknown:1',
                true,
            ),
        );

        $decorated = self::decorator()->decorate($message);

        self::assertSame($message, $decorated);
        self::assertSame('top-up-1', $decorated->header(MessageHeaders::CORRELATION_ID));
    }

    #[Test]
    public function aLookupThatThrowsLeavesTheFactsCorrelationAndTheCreditIsStillStored(): void
    {
        $messages = new InMemoryMessageRepository();
        $balances = new EventSourcedAggregateRootRepository(
            CustomerBalance::class,
            $messages,
            decorator: new MessageDecoratorChain(
                new class implements MessageDecorator {
                    public function decorate(Message $message): Message
                    {
                        return $message->withHeader(MessageHeaders::CORRELATION_ID, 'top-up-1');
                    }
                },
                new ShortfallCorrelationMessageDecorator(new class implements OrderCorrelations {
                    /**
                     * @return Option<CorrelationId>
                     */
                    public function correlationOf(OrderId $order): Option
                    {
                        throw new RuntimeException('the order lookup is down');
                    }
                }),
            ),
        );

        $balance = CustomerBalance::open(CustomerBalanceId::fromString('bal-1'));
        $balance->settleShortfallsFromCredit();
        $balance->recordShortfall(OrderId::fromString('order-1'), Money::of('4.00', 'GBP'));
        $balance->credit(Money::of('10.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
        $balances->persist($balance);

        $stored = Vec\values($messages->retrieveAll(CustomerBalanceId::fromString('bal-1')));
        $payloads = Vec\map($stored, static fn(Message $message): object => $message->payload());

        self::assertCount(4, $stored);
        self::assertInstanceOf(BalanceCredited::class, $payloads[2]);
        self::assertInstanceOf(BalanceAppliedToOrder::class, $payloads[3]);
        self::assertTrue($payloads[3]->settlesShortfall);

        foreach ($stored as $message) {
            self::assertSame('top-up-1', $message->header(MessageHeaders::CORRELATION_ID));
        }
    }

    #[Test]
    public function anApplicationSomeoneAskedForKeepsItsOwnCorrelation(): void
    {
        $decorated = self::decorator()
            ->decorate(self::inTopUp(
                new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('4.00', 'GBP')),
            ));

        self::assertSame('top-up-1', $decorated->header(MessageHeaders::CORRELATION_ID));
    }

    #[Test]
    public function anyOtherMessageIsLeftAsItWas(): void
    {
        $message = self::inTopUp(new stdClass());

        self::assertSame($message, self::decorator()->decorate($message));
    }

    private static function inTopUp(object $payload): Message
    {
        return new Message($payload, [MessageHeaders::CORRELATION_ID => 'top-up-1']);
    }

    private static function decorator(): ShortfallCorrelationMessageDecorator
    {
        return new ShortfallCorrelationMessageDecorator(new class implements OrderCorrelations {
            /**
             * @return Option<CorrelationId>
             */
            public function correlationOf(OrderId $order): Option
            {
                return $order->value === 'order-unknown'
                    ? None()
                    : Some(CorrelationId::fromString("checkout-{$order->value}"));
            }
        });
    }
}
