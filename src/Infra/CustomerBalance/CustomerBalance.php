<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceHolding;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceAggregateRoot;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalState;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\CustomerBalance\BalanceApplications;
use JoelButcher\Billing\Core\CustomerBalance\BalanceCash;
use JoelButcher\Billing\Core\CustomerBalance\BalancePayoutTransactionFactory;
use JoelButcher\Billing\Core\CustomerBalance\CreditsReceived;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePolicy;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayApplicationIngested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceMirrorDiscrepancyDetected;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use JoelButcher\Billing\Core\CustomerBalance\MirrorReconciliation;
use JoelButcher\Billing\Core\CustomerBalance\TopUpFunding;
use JoelButcher\Billing\Core\CustomerBalance\WithdrawalLifecycle;
use JoelButcher\Billing\Core\CustomerBalance\WithdrawalRequest;
use Psl\Dict;
use Psl\Iter;
use Psl\Json;
use Psl\Vec;
use Superscript\Monads\Option\Option;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * The EventSauce aggregate root behind {@see CustomerBalanceAggregateRoot}.
 *
 * It keeps two sub-balances per currency: the internal balance the core is
 * authoritative for, and a mirror of what a gateway holds. Spending the internal
 * balance is guarded by {@see CustomerBalancePolicy}, and an application that
 * would overdraw it comes back as an `Err` rather than an exception. A gateway
 * application is the reverse case: the gateway is authoritative, so its fact is
 * always recorded and any drift from the mirror is raised beside it.
 */
final class CustomerBalance implements CustomerBalanceAggregateRoot
{
    /** @use AggregateRootBehaviour<CustomerBalanceId> */
    use AggregateRootBehaviour;

    /** @var array<string, BalanceHolding> currency code => internal (core-authoritative) sub-balance */
    private array $internalHoldings = [];

    /** @var array<string, BalanceHolding> currency code => gateway-held mirror sub-balance */
    private array $gatewayHoldings = [];

    /** @var array<string, array<string, Money>> order id => currency code => cumulative amount applied */
    private array $appliedByOrder = [];

    /** @var array<non-empty-string, true> ingested gateway application event id => seen */
    private array $ingestedGatewayEvents = [];

    /** @var array<string, Money> charge key => amount it was debited for */
    private array $debitedCharges = [];

    private ?CreditsReceived $creditsReceived = null;

    private ?CreditsReceived $gatewayCreditsPushed = null;

    private ?BalanceApplications $applications = null;

    /**
     * @var array<non-empty-string, array{
     *     request: WithdrawalRequest,
     *     state: WithdrawalState,
     *     gatewayRef: ?ExternalRef,
     *     paid: ?array{transaction: TransactionId, at: Instant},
     *     cash: Money,
     * }> withdrawal id => where it has got to, and the card cash it reserved
     */
    private array $withdrawals = [];

    /** @var array<string, array<string, TopUpFunding>> charge key => currency code => cash it put on the balance */
    private array $topUps = [];

    /** @var array<string, array<string, true>> payment id => keys of the charges that captured its top-ups, in credit order */
    private array $topUpChargesByPayment = [];

    /** @var array<string, BalanceCash> currency code => card cash the internal balance still holds */
    private array $cash = [];

    /** @var array<string, array<string, Money>> order id => currency code => cash its applications drew */
    private array $cashAppliedByOrder = [];

    /** @var array<string, array<string, Money>> payment id => dispute => cash its recovery took */
    private array $cashRecovered = [];

    /** @var array<string, array<string, array<string, Money>>> payment id => dispute => charge key => claim it took */
    private array $recoveredTopUps = [];

    /** @var array<string, array<string, BalanceChargebackRecovered>> payment id => dispute => recovery */
    private array $recoveries = [];

    /** @var array<string, array<string, true>> payment id => dispute => restored */
    private array $restoredRecoveries = [];

    /** @var array<string, Money> currency code => owed for chargebacks the balance could not cover */
    private array $owed = [];

    /**
     * @var array<string, array<string, array{payment: PaymentId, dispute: non-empty-string, owed: Money}>>
     *      currency code => recovery key => what that recovery still has owed, oldest recovery first
     */
    private array $debts = [];

    /** @var array<string, array<string, Money>> payment id => dispute => what later credit paid of its debt */
    private array $owedSettled = [];

    /** @var array<string, array<string, Money>> payment id => dispute => cash those payments drew */
    private array $cashOwedSettled = [];

    /** @var array<string, array<string, Money>> payment id => dispute => what was paid towards its debt outside the balance */
    private array $paidElsewhere = [];

    /** @var array<string, array<string, Money>> payment id => dispute => what was written off of its debt */
    private array $writtenOff = [];

    /** @var array<string, Money> how, which recovery, and under which reference => what it cleared */
    private array $clearances = [];

    private bool $settlesShortfalls = false;

    /**
     * @var array<string, array<string, array{order: OrderId, outstanding: Money, settlements: int<0, max>}>>
     *      currency code => order id => its open claim, in the order the claims were recorded
     */
    private array $shortfalls = [];

    /**
     * @var array<string, array{settled: Money, released: bool, writtenOff: ?string}> order id => every
     *      claim ever recorded, open or not: what settled it, whether it has been closed (released or
     *      written off), and the reference it was written off under, if it was
     */
    private array $claims = [];

    /** @var int<0, max> how many claims this balance has recorded */
    private int $shortfallsRecorded = 0;

