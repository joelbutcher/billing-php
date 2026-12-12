<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use DomainException;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class PrincipalTermsTest extends TestCase
{
    private const int FROM = 1_798_761_600;

    private const int EFFECTIVE_FROM = 1_830_297_600;

    /**
     * @return AggregateScenario<PrincipalTerms>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(
            PrincipalTerms::class,
            PrincipalTermsId::forPrincipal(Provider::fromString('acme')),
        );
    }

    #[Test]
    public function aPrincipalWithNoTermsLeavesEveryCodeToTheAgent(): void
    {
        self::scenario()
            ->thenState(static function (PrincipalTerms $terms): void {
                self::assertSame(TaxSettlement::Agent, $terms->taxSettlementAt('TAX', Instant::of(self::FROM)));
            });
    }

    #[Test]
    public function anElectionIsRecordedAndAnswersFromItsInstant(): void
    {
        self::scenario()
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough('TAX', Instant::of(self::FROM)))
            ->then(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->andState(static function (PrincipalTerms $terms): void {
                self::assertSame(TaxSettlement::Agent, $terms->taxSettlementAt('TAX', Instant::of(self::FROM - 1)));
                self::assertSame(TaxSettlement::Principal, $terms->taxSettlementAt('TAX', Instant::of(self::FROM)));
            });
    }

    #[Test]
    public function aRevocationIsRecordedAndHandsTheCodeBackToTheAgentFromItsInstant(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
            ))
            ->then(new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->andState(static function (PrincipalTerms $terms): void {
                self::assertSame(TaxSettlement::Principal, $terms->taxSettlementAt(
                    'TAX',
                    Instant::of(self::EFFECTIVE_FROM - 1),
                ));
                self::assertSame(TaxSettlement::Agent, $terms->taxSettlementAt(
                    'TAX',
                    Instant::of(self::EFFECTIVE_FROM),
                ));
            });
    }

    #[Test]
    public function aRedeliveredElectionRecordsNothing(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough('TAX', Instant::of(self::FROM)))
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredRevocationRecordsNothing(): void
    {
        self::scenario()
            ->given(
                new TaxPassThroughElected('TAX', Instant::of(self::FROM)),
                new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)),
            )
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function electingACodeAlreadyElectedIsRefused(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
            ))
            ->thenFailsWith(DomainException::class, 'is already settled by the principal');
    }

    #[Test]
    public function revokingACodeNeverElectedIsRefused(): void
    {
        self::scenario()
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough('TAX', Instant::of(self::FROM)))
            ->thenFailsWith(DomainException::class, 'is already settled by the agent');
    }

    #[Test]
    public function aChangeDatedBeforeTheLatestIsRefused(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough('TAX', Instant::of(self::FROM)))
            ->thenFailsWith(DomainException::class, 'must come after it');
    }

    #[Test]
    public function anElectionWithNoCodeIsRefused(): void
    {
        self::scenario()
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough('', Instant::of(self::FROM)))
            ->thenFailsWith(InvalidArgumentException::class, 'must name a tax code');
    }

    #[Test]
    public function aRevocationWithNoCodeIsRefused(): void
    {
        self::scenario()
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough('', Instant::of(self::FROM)))
            ->thenFailsWith(InvalidArgumentException::class, 'must name a tax code');
    }

    #[Test]
    public function aScheduledElectionIsWithdrawnAtItsOwnInstantBeforeItTakesEffect(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
                Instant::of(self::FROM),
            ))
            ->then(new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->andState(static function (PrincipalTerms $terms): void {
                self::assertSame(TaxSettlement::Agent, $terms->taxSettlementAt(
                    'TAX',
                    Instant::of(self::EFFECTIVE_FROM),
                ));
            });
    }

    #[Test]
    public function aScheduledRevocationIsWithdrawnTheSameWay(): void
    {
        self::scenario()
            ->given(
                new TaxPassThroughElected('TAX', Instant::of(self::FROM)),
                new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)),
            )
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
                Instant::of(self::EFFECTIVE_FROM - 1),
            ))
            ->then(new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->andState(static function (PrincipalTerms $terms): void {
                self::assertSame(TaxSettlement::Principal, $terms->taxSettlementAt(
                    'TAX',
                    Instant::of(self::EFFECTIVE_FROM),
                ));
            });
    }

    #[Test]
    public function aRedeliveredWithdrawalRecordsNothing(): void
    {
        self::scenario()
            ->given(
                new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)),
                new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)),
            )
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
                Instant::of(self::FROM),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function anElectionThatHasTakenEffectCannotBeWithdrawn(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::FROM),
                Instant::of(self::FROM),
            ))
            ->thenFailsWith(DomainException::class, 'it can no longer be replaced');
    }

    #[Test]
    public function aWithdrawalDecidedAtNoInstantIsRefused(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
            ))
            ->thenFailsWith(DomainException::class, 'must come after it');
    }

    #[Test]
    public function aWithdrawnElectionCannotBeReinstatedAtItsInstant(): void
    {
        self::scenario()
            ->given(
                new TaxPassThroughElected('TAX', Instant::of(self::EFFECTIVE_FROM)),
                new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)),
            )
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
                Instant::of(self::FROM),
            ))
            ->thenFailsWith(DomainException::class, 'it cannot be reinstated there');
    }

    #[Test]
    public function aBackdatedElectionIsRefused(): void
    {
        self::scenario()
            ->when(static fn(PrincipalTerms $terms) => $terms->electTaxPassThrough(
                'TAX',
                Instant::of(self::FROM),
                Instant::of(self::FROM + 1),
            ))
            ->thenFailsWith(DomainException::class, 'would be backdated');
    }

    #[Test]
    public function aBackdatedRevocationIsRefused(): void
    {
        self::scenario()
            ->given(new TaxPassThroughElected('TAX', Instant::of(self::FROM)))
            ->when(static fn(PrincipalTerms $terms) => $terms->revokeTaxPassThrough(
                'TAX',
                Instant::of(self::EFFECTIVE_FROM),
                Instant::of(self::EFFECTIVE_FROM + 1),
            ))
            ->thenFailsWith(DomainException::class, 'would be backdated');
    }

    /**
     * @return iterable<non-empty-string, array{object, non-empty-string}>
     */
    public static function storedEvents(): iterable
    {
        yield 'election' => [
            new TaxPassThroughElected('TAX', Instant::of(self::FROM)),
            'billing.principal_terms.tax_pass_through_elected',
        ];
        yield 'revocation' => [
            new TaxPassThroughRevoked('TAX', Instant::of(self::EFFECTIVE_FROM)),
            'billing.principal_terms.tax_pass_through_revoked',
        ];
    }

    #[Test]
    #[DataProvider('storedEvents')]
    public function eachTermsEventSerializesUnderItsStableNameAndRoundTrips(object $event, string $name): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            LedgerEventNames::MAP,
        )));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame($name, $serialized['headers'][Header::EVENT_TYPE] ?? null);
        self::assertEquals($event, $serializer->unserializePayload($serialized)->payload());
    }
}
