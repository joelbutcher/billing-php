<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BasisPerProvider;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\FeeFundingPolicy;
use JoelButcher\Billing\Core\Ledger\OperatingTransferDue;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FeeFundingPolicy::class)]
#[CoversClass(OperatingTransferDue::class)]
#[CoversClass(UnroutablePayout::class)]
final class FeeFundingPolicyTest extends TestCase
{
    #[Test]
    public function aFeeTakenFromMoneyHeldForCustomersIsDueFromTheBusiness(): void
    {
        $due = FeeFundingPolicy::dueFor($this->recorded(new Fee()), $this->chart(HoldingBasis::Customers))->expect(
            'a transfer is due for this fee',
        );

        self::assertEquals(new TransferFromOperating(), $due->type);
        self::assertTrue(TransactionId::fromString('fee-1:funding')->equals($due->id));
        self::assertTrue(Provider::fromString('stripe')->equals($due->counterparty));
        self::assertTrue(Money::of('0.35', 'GBP')->isEqualTo($due->amount));
    }

    #[Test]
    public function aDisputeFeeIsDueFromTheBusinessToo(): void
    {
        $due = FeeFundingPolicy::dueFor(
            $this->recorded(new DisputeFee(), '15.00'),
            $this->chart(HoldingBasis::Customers),
        )->expect('a transfer is due for this fee');

        self::assertEquals(new TransferFromOperating(), $due->type);
        self::assertTrue(Money::of('15.00', 'GBP')->isEqualTo($due->amount));
    }

    #[Test]
    public function aFeeTheGatewayHandsBackIsDueToTheBusiness(): void
    {
        $due = FeeFundingPolicy::dueFor(
            $this->recorded(new FeeReversal()),
            $this->chart(HoldingBasis::Customers),
        )->expect('a transfer is due for this fee');

        self::assertEquals(new TransferToOperating(), $due->type);
        self::assertTrue(Money::of('0.35', 'GBP')->isEqualTo($due->amount));
    }

    #[Test]
    public function aFeeTakenFromMoneyHeldAsThePrincipalsAgentIsFundedTheSameWay(): void
    {
        $due = FeeFundingPolicy::dueFor($this->recorded(new Fee()), $this->chart(HoldingBasis::Principal))->expect(
            'a transfer is due for this fee',
        );

        self::assertEquals(new TransferFromOperating(), $due->type);
    }

    #[Test]
    public function aFeeTakenFromTheFirmsOwnMoneyNeedsNoTransfer(): void
    {
        self::assertTrue(
            FeeFundingPolicy::dueFor($this->recorded(new Fee()), $this->chart(HoldingBasis::Own))->isNone(),
        );
    }

    #[Test]
    #[DataProvider('notFees')]
    public function aTransactionThatIsNotAFeeNeedsNoTransfer(TransactionType $type): void
    {
        self::assertTrue(
            FeeFundingPolicy::dueFor($this->recorded($type), $this->chart(HoldingBasis::Customers))->isNone(),
        );
    }

    /**
     * @return iterable<string, array{TransactionType}>
     */
    public static function notFees(): iterable
    {
        yield 'charge' => [new Charge()];
        yield 'payout' => [new Payout()];
        yield 'transfer from operating' => [new TransferFromOperating()];
    }

    #[Test]
    public function theFeesGatewayDecidesWhichHeldAccountIsMadeGood(): void
    {
        $chart = new SegregatedAgencyChartOfAccounts(
            new BasisPerProvider()
                ->route('acme_customers', HoldingBasis::Customers)
                ->route('acme_principal', HoldingBasis::Principal),
        );
        $policy = new DefaultPostingPolicy(new SingleBank('gbp'));

        foreach ([
            'acme_customers' => 'customer_money_bank:gbp',
            'acme_principal' => 'principal_money_bank:gbp',
        ] as $provider => $held) {
            $transfer = FeeFundingPolicy::dueFor($this->recorded(new Fee(), provider: $provider), $chart)
                ->expect('a transfer is due for this fee')
                ->confirmed('bt_1', Instant::of(1_750_000_100));

            $lines = $policy->post($transfer, $chart)->lines;

            self::assertSame($held, $lines->at(0)->account->code);
            self::assertSame('operating_bank:gbp', $lines->at(1)->account->code);
        }
    }

