<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\AccountReference;

/**
 * Everything a {@see TransactionType} may depend on to choose its accounts.
 *
 * Some accounts are dimensioned by more than the type: gateway clearing, gateway
 * fees, dispute fees, finance clearing and commission income by the provider,
 * the customer balance by where the balance resides, the payout bank by a
 * standing routing arrangement. Each of those is offered here as a role with its
 * dimension already applied, so a type names the *role* it moves money through
 * and never supplies the dimension itself — which is what keeps a new type from
 * growing its own `match`.
 *
 * - The provider is the transaction's own external reference: the gateway or
 *   lender the money moved through. It is not exposed, because no type should
 *   need it except to dimension an account, and that is done here.
 * - The balance residency is not carried on the {@see Transaction}, so it is
 *   supplied by whoever builds the context. The default posting policy passes
 *   `internal`, the core-authoritative residency.
 * - The payout bank is resolved only when a type asks for it. A
 *   {@see PayoutBankRouting} may refuse a payout it has no account for
 *   ({@see UnroutablePayout}), and that refusal must never fire for a charge or a
 *   fee that has no bank leg at all.
 * - On a {@see SegregatedAgencyChart}, every bank leg is also placed by the
 *   {@see HoldingBasis} that chart resolves for the transaction, so the same
 *   routed reference lands in a customer-money, principal-money or operating account as the
 *   money requires. Other charts keep one kind of bank account and have no basis.
 *
 * The {@see $chart} stays public for the accounts no dimension applies to
 * (receivables, revenue, refunds, …). That leaves a dimensioned account reachable
 * through it too, so a type calling `$context->chart->gatewayClearing(…)` or
 * `$context->chart->customerBalance(…)` instead of the role here is a mistake the
 * type system will not catch. Closing that would mean mirroring the whole chart on
 * this class, and the public {@see $transaction} would still let a type read
 * anything it liked.
 */