    public static function open(CustomerBalanceId $customerBalanceId): self
    {
        return new self($customerBalanceId);
    }

    /**
     * A redelivered `billing.refund.requested` must not hand the customer a second copy of the same
     * refund. Dispatch is at-least-once, so `refund_to_balance` is the one origin a caller can
     * see twice for the same fact, and it is also the one origin that names something durable
     * enough to dedupe against — see {@see CreditOrigin::refundToBalance()}.
     *
     * A refund id already credited here is therefore treated as a no-op, not a refusal:
     * redelivery is the ordinary shape of at-least-once dispatch, not a programmer error, and
     * "a message changing nothing leaves an empty reaction" is the same rule
     * {@see \JoelButcher\Billing\Contracts\Process\ProcessManager} states for a saga. A goodwill or
     * overpayment credit names no refund and is never deduplicated: a second one there is a
     * legitimate second credit, exactly as {@see self::ingestGatewayApplication()} only dedupes
     * the external event id it is given, never a plain amount.
     */
    public function credit(Money $amount, CreditOrigin $origin): void
    {
        if ($this->creditsReceived()->contains($origin)) {
            return;
        }

        CustomerBalancePolicy::assertCanCredit($amount);

        $this->recordThat(new BalanceCredited($amount, $origin));

        if ($this->settlesShortfalls) {
            $this->settleFrom($amount);
        }
    }

    /**
     * Pay what is owed in the credit's currency out of a credit just recorded: chargeback
     * debt first, then open claims, each oldest first. It only records, and never refuses,
     * so nothing here can throw once the credit is recorded.
     */
    private function settleFrom(Money $credit): void
    {
        $code = $credit->getCurrency()->getCurrencyCode();

        $this->settle($this->debts[$code] ?? [], $this->shortfalls[$code] ?? [], $credit);
    }

    /**
     * Pay `$debts`, then `$claims`, each in the order given, out of `$funds`, recording one
     * fact per payment. It only records, and never refuses.
     *
     * @param array<string, array{payment: PaymentId, dispute: non-empty-string, owed: Money}> $debts
     * @param array<string, array{order: OrderId, outstanding: Money, settlements: int<0, max>}> $claims
     */
    private function settle(array $debts, array $claims, Money $funds): void
    {
        $settled = CustomerBalancePolicy::settleFromCredit(
            $funds,
            Dict\map($debts, static fn(array $debt): Money => $debt['owed']),
            Dict\map($claims, static fn(array $claim): Money => $claim['outstanding']),
        );

        foreach ($settled['debts'] as $key => $paid) {
            $this->recordThat(
                new BalanceChargebackOwedSettled($debts[$key]['payment'], $debts[$key]['dispute'], $paid),
            );
        }

        foreach ($settled['claims'] as $key => $paid) {
            $order = $claims[$key]['order'];

            $this->recordThat(self::application(
                $order,
                $paid,
                CustomerBalancePolicy::shortfallSettlement($order, $claims[$key]['settlements'] + 1),
                settlesShortfall: true,
            ));
        }
    }

    /**
     * Every `billing.balance.applied_to_order` this balance records is built here, whether someone
     * asked for it or it settles a claim.
     *
     * @param non-empty-string|null $application
     */
    private static function application(
        OrderId $orderId,
        Money $amount,
        ?string $application,
        bool $settlesShortfall,
    ): BalanceAppliedToOrder {
        return new BalanceAppliedToOrder($orderId, $amount, $application, $settlesShortfall);
    }

    public function settleShortfallsFromCredit(): void
    {
        if (!$this->settlesShortfalls) {
            $this->recordThat(new BalanceShortfallSettlementEnabled());
        }
    }

    public function stopSettlingShortfallsFromCredit(): void
    {
        if ($this->settlesShortfalls) {
            $this->recordThat(new BalanceShortfallSettlementDisabled());
        }
    }

    public function settlesShortfallsFromCredit(): bool
    {
        return $this->settlesShortfalls;
    }

    /**
     * An order already claimed is checked before the amount is validated, so a redelivered
     * command records nothing and is never refused.
     */
    public function recordShortfall(OrderId $orderId, Money $amount): void
    {
        if (Iter\contains_key($this->claims, $orderId->value)) {
            return;
        }

        CustomerBalancePolicy::assertCanRecordShortfall($amount);

        $this->recordThat(new BalanceShortfallRecorded($orderId, $amount, $this->shortfallsRecorded + 1));

        // The claim is the order's draw on this balance, so what the balance holds pays it at
        // once, in the same write. Decided from what the balance holds now, so no credit can
        // land between the claim and the draw.
        $currency = $amount->getCurrency();
        $code = $currency->getCurrencyCode();
        $holds = $this->internalHoldingFor($currency)->available;

        if ($this->settlesShortfalls) {
            // What the balance holds pays what is owed in the order new credit would: debt,
            // then older claims, and this claim, the newest, last.
            $this->settle($this->debts[$code] ?? [], $this->shortfalls[$code], $holds);

            return;
        }

        // A balance that does not settle shortfalls draws for this order alone and claims
        // nothing for later credit, so the claim is released in the same write.
        $this->settle([], [$orderId->value => $this->shortfalls[$code][$orderId->value]], $holds);
        $this->releaseShortfall($orderId, ShortfallReleaseReason::OptedOut);
    }