    #[Test]
    public function aRoutingThatHoldsTheTransferOnAnotherBasisThanTheFeeIsRefusedBeforeAnyMoneyMoves(): void
    {
        $chart = new SegregatedAgencyChartOfAccounts(new readonly class implements HoldingBasisRouting {
            public function basisFor(Transaction $transaction): HoldingBasis
            {
                return $transaction->type instanceof Fee ? HoldingBasis::Customers : HoldingBasis::Principal;
            }
        });

        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage(
            'A "fee" was taken from money held on the Customers basis, but its "transfer_from_operating" would be '
            . 'posted on the Principal basis; route both to the same basis.',
        );

        FeeFundingPolicy::dueFor($this->recorded(new Fee()), $chart);
    }

    #[Test]
    public function aFeeFromAGatewayWithNoBasisIsUnroutable(): void
    {
        $chart = new SegregatedAgencyChartOfAccounts(new BasisPerProvider()->route('acme', HoldingBasis::Customers));

        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('No holding basis is routed for provider "stripe".');

        FeeFundingPolicy::dueFor($this->recorded(new Fee()), $chart);
    }

    #[Test]
    public function aConfirmedFundingRecordsTheBankTransferThatMadeTheShortfallGood(): void
    {
        $transfer = FeeFundingPolicy::dueFor($this->recorded(new Fee()), $this->chart(HoldingBasis::Customers))
            ->expect('a transfer is due for this fee')
            ->confirmed('bt_8812', Instant::of(1_750_000_100));

        self::assertEquals(new TransferFromOperating(), $transfer->type);
        self::assertTrue(TransactionId::fromString('fee-1:funding')->equals($transfer->id));
        self::assertTrue(Money::of('0.35', 'GBP')->isEqualTo($transfer->money));
        self::assertEquals(
            new ExternalRef(Provider::fromString('stripe'), 'gateway_fee', 'bt_8812'),
            $transfer->externalRef,
        );
        self::assertEquals(new Provenance(ProvenanceType::Manual, 'bt_8812'), $transfer->provenance);
        self::assertTrue(Instant::of(1_750_000_100)->isEqualTo($transfer->occurredAt));
    }

    #[Test]
    public function aConfirmedReturnRecordsWhyTheMoneyWentBackToTheBusiness(): void
    {
        $transfer = FeeFundingPolicy::dueFor($this->recorded(new FeeReversal()), $this->chart(HoldingBasis::Customers))
            ->expect('a transfer is due for this fee')
            ->confirmed('bt_8813', Instant::of(1_750_000_100));

        self::assertEquals(new TransferToOperating(), $transfer->type);
        self::assertSame('gateway_fee_returned', $transfer->externalRef->type);
    }

    #[Test]
    public function theSameFeeAlwaysYieldsTheSameTransferId(): void
    {
        $chart = $this->chart(HoldingBasis::Customers);

        self::assertEquals(
            FeeFundingPolicy::dueFor($this->recorded(new Fee()), $chart),
            FeeFundingPolicy::dueFor($this->recorded(new Fee()), $chart),
        );
    }

    private function chart(HoldingBasis $basis): SegregatedAgencyChartOfAccounts
    {
        return new SegregatedAgencyChartOfAccounts(new SingleBasis($basis));
    }

    /** @param non-empty-string $provider */
    private function recorded(TransactionType $type, string $amount = '0.35', string $provider = 'stripe'): Transaction
    {
        return new Transaction(
            TransactionId::fromString('fee-1'),
            $type,
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString($provider), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Settlement, 'po_1'),
            Instant::of(1_750_000_000),
        );
    }
}
