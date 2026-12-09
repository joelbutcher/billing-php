<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Process\CapturedPaymentSource;
use JoelButcher\Billing\Core\Process\PaymentCollectionAccounting;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The money half both collection sagas share. Their own tests fold the facts each subscribes to;
 * these pin the edges of {@see PaymentCollectionAccounting::fold()} that neither flow reaches on
 * its own — because the sagas hand it every payload they did not handle themselves.
 */
#[CoversClass(PaymentCollectionAccounting::class)]
final class PaymentCollectionAccountingTest extends TestCase
{
    private const string PAYMENT = 'pay-1';

    private const string ORDER = 'order-1';

    private static function initiated(): PaymentCollectionState
    {
        return PaymentCollectionState::fresh()->initiated(
            PaymentId::fromString(self::PAYMENT),
            OrderId::fromString(self::ORDER),
            Money::of('100.00', 'GBP'),
        );
    }

    private static function onAllocation(object $payload): ProcessInput
    {
        return Delivery::of(
            'auth_capture',
            $payload,
            'evt-allocation',
            AllocationId::fromString('alloc-' . self::ORDER),
            self::PAYMENT,
        );
    }

    #[Test]
    public function a_reversal_of_this_payments_own_allocation_is_no_acknowledgement_of_the_collection(): void
    {
        // Same stream, same source, same obligation, same amount as the allocation the collection is
        // waiting on — but money coming OUT. Folding it as an answer would settle the collection on a
        // refund or a chargeback of the very money it is waiting to see land.
        $state = self::initiated()
            ->collecting('gw-capture-1', AllocationId::fromString('alloc-' . self::ORDER), Money::of('100.00', 'GBP'));

        $reversed = new AllocationReversed(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of('100.00', 'GBP'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
        );

        $folded = PaymentCollectionAccounting::fold($state, self::onAllocation($reversed), $reversed);

        self::assertSame($state, $folded);
        self::assertFalse($folded->isAccounted());
    }

    #[Test]
    public function an_allocation_fact_reaching_a_collection_that_has_commanded_no_stream_changes_nothing(): void
    {
        // Allocation facts broadcast to every payment in the workflow, including one that has not
        // collected anything — and so has no stream whose facts could be its own.
        $state = self::initiated();
        $recorded = new AllocationRecorded(
            CapturedPaymentSource::of(PaymentId::fromString(self::PAYMENT)),
            Money::of('100.00', 'GBP'),
            ObligationRef::forOrder(OrderId::fromString(self::ORDER)),
        );

        self::assertSame($state, PaymentCollectionAccounting::fold($state, self::onAllocation($recorded), $recorded));
    }
}