    /**
     * A claim recorded and not yet released is always answered, even when credit has already
     * settled all of it, so whoever asked for the release always hears back. The answer
     * carries what the claim was settled by, so the saga waits for every settlement recorded
     * before the release even when the release reaches it first.
     */
    public function releaseShortfall(OrderId $orderId, ShortfallReleaseReason $reason): void
    {
        $claim = $this->claims[$orderId->value] ?? null;

        if ($claim === null || $claim['released']) {
            return;
        }

        $this->recordThat(
            new BalanceShortfallReleased(
                $orderId,
                $this->shortfallOutstandingFor($orderId)->unwrapOr(Money::zero($claim['settled']->getCurrency())),
                $claim['settled'],
                $reason,
            ),
        );
    }

    /**
     * A write-off already recorded under the same reference is a redelivery and records
     * nothing; checked before anything else, so a redelivery is never refused.
     */
    public function writeOffShortfall(OrderId $orderId, string $reference): void
    {
        $reference = CustomerBalancePolicy::clearanceReference($reference);
        $claim = $this->claims[$orderId->value] ?? null;

        if ($claim !== null && $claim['writtenOff'] === $reference) {
            return;
        }

        // A claim credit has settled in full is closed in all but name: nothing is left to give up.
        $outstanding = $this->shortfallOutstandingFor($orderId)->unwrapOr(null);

        if ($claim === null || $claim['released'] || $outstanding === null) {
            CustomerBalancePolicy::refuseShortfallWriteOff($orderId);
        }

        $this->recordThat(new BalanceShortfallWrittenOff($orderId, $outstanding, $claim['settled'], $reference));
    }

    /**
     * @return Option<Money>
     */
    public function shortfallOutstandingFor(OrderId $orderId): Option
    {
        foreach ($this->shortfalls as $claims) {
            $claim = $claims[$orderId->value] ?? null;

            if ($claim !== null) {
                return Some($claim['outstanding']);
            }
        }

        return None();
    }

    public function debit(Money $amount): void
    {
        CustomerBalancePolicy::assertCanDebit($this->internalHoldingFor($amount->getCurrency()), $amount);

        $this->recordThat(new BalanceDebited($amount));
    }

    /**
     * @return Result<Money, BalanceRejection>
     */
    public function debitFor(ExternalRef $charge, Money $amount): Result
    {
        $decision = CustomerBalancePolicy::chargeDebit(
            $this->internalHoldingFor($amount->getCurrency()),
            $this->debitedCharges[self::chargeKey($charge)] ?? null,
            $amount,
        );

        return $decision->map(function (bool $record) use ($charge, $amount): Money {
            if ($record) {
                $this->recordThat(new BalanceDebited($amount, Some($charge)));
            }

            return $amount;
        });
    }

    /**
     * @return Result<Money, BalanceRejection>
     */
    public function applyToOrder(OrderId $orderId, Money $amount, ?string $application = null): Result
    {
        $application = CustomerBalancePolicy::namedApplication($application);
        $first = $this->applications()->firstApplied($application, $orderId);

        if ($first !== null) {
            return Ok($first);
        }

        if (!$this->internalHoldingFor($amount->getCurrency())->covers($amount)) {
            return Err(BalanceRejection::insufficientBalance());
        }

        $this->recordThat(self::application($orderId, $amount, $application, settlesShortfall: false));

        return Ok($amount);
    }

    public function reverseApplication(OrderId $orderId, Money $amount): void
    {
        $applied = $this->appliedByOrder[$orderId->value][$amount->getCurrency()->getCurrencyCode()] ?? null;

        CustomerBalancePolicy::assertReversalAllowed($applied, $amount);

        $this->recordThat(new BalanceApplicationReversed($orderId, $amount));
    }

    public function pushGatewayCredit(Money $amount, CreditOrigin $origin, ExternalRef $customer): void
    {
        if ($this->gatewayCreditsPushed()->contains($origin)) {
            return;
        }

        CustomerBalancePolicy::assertCanPushGatewayCredit($amount);

        $this->recordThat(new BalanceGatewayCreditPushed($amount, $origin, $customer));
    }

    /**
     * @param non-empty-string $gatewayEventId
     */
    public function ingestGatewayApplication(Money $amount, ExternalRef $invoice, string $gatewayEventId): void
    {
        if (Iter\contains_key($this->ingestedGatewayEvents, $gatewayEventId)) {
            return;
        }

        CustomerBalancePolicy::assertCanIngestGatewayApplication($amount);

        // The gateway is authoritative: record the external fact unconditionally. Capture the
        // pre-ingest mirror so drift beyond a stale mirror can be flagged (not dropped).
        $mirrorBefore = $this->gatewayMirrorIn($amount->getCurrency());
        $drifted = MirrorReconciliation::hasDrifted($amount, $mirrorBefore);

        $this->recordThat(new BalanceGatewayApplicationIngested($amount, $invoice, $gatewayEventId));

        if ($drifted) {
            // The application evidences the gateway held at least $amount; our mirror showed less.
            $this->recordThat(new BalanceMirrorDiscrepancyDetected($amount, $mirrorBefore));
        }
    }

    public function reconcileMirror(Money $gatewayBalance): void
    {
        $mirrored = $this->gatewayMirrorIn($gatewayBalance->getCurrency());

        if (MirrorReconciliation::disagrees($gatewayBalance, $mirrored)) {
            $this->recordThat(new BalanceMirrorDiscrepancyDetected($gatewayBalance, $mirrored));
        }
    }

