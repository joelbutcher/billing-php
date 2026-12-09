<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The pure reconciliation of one settlement report against the ledger facts it is
 * handed. It queries nothing and reads no clock: ids come from the
 * {@see IdGenerator} passed in, and everything known about the ledger arrives in
 * {@see ReconciliationFacts}.
 *
 * Every report line either matches a known transaction or raises an unmatched-line
 * discrepancy, so no line is silently dropped. A matched line still produces its
 * fee fact even when its amount disagrees with the ledger, and the declared payout
 * is recorded even when the lines do not add up to it: that money really moved,
 * and the disagreement is raised beside it rather than instead of it.
 */
final class SettlementReconciliation
{
    /**
     * Reconcile the report and return the facts the Settlement aggregate should record.
     *
     * Call this before recording anything: the type check below runs first, so a
     * refusal leaves the aggregate untouched.
     *
     * @throws UnsupportedTransactionType when a known transaction's type would not replay as itself (broken wiring)
     */
    public static function reconcile(
        SettlementId $settlementId,
        SettlementReport $report,
        IdGenerator $ids,
        ReconciliationFacts $facts,
    ): SettlementReconciliationResult {
        self::assertRecordable($facts);

        $provenance = new Provenance(ProvenanceType::Settlement, $settlementId->value);

        /** @var list<SettlementLine> $matched */
        $matched = [];

        /** @var list<SettlementDiscrepancy> $discrepancies */
        $discrepancies = [];

        /** @var list<Transaction> $fees */
        $fees = [];

        foreach ($report->lines as $line) {
            $ledger = self::knownFor($line->reference, $facts->known);

            if ($ledger === null) {
                $discrepancies[] = SettlementDiscrepancy::unmatchedLine($line);

                continue;
            }

            $matched[] = $line;

            // A matched line still owes its fee fact and its share of the payout:
            // the gateway kept that money whatever the ledger says the charge was.
            // The disagreement is raised alongside, never instead.
            if (!$line->settlesAmount($ledger->money)) {
                $discrepancies[] = SettlementDiscrepancy::amountMismatch($line, $ledger);
            }

            // A fee the gateway kept is a Fee; one it handed back — a negative fee,
            // typically returned with a refund — is a FeeReversal of the magnitude.
            // A zero fee moved no money and is no fact.
            $fee = self::movement(
                $line->fee,
                new Fee(),
                new FeeReversal(),
                $line->reference,
                $provenance,
                $report->settledAt,
                $ids,
            );

            if ($fee->isSome()) {
                $fees[] = $fee->unwrap();
            }
        }

        // The money that reached the bank — or, when the period's refunds and fees
        // outweigh its sales, the money the gateway pulled back out of it.
        $payout = self::movement(
            $report->declaredPayout,
            new Payout(),
            new PayoutReversal(),
            $report->payout,
            $provenance,
            $report->settledAt,
            $ids,
        );

        if (!$report->declaredPayout->isEqualTo($report->expectedPayout())) {
            $discrepancies[] = SettlementDiscrepancy::payoutMismatch(
                $report->declaredPayout,
                $report->expectedPayout(),
            );
        }

        // Last, and deliberately: everything wrong WITH this report is raised before
        // what is missing FROM it.
        foreach ($facts->outstanding as $transaction) {
            if (self::settledBy($report, $transaction)) {
                continue;
            }

            $discrepancies[] = SettlementDiscrepancy::unsettledTransaction($transaction);
        }

        return new SettlementReconciliationResult($matched, $fees, $payout, $discrepancies);
    }

    /**
     * Refuse a known transaction whose type the registry would not decode back to itself.
     *
     * The fee and payout facts this run records are always built-in types, chosen in
     * {@see movement()}. The transactions a discrepancy carries are not: they are the consumer's,
     * handed in through {@see ReconciliationFacts}, and an amount mismatch or an unsettled
     * transaction records one verbatim in `billing.settlement.discrepancy_detected`. Its type would
     * otherwise only be checked against the registry when that event is serialized — after
     * `recordThat()`, with the report and every fact before it already recorded. Asking here,
     * before the aggregate exists, is what lets the refusal leave nothing behind.
     *
     * Every known transaction is checked, not only the ones a discrepancy happens to carry. The
     * ledger refuses to record an unregistered type, so a known transaction of one did not come
     * from the ledger at all: that is broken wiring, and it should fail on the first run rather
     * than on the first report that happens to disagree with that transaction.
     *
     * @throws UnsupportedTransactionType when a known transaction's type would not replay as itself
     */
    private static function assertRecordable(ReconciliationFacts $facts): void
    {
        foreach ($facts->known as $transaction) {
            TransactionTypeNames::default()->wireNameOf($transaction->type);
        }
    }

    /** Does any line of this report settle {@see $transaction}? */
    private static function settledBy(SettlementReport $report, Transaction $transaction): bool
    {
        foreach ($report->lines as $line) {
            if ($line->reference->equals($transaction->externalRef)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ledger fact this line references, or null when none does.
     *
     * The first match wins. A ledger holding two Transactions against one
     * external reference is already a ledger-side defect, and picking between
     * them here would invent an answer the reconciler has no basis for.
     *
     * @param array<array-key, Transaction> $knownTransactions
     */
    private static function knownFor(ExternalRef $reference, array $knownTransactions): ?Transaction
    {
        foreach ($knownTransactions as $known) {
            if ($known->externalRef->equals($reference)) {
                return $known;
            }
        }

        return null;
    }

    /**
     * The fact for a signed amount the report states: the forward type when money
     * moved the usual way, its reversal — over the magnitude — when it moved back,
     * and nothing when it is zero, since a zero amount moved no money.
     *
     * A {@see Transaction} amount is strictly positive and its direction belongs
     * to the type, so the sign is read exactly once, here, into the choice of
     * type. Recording the magnitude under the forward type instead would post a
     * real movement the wrong way round and fork the books from the bank
     * statement — the failure recording the declared payout exists to prevent.
     *
     * @return Option<Transaction>
     */
    private static function movement(
        Money $signed,
        TransactionType $forward,
        TransactionType $reversal,
        ExternalRef $reference,
        Provenance $provenance,
        Instant $occurredAt,
        IdGenerator $ids,
    ): Option {
        if ($signed->isZero()) {
            return None();
        }

        return Some(
            new Transaction(
                TransactionId::fromString($ids->ulid()),
                $signed->isPositive() ? $forward : $reversal,
                $signed->abs(),
                $reference,
                $provenance,
                $occurredAt,
            ),
        );
    }
}
