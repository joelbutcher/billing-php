<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes\Adjustment;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Core\Ledger\BillingTransactionCodec;
use JoelButcher\Billing\Core\Ledger\BillingTransactionTypes;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\ChargeOrCredit;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\PriceMatchCredit;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\ResetsTransactionTypes;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\TransactionType as LedgerTransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;
use Psl\Vec;

#[CoversClass(TransactionTypeNames::class)]
#[CoversClass(UnsupportedTransactionType::class)]
final class TransactionTypeNamesTest extends TestCase
{
    use ResetsTransactionTypes;

    #[\Override]
    protected function tearDown(): void
    {
        // register() changes the process-wide registry; every other test expects billing's own.
        self::resetTransactionTypes();
    }

    #[Test]
    public function noTypeTheCoreShipsCarriesTheReservedPrefixOrARetiredName(): void
    {
        foreach (self::coreNames() as $name) {
            self::assertStringStartsNotWith(TransactionTypeNames::RESERVED_PREFIX, $name);
            self::assertNotContains($name, TransactionTypeNames::RETIRED);
        }
    }

    #[Test]
    public function theRetiredNamesStayReserved(): void
    {
        self::assertSame(
            [
                'adjustment',
                'finance_settlement',
                'clawback',
                'remittance',
            ],
            TransactionTypeNames::RETIRED,
        );
        self::assertSame('x_', TransactionTypeNames::RESERVED_PREFIX);
        self::assertSame(TransactionTypeNames::RETIRED, Vec\map(BillingTransactionTypes::shipped()->retired(), static fn(
            LedgerTransactionType $type,
        ): string => $type->wireName()));
    }

    /**
     * The ledger reads a retired type's stored facts back and refuses new ones, so
     * a retired name resolves to the type that holds it rather than failing.
     */
    #[Test]
    public function aRetiredNameReadsBackAsTheTypeThatHoldsIt(): void
    {
        self::assertInstanceOf(Adjustment::class, TransactionTypeNames::default()->named('adjustment'));
        self::assertSame(BillingTransactionTypes::NAME, TransactionTypeRegistry::global()->ownerOf('adjustment'));
    }

    #[Test]
    public function aRetiredNameCanNeverBeRegisteredAgain(): void
    {
        $type = self::typeNamed('adjustment');

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "adjustment" for '
            . $type::class
            . ' is retired by joelbutcher/billing and can never be registered again.',
        );