    /**
     * @return Result<Money, BalanceRejection>
     */
    public function requestWithdrawal(
        WithdrawalId $withdrawal,
        Money $amount,
        ExternalRef $topUpCharge,
        ChargeRefundability $refundability,
    ): Result {
        $request = new WithdrawalRequest($amount, $topUpCharge);
        $previous = $this->withdrawals[$withdrawal->value] ?? null;

        $decision = CustomerBalancePolicy::withdrawal(
            $this->internalHoldingFor($amount->getCurrency()),
            $previous['request'] ?? null,
            $previous['state'] ?? null,
            $request,
            $refundability,
            $this->topUps[self::chargeKey($topUpCharge)][$amount->getCurrency()->getCurrencyCode()] ?? null,
            $this->withdrawnFromCharge($topUpCharge, $amount->getCurrency()),
            $this->cashFor($amount->getCurrency())->held,
            $this->owedIn($amount->getCurrency()),
        );

        return $decision->map(function (bool $record) use ($withdrawal, $amount, $topUpCharge): Money {
            if ($record) {
                $this->recordThat(new BalanceWithdrawalRequested($withdrawal, $amount, $topUpCharge));
            }

            return $amount;
        });
    }

    public function submitWithdrawal(WithdrawalId $withdrawal, GatewayAck $ack): void
    {
        $charge = $this->withdrawalNamed($withdrawal)['request']->charge;

        $this->assertWithdrawalCanMove($withdrawal, WithdrawalState::SubmittedToGateway, 'submit to the gateway');

        if (!$ack->ref->provider->equals($charge->provider)) {
            throw new DomainException(
                "Withdrawal {$withdrawal->value} was acknowledged by {$ack->ref->provider->value}, but it is refunded "
                . "through {$charge->provider->value} {$charge->type} {$charge->id}.",
            );
        }

        $this->recordThat(new BalanceWithdrawalSubmitted($withdrawal, $ack->ref, $ack->acknowledgedAt));
    }

    public function markWithdrawalPaid(WithdrawalId $withdrawal, Instant $paidAt): void
    {
        $this->assertWithdrawalCanMove($withdrawal, WithdrawalState::Paid, 'mark paid');

        $this->recordThat(
            new BalanceWithdrawalPaid(
                $withdrawal,
                BalancePayoutTransactionFactory::transactionIdFor($this->aggregateRootId(), $withdrawal),
                $paidAt,
            ),
        );
    }

    public function failWithdrawal(WithdrawalId $withdrawal, GatewayError $error, Instant $failedAt): void
    {
        $this->assertWithdrawalCanMove($withdrawal, WithdrawalState::Failed, 'mark failed');

        $this->recordThat(new BalanceWithdrawalFailed($withdrawal, $error, $failedAt));
    }

    /**
     * @return Option<WithdrawalState>
     */
    public function withdrawalState(WithdrawalId $withdrawal): Option
    {
        $known = $this->withdrawals[$withdrawal->value] ?? null;

        return $known === null ? None() : Some($known['state']);
    }

    /**
     * @return Option<Transaction>
     */
    public function producedWithdrawalTransaction(WithdrawalId $withdrawal): Option
    {
        $known = $this->withdrawals[$withdrawal->value] ?? null;

        if ($known === null || $known['paid'] === null || $known['gatewayRef'] === null) {
            return None();
        }

        return Some(BalancePayoutTransactionFactory::forWithdrawal(
            $this->aggregateRootId(),
            $known['request']->amount,
            $known['gatewayRef'],
            $known['paid']['transaction'],
            $known['paid']['at'],
        ));
    }

    private function withdrawnFromCharge(ExternalRef $charge, Currency $currency): Money
    {
        $withdrawals = [];

        foreach ($this->withdrawals as $withdrawal) {
            $withdrawals[] = [$withdrawal['request'], $withdrawal['state']];
        }

        return CustomerBalancePolicy::withdrawnFromCharge($charge, $currency, $withdrawals);
    }

    /**
     * @return array{
     *     request: WithdrawalRequest,
     *     state: WithdrawalState,
     *     gatewayRef: ?ExternalRef,
     *     paid: ?array{transaction: TransactionId, at: Instant},
     *     cash: Money,
     * }
     */
    private function withdrawalNamed(WithdrawalId $withdrawal): array
    {
        return (
            $this->withdrawals[$withdrawal->value] ?? throw new DomainException(
                "No withdrawal {$withdrawal->value} has been requested on this balance.",
            )
        );
    }

    private function assertWithdrawalCanMove(WithdrawalId $withdrawal, WithdrawalState $to, string $verb): void
    {
        $from = $this->withdrawalNamed($withdrawal)['state'];

        if (!WithdrawalLifecycle::canTransition($from, $to)) {
            throw new DomainException("Cannot {$verb} a withdrawal in the {$from->value} state.");
        }
    }

    /**
     * A recovery already recorded for this payment and dispute is a redelivery and
     * records nothing; checked before the claim is validated, so a redelivery can never
     * be refused.
     */
    public function recoverChargeback(PaymentId $payment, string $dispute, Money $claim): void
    {
        if (($this->recoveries[$payment->value][$dispute] ?? null) !== null) {
            return;
        }

        CustomerBalancePolicy::assertCanRecoverChargeback($claim);

        // Only a top-up credited naming its charge put card cash on the balance. A payment the
        // balance does not know as such paid in no cash, so it takes back none: another top-up's
        // cash is that top-up's, and the whole claim is owed.
        $recovered = CustomerBalancePolicy::recoverable(
            $this->internalHoldingFor($claim->getCurrency()),
            Iter\contains_key($this->topUpChargesByPayment, $payment->value)
                ? $this->cashFor($claim->getCurrency())->held
                : Money::zero($claim->getCurrency()),
            $claim,
        );

        $this->recordThat(new BalanceChargebackRecovered($payment, $dispute, $recovered, $claim->minus($recovered)));
    }

