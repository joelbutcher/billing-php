<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type;

/**
 * Pins the stored bytes of the two agency placement events. Both shapes are
 * permanent: a later key may be added with a default, but none here may change.
 */
#[CoversClass(AgencyPlacementBooked::class)]
#[CoversClass(AgencyPlacementReversed::class)]
#[CoversClass(LedgerPayload::class)]
final class AgencyPlacementEventsTest extends TestCase
{
    #[Test]
    public function aBookedPlacementStoresEachComponentAndRoundTrips(): void
    {
        $event = new AgencyPlacementBooked(
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::of('0.10', 'GBP'),
                Money::of('1.70', 'GBP'),
                [new TaxTotal('TAX', Money::of('0.90', 'GBP'))],
            ),
            Instant::of(1_750_000_000, 5),
        );
        $bytes = [
            'principal' => 'acme',
            'owed_onward' => ['amount' => '6.60', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.10', 'currency' => 'GBP'],
            'commission' => ['amount' => '1.70', 'currency' => 'GBP'],
            'taxes' => [['code' => 'TAX', 'amount' => ['amount' => '0.90', 'currency' => 'GBP']]],
            'booked_at' => ['second' => 1_750_000_000, 'nano' => 5],
        ];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, AgencyPlacementBooked::fromPayload($bytes));
    }

    #[Test]
    public function aReversalStoresTheSplitItWasPostedFromAndRoundTrips(): void
    {
        $event = new AgencyPlacementReversed(new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of('3.30', 'GBP'),
            Money::of('0.05', 'GBP'),
            Money::of('0.85', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.45', 'GBP'))],
        ));
        $bytes = [
            'transaction_id' => 'txn-1',
            'principal' => 'acme',
            'owed_onward' => ['amount' => '3.30', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.05', 'currency' => 'GBP'],
            'commission' => ['amount' => '0.85', 'currency' => 'GBP'],
            'taxes' => [['code' => 'TAX', 'amount' => ['amount' => '0.45', 'currency' => 'GBP']]],
        ];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, AgencyPlacementReversed::fromPayload($bytes));
    }

    #[Test]
    public function anUntaxedPlacementStoresAnEmptyBreakdown(): void
    {
        $event = new AgencyPlacementBooked(
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
            ),
            Instant::of(1_750_000_000),
        );

        self::assertSame([], $event->toPayload()['taxes']);
        self::assertEquals($event, AgencyPlacementBooked::fromPayload($event->toPayload()));
    }

    /**
     * @return list<TaxTotal>
     */
    private static function twoCodes(): array
    {
        return [new TaxTotal('TAX', Money::of('0.90', 'GBP')), new TaxTotal('OTHER', Money::of('0.10', 'GBP'))];
    }

    #[Test]
    public function aPlacementRoutingTaxToThePrincipalStoresEveryCodesSettlementLast(): void
    {
        $event = new AgencyPlacementBooked(new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            self::twoCodes(),
            ['TAX' => TaxSettlement::Principal],
        ), Instant::of(1_750_000_000));
        $bytes = [
            'principal' => 'acme',
            'owed_onward' => ['amount' => '6.60', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.00', 'currency' => 'GBP'],
            'commission' => ['amount' => '1.70', 'currency' => 'GBP'],
            'taxes' => [
                ['code' => 'TAX', 'amount' => ['amount' => '0.90', 'currency' => 'GBP']],
                ['code' => 'OTHER', 'amount' => ['amount' => '0.10', 'currency' => 'GBP']],
            ],
            'booked_at' => ['second' => 1_750_000_000, 'nano' => 0],
            'tax_settlements' => [
                ['code' => 'TAX', 'settled_by' => 'principal'],
                ['code' => 'OTHER', 'settled_by' => 'agent'],
            ],
        ];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, AgencyPlacementBooked::fromPayload($bytes));
        self::assertSame(
            TaxSettlement::Principal,
            AgencyPlacementBooked::fromPayload($bytes)->components->settlementOf('TAX'),
        );
    }

    #[Test]
    public function aPlacementRoutingEveryCodeToTheAgentStoresNoSettlements(): void
    {
        $event = new AgencyPlacementBooked(new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            self::twoCodes(),
            ['TAX' => TaxSettlement::Agent, 'OTHER' => TaxSettlement::Agent],
        ), Instant::of(1_750_000_000));

        self::assertArrayNotHasKey('tax_settlements', $event->toPayload());
    }

    /**
     * A placement booked before tax could be routed has no `tax_settlements` key,
     * and decodes with every code settled by the agent.
     */
    #[Test]
    public function aStoredPlacementWithoutSettlementsDecodesAsSettledByTheAgent(): void
    {
        $booked = AgencyPlacementBooked::fromPayload([
            'principal' => 'acme',
            'owed_onward' => ['amount' => '6.60', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.00', 'currency' => 'GBP'],
            'commission' => ['amount' => '1.70', 'currency' => 'GBP'],
            'taxes' => [['code' => 'TAX', 'amount' => ['amount' => '0.90', 'currency' => 'GBP']]],
            'booked_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ]);

        self::assertSame(TaxSettlement::Agent, $booked->components->settlementOf('TAX'));
        self::assertSame([], $booked->components->taxSettlements);
    }

    #[Test]
    public function aReversalOfTaxRoutedToThePrincipalStoresTheRoutingItRelievedAndRoundTrips(): void
    {
        $event = new AgencyPlacementReversed(
            new AgencyReversalSplit(
                TransactionId::fromString('txn-1'),
                Provider::fromString('acme'),
                Money::of('3.30', 'GBP'),
                Money::zero('GBP'),
                Money::of('0.85', 'GBP'),
                [new TaxTotal('TAX', Money::of('0.45', 'GBP'))],
                ['TAX' => TaxSettlement::Principal],
            ),
        );
        $bytes = [
            'transaction_id' => 'txn-1',
            'principal' => 'acme',
            'owed_onward' => ['amount' => '3.30', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.00', 'currency' => 'GBP'],
            'commission' => ['amount' => '0.85', 'currency' => 'GBP'],
            'taxes' => [['code' => 'TAX', 'amount' => ['amount' => '0.45', 'currency' => 'GBP']]],
            'tax_settlements' => [['code' => 'TAX', 'settled_by' => 'principal']],
        ];

        self::assertSame($bytes, $event->toPayload());
        self::assertEquals($event, AgencyPlacementReversed::fromPayload($bytes));
    }

    #[Test]
    public function aStoredReversalWithoutSettlementsDecodesAsSettledByTheAgent(): void
    {
        $reversed = AgencyPlacementReversed::fromPayload([
            'transaction_id' => 'txn-1',
            'principal' => 'acme',
            'owed_onward' => ['amount' => '3.30', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.00', 'currency' => 'GBP'],
            'commission' => ['amount' => '0.85', 'currency' => 'GBP'],
            'taxes' => [['code' => 'TAX', 'amount' => ['amount' => '0.45', 'currency' => 'GBP']]],
        ]);

        self::assertSame(TaxSettlement::Agent, $reversed->split->settlementOf('TAX'));
        self::assertSame([], $reversed->split->taxSettlements);
    }

    #[Test]
    public function aStoredPlacementDecodesEveryCodeRoutedToThePrincipal(): void
    {
        $booked = AgencyPlacementBooked::fromPayload([
            'principal' => 'acme',
            'owed_onward' => ['amount' => '6.60', 'currency' => 'GBP'],
            'fee' => ['amount' => '0.00', 'currency' => 'GBP'],
            'commission' => ['amount' => '1.70', 'currency' => 'GBP'],
            'taxes' => [
                ['code' => 'TAX', 'amount' => ['amount' => '0.90', 'currency' => 'GBP']],
                ['code' => 'OTHER', 'amount' => ['amount' => '0.10', 'currency' => 'GBP']],
            ],
            'booked_at' => ['second' => 1_750_000_000, 'nano' => 0],
            'tax_settlements' => [
                ['code' => 'TAX', 'settled_by' => 'principal'],
                ['code' => 'OTHER', 'settled_by' => 'principal'],
            ],
        ]);

        self::assertSame(
            ['TAX' => TaxSettlement::Principal, 'OTHER' => TaxSettlement::Principal],
            $booked->components->taxSettlements,
        );
    }

    /**
     * Codes that read as numbers stay strings through the stored routing and back.
     */
    #[Test]
    public function aPlacementRoutingNumericCodesRoundTrips(): void
    {
        $event = new AgencyPlacementBooked(
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
                [new TaxTotal('0', Money::of('0.90', 'GBP')), new TaxTotal('1', Money::of('0.10', 'GBP'))],
                ['0' => TaxSettlement::Principal],
            ),
            Instant::of(1_750_000_000),
        );

        $decoded = AgencyPlacementBooked::fromPayload(self::stored($event->toPayload()));

        self::assertEquals($event, $decoded);
        self::assertSame(TaxSettlement::Principal, $decoded->components->settlementOf('0'));
        self::assertSame(TaxSettlement::Agent, $decoded->components->settlementOf('1'));
    }

    #[Test]
    public function aReversalRoutingNumericCodesRoundTrips(): void
    {
        $event = new AgencyPlacementReversed(
            new AgencyReversalSplit(
                TransactionId::fromString('txn-1'),
                Provider::fromString('acme'),
                Money::of('3.30', 'GBP'),
                Money::zero('GBP'),
                Money::of('0.85', 'GBP'),
                [new TaxTotal('0', Money::of('0.45', 'GBP')), new TaxTotal('1', Money::of('0.05', 'GBP'))],
                ['0' => TaxSettlement::Principal],
            ),
        );

        $decoded = AgencyPlacementReversed::fromPayload(self::stored($event->toPayload()));

        self::assertEquals($event, $decoded);
        self::assertSame(TaxSettlement::Principal, $decoded->split->settlementOf('0'));
    }

    /**
     * The payload as a JSON event store would hand it back.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private static function stored(array $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce(json_decode(
            json_encode($payload, JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR,
        ));
    }
}
