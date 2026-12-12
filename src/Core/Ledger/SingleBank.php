<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\Transaction;

/**
 * One bank account for every payout: the common single-currency, single-account
 * case. It is the default routing of {@see DefaultPostingPolicy}, so if you have
 * one account you configure nothing. With more than one currency, use
 * {@see BankPerCurrency}.
 */
final readonly class SingleBank implements PayoutBankRouting
{
    /** @var non-empty-string */
    public string $reference;

    public function __construct(string $reference = 'default')
    {
        if ($reference === '') {
            throw new InvalidArgumentException('A payout bank reference cannot be empty.');
        }

        $this->reference = $reference;
    }

    public function bankFor(Transaction $payout): string
    {
        return $this->reference;
    }
}