    public function restoreChargebackRecovery(PaymentId $payment, string $dispute): void
    {
        $recovery = CustomerBalancePolicy::assertRecovered($this->recoveries[$payment->value][$dispute] ?? null);

        if ($this->restoredRecoveries[$payment->value][$dispute] ?? false) {
            return;
        }

        $zero = Money::zero($recovery->outstanding->getCurrency());

        $this->recordThat(CustomerBalancePolicy::restorationOf(
            $recovery,
            $this->owedSettled[$payment->value][$dispute] ?? $zero,
            $this->paidElsewhere[$payment->value][$dispute] ?? $zero,
            $this->writtenOff[$payment->value][$dispute] ?? $zero,
        ));
    }

    public function recordOwedPaidElsewhere(PaymentId $payment, string $dispute, Money $amount, string $reference): void
    {
        if ($this->mayClearOwed('paid_elsewhere', $payment, $dispute, $amount, $reference)) {
            $this->recordThat(
                new BalanceChargebackOwedPaidElsewhere(
                    $payment,
                    $dispute,
                    $amount,
                    CustomerBalancePolicy::clearanceReference($reference),
                ),
            );
        }
    }

    public function writeOffOwed(PaymentId $payment, string $dispute, Money $amount, string $reference): void
    {
        if ($this->mayClearOwed('written_off', $payment, $dispute, $amount, $reference)) {
            $this->recordThat(
                new BalanceChargebackOwedWrittenOff(
                    $payment,
                    $dispute,
                    $amount,
                    CustomerBalancePolicy::clearanceReference($reference),
                ),
            );
        }
    }

    /**
     * False for a clearance already recorded under the same reference for the same amount, a
     * redelivery, which is checked before anything else is validated so it is never refused; the
     * same reference for another amount is refused. Otherwise the clearance is
     * checked against what the recovery still has owed in the amount's currency, so a recovery
     * already restored, paid off, or in another currency is refused before anything is recorded.
     */
    private function mayClearOwed(
        string $how,
        PaymentId $payment,
        string $dispute,
        Money $amount,
        string $reference,
    ): bool {
        CustomerBalancePolicy::clearanceReference($reference);

        if (CustomerBalancePolicy::isClearanceRedelivery(
            $this->clearances[self::clearanceKey($how, $payment, $dispute, $reference)] ?? null,
            $amount,
            $reference,
        )) {
            return false;
        }

        CustomerBalancePolicy::assertRecovered($this->recoveries[$payment->value][$dispute] ?? null);

        $currency = $amount->getCurrency();
        $stillOwed = $this->debts[$currency->getCurrencyCode()][self::recoveryKey(
            $payment,
            $dispute,
        )]['owed'] ?? Money::zero($currency);

        CustomerBalancePolicy::assertCanClearOwed($stillOwed, $amount);

        return true;
    }

    /** One key per kind of clearance, recovery and reference together. */
    private static function clearanceKey(string $how, PaymentId $payment, string $dispute, string $reference): string
    {
        return Json\encode([$how, $payment->value, $dispute, $reference]);
    }

    public function owedIn(Currency $currency): Money
    {
        return $this->chargebackOwedIn($currency)->plus($this->claimsOutstandingIn($currency));
    }

    public function chargebackOwedIn(Currency $currency): Money
    {
        return $this->owed[$currency->getCurrencyCode()] ?? Money::zero($currency);
    }

    public function claimsOutstandingIn(Currency $currency): Money
    {
        $outstanding = Money::zero($currency);

        foreach ($this->shortfalls[$currency->getCurrencyCode()] ?? [] as $claim) {
            $outstanding = $outstanding->plus($claim['outstanding']);
        }

        return $outstanding;
    }

    public function internalAvailableIn(Currency $currency): Money
    {
        return $this->internalHoldingFor($currency)->available;
    }

    public function gatewayMirrorIn(Currency $currency): Money
    {
        return $this->gatewayHoldingFor($currency)->available;
    }

    private function cashFor(Currency $currency): BalanceCash
    {
        return $this->cash[$currency->getCurrencyCode()] ?? BalanceCash::zero($currency);
    }

    /**
     * Take a spend of `$amount` off the internal balance, drawing on other credit before
     * card cash, and answer how much cash it drew. Call before the holding moves.
     */
    private function spend(Money $amount): Money
    {
        $currency = $amount->getCurrency();
        $cash = $this->cashFor($currency);
        $fromCash = $cash->drawnBy($amount, $this->internalHoldingFor($currency)->available);

        $this->cash[$currency->getCurrencyCode()] = $cash->minus($fromCash);

        return $fromCash;
    }

    /** Take `$amount` of card cash first, and answer how much was cash. */
    private function takeCash(Money $amount): Money
    {
        $cash = $this->cashFor($amount->getCurrency());
        $taken = $cash->takenFirst($amount);

        $this->cash[$amount->getCurrency()->getCurrencyCode()] = $cash->minus($taken);

        return $taken;
    }

