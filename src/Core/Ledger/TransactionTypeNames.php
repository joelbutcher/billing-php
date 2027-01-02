<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use Psl\Exception\InvariantViolationException;

/**
 * Billing's view of the ledger's {@see TransactionTypeRegistry}: which
 * {@see TransactionType} each wire name means, in billing's own terms.
 *
 * The ledger owns the rules that keep a wire name permanent: every name is
 * lower_snake_case, one class holds one name and one name one class, nobody
 * registers a retired name again, and your own names start with
 * {@see RESERVED_PREFIX} so no name you choose can collide with one billing ships
 * now or adds later. Every way of getting the mapping wrong fails when it is
 * registered rather than surfacing as an unreadable stream months later.
 *
 * Billing adds two rules of its own:
 *
 * - a type that billing records is a billing {@see TransactionType}, which knows
 *   the accounts it posts to, so {@see named()} never hands back a type billing
 *   cannot post;
 * - no type both {@see RecordsSupply} and {@see ReversesSupply}: the two markers
 *   name opposite sides of the posting as the income side.
 *
 * It guards the write side as well as the read side ({@see wireNameOf()}).
 * {@see TransactionType} is an open interface, so without that a type could be
 * recorded that replay then cannot read back — or, worse, reads back as a
 * different type that shares its name and posts the other way.
 *
 * You can add types of your own with {@see register()}, once, at boot. They are
 * stored by {@see BillingTransactionCodec}, in the same shape as billing's own.
 */
final class TransactionTypeNames
{
    /**
     * The prefix every wire name you register must start with. Billing never
     * ships a name that starts with it.
     */
    public const string RESERVED_PREFIX = TransactionTypeRegistry::APPLICATION_PREFIX;

    /**
     * Wire names billing no longer records. None is ever registered again, by
     * billing or by you: a stored fact may still carry one, and a new type under
     * it would read that fact back as something it never was. Each is registered
     * with the ledger as a retired type ({@see BillingTransactionTypes::retired()}),
     * so a fact stored under it still reads back, and recording one is refused.
     *
     * @var list<non-empty-string>
     */
    public const array RETIRED = [
        'adjustment',
        'finance_settlement',
        'clawback',
        'remittance',
    ];

    /** {@see default()}, kept while the global registry it wraps is unchanged. */
    private static ?self $default = null;

    private function __construct(
        private readonly TransactionTypeRegistry $registry,
    ) {}

    /**
     * A registry holding exactly these types, under billing's rules, with billing's
     * retired names. It never touches {@see default()}.
     *
     * @throws InvariantViolationException on a malformed, reserved or retired name, or a duplicated class or name
     *     (programmer error)
     * @throws InvalidArgumentException when a type both records and reverses a supply (programmer error)
     */
    public static function of(TransactionType ...$types): self
    {
        self::assertSupplyMarkers(...$types);

        return new self(TransactionTypeRegistry::empty()->withPackage(BillingTransactionTypes::of(...$types)));
    }

    /**
     * The registry the ledger records against and replay reads through: every type
     * billing ships, plus any you have added with {@see register()}.
     *
     * Billing's types are registered from `bootstrap/ledger.php` when Composer's
     * autoloader starts. Should the global registry not hold them (a test that
     * replaced it, say), this registers them before answering.
     *
     * The same instance is returned for as long as the global registry is
     * unchanged, so asking for it per fact costs a lookup, not a rebuild.
     */
    public static function default(): self
    {
        if (TransactionTypeRegistry::global()->ownerOf('charge') !== BillingTransactionTypes::NAME) {
            BillingTransactionTypes::register();
        }

        $global = TransactionTypeRegistry::global();

        if (self::$default?->registry !== $global) {
            self::$default = new self($global);
        }

        return self::$default;
    }

    /**
     * Add your own types to {@see default()}, so the ledger records them and replay
     * reads them back. Call it once at boot, before anything records or replays a
     * transaction of these types.
     *
     * It only ever adds. A type already registered under the same name is left as
     * it is, so a boot that runs twice in one process is harmless.
     *
     * @throws InvariantViolationException|InvalidArgumentException when a type cannot be added (see
     *     {@see extend()}) (programmer error)
     */
    public static function register(TransactionType ...$types): void
    {
        self::assertSupplyMarkers(...$types);
        self::default();

        TransactionTypeRegistry::registerApplication(new BillingTransactionCodec(), ...$types);
    }

    /**
     * A registry holding this one's types plus these. Each added wire name must
     * start with {@see RESERVED_PREFIX}.
     *
     * @throws InvariantViolationException on a malformed name, a name without the prefix, a retired name, a name
     *     registered to another type, or a type already registered under another name (programmer error)
     * @throws InvalidArgumentException when a type both records and reverses a supply (programmer error)
     */
    public function extend(TransactionType ...$types): self
    {
        self::assertSupplyMarkers(...$types);

        return new self($this->registry->withApplication(new BillingTransactionCodec(), ...$types));
    }

    /**
     * The type a stored wire name means, retired or not.
     *
     * @throws LedgerUnsupportedTransactionType when no type is registered under the name, or it is not a billing
     *     {@see TransactionType} (programmer error)
     */
    public function named(string $wireName): TransactionType
    {
        $type = $this->registry->named($wireName);

        if (!$type instanceof TransactionType) {
            throw UnsupportedTransactionType::notABillingType($type::class, $wireName);
        }

        return $type;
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
     * @return non-empty-string
     *
     * @throws LedgerUnsupportedTransactionType when the name is unregistered or registered to another type
     *     (programmer error)
     */
    public function wireNameOf(TransactionType $type): string
    {
        return $this->registry->wireNameOf($type);
    }

    /**
     * @throws InvalidArgumentException when a type implements both supply markers
     */
    private static function assertSupplyMarkers(TransactionType ...$types): void
    {
        foreach ($types as $type) {
            // The two markers name opposite sides of the posting as the income side, and
            // opposite meanings for a positive tax code, so a type cannot be both.
            if ($type instanceof RecordsSupply && $type instanceof ReversesSupply) {
                throw new InvalidArgumentException(
                    "Transaction type \"{$type->wireName()}\" ("
                    . $type::class
                    . ') implements both RecordsSupply and ReversesSupply; '
                    . 'a type either adds to a supply or undoes one, never both.',
                );
            }
        }
    }
}
