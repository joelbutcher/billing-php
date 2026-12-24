<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BillingTransactionCodec;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The ledger's own events are covered by its suite. What billing adds is the
 * shape a billing fact takes inside `billing.ledger.transaction_recorded`, and the
 * names of its agency and principal-terms events.
 */
#[CoversClass(BillingTransactionCodec::class)]
#[CoversClass(LedgerEventNames::class)]
final class LedgerEventsTest extends TestCase
{
    #[Test]
    public function aBillingFactRoundTripsThroughTheLedgersTransactionRecorded(): void
    {
        $event = new TransactionRecorded($this->transaction());

        self::assertSame('charge', $event->toPayload()['type']);

        $rebuilt = TransactionRecorded::fromPayload($event->toPayload())->transaction;

        self::assertInstanceOf(Transaction::class, $rebuilt);
        self::assertTrue($rebuilt->equals($this->transaction()));
        self::assertInstanceOf(Charge::class, $rebuilt->type);
        self::assertTrue($rebuilt->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->externalRef->equals($this->transaction()->externalRef));
    }

    #[Test]
    public function theEventNameMapPinsEveryStableSerializedName(): void
    {
        self::assertSame(
            [
                AgencyPlacementBooked::class => 'billing.agency_placement.booked',
                AgencyPlacementReversed::class => 'billing.agency_placement.reversed',
                TaxPassThroughElected::class => 'billing.principal_terms.tax_pass_through_elected',
                TaxPassThroughRevoked::class => 'billing.principal_terms.tax_pass_through_revoked',
            ],
            LedgerEventNames::MAP,
        );
    }

    private function transaction(): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }
}
