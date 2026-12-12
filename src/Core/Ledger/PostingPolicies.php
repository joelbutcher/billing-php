<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\PostingPolicy;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Chooses the {@see PostingPolicy} for each transaction type: one fallback for
 * every type, with optional per-type overrides. Immutable: override() returns a
 * new registry rather than changing this one.
 *
 * ```php
 * $policies = PostingPolicies::default()->override(new Commission(), $myCommissionPolicy);
 *
 * $entry = $policies->post($transaction, $accounts);
 * ```
 */
final readonly class PostingPolicies
{
    /**
     * @param array<non-empty-string, PostingPolicy> $overrides keyed by {@see TransactionType::wireName()}
     */
    private function __construct(
        private PostingPolicy $fallback,
        private array $overrides,
    ) {}

    /**
     * The {@see DefaultPostingPolicy} for every type.
     */
    public static function default(): self
    {
        return new self(new DefaultPostingPolicy(), []);
    }

    /**
     * Your own policy for every type that has no override.
     */
    public static function withFallback(PostingPolicy $fallback): self
    {
        return new self($fallback, []);
    }

    /**
     * Replaces the policy for one type. Overrides are keyed by the type's wire
     * name rather than the instance, so every instance of a type (the one you
     * registered, one a factory created, one replay decoded) finds the same policy.
     */
    public function override(TransactionType $type, PostingPolicy $policy): self
    {
        return new self($this->fallback, [...$this->overrides, $type->wireName() => $policy]);
    }

    public function policyFor(TransactionType $type): PostingPolicy
    {
        return $this->overrides[$type->wireName()] ?? $this->fallback;
    }

    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry
    {
        return $this->policyFor($transaction->type)->post($transaction, $accounts);
    }
}
