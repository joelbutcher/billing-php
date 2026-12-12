<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Core\Ledger\PrincipalTermsPolicy;
use JoelButcher\Billing\Core\Ledger\TaxSettlementChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrincipalTermsPolicy::class)]
#[CoversClass(TaxSettlementChange::class)]
final class PrincipalTermsPolicyTest extends TestCase
{
    private const int FROM = 1_798_761_600;

    private static function elect(string $code, int $at): TaxSettlementChange
    {
        return new TaxSettlementChange($code, TaxSettlement::Principal, Instant::of($at));
    }

    private static function revoke(string $code, int $at): TaxSettlementChange
    {
        return new TaxSettlementChange($code, TaxSettlement::Agent, Instant::of($at));
    }

    #[Test]
    public function aCodeWithNoChangesIsSettledByTheAgent(): void
    {
        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt([], 'TAX', Instant::of(self::FROM)));
    }

    #[Test]
    public function anElectionTakesEffectFromItsOwnInstantInclusive(): void
    {
        $changes = [self::elect('TAX', self::FROM)];

        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM - 1),
        ));
        self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM),
        ));
        self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM + 1),
        ));
    }

    #[Test]
    public function anotherCodesChangeDoesNotAnswerForThisOne(): void
    {
        $changes = [self::elect('OTHER', self::FROM)];

        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM),
        ));
        self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
            $changes,
            'OTHER',
            Instant::of(self::FROM),
        ));
    }

    #[Test]
    public function theLatestChangeInForceAnswersWhateverOrderTheChangesAreListedIn(): void
    {
        $election = self::elect('TAX', self::FROM);
        $revocation = self::revoke('TAX', self::FROM + 100);

        foreach ([
            [$election,   $revocation],
            [$revocation, $election],
        ] as $changes) {
            self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
                $changes,
                'TAX',
                Instant::of(self::FROM + 99),
            ));
            self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
                $changes,
                'TAX',
                Instant::of(self::FROM + 100),
            ));
        }
    }

    #[Test]
    public function aFirstElectionIsRecorded(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide([], self::elect('TAX', self::FROM)));
    }

    #[Test]
    public function aRevocationAfterAnElectionIsRecorded(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide(
            [self::elect('TAX', self::FROM)],
            self::revoke('TAX', self::FROM + 1),
        ));
    }

    #[Test]
    public function anotherCodesChangesDoNotConstrainThisOne(): void
    {
        $changes = [self::elect('OTHER', self::FROM + 100)];

        self::assertTrue(PrincipalTermsPolicy::decide($changes, self::elect('TAX', self::FROM)));
    }

    #[Test]
    public function theSameChangeDeliveredAgainIsNotRecorded(): void
    {
        $changes = [self::elect('TAX', self::FROM), self::revoke('TAX', self::FROM + 100)];

        self::assertFalse(PrincipalTermsPolicy::decide($changes, self::elect('TAX', self::FROM)));
        self::assertFalse(PrincipalTermsPolicy::decide($changes, self::revoke('TAX', self::FROM + 100)));
    }

    #[Test]
    public function aChangeAtTheSameInstantAsTheLatestIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Tax code TAX last changed from 2027-01-01T00:00Z; a change from 2027-01-01T00:00Z must come after it.',
        );

        PrincipalTermsPolicy::decide([self::elect('TAX', self::FROM)], self::revoke('TAX', self::FROM));
    }

    #[Test]
    public function aChangeBeforeTheLatestIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must come after it');

        PrincipalTermsPolicy::decide(
            [self::elect('TAX', self::FROM), self::revoke('TAX', self::FROM + 100)],
            self::elect('TAX', self::FROM + 50),
        );
    }

    #[Test]
    public function electingACodeAlreadyElectedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tax code TAX is already settled by the principal from 2027-01-01T00:00:01Z.');

        PrincipalTermsPolicy::decide([self::elect('TAX', self::FROM)], self::elect('TAX', self::FROM + 1));
    }

    #[Test]
    public function revokingACodeNeverElectedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tax code TAX is already settled by the agent from 2027-01-01T00:00:01Z.');

        PrincipalTermsPolicy::decide([self::elect('OTHER', self::FROM)], self::revoke('TAX', self::FROM + 1));
    }

    #[Test]
    public function aChangeNamesItsCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A tax settlement change must name a tax code.');

        new TaxSettlementChange('', TaxSettlement::Principal, Instant::of(self::FROM));
    }

    #[Test]
    public function aChangeEqualsOnlyTheSameCodeSettlementAndInstant(): void
    {
        $change = self::elect('TAX', self::FROM);

        self::assertTrue($change->equals(self::elect('TAX', self::FROM)));
        self::assertFalse($change->equals(self::elect('OTHER', self::FROM)));
        self::assertFalse($change->equals(self::revoke('TAX', self::FROM)));
        self::assertFalse($change->equals(self::elect('TAX', self::FROM + 1)));
    }

    #[Test]
    public function anOlderChangeListedBetweenNewerOnesDoesNotHideTheLatest(): void
    {
        $changes = [
            self::elect('TAX', self::FROM + 100),
            self::revoke('TAX', self::FROM + 50),
            self::revoke('TAX', self::FROM + 200),
        ];

        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM + 300),
        ));
    }

    #[Test]
    public function anotherCodesEarlierChangeDoesNotHideThisCodesLatest(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tax code TAX is already settled by the principal from ');

        PrincipalTermsPolicy::decide(
            [self::elect('OTHER', self::FROM), self::elect('TAX', self::FROM + 100)],
            self::elect('TAX', self::FROM + 200),
        );
    }
}