    private function returnCash(Money $amount): void
    {
        $this->cash[$amount->getCurrency()->getCurrencyCode()] = $this->cashFor($amount->getCurrency())->plus($amount);
    }

    private function internalHoldingFor(Currency $currency): BalanceHolding
    {
        return $this->internalHoldings[$currency->getCurrencyCode()] ?? BalanceHolding::zero($currency);
    }

    private function gatewayHoldingFor(Currency $currency): BalanceHolding
    {
        return $this->gatewayHoldings[$currency->getCurrencyCode()] ?? BalanceHolding::zero($currency);
    }

    private function creditsReceived(): CreditsReceived
    {
        return $this->creditsReceived ??= CreditsReceived::none();
    }

    private function gatewayCreditsPushed(): CreditsReceived
    {
        return $this->gatewayCreditsPushed ??= CreditsReceived::none();
    }

    private function applications(): BalanceApplications
    {
        return $this->applications ??= BalanceApplications::none();
    }

    protected function applyBalanceCredited(BalanceCredited $event): void
    {
        $currency = $event->amount->getCurrency();
        $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor(
            $currency,
        )->credit($event->amount);

        $this->creditsReceived()->record($event->origin);

        // Only an internal credit that names both the payment and the charge funds a
        // withdrawal; the factory cannot build a charge without its payment.
        $event->origin->charge->inspect(function (ExternalRef $charge) use ($event): void {
            $this->returnCash($event->amount);

            $key = self::chargeKey($charge);
            $code = $event->amount->getCurrency()->getCurrencyCode();
            $known = $this->topUps[$key][$code] ?? null;

            $this->topUps[$key][$code] = $known === null
                ? TopUpFunding::of($event->amount)
                : $known->credited($event->amount);

            $event->origin->payment->inspect(function (PaymentId $payment) use ($key): void {
                $this->topUpChargesByPayment[$payment->value][$key] = true;
            });
        });
    }

    protected function applyBalanceDebited(BalanceDebited $event): void
    {
        $this->spend($event->amount);

        $currency = $event->amount->getCurrency();
        $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor(
            $currency,
        )->debit($event->amount);

        $event->charge->inspect(function (ExternalRef $charge) use ($event): void {
            $this->debitedCharges[self::chargeKey($charge)] = $event->amount;
        });
    }

    /** One key per provider, type and id together, so no two distinct references collide. */
    private static function chargeKey(ExternalRef $charge): string
    {
        return Json\encode([$charge->provider->value, $charge->type, $charge->id]);
    }

    protected function applyBalanceAppliedToOrder(BalanceAppliedToOrder $event): void
    {
        $currency = $event->amount->getCurrency();
        $code = $currency->getCurrencyCode();

        $fromCash = $this->spend($event->amount);
        $drawn = $this->cashAppliedByOrder[$event->orderId->value][$code] ?? Money::zero($currency);
        $this->cashAppliedByOrder[$event->orderId->value][$code] = $drawn->plus($fromCash);

        $this->internalHoldings[$code] = $this->internalHoldingFor($currency)->debit($event->amount);

        $applied = $this->appliedByOrder[$event->orderId->value][$code] ?? Money::zero($currency);
        $this->appliedByOrder[$event->orderId->value][$code] = $applied->plus($event->amount);

        $this->applications()->record($event->application, $event->orderId, $event->amount);

        // Only a settlement comes off a claim. An application someone asked for is not one,
        // and the order's saga releases the claim when it sees one.
        if ($event->settlesShortfall) {
            $this->reduceClaim($code, $event->orderId, $event->amount);
        }
    }

    /**
     * Take a settlement off an order's open claim and count it, and forget the claim once
     * nothing is left of it.
     */
    private function reduceClaim(string $code, OrderId $orderId, Money $paid): void
    {
        $this->claims[$orderId->value]['settled'] = $this->claims[$orderId->value]['settled']->plus($paid);

        $claim = $this->shortfalls[$code][$orderId->value];
        $outstanding = $claim['outstanding']->minus($paid);

        if ($outstanding->isPositive()) {
            $this->shortfalls[$code][$orderId->value] = [
                'order' => $orderId,
                'outstanding' => $outstanding,
                'settlements' => $claim['settlements'] + 1,
            ];

            return;
        }

        unset($this->shortfalls[$code][$orderId->value]);
    }

    protected function applyBalanceShortfallSettlementEnabled(BalanceShortfallSettlementEnabled $event): void
    {
        $this->settlesShortfalls = true;
    }

    protected function applyBalanceShortfallSettlementDisabled(BalanceShortfallSettlementDisabled $event): void
    {
        $this->settlesShortfalls = false;
    }

    protected function applyBalanceShortfallRecorded(BalanceShortfallRecorded $event): void
    {
        $code = $event->amount->getCurrency()->getCurrencyCode();

        $this->shortfalls[$code][$event->orderId->value] = [
            'order' => $event->orderId,
            'outstanding' => $event->amount,
            'settlements' => 0,
        ];
        $this->claims[$event->orderId->value] = [
            'settled' => Money::zero($event->amount->getCurrency()),
            'released' => false,
            'writtenOff' => null,
        ];
        $this->shortfallsRecorded = $event->sequence;
    }

    protected function applyBalanceShortfallReleased(BalanceShortfallReleased $event): void
    {
        unset($this->shortfalls[$event->outstanding->getCurrency()->getCurrencyCode()][$event->orderId->value]);
        $this->claims[$event->orderId->value]['released'] = true;
    }

