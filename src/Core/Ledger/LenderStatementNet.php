<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * What a lender's statement came to once everything on it was netted, booked by which
 * way the net went. A positive net is money the lender owes the business, so it is a
 * `lender_settlement`; a negative net is money the business owes the lender, so it is a
 * `lender_payment` for the same figure unsigned; a net of exactly zero moves no money,
 * so it records nothing and says so, for the caller to note the statement as reconciled.
 *
 * The lender's figure is taken as given here: {@see of()} does not check it against the
 * advances on the statement, and books it as a manual entry. {@see fromStatement()} books
 * the net of a `LenderStatement` aggregate with a `lender_statement` provenance pointing
 * back to it, and that aggregate is the path that checks the figure line by line. Build
 * one per statement and record {@see transaction()} when it is there.
 */
final readonly class LenderStatementNet
{
    /**
     * @param Option<Transaction> $transaction
     */
    private function __construct(
        private Option $transaction,
    ) {}

    /**
     * @param Money $net positive when the lender pays the business, negative when the business pays the lender
     *
     * @throws InvalidArgumentException when the statement reference is empty
     */
    public static function of(
        TransactionId $transactionId,
        Provider $lender,
        Money $net,
        string $statementReference,
        Instant $at,
    ): self {
        // Checked before the provenance is built and before the zero case, so a statement with no
        // reference is refused with this message whichever way it netted.
        if ($statementReference === '') {
            throw new InvalidArgumentException('A lender statement needs a reference.');
        }

        return self::book(
            $transactionId,
            $lender,
            $net,
            $statementReference,
            $at,
            new Provenance(ProvenanceType::Manual, $statementReference),
        );
    }

    /**
     * Books the net of a statement the core holds, so the ledger entry points back to the
     * statement it came from. The sign rules are those of {@see of()}; the lender, net,
     * reference and date are the report's own. The report already refuses an empty reference.
     */
    public static function fromStatement(
        TransactionId $transactionId,
        LenderStatementId $statementId,
        LenderStatementReport $report,
    ): self {
        return self::book(
            $transactionId,
            $report->lender,
            $report->net,
            $report->reference,
            $report->issuedAt,
            new Provenance(ProvenanceType::LenderStatement, $statementId->value),
        );
    }

    /**
     * The shared sign rules. The caller has already vouched for a non-empty reference.
     */
    private static function book(
        TransactionId $transactionId,
        Provider $lender,
        Money $net,
        string $statementReference,
        Instant $at,
        Provenance $provenance,
    ): self {
        if ($net->isZero()) {
            return new self(None());
        }

        return new self(Some(
            $net->isPositive()
                ? LenderSettlementTransactionFactory::forSettlement(
                    $transactionId,
                    $lender,
                    $net,
                    $statementReference,
                    $at,
                    $provenance,
                )
                : LenderSettlementTransactionFactory::forPayment(
                    $transactionId,
                    $lender,
                    $net->negated(),
                    $statementReference,
                    $at,
                    $provenance,
                ),
        ));
    }

    /**
     * @return Option<Transaction> none when the statement netted to zero
     */
    public function transaction(): Option
    {
        return $this->transaction;
    }

    public function nettedToZero(): bool
    {
        return $this->transaction->isNone();
    }
}
