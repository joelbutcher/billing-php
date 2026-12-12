<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Process\DeadlineFired;
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;
use JoelButcher\Billing\Core\Process\PaymentCollectionRouting;
use JoelButcher\Billing\Tests\Unit\Process\Fixtures\Delivery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The routing all four payment sagas share. Each saga's own tests route the handful of payloads
 * it subscribes to; this pins the whole table once, so a payment fact dropped from it — which
 * would leave every saga following that payment deaf to it — cannot hide behind a saga that
 * happens not to subscribe.
 */
#[CoversClass(PaymentCollectionRouting::class)]
final class PaymentCollectionRoutingTest extends TestCase
{
    private const string PAYMENT = 'pay-1';

    private static function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function paymentFacts(): iterable
    {
        $amount = Money::of('100.00', 'GBP');
        $at = Instant::of(Delivery::DEFAULT_RECORDED_AT);

        yield 'initiated' => [
            new PaymentInitiated(
                MethodFamily::AuthCapture,
                $amount,
                Provider::fromString('stripe'),
                Some(OrderId::fromString('order-1')),
                None(),
            ),
        ];
        yield 'authorized' => [
            new PaymentAuthorized($amount, AuthorizationTerms::survivingPartialCapture($amount), self::reference()),
        ];
        yield 'submitted' => [new PaymentSubmitted(self::reference())];
        yield 'confirmed' => [new PaymentConfirmed($amount, self::reference(), 'gw-confirmed-1', $at)];
        yield 'captured' => [new PaymentCaptured($amount, self::reference(), 'gw-captured-1', $at)];
        yield 'voided' => [new PaymentVoided(self::reference())];
        yield 'authorization expired' => [new PaymentAuthorizationExpired($at)];
        yield 'failed' => [
            new PaymentFailed(
                new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined.', false, None()),
                'gw-failed-1',
            ),
        ];
        yield 'disputed' => [new PaymentDisputed($amount, self::reference(), 'gw-disputed-1', $at)];
        yield 'dispute resolved' => [new PaymentDisputeResolved(DisputeOutcome::Won, 'gw-resolved-1')];
    }

    #[Test]
    #[DataProvider('paymentFacts')]
    public function a_payment_fact_addresses_exactly_the_payment_it_was_recorded_on(object $payload): void
    {
        $route = PaymentCollectionRouting::route(new Message($payload, [
            Header::AGGREGATE_ROOT_ID => PaymentId::fromString(self::PAYMENT),
        ]));

        self::assertSame(ProcessRouteKind::Scoped, $route->kind);
        self::assertSame([self::PAYMENT], $route->scopes);
    }

    #[Test]
    #[DataProvider('paymentFacts')]
    public function a_payment_fact_recorded_on_another_kind_of_stream_reaches_nothing(object $payload): void
    {
        // A wiring fault, and it must stay one: broadcasting it would put one payment's fact in
        // front of every payment in the workflow.
        $route = PaymentCollectionRouting::route(new Message($payload, [
            Header::AGGREGATE_ROOT_ID => OrderId::fromString('order-1'),
        ]));

        self::assertSame(ProcessRouteKind::None, $route->kind);
    }

    /**
     * @return iterable<non-empty-string, array{object}>
     */
    public static function factsThatNameNoPayment(): iterable
    {
        $source = FundingSourceRef::capturedPayment(self::PAYMENT);
        $obligation = ObligationRef::forOrder(OrderId::fromString('order-1'));

        yield 'order cancelled' => [new OrderCancelled()];
        yield 'allocation recorded' => [new AllocationRecorded($source, Money::of('100.00', 'GBP'), $obligation)];
        yield 'allocation overpayment detected' => [
            new AllocationOverpaymentDetected($source, Money::of('8.00', 'GBP')),
        ];
        yield 'allocation reversed' => [new AllocationReversed($source, Money::of('100.00', 'GBP'), $obligation)];
        yield 'deadline fired' => [
            new DeadlineFired(DeadlineId::fromString('deadline-1'), Instant::of(Delivery::DEFAULT_RECORDED_AT)),
        ];
    }

    #[Test]
    #[DataProvider('factsThatNameNoPayment')]
    public function a_fact_that_names_no_payment_reaches_every_instance_in_the_workflow(object $payload): void
    {
        // No projection is consulted to find the instance it is for; each one checks for itself.
        $route = PaymentCollectionRouting::route(new Message($payload, [
            Header::AGGREGATE_ROOT_ID => AllocationId::fromString('alloc-order-1'),
        ]));

        self::assertSame(ProcessRouteKind::Workflow, $route->kind);
    }

    #[Test]
    public function an_unrelated_payload_routes_nowhere(): void
    {
        self::assertSame(ProcessRouteKind::None, PaymentCollectionRouting::route(new Message(new stdClass()))->kind);
    }

    #[Test]
    public function a_saga_that_routes_its_own_payment_facts_can_still_address_one_to_its_payment(): void
    {
        // The refund saga routes its own refund facts and borrows only this half — so it is part of
        // the shared contract, not a detail of route().
        $route = PaymentCollectionRouting::toPayment(new Message(new stdClass(), [
            Header::AGGREGATE_ROOT_ID => PaymentId::fromString(self::PAYMENT),
        ]));

        self::assertSame([self::PAYMENT], $route->scopes);
    }

    #[Test]
    public function a_delivery_with_no_scope_is_addressed_to_no_payment(): void
    {
        // The scope is the half of the identity check the envelope cannot supply. Without it the
        // stream proves nothing about which instance the message is for.
        $input = Delivery::of('auth_capture', new stdClass(), 'evt-1', PaymentId::fromString(self::PAYMENT));

        self::assertNull(PaymentCollectionRouting::addressedPayment($input));
    }

    #[Test]
    public function a_delivery_is_addressed_to_its_payment_only_when_stream_and_scope_agree(): void
    {
        $payment = PaymentId::fromString(self::PAYMENT);

        self::assertTrue(
            PaymentCollectionRouting::addressedPayment(Delivery::of(
                'auth_capture',
                new stdClass(),
                'evt-1',
                $payment,
                self::PAYMENT,
            ))?->equals($payment) ?? false,
        );
        self::assertNull(PaymentCollectionRouting::addressedPayment(Delivery::of(
            'auth_capture',
            new stdClass(),
            'evt-1',
            PaymentId::fromString('pay-2'),
            self::PAYMENT,
        )));
        self::assertNull(PaymentCollectionRouting::addressedPayment(Delivery::of(
            'auth_capture',
            new stdClass(),
            'evt-1',
            OrderId::fromString(self::PAYMENT),
            self::PAYMENT,
        )));
    }
}
