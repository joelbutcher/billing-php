<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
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
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use Psl\Iter;
use Psl\Regex;
use Psl\Vec;

/**
 * The registry replay uses to turn a stored wire name back into the
 * {@see TransactionType} it names.
 *
 * It follows {@see \JoelButcher\Billing\Core\Shared\EventNames} deliberately,
 * because the risk is the same one: a wire name is written into stored events
 * forever, so every way of getting the mapping wrong fails at construction
 * rather than surfacing as an unreadable stream months later:
 *
 * - a name that is not lower_snake_case (a typo would otherwise be a valid,
 *   permanent identifier nobody meant to mint);
 * - one type class registered twice, which would make its name ambiguous;
 * - two types claiming one name, which would make replay pick between them;
 * - a name the core has retired, which stored facts may still carry with its old
 *   meaning.
 *
 * Looking up a name nothing registers throws too: stored data is never wrong
 * about its own wire names, so an unknown one means the build lost a type.
 *
 * It guards the write side as well as the read side ({@see wireNameOf()}).
 * {@see TransactionType} is an open interface, so without that a type could be
 * recorded that replay then cannot read back — or, worse, reads back as a
 * different type that shares its name and posts the other way.
 *
 * You can add types of your own with {@see register()}, once, at boot. Their wire
 * names must start with {@see RESERVED_PREFIX}, which the core never uses, so no
 * name you choose can collide with one the core ships now or adds later.
 */
final class TransactionTypeNames
{
    /**
     * The prefix every wire name you register must start with. The core never
     * ships a name that starts with it.
     */
    public const string RESERVED_PREFIX = 'x_';

    /**
     * Wire names the core no longer registers. None is ever
     * registered again, by the core or by you: a stored fact may still carry one,
     * and a new type under it would read that fact back as something it never was.
     *
     * @var list<non-empty-string>
     */
    public const array RETIRED = [
        'adjustment',
        'finance_settlement',
        'clawback',
        'remittance',
    ];

    /** {@see default()}, once built. A readonly class cannot hold it, hence the per-property readonly below. */
    private static ?self $default = null;

    /**
     * Anchored with `\z`, not `$`: in PCRE `$` also matches before a final
     * newline, so `"fee\n"` would pass and become a permanent identifier that
     * never equals `fee`.
     */
    private const string NAME_PATTERN = '/^[a-z]+(_[a-z]+)*\z/';

    /** {@see NAME_PATTERN} behind {@see RESERVED_PREFIX}. */
    private const string REGISTERED_NAME_PATTERN = '/^x_[a-z]+(_[a-z]+)*\z/';

    /**
     * @param array<non-empty-string, TransactionType> $types keyed by wire name
     */
    private function __construct(
        private readonly array $types,
    ) {}

    /**
     * @throws InvalidArgumentException on a malformed or retired name, a duplicated class or a duplicated name (programmer error)
     */
    public static function of(TransactionType ...$types): self
    {
        /** @var array<non-empty-string, TransactionType> $byName */
        $byName = [];

        /** @var array<class-string, non-empty-string> $classes */
        $classes = [];

        foreach ($types as $type) {
            $name = $type->wireName();
            $class = $type::class;

            if (!Regex\matches($name, self::NAME_PATTERN)) {
                throw new InvalidArgumentException(
                    "Transaction type wire name \"{$name}\" for {$class} must be a lower_snake_case name.",
                );
            }

            if (Iter\contains(self::RETIRED, $name)) {
                throw new InvalidArgumentException(
                    "Transaction type wire name \"{$name}\" for {$class} is retired and can never be registered again.",
                );
            }

            // The two markers name opposite sides of the posting as the income side, and
            // opposite meanings for a positive tax code, so a type cannot be both.
            if ($type instanceof RecordsSupply && $type instanceof ReversesSupply) {
                throw new InvalidArgumentException(
                    "Transaction type \"{$name}\" ({$class}) implements both RecordsSupply and ReversesSupply; "
                    . 'a type either adds to a supply or undoes one, never both.',
                );
            }

            if (Iter\contains_key($classes, $class)) {
                throw new InvalidArgumentException("Transaction type {$class} is registered more than once.");
            }

            if (Iter\contains_key($byName, $name)) {
                $claimant = $byName[$name]::class;

                throw new InvalidArgumentException(
                    "Transaction type wire name \"{$name}\" is claimed by both {$claimant} and {$class}.",
                );
            }

            $byName[$name] = $type;
            $classes[$class] = $name;
        }

        return new self($byName);
    }