    protected function applyBalanceShortfallWrittenOff(BalanceShortfallWrittenOff $event): void
    {
        unset($this->shortfalls[$event->outstanding->getCurrency()->getCurrencyCode()][$event->orderId->value]);
        $this->claims[$event->orderId->value] = [
            'settled' => $event->settled,
            'released' => true,
            'writtenOff' => $event->reference,
        ];
    }

    protected function applyBalanceChargebackOwedSettled(BalanceChargebackOwedSettled $event): void
    {
        $currency = $event->amount->getCurrency();
        $code = $currency->getCurrencyCode();
        $zero = Money::zero($currency);

        $fromCash = $this->spend($event->amount);
        $this->cashOwedSettled[$event->payment->value][$event->dispute] = ($this->cashOwedSettled[$event->payment->value][$event->dispute]
        ?? $zero)->plus($fromCash);
        $this->owedSettled[$event->payment->value][$event->dispute] = ($this->owedSettled[$event->payment->value][$event->dispute]
        ?? $zero)->plus($event->amount);

        $this->internalHoldings[$code] = $this->internalHoldingFor($currency)->debit($event->amount);
        $this->reduceDebt($event->payment, $event->dispute, $event->amount);
    }

    protected function applyBalanceChargebackOwedPaidElsewhere(BalanceChargebackOwedPaidElsewhere $event): void
    {
        $this->paidElsewhere[$event->payment->value][$event->dispute] = ($this->paidElsewhere[$event->payment->value][$event->dispute] ?? Money::zero(
            $event->amount->getCurrency(),
        ))->plus($event->amount);
        $this->clearances[self::clearanceKey('paid_elsewhere', $event->payment, $event->dispute, $event->reference)] =
            $event->amount;

        $this->reduceDebt($event->payment, $event->dispute, $event->amount);
    }

    protected function applyBalanceChargebackOwedWrittenOff(BalanceChargebackOwedWrittenOff $event): void
    {
        $this->writtenOff[$event->payment->value][$event->dispute] = ($this->writtenOff[$event->payment->value][$event->dispute] ?? Money::zero(
            $event->amount->getCurrency(),
        ))->plus($event->amount);
        $this->clearances[self::clearanceKey('written_off', $event->payment, $event->dispute, $event->reference)] =
            $event->amount;

        $this->reduceDebt($event->payment, $event->dispute, $event->amount);
    }

    /** The customer owes `$paid` less on one recovery; forget the debt once nothing is owed. */
    private function reduceDebt(PaymentId $payment, string $dispute, Money $paid): void
    {
        $currency = $paid->getCurrency();
        $code = $currency->getCurrencyCode();
        $this->owed[$code] = $this->chargebackOwedIn($currency)->minus($paid);

        $key = self::recoveryKey($payment, $dispute);
        $left = $this->debts[$code][$key]['owed']->minus($paid);

        if ($left->isPositive()) {
            $this->debts[$code][$key]['owed'] = $left;

            return;
        }

        unset($this->debts[$code][$key]);
    }

    /** One key per payment and dispute together. */
    private static function recoveryKey(PaymentId $payment, string $dispute): string
    {
        return Json\encode([$payment->value, $dispute]);
    }

    protected function applyBalanceApplicationReversed(BalanceApplicationReversed $event): void
    {
        $currency = $event->amount->getCurrency();
        $code = $currency->getCurrencyCode();

        $this->internalHoldings[$code] = $this->internalHoldingFor($currency)->credit($event->amount);
        $this->appliedByOrder[$event->orderId->value][$code] = $this->appliedByOrder[$event->orderId->value][$code]->minus($event->amount);

        // A reversal gives back cash first, but never more than the order's applications drew.
        $drawn = $this->cashAppliedByOrder[$event->orderId->value][$code] ?? Money::zero($currency);
        $returned = $this->cashFor($currency)->returnedBy($event->amount, $drawn);
        $this->cashAppliedByOrder[$event->orderId->value][$code] = $drawn->minus($returned);
        $this->returnCash($returned);
    }

    protected function applyBalanceGatewayCreditPushed(BalanceGatewayCreditPushed $event): void
    {
        $currency = $event->amount->getCurrency();
        $this->gatewayHoldings[$currency->getCurrencyCode()] = $this->gatewayHoldingFor(
            $currency,
        )->credit($event->amount);

        $this->gatewayCreditsPushed()->record($event->origin);
    }

    protected function applyBalanceGatewayApplicationIngested(BalanceGatewayApplicationIngested $event): void
    {
        $currency = $event->amount->getCurrency();
        $mirror = $this->gatewayHoldingFor($currency);

        // Clamp at zero — the fact is authoritative, but the mirror never goes negative.
        // Drift beyond the mirror is surfaced as a discrepancy fact by the command method.
        $this->gatewayHoldings[$currency->getCurrencyCode()] = $mirror->covers($event->amount)
            ? $mirror->debit($event->amount)
            : BalanceHolding::zero($currency);

        $this->ingestedGatewayEvents[$event->gatewayEventId] = true;
    }

