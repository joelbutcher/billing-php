<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

/**
 * Provider-neutral reason attached to a change to a gateway-held customer balance
 * through {@see SupportsCustomerBalance}. It mirrors the CustomerBalance context's
 * credit sources without importing them, so the port depends on no context.
 */
enum BalanceReason: string
{
    case Overpayment = 'overpayment';
    case RefundToBalance = 'refund_to_balance';
    case Goodwill = 'goodwill';
    case CreditNote = 'credit_note';
    case BalanceApplication = 'balance_application';
    case Other = 'other';
}
