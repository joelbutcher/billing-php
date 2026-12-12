<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * The classification of a ledger account. Backing values are permanent wire
 * identifiers stored in serialized journal-entry payloads, so a case may be
 * added but never renamed.
 *
 * `ContraIncome` covers accounts that reduce income (refunds, chargebacks,
 * clawbacks); it is modelled distinctly from `Expense` so revenue-net-of-refunds
 * reporting falls out of the chart without inference.
 */
enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Income = 'income';
    case Expense = 'expense';
    case ContraIncome = 'contra_income';
}
