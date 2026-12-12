<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversNothing]
final class LenderAdvanceEventSerializationTest extends TestCase
{
    private static function ref(string $type): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), $type, "{$type}_1");
    }

    private static function at(): Instant
    {
        return Instant::of(1_750_000_000);
    }

    /**
     * @return Vector<OrderId>
     */
    private static function orders(): Vector
    {
        return new Vector([OrderId::fromString('order-1')]);
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function lenderAdvanceEvents(): iterable
    {
        $amount = Money::of('90.00', 'GBP');

        yield 'funded' => [
            new LenderAdvanceFunded(
                Provider::fromString('acme_lender'),
                self::orders(),
                Money::of('900.00', 'GBP'),
                self::ref('advance'),
                TransactionId::fromString('txn-adv'),
                self::at(),
            ),
            'billing.lender_advance.funded',
        ];
        yield 'commission recorded' => [
            new LenderAdvanceCommissionRecorded(
                TransactionId::fromString('txn-com'),
                $amount,
                self::ref('commission'),
                self::at(),
            ),
            'billing.lender_advance.commission_recorded',
        ];
        yield 'commission clawback recorded' => [
            new LenderAdvanceCommissionClawbackRecorded(
                TransactionId::fromString('txn-ccb'),
                $amount,
                self::ref('clawback'),
                self::at(),
            ),
            'billing.lender_advance.commission_clawback_recorded',
        ];
        yield 'clawback recorded' => [
            new LenderAdvanceClawbackRecorded(
                TransactionId::fromString('txn-clw'),
                $amount,
                self::ref('clawback'),
                self::orders(),
                self::at(),
            ),
            'billing.lender_advance.clawback_recorded',
        ];
        yield 'refunded to lender' => [
            new LenderAdvanceRefundedToLender(
                TransactionId::fromString('txn-rtl'),
                $amount,
                [new TaxTotal('LEVY', Money::of('9.23', 'GBP'))],
                self::ref('refund'),
                self::orders(),
                self::at(),
            ),
            'billing.lender_advance.refunded_to_lender',
        ];
        yield 'ended early' => [
            new LenderAdvanceEndedEarly(
                TransactionId::fromString('txn-end-rtl'),
                TransactionId::fromString('txn-end-clw'),
                Money::of('500.00', 'GBP'),
                Money::of('300.00', 'GBP'),
                [new TaxTotal('VAT', Money::of('50.00', 'GBP'))],
                self::ref('early_ending'),
                EndingReason::fromString('written_off_by_lender'),
                self::orders(),
                self::at(),
            ),
            'billing.lender_advance.ended_early',
        ];
    }

    #[Test]
    #[DataProvider('lenderAdvanceEvents')]
    public function lenderAdvanceEventsSerializeUnderTheirStableNamesAndRoundTrip(
        object $event,
        string $expectedName,
    ): void {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            $expectedName,
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the published-language name, not the class name.',
        );

        self::assertEquals($event, $serializer->unserializePayload($serialized)->payload());
    }
}