final readonly class PostingContext
{
    /** @var non-empty-string */
    private string $residency;

    public function __construct(
        public Transaction $transaction,
        public ChartOfAccounts $chart,
        private PayoutBankRouting $banks,
        string $residency,
    ) {
        if ($residency === '') {
            throw new InvalidArgumentException('A balance residency cannot be empty.');
        }

        $this->residency = $residency;
    }

    /**
     * The two accounts the transaction's type posts, oriented: the account debited
     * and the account credited, whichever way the type runs.
     *
     * The one place a type's declared {@see TransactionType::forwardPair()} meets
     * its {@see TransactionType::direction()}. Every caller that turns a type into
     * ledger sides asks here, so none can read a Reverse type's declared pair as
     * the posted one, or orient it by the wrong direction.
     *
     * The type is the {@see Transaction}'s own, not an argument: a context built
     * for one fact cannot be asked to post a different type against that fact's
     * provider, amount or payout routing.
     *
     * @throws UnsupportedTransactionType when the type cannot be posted in this version (programmer error)
     * @throws UnroutablePayout when the type pays out and no bank account is routed for it (programmer error)
     */
    public function postingPair(): AccountPair
    {
        $type = $this->transaction->type;

        return $type->direction()->orient($type->forwardPair($this));
    }

    /** The gateway's clearing account: what the provider the money moved through holds for the business. */
    public function gatewayClearing(): AccountReference
    {
        return $this->chart->gatewayClearing($this->provider());
    }

    /** Processing fees levied by the provider the money moved through. */
    public function gatewayFees(): AccountReference
    {
        return $this->chart->gatewayFees($this->provider());
    }

    /** Dispute fees levied by the provider the money moved through. */
    public function disputeFees(): AccountReference
    {
        return $this->chart->disputeFees($this->provider());
    }

    /** The lender's clearing account, for the lender the money moved through. */
    public function lenderClearing(): AccountReference
    {
        return $this->chart->lenderClearing($this->provider());
    }

    /** Commission income earned from the counterparty the money moved through. */
    public function commissionIncome(): AccountReference
    {
        return $this->chart->commissionIncome($this->provider());
    }

    /**
     * What is owed onward to the principal the money is collected for, the
     * transaction's counterparty. Only an {@see AgencyChart} keeps such an
     * account, so on any other chart this refuses: posting money owed to a
     * principal through a chart that cannot hold it is a wiring error.
     *
     * @throws UnsupportedTransactionType when the chart has no principal account (programmer error)
     */
    public function principalCreditor(): AccountReference
    {
        if (!$this->chart instanceof AgencyChart) {
            throw UnsupportedTransactionType::needsAPrincipalAccount(
                $this->transaction->type->wireName(),
                $this->chart::class,
            );
        }

        return $this->chart->principalCreditor($this->provider());
    }

    /**
     * The tax owed to the principal the money is collected for, the transaction's
     * counterparty, when that principal settles the tax with the authority itself.
     * Only an {@see AgencyChart} keeps such an account, so on any other chart
     * this refuses.
     *
     * @throws UnsupportedTransactionType when the chart has no principal account (programmer error)
     */
    public function principalTaxCreditor(): AccountReference
    {
        if (!$this->chart instanceof AgencyChart) {
            throw UnsupportedTransactionType::needsAPrincipalAccount(
                $this->transaction->type->wireName(),
                $this->chart::class,
            );
        }

        return $this->chart->principalTaxCreditor($this->provider());
    }

    /** The customer-balance liability in this posting's residency. */
    public function customerBalance(): AccountReference
    {
        return $this->chart->customerBalance($this->residency);
    }

    /**
     * The bank account this transaction pays out to, or a reversed payout is
     * pulled back from.
     *
     * @throws UnroutablePayout when the routing has no account for it (programmer error)
     */
    public function payoutBank(): AccountReference
    {
        if (!$this->chart instanceof SegregatedAgencyChart) {
            return $this->chart->bank($this->banks->bankFor($this->transaction));
        }

        return $this->chart->bankOn(
            $this->chart->basisFor($this->transaction),
            $this->banks->bankFor($this->transaction),
        );
    }

    /**
     * The business's own account under the routed bank reference, for a transfer
     * into or out of the money it holds for others. Only a
     * {@see SegregatedAgencyChart} keeps the two apart.
     *
     * @throws UnsupportedTransactionType when the chart keeps one kind of bank account (programmer error)
     * @throws UnroutablePayout when the routing has no account for it (programmer error)
     */
    public function operatingBank(): AccountReference
    {
        return $this->segregatedChart()->bankOn(HoldingBasis::Own, $this->banks->bankFor($this->transaction));
    }

    /**
     * The account holding money for others, on the transaction's basis and under
     * the routed bank reference: the other side of a transfer with the operating
     * account. Money routed to the `Own` basis is not held for anyone, so a
     * transfer of it would move the business's money to itself; that refuses.
     *
     * @throws UnsupportedTransactionType when the chart keeps one kind of bank account (programmer error)
     * @throws UnroutablePayout when the transaction's money is routed to the `Own` basis, or no account or basis is routed for it (programmer error)
     */
    public function heldBank(): AccountReference
    {
        $chart = $this->segregatedChart();
        $basis = $chart->basisFor($this->transaction);

        if ($basis === HoldingBasis::Own) {
            throw UnroutablePayout::ownMoneyIsNotHeld($this->transaction->type->wireName());
        }

        return $chart->bankOn($basis, $this->banks->bankFor($this->transaction));
    }

    private function segregatedChart(): SegregatedAgencyChart
    {
        if (!$this->chart instanceof SegregatedAgencyChart) {
            throw UnsupportedTransactionType::needsSegregatedBanks(
                $this->transaction->type->wireName(),
                $this->chart::class,
            );
        }

        return $this->chart;
    }

    /** The gateway or lender the money moved through. */
    private function provider(): Provider
    {
        return $this->transaction->externalRef->provider;
    }
}
