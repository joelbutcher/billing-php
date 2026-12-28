<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Core\Ledger\LenderStatementNet;
use JoelButcher\Ledger\Contracts\TransactionId;
use Psl\Iter;
use Psl\Vec;

/**
 * The pure reconciliation of one lender statement against the lender facts the ledger
 * already holds. It queries nothing, reads no clock and generates no id: the net
 * transaction's id is passed in, and everything known arrives in {@see LenderStatementFacts}.
 *
 * Each known fact must belong to the statement's lender, so a line is found by its
 * reference id alone: the provider is already the lender on both sides, and the reference
 * type is the consumer's own label for the fact, which a statement need not repeat. A line
 * is the lender's single figure for one resource, so two facts sharing a reference id (an
 * early ending that refunds the lender and claws back an advance under one reference) are
 * summed under it before the line is compared.
 *
 * Every line lands in exactly one bucket: matched when its signed figure equals the known
 * facts' sum, an amount mismatch when the reference is known but the figure differs, or an
 * unmatched line when nothing carries the reference. None is silently dropped, and a line
 * that moves a different figure never passes as matched. This deliberately differs from
 * Settlement, where a mismatched line is still matched because it owes its fee fact; a
 * statement line has no such side effect, so matching it would only hide the disagreement.
 *
 * The declared net is booked whatever the discrepancies say: that money really moved, and
 * the disagreement is raised beside it rather than instead of it.
 */
final class LenderStatementReconciliation
{
    /**
     * Reconcile the statement and return what the LenderStatement aggregate should record.
     *
     * Call this before recording anything: the refusals below run first, so a refusal
     * leaves the aggregate untouched.
     *
     * @throws InvalidArgumentException when a known transaction is another lender's, is in another
     *     currency, is not a lender advance fact, or is handed in twice (broken wiring)
     */
    public static function reconcile(
        LenderStatementId $id,
        LenderStatementReport $report,
        TransactionId $netTransactionId,
        LenderStatementFacts $facts,
    ): LenderStatementReconciliationResult {
        self::assertReconcilable($report, $facts);

        /** @var list<LenderStatementLine> $matched */
        $matched = [];

        /** @var list<LenderStatementDiscrepancy> $discrepancies */
        $discrepancies = [];

        foreach ($report->lines as $line) {
            $known = Vec\filter(
                $facts->known,
                static fn(Transaction $transaction): bool => $transaction->externalRef->id === $line->reference->id,
            );

            if ($known === []) {
                $discrepancies[] = LenderStatementDiscrepancy::unmatchedLine($line);

                continue;
            }

            $ledger = self::signedTotal($known, $report->net);

            if (!$line->amount->isEqualTo($ledger)) {
                $discrepancies[] = LenderStatementDiscrepancy::amountMismatch($line, $ledger);

                continue;
            }

            $matched[] = $line;
        }

        // Last, and deliberately: everything wrong WITH a line is raised before the
        // statement's own arithmetic.
        if (!$report->linesTotal()->isEqualTo($report->net)) {
            $discrepancies[] = LenderStatementDiscrepancy::netMismatch($report->net, $report->linesTotal());
        }

        return new LenderStatementReconciliationResult(
            $matched,
            $discrepancies,
            LenderStatementNet::fromStatement($netTransactionId, $id, $report)->transaction(),
        );
    }

    /**
     * Refuse a known transaction the statement cannot be reconciled against, before anything is built.
     *
     * Each is the caller wiring the facts wrongly, not a business outcome, so it is an exception
     * rather than a discrepancy. A transaction of another lender would be found by its reference id
     * alone and could settle a line it has nothing to do with; one in another currency could not be
     * summed with the line; one outside the lender advance types has no direction to sum by; and the
     * same transaction handed in twice would be summed twice and raise a false amount mismatch.
     *
     * @throws InvalidArgumentException
     */
    private static function assertReconcilable(LenderStatementReport $report, LenderStatementFacts $facts): void
    {
        foreach ($facts->known as $transaction) {
            if (!$transaction->externalRef->provider->equals($report->lender)) {
                throw new InvalidArgumentException('Every known transaction must belong to the statement lender.');
            }

            if (
                $transaction->money->getCurrency()->getCurrencyCode() !== $report->net->getCurrency()->getCurrencyCode()
            ) {
                throw new InvalidArgumentException('Every known transaction must share the statement currency.');
            }

            if (self::paidByLender($transaction->type) === null) {
                throw new InvalidArgumentException('A known transaction must be a lender advance fact.');
            }
        }

        $ids = Vec\map($facts->known, static fn(Transaction $transaction): string => $transaction->id->value);

        if (Iter\count(Vec\unique($ids)) !== Iter\count($ids)) {
            throw new InvalidArgumentException('Every known transaction must be distinct.');
        }
    }

    /**
     * The sum of these facts signed from the business's side, as a statement line is:
     * positive when the lender pays the business, negative when the business owes the lender.
     *
     * @param list<Transaction> $known the facts sharing one reference id, already vetted by {@see assertReconcilable()}
     */
    private static function signedTotal(array $known, Money $net): Money
    {
        $total = Money::zero($net->getCurrency());

        foreach ($known as $transaction) {
            $total = self::paidByLender($transaction->type)
                ? $total->plus($transaction->money)
                : $total->minus($transaction->money);
        }

        return $total;
    }

    /**
     * Which way a fact moves money: true when the lender pays the business, false when the business
     * owes the lender, and null for a type a statement does not settle.
     *
     * Mapped by class rather than by the type's ledger direction: every one of these is a forward
     * posting, so that direction says nothing about who pays whom.
     */
    private static function paidByLender(TransactionType $type): ?bool
    {
        return match ($type::class) {
            LenderAdvance::class, Commission::class => true,
            AdvanceClawback::class, CommissionClawback::class, RefundToLender::class => false,
            default => null,
        };
    }
}
