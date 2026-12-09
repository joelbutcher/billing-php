<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionPhase;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The collection state's own contract, as a {@see \JoelButcher\Billing\Contracts\Process\ProcessStateStore}
 * hands it back to either collection saga. The sagas' tests exercise it through their flows; these
 * pin the edges a flow never reaches by itself — a state rebuilt from storage, and a payment
 * captured in more than one part.
 */
#[CoversClass(PaymentCollectionState::class)]
final class PaymentCollectionStateTest extends TestCase
{
    private static function initiated(): PaymentCollectionState
    {
        return PaymentCollectionState::fresh()->initiated(
            PaymentId::fromString('pay-1'),
            OrderId::fromString('order-1'),
            Money::of('100.00', 'GBP'),
        );
    }

    #[Test]
    public function a_state_that_knows_its_payment_but_not_the_order_it_funds_has_not_started(): void
    {
        // Nothing acts before the payment is known AND it is known what it funds: a collection
        // with no order has no obligation to allocate against, so a saga treating it as started
        // would commit money it can never place.
        $orderless = new PaymentCollectionState(
            PaymentCollectionPhase::Collecting,
            Some(PaymentId::fromString('pay-1')),
            None(),
            Some(Money::of('100.00', 'GBP')),
            None(),
            None(),
            None(),
            None(),
            None(),
            [],
        );

        self::assertFalse($orderless->isStarted());
        self::assertTrue(self::initiated()->isStarted());
    }

    #[Test]
    public function every_capture_folded_in_is_remembered_not_only_the_latest(): void
    {
        // An authorization captured in two parts, then the FIRST capture's webhook resent. The
        // gateway event id is the only redelivery key there is, so forgetting it would offer that
        // money to the obligation a second time.
        $allocation = AllocationId::fromString('alloc-order-1');
        $state = self::initiated();

        self::assertFalse($state->isFullyCollected(), 'nothing has come in yet');

        $state = $state->collecting('gw-capture-1', $allocation, Money::of('60.00', 'GBP'))->collecting(
            'gw-capture-2',
            $allocation,
            Money::of('40.00', 'GBP'),
        );

        self::assertTrue($state->hasCollected('gw-capture-1'));
        self::assertTrue($state->hasCollected('gw-capture-2'));
        self::assertFalse($state->hasCollectedNothing());
        self::assertTrue($state->isFullyCollected());
    }
}
