<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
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
 * The lender's figure is taken as given: the core does not check it against the advances
 * on the statement. Build one per statement and record {@see transaction()} when it is
 * there.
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
        // Checked before the zero case, so a statement with no reference is refused whichever way it netted.
        if ($statementReference === '') {
            throw new InvalidArgumentException('A lender statement needs a reference.');
        }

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
                )
                : LenderSettlementTransactionFactory::forPayment(
                    $transactionId,
                    $lender,
                    $net->negated(),
                    $statementReference,
                    $at,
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
