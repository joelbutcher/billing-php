<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Adjustment;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Clawback;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\FinanceSettlement;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Remittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalancePayout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecoveryReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PriceReduction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ShortfallWaiver;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionTypePackage;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use Psl\Vec;

/**
 * Billing's transaction types, as the package it registers with the ledger: the
 * types it ships, the wire names it has retired, and {@see BillingTransactionCodec},
 * which stores every fact of them in billing's shape.
 *
 * Billing registers it from `bootstrap/ledger.php`, a file in Composer's
 * `autoload.files`, so it is in the ledger's registry before any code can record
 * or replay a billing fact, with no boot call to forget. Registering it again is
 * harmless.
 */
final readonly class BillingTransactionTypes implements TransactionTypePackage
{
    /** The name the ledger reports as the owner of billing's wire names. */
    public const string NAME = 'joelbutcher/billing';

    /**
     * @param list<TransactionType> $types
     */
    private function __construct(
        private array $types,
    ) {}

    /**
     * Every type billing ships. A wire name, once recorded, stays here for as long
     * as any stored fact may carry it.
     */
    public static function shipped(): self
    {
        return new self([
            new Charge(),
            new Refund(),
            new Fee(),
            new Payout(),
            new Chargeback(),
            new ChargebackReversal(),
            new AdditionalCharge(),
            new BalanceCredit(),
            new BalanceDebit(),
            new LenderAdvance(),
            new AdvanceClawback(),
            new Commission(),
            new PrincipalRemittance(),
            new DisputeFee(),
            new WriteOff(),
            new GoodwillCredit(),
            new CreditNote(),
            new RefundToBalance(),
            new FeeReversal(),
            new PayoutReversal(),
            new TransferToOperating(),
            new TransferFromOperating(),
            new BalancePayout(),
            new ChargebackRecovery(),
            new ChargebackRecoveryReversal(),
            new PrincipalTaxRemittance(),
            new WriteOffReversal(),
            new LenderSettlement(),
            new RefundToLender(),
            new CommissionClawback(),
            new PriceReduction(),
            new RefundReversal(),
            new LenderPayment(),
            new ShortfallWaiver(),
        ]);
    }

    /**
     * A package of only these types, with billing's retired names and codec, for
     * {@see TransactionTypeNames::of()}.
     */
    public static function of(TransactionType ...$types): self
    {
        return new self(Vec\values($types));
    }

    /**
     * Add {@see shipped()} to the ledger's global registry.
     *
     * @throws \InvalidArgumentException when another registrant already holds one of billing's wire names
     *     (programmer error)
     */
    public static function register(): void
    {
        TransactionTypeRegistry::registerPackage(self::shipped());
    }

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<TransactionType>
     */
    public function types(): array
    {
        return $this->types;
    }

    /**
     * The four names of {@see TransactionTypeNames::RETIRED}, each as a type that can
     * be read but has no posting of its own.
     *
     * @return list<TransactionType>
     */
    public function retired(): array
    {
        return [new Adjustment(), new FinanceSettlement(), new Clawback(), new Remittance()];
    }

    public function codec(): TransactionCodec
    {
        return new BillingTransactionCodec();
    }
}
