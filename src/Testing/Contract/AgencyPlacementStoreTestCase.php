<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Contract;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Proves that your message repository keeps two reversals of one agency
 * placement apart, and gives a taxed placement back routed as it was booked.
 *
 * The placement's stream refuses reversals that together exceed it, but only
 * against the reversals it has already read. Two handlers that read the stream at
 * the same version and reverse it at once each pass that check; what stops the
 * second is your message repository refusing to persist a version the stream
 * already holds. A repository that appends regardless passes every
 * single-threaded test you can write, so extend this case with your own:
 *
 * ```php
 * final class PlacementStoreTest extends AgencyPlacementStoreTestCase
 * {
 *     protected function messageRepository(): MessageRepository
 *     {
 *         return $this->freshDatabaseMessageRepository();
 *     }
 * }
 * ```
 */
abstract class AgencyPlacementStoreTestCase extends TestCase
{
    /**
     * An empty message repository backed by your real store, the same one your
     * placement repository writes to.
     */
    abstract protected function messageRepository(): MessageRepository;

    #[Test]
    public function aReversalPersistedFromAStaleReadIsRefused(): void
    {
        $messages = $this->messageRepository();
        $placements = new EventSourcedAggregateRootRepository(
            AgencyPlacement::class,
            $messages,
            decorator: new DefaultHeadersDecorator(BillingClassNames::inflector()),
            classNameInflector: BillingClassNames::inflector(),
        );
        $id = AgencyPlacementId::forOrder(OrderId::fromString('order-store-contract'));

        $placements->persist(AgencyPlacement::book(
            $id,
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
            ),
            Instant::of(1_750_000_000),
        ));

        // Two handlers read the stream at the same version, and each gives the whole placement back.
        $first = $placements->retrieve($id);
        $second = $placements->retrieve($id);
        $first->reverse(self::fullReversal('txn-store-contract-1'))->expect('the placement is untouched');
        $second->reverse(self::fullReversal('txn-store-contract-2'))->expect('this handler read it untouched too');

        $placements->persist($first);

        try {
            $placements->persist($second);
        } catch (Throwable) {
            self::assertSame(1, self::reversalsIn($messages, $id), 'The refused write must leave nothing behind.');

            return;
        }

        self::fail(
            'The message repository persisted a second reversal over a version the stream already held. '
            . 'Refuse a stale version, for example with a unique (aggregate_root_id, version) index.',
        );
    }

    /**
     * A placement that routes a tax code to the principal must come back from your
     * store routed the same way, or its reversals would relieve the agent's tax
     * liability instead of the principal's tax account. The code here reads as a
     * number, as many tax codes do, so a store that turns keys into integers is
     * caught too.
     */
    #[Test]
    public function aTaxedPlacementKeepsWhoSettlesEachCode(): void
    {
        $placements = new EventSourcedAggregateRootRepository(
            AgencyPlacement::class,
            $this->messageRepository(),
            decorator: new DefaultHeadersDecorator(BillingClassNames::inflector()),
            classNameInflector: BillingClassNames::inflector(),
        );
        $id = AgencyPlacementId::forOrder(OrderId::fromString('order-store-contract-taxed'));

        $placements->persist(AgencyPlacement::book(
            $id,
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
                [new TaxTotal('20', Money::of('0.90', 'GBP')), new TaxTotal('5', Money::of('0.10', 'GBP'))],
                ['20' => TaxSettlement::Principal],
            ),
            Instant::of(1_750_000_000),
        ));

        $placement = $placements->retrieve($id);
        $split = $placement->reverse(new Transaction(
            TransactionId::fromString('txn-store-contract-taxed'),
            new CreditNote(),
            Money::of('9.30', 'GBP'),
            new ExternalRef(Provider::fromString('acme'), 'balance', 'bal-store-contract'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal-store-contract'),
            Instant::of(1_750_000_100),
            [new TaxTotal('20', Money::of('0.90', 'GBP')), new TaxTotal('5', Money::of('0.10', 'GBP'))],
        ))->expect('a full reversal fits a placement read back from the store')->split;

        self::assertSame(
            TaxSettlement::Principal,
            $split->settlementOf('20'),
            'The message repository lost who settles tax code 20. Store the event payload whole, '
            . 'including billing.agency_placement.booked\'s tax_settlements.',
        );
        self::assertSame(TaxSettlement::Agent, $split->settlementOf('5'));
    }

    private static function fullReversal(string $id): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new CreditNote(),
            Money::of('8.30', 'GBP'),
            new ExternalRef(Provider::fromString('acme'), 'balance', 'bal-store-contract'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal-store-contract'),
            Instant::of(1_750_000_100),
        );
    }

    private static function reversalsIn(MessageRepository $messages, AgencyPlacementId $id): int
    {
        $count = 0;

        foreach ($messages->retrieveAll($id) as $message) {
            if (!$message->payload() instanceof AgencyPlacementReversed) {
                continue;
            }

            $count++;
        }

        return $count;
    }
}
