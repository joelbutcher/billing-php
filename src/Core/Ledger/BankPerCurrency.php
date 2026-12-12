<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;

/**
 * A payout bank per currency. The core ships this routing because the constraint
 * is physical: a GBP payout cannot land in a EUR account, whatever the business
 * would prefer.
 *
 * ```php
 * $routing = new BankPerCurrency(['GBP' => 'acme_bank_gbp'])->route('EUR', 'acme_bank_eur');
 * $policy = new DefaultPostingPolicy($routing);
 * ```
 *
 * There is deliberately no fallback account: a payout in an unrouted currency
 * throws {@see UnroutablePayout}. Anything richer than currency (reserve versus
 * operating, one account per connected seller) is a business arrangement, so
 * write your own {@see PayoutBankRouting} for it.
 */
final readonly class BankPerCurrency implements PayoutBankRouting
{
    /** @var array<non-empty-string, non-empty-string> */
    private array $banks;

    /**
     * @param array<string, string> $banks currency code => bank reference
     */
    public function __construct(array $banks = [])
    {
        $validated = [];

        foreach ($banks as $currencyCode => $bank) {
            if ($bank === '') {
                throw new InvalidArgumentException('A payout bank reference cannot be empty.');
            }

            if ($currencyCode === '') {
                throw new InvalidArgumentException('A payout routing currency cannot be empty.');
            }

            $validated[$currencyCode] = $bank;
        }

        $this->banks = $validated;
    }

    /**
     * Adds one route, returning a new routing. Immutable so a routing handed to
     * one posting policy cannot be widened by whoever configures the next.
     */
    public function route(string $currencyCode, string $bank): self
    {
        return new self([...$this->banks, $currencyCode => $bank]);
    }

    public function bankFor(Transaction $payout): string
    {
        $currency = $payout->money->getCurrency()->getCurrencyCode();

        return $this->banks[$currency] ?? throw UnroutablePayout::forCurrency($currency);
    }
}