        TransactionTypeNames::of($type);
    }

    #[Test]
    public function registeringATypeAddsItToTheDefaultRegistryAlongsideTheCoreTypes(): void
    {
        $type = self::typeNamed('x_incentive');
        $before = TransactionTypeNames::default();

        TransactionTypeNames::register($type);

        self::assertSame($type, TransactionTypeNames::default()->named('x_incentive'));
        self::assertSame('x_incentive', TransactionTypeNames::default()->wireNameOf(self::typeNamed('x_incentive')));
        self::assertInstanceOf(Charge::class, TransactionTypeNames::default()->named('charge'));
        self::assertSame(TransactionTypeNames::default(), TransactionTypeNames::default());
        self::assertNotSame($before, TransactionTypeNames::default());

        $this->expectException(LedgerUnsupportedTransactionType::class);

        $before->named('x_incentive');
    }

    #[Test]
    public function registeringTheSameTypesAgainChangesNothing(): void
    {
        TransactionTypeNames::register(self::typeNamed('x_incentive'), self::otherTypeNamed('x_bonus'));
        TransactionTypeNames::register(self::typeNamed('x_incentive'));
        TransactionTypeNames::register(self::typeNamed('x_incentive'), self::otherTypeNamed('x_bonus'));

        self::assertSame('x_incentive', TransactionTypeNames::default()->named('x_incentive')->wireName());
        self::assertSame('x_bonus', TransactionTypeNames::default()->named('x_bonus')->wireName());
        self::assertSame('application', TransactionTypeRegistry::global()->ownerOf('x_incentive'));
    }

    #[Test]
    public function registeringKeepsEveryTypeRegisteredBefore(): void
    {
        TransactionTypeNames::register(self::typeNamed('x_incentive'));
        TransactionTypeNames::register(self::otherTypeNamed('x_bonus'));

        self::assertSame('x_incentive', TransactionTypeNames::default()->named('x_incentive')->wireName());
        self::assertSame('x_bonus', TransactionTypeNames::default()->named('x_bonus')->wireName());
    }

    #[Test]
    public function extendingLeavesTheRegistryItExtendsAsItWas(): void
    {
        $base = TransactionTypeNames::of(new Charge());
        $extended = $base->extend(self::typeNamed('x_incentive'));

        self::assertSame('x_incentive', $extended->named('x_incentive')->wireName());
        self::assertInstanceOf(Charge::class, $extended->named('charge'));

        $this->expectException(LedgerUnsupportedTransactionType::class);

        $base->named('x_incentive');
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function namesWithoutTheReservedPrefix(): iterable
    {
        yield 'a plain name' => ['incentive_paid'];
        yield 'a core name' => ['charge'];
        yield 'the prefix in the middle' => ['my_x_incentive'];
    }

    #[Test]
    #[DataProvider('namesWithoutTheReservedPrefix')]
    public function aTypeYouAddMustCarryTheReservedPrefix(string $name): void
    {
        /** @var non-empty-string $name */
        $type = self::typeNamed($name);

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Transaction type wire name \"{$name}\" for " . $type::class . ' must start with "x_"',
        );

        TransactionTypeNames::default()->extend($type);
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function malformedNamesAfterThePrefix(): iterable
    {
        yield 'the prefix alone' => ['x_'];
        yield 'upper case after the prefix' => ['x_Incentive'];
        yield 'a doubled underscore after the prefix' => ['x__incentive'];
        yield 'a trailing newline' => ["x_incentive\n"];
        yield 'leading text' => [' x_incentive'];
    }

    #[Test]
    #[DataProvider('malformedNamesAfterThePrefix')]
    public function aTypeYouAddMustBeLowerSnakeCaseAfterThePrefix(string $name): void
    {
        /** @var non-empty-string $name */
        $type = self::typeNamed($name);

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            "Transaction type wire name \"{$name}\" for " . $type::class . ' must be a lower_snake_case name.',
        );

        TransactionTypeNames::default()->extend($type);
    }

    #[Test]
    public function aTypeYouAddCannotTakeANameRegisteredToAnotherType(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage('Transaction type wire name "x_incentive" is claimed by both ');

        TransactionTypeNames::register(self::typeNamed('x_incentive'));
        TransactionTypeNames::register(self::otherTypeNamed('x_incentive'));
    }

    #[Test]
    public function aTypeYouAddCannotBeRegisteredUnderASecondName(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(' is registered more than once, under "x_incentive" and "x_bonus".');

        TransactionTypeNames::register(self::typeNamed('x_incentive'));
        TransactionTypeNames::register(self::typeNamed('x_bonus'));
    }

    #[Test]
    public function aTypeThatBothRecordsAndReversesASupplyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Transaction type "x_charge_or_credit" ('
            . ChargeOrCredit::class
            . ') implements both RecordsSupply and ReversesSupply; a type either adds to a supply or undoes one, '
            . 'never both.',
        );

        TransactionTypeNames::of(new ChargeOrCredit());
    }

    #[Test]
    public function aTypeYouRegisterCannotBothRecordAndReverseASupply(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('implements both RecordsSupply and ReversesSupply');

        TransactionTypeNames::register(new ChargeOrCredit());
    }

    /**
     * Only a type carrying both markers is refused: one that only adds to a supply,
     * or only undoes part of one, is an ordinary taxable type.
     */
    #[Test]
    public function aTypeThatOnlyRecordsOrOnlyReversesASupplyIsAccepted(): void
    {
        $names = TransactionTypeNames::of(new AdditionalCharge())->extend(new PriceMatchCredit());

        self::assertInstanceOf(AdditionalCharge::class, $names->named('additional_charge'));
        self::assertInstanceOf(PriceMatchCredit::class, $names->named('x_price_match_credit'));
    }

    #[Test]
    public function aTypeYouExtendWithCannotBothRecordAndReverseASupply(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('implements both RecordsSupply and ReversesSupply');

        TransactionTypeNames::default()->extend(new ChargeOrCredit());
    }

    /**
     * Composer's autoloader registers billing's types, but a registry that lost
     * them (a test that replaced it, say) must not leave billing unable to read
     * its own facts.
     */
    #[Test]
    public function theDefaultRegistryRegistersBillingsTypesWhenTheLedgerHoldsNone(): void
    {
        self::forgetEveryTransactionType();

        self::assertInstanceOf(Charge::class, TransactionTypeNames::default()->named('charge'));
        self::assertSame(BillingTransactionTypes::NAME, TransactionTypeRegistry::global()->ownerOf('charge'));
    }

    /**
     * Billing's retired names have to be in the registry before yours are checked
     * against them.
     */
    #[Test]
    public function registeringATypeRegistersBillingsTypesFirst(): void
    {
        self::forgetEveryTransactionType();

        TransactionTypeNames::register(self::typeNamed('x_incentive'));

        self::assertSame(BillingTransactionTypes::NAME, TransactionTypeRegistry::global()->ownerOf('adjustment'));
    }

    /**
     * A type registered with the ledger directly, without billing's posting
     * contract, can be stored by the ledger but never posted by billing.
     */
    #[Test]
    public function aNameHeldByATypeWithoutBillingsContractIsRefused(): void
    {
        $type = self::ledgerOnlyTypeNamed('x_ledger_only');
        TransactionTypeRegistry::registerApplication(new BillingTransactionCodec(), $type);

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . $type::class
            . ' under the wire name "x_ledger_only" does not implement '
            . TransactionType::class
            . ', so billing cannot post or store a fact of it.',
        );

        TransactionTypeNames::default()->named('x_ledger_only');
    }

    #[Test]
    public function aRefusedRegistrationLeavesTheDefaultRegistryAsItWas(): void
    {
        TransactionTypeNames::register(self::typeNamed('x_incentive'));
        $before = TransactionTypeNames::default();

        try {
            TransactionTypeNames::register(self::otherTypeNamed('x_bonus'), self::otherTypeNamed('incentive_paid'));
            self::fail('The registration should have been refused.');
        } catch (InvariantViolationException $refusal) {
            self::assertStringContainsString('"incentive_paid"', $refusal->getMessage());
        }

        self::assertSame($before, TransactionTypeNames::default());
    }

    #[Test]
    public function itResolvesEachRegisteredNameToTheTypeRegisteredUnderIt(): void
    {
        $alpha = self::typeNamed('alpha');
        $beta = self::otherTypeNamed('beta');

        $names = TransactionTypeNames::of($alpha, $beta);

        self::assertSame($alpha, $names->named('alpha'));
        self::assertSame($beta, $names->named('beta'));
    }

    #[Test]
    public function theDefaultRegistryIsBuiltOnceAndShared(): void
    {
        // Replay resolves a name per stored fact; rebuilding and re-validating the
        // registry for each one would be pure waste.
        self::assertSame(TransactionTypeNames::default(), TransactionTypeNames::default());
    }

    #[Test]
    public function theDefaultRegistryResolvesEveryBuiltInTypeByItsOwnWireName(): void
    {
        $names = TransactionTypeNames::default();

        foreach ([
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
            new RefundReversal(),
        ] as $type) {
            self::assertInstanceOf($type::class, $names->named($type->wireName()));
        }
    }

    #[Test]
    public function anUnregisteredNameFailsFastNamingWhatWasAskedFor(): void
    {
        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "gamma".');

        TransactionTypeNames::of(self::typeNamed('alpha'))->named('gamma');
    }

    #[Test]
    public function aRegisteredTypeIsRecordedUnderItsOwnWireName(): void
    {
        // A fresh instance, not the registered one: a type is stateless, so any
        // instance of the registered class must pass.
        self::assertSame('fee', TransactionTypeNames::of(new Charge(), new Fee())->wireNameOf(new Fee()));
    }

    #[Test]
    public function aTypeWhoseWireNameIsNotRegisteredCannotBeRecorded(): void
    {
        $type = self::typeNamed('gamma');

        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . $type::class
            . ' cannot be recorded: its wire name "gamma" is not registered, so the '
            . 'fact could not be replayed.',
        );

        TransactionTypeNames::of(self::otherTypeNamed('alpha'))->wireNameOf($type);
    }

    /**
     * The dangerous case: the name *is* registered, so replay would succeed — as
     * the other type, which moves money its own way.
     */
    #[Test]
    public function aTypeWhoseWireNameIsRegisteredToAnotherTypeCannotBeRecorded(): void
    {
        $registered = self::typeNamed('alpha');
        $impostor = self::otherTypeNamed('alpha');

        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . $impostor::class
            . ' cannot be recorded: its wire name "alpha" is registered to '
            . $registered::class
            . ', so the fact would replay as that type.',
        );

        TransactionTypeNames::of($registered)->wireNameOf($impostor);
    }

    #[Test]
    public function anEmptyRegistryResolvesNothing(): void
    {
        $this->expectException(LedgerUnsupportedTransactionType::class);

        TransactionTypeNames::of()->named('alpha');
    }

    /**
     * @return iterable<string, array{non-empty-string}>
     */
    public static function malformedNames(): iterable
    {
        yield 'upper case' => ['Fee'];
        yield 'kebab case' => ['dispute-fee'];
        yield 'dotted like an event name' => ['transaction.fee'];
        yield 'leading underscore' => ['_fee'];
        yield 'trailing underscore' => ['fee_'];
        yield 'doubled underscore' => ['dispute__fee'];
        yield 'digit' => ['fee2'];
        yield 'leading text before a valid name' => [' fee'];
        yield 'trailing text after a valid name' => ['fee '];
        yield 'trailing newline, which a `$` anchor lets through' => ["fee\n"];
    }

    #[Test]
    #[DataProvider('malformedNames')]
    public function aNameThatIsNotLowerSnakeCaseIsRefused(string $name): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage("Transaction type wire name \"{$name}\" for ");
        $this->expectExceptionMessage(' must be a lower_snake_case name.');

        /** @var non-empty-string $name */
        TransactionTypeNames::of(self::typeNamed($name));
    }

    #[Test]
    public function oneTypeClassRegisteredTwiceIsRefusedEvenUnderDifferentNames(): void
    {
        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(' is registered more than once, under "alpha" and "beta".');

        TransactionTypeNames::of(self::typeNamed('alpha'), self::typeNamed('beta'));
    }

    #[Test]
    public function twoTypesClaimingOneNameAreRefused(): void
    {
        $first = self::typeNamed('alpha');
        $second = self::otherTypeNamed('alpha');

        $this->expectException(InvariantViolationException::class);
        $this->expectExceptionMessage(
            'Transaction type wire name "alpha" is claimed by both '
            . $first::class
            . ' (joelbutcher/billing) and '
            . $second::class
            . ' (joelbutcher/billing).',
        );

        TransactionTypeNames::of($first, $second);
    }

    /** @return list<string> */
    private static function coreNames(): array
    {
        return Vec\map(BillingTransactionTypes::shipped()->types(), static fn(
            TransactionType $type,
        ): string => $type->wireName());
    }

    /**
     * Every type this returns is an instance of one anonymous class.
     *
     * @param non-empty-string $wireName
     */
    private static function typeNamed(string $wireName): TransactionType
    {
        return new readonly class($wireName) implements TransactionType {
            /** @param non-empty-string $name */
            public function __construct(
                private string $name,
            ) {}

            public function wireName(): string
            {
                return $this->name;
            }

            public function direction(): Direction
            {
                return Direction::Forward;
            }

            public function forwardPair(PostingContext $context): AccountPair
            {
                throw new LogicException('A registry fixture is never posted.');
            }
        };
    }

    /**
     * A second anonymous class, distinct from {@see typeNamed()}'s.
     *
     * @param non-empty-string $wireName
     */
    private static function otherTypeNamed(string $wireName): TransactionType
    {
        return new readonly class($wireName) implements TransactionType {
            /** @param non-empty-string $name */
            public function __construct(
                private string $name,
            ) {}

            public function wireName(): string
            {
                return $this->name;
            }

            public function direction(): Direction
            {
                return Direction::Reverse;
            }

            public function forwardPair(PostingContext $context): AccountPair
            {
                throw new LogicException('A registry fixture is never posted.');
            }
        };
    }

    /**
     * A type with only the ledger's contract: no accounts to post to.
     *
     * @param non-empty-string $wireName
     */
    private static function ledgerOnlyTypeNamed(string $wireName): LedgerTransactionType
    {
        return new readonly class($wireName) implements LedgerTransactionType {
            /** @param non-empty-string $name */
            public function __construct(
                private string $name,
            ) {}

            public function wireName(): string
            {
                return $this->name;
            }

            public function direction(): Direction
            {
                return Direction::Forward;
            }
        };
    }
}