    protected function applyBalanceChargebackRecovered(BalanceChargebackRecovered $event): void
    {
        $currency = $event->recovered->getCurrency();

        $cash = $this->cashFor($currency);
        $fromCash = $cash->recoveredBy(
            $event->recovered,
            $this->internalHoldingFor($currency)->available,
            Iter\contains_key($this->topUpChargesByPayment, $event->payment->value),
        );
        $this->cash[$currency->getCurrencyCode()] = $cash->minus($fromCash);
        $this->cashRecovered[$event->payment->value][$event->dispute] = $fromCash;

        // A balance that held nothing gives up nothing, and a holding refuses a zero debit.
        if ($event->recovered->isPositive()) {
            $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor(
                $currency,
            )->debit($event->recovered);
        }

        $this->owed[$currency->getCurrencyCode()] = $this->chargebackOwedIn($currency)->plus($event->outstanding);
        $this->recoveries[$event->payment->value][$event->dispute] = $event;

        if ($event->outstanding->isPositive()) {
            $this->debts[$currency->getCurrencyCode()][self::recoveryKey($event->payment, $event->dispute)] = [
                'payment' => $event->payment,
                'dispute' => $event->dispute,
                'owed' => $event->outstanding,
            ];
        }

        $code = $currency->getCurrencyCode();
        $spread = CustomerBalancePolicy::chargebackAcrossTopUps(
            $this->topUpsFundedBy($event->payment, $currency),
            $event->recovered->plus($event->outstanding),
        );
        $this->recoveredTopUps[$event->payment->value][$event->dispute] = $spread;

        foreach ($spread as $key => $claim) {
            $this->topUps[$key][$code] = $this->topUps[$key][$code]->afterChargeback($claim);
        }
    }

    protected function applyBalanceChargebackRecoveryRestored(BalanceChargebackRecoveryRestored $event): void
    {
        $currency = $event->restored->getCurrency();

        if ($event->restored->isPositive()) {
            $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor(
                $currency,
            )->credit($event->restored);
        }

        $this->owed[$currency->getCurrencyCode()] = $this->chargebackOwedIn($currency)->minus($event->cleared);
        $this->restoredRecoveries[$event->payment->value][$event->dispute] = true;
        unset($this->debts[$currency->getCurrencyCode()][self::recoveryKey($event->payment, $event->dispute)]);

        // What the recovery took, and what later credit paid towards its debt, come back as
        // the card cash each of them drew.
        $this->returnCash($this->cashRecovered[$event->payment->value][$event->dispute] ?? Money::zero($currency));
        $this->returnCash($this->cashOwedSettled[$event->payment->value][$event->dispute] ?? Money::zero($currency));

        // Undo exactly what the recovery took from each charge.
        $code = $currency->getCurrencyCode();

        foreach ($this->recoveredTopUps[$event->payment->value][$event->dispute] ?? [] as $key => $claim) {
            $this->topUps[$key][$code] = $this->topUps[$key][$code]->afterRestoration($claim);
        }
    }

    /**
     * The top-ups a payment funded on this balance in one currency, in the order they
     * were first credited.
     *
     * @return array<string, TopUpFunding>
     */
    private function topUpsFundedBy(PaymentId $payment, Currency $currency): array
    {
        $funded = [];

        foreach (Vec\keys($this->topUpChargesByPayment[$payment->value] ?? []) as $key) {
            $topUp = $this->topUps[$key][$currency->getCurrencyCode()] ?? null;

            if ($topUp !== null) {
                $funded[$key] = $topUp;
            }
        }

        return $funded;
    }

    protected function applyBalanceMirrorDiscrepancyDetected(BalanceMirrorDiscrepancyDetected $event): void
    {
        // A pure audit fact — the mirror is not corrected here.
    }

    protected function applyBalanceWithdrawalRequested(BalanceWithdrawalRequested $event): void
    {
        $cash = $this->takeCash($event->amount);
        $currency = $event->amount->getCurrency();
        $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor(
            $currency,
        )->debit($event->amount);

        $this->withdrawals[$event->withdrawal->value] = [
            'request' => new WithdrawalRequest($event->amount, $event->charge),
            'state' => WithdrawalState::Requested,
            'gatewayRef' => null,
            'paid' => null,
            'cash' => $cash,
        ];
    }

    protected function applyBalanceWithdrawalSubmitted(BalanceWithdrawalSubmitted $event): void
    {
        $withdrawal = $this->withdrawals[$event->withdrawal->value];
        $withdrawal['state'] = WithdrawalState::SubmittedToGateway;
        $withdrawal['gatewayRef'] = $event->gatewayRef;

        $this->withdrawals[$event->withdrawal->value] = $withdrawal;
    }

    protected function applyBalanceWithdrawalPaid(BalanceWithdrawalPaid $event): void
    {
        $withdrawal = $this->withdrawals[$event->withdrawal->value];
        $withdrawal['state'] = WithdrawalState::Paid;
        $withdrawal['paid'] = ['transaction' => $event->transaction, 'at' => $event->paidAt];

        $this->withdrawals[$event->withdrawal->value] = $withdrawal;
    }

    protected function applyBalanceWithdrawalFailed(BalanceWithdrawalFailed $event): void
    {
        $withdrawal = $this->withdrawals[$event->withdrawal->value];
        $amount = $withdrawal['request']->amount;
        $currency = $amount->getCurrency();

        $this->internalHoldings[$currency->getCurrencyCode()] = $this->internalHoldingFor($currency)->credit($amount);
        $this->returnCash($withdrawal['cash']);

        $withdrawal['state'] = WithdrawalState::Failed;
        $this->withdrawals[$event->withdrawal->value] = $withdrawal;
    }
}
