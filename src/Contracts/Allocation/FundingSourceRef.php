<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use InvalidArgumentException;

/**
 * An opaque reference to the funding being allocated: a captured payment, a
 * customer-balance application, a lender advance, or a waiver.
 *
 * Allocation compares sources only by their {@see FundingSourceKind} and
 * reference, and never interprets the reference beyond equality, so it needs no
 * knowledge of the Payments or CustomerBalance aggregates. Use the reference your
 * own system already holds for the funding, such as the payment id.
 */
final readonly class FundingSourceRef
{
    public function __construct(
        public FundingSourceKind $kind,
        public string $reference,
    ) {
        if ($reference === '') {
            throw new InvalidArgumentException('A funding source reference cannot be empty.');
        }
    }

    public static function capturedPayment(string $reference): self
    {
        return new self(FundingSourceKind::CapturedPayment, $reference);
    }

    public static function balanceApplication(string $reference): self
    {
        return new self(FundingSourceKind::BalanceApplication, $reference);
    }

    public static function lenderAdvance(string $reference): self
    {
        return new self(FundingSourceKind::LenderAdvance, $reference);
    }

    /**
     * The business choosing not to collect what an order still owes. Not money that
     * arrived: allocate it with `FundingCapacity::exactly($amount)`, and use the
     * reference you gave the waiver's `shortfall_waiver` transaction.
     */
    public static function waiver(string $reference): self
    {
        return new self(FundingSourceKind::Waiver, $reference);
    }

    public function equals(self $other): bool
    {
        return $other->kind === $this->kind && $other->reference === $this->reference;
    }

    /**
     * A stable key for indexing net allocation per funding source, so a reversal
     * can be bounded by what this source allocated.
     *
     * @return non-empty-string
     */
    public function key(): string
    {
        return "{$this->kind->value}:{$this->reference}";
    }
}