    /**
     * The registry the ledger records against and replay reads through: every type
     * the core ships, plus any you have added with {@see register()}. A wire name,
     * once recorded, stays registered here for as long as any stored fact may
     * carry it.
     *
     * Built and validated once per process, then shared: replay resolves a name
     * for every transaction fact it reads, and the registry is immutable and its
     * types stateless, so rebuilding it per lookup would only repeat the same
     * allocations and checks for every type.
     */
    public static function default(): self
    {
        return self::$default ??= self::of(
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
        );
    }

    /**
     * Add your own types to {@see default()}, so the ledger records them and replay
     * reads them back. Call it once at boot, before anything records or replays a
     * transaction of these types.
     *
     * It only ever adds. A type already registered is left as it is, so a boot that
     * runs twice in one process is harmless, and a name that could be read back
     * once in a process can always be read back as the same type.
     *
     * @throws InvalidArgumentException when a type cannot be added (see {@see extend()}) (programmer error)
     */
    public static function register(TransactionType ...$types): void
    {
        self::$default = self::default()->extend(...$types);
    }

    /**
     * A registry holding this one's types plus these. Each added wire name must
     * start with {@see RESERVED_PREFIX}. A type already registered under the same
     * name is skipped.
     *
     * @throws InvalidArgumentException on a name without the prefix, a name registered to another type,
     *                                  or a type already registered under another name (programmer error)
     */
    public function extend(TransactionType ...$types): self
    {
        $added = [];

        foreach ($types as $type) {
            $name = $type->wireName();
            $class = $type::class;

            if (!Regex\matches($name, self::REGISTERED_NAME_PATTERN)) {
                throw new InvalidArgumentException(
                    "Transaction type wire name \"{$name}\" for {$class} must be a lower_snake_case name "
                    . 'starting with "'
                    . self::RESERVED_PREFIX
                    . '".',
                );
            }

            $registered = $this->types[$name] ?? null;

            if ($registered === null || $registered::class !== $class) {
                $added[] = $type;
            }
        }

        return self::of(...Vec\values($this->types), ...$added);
    }

    /**
     * @throws UnsupportedTransactionType when no type is registered under the name, or the name is retired (programmer error)
     */
    public function named(string $wireName): TransactionType
    {
        if (Iter\contains(self::RETIRED, $wireName)) {
            throw UnsupportedTransactionType::retiredWireName($wireName);
        }

        return $this->types[$wireName] ?? throw UnsupportedTransactionType::unknownWireName($wireName);
    }

    /**
     * The wire name to record a fact of this type under, returned only once the
     * registry confirms that {@see named()} resolves it back to this type's class.
     *
     * Encoding must ask this rather than read {@see TransactionType::wireName()}
     * directly: the round trip is only safe if the write is checked against the
     * same registry the read uses, and a missed registration or a name collision
     * then fails in the first test that records the type, not on the first replay
     * of permanent history.
     *
     * Encoding is the backstop, not the guard: it runs when a message is
     * serialized, after the aggregate has recorded it. The ledger asks first, in
     * {@see LedgerPolicy::assertCanRecordTransaction()}, so a refused type leaves
     * nothing recorded.
     *
     * @return non-empty-string
     *
     * @throws UnsupportedTransactionType when the name is unregistered or registered to another type (programmer error)
     */
    public function wireNameOf(TransactionType $type): string
    {
        $wireName = $type->wireName();
        $registered = $this->types[$wireName] ?? throw UnsupportedTransactionType::unregisteredType(
            $type::class,
            $wireName,
        );

        if ($registered::class !== $type::class) {
            throw UnsupportedTransactionType::wireNameClaimedByAnotherType($type::class, $wireName, $registered::class);
        }

        return $wireName;
    }
}
