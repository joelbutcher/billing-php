<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use DomainException;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Core\Ledger\PrincipalTermsPolicy;
use JoelButcher\Billing\Core\Ledger\TaxSettlementChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A change scheduled for the future can be withdrawn by the opposite change at
 * its own instant, but only while it has not taken effect, judged against the
 * instant the caller says the decision is made at.
 */
#[CoversClass(PrincipalTermsPolicy::class)]
final class PrincipalTermsReplacementTest extends TestCase
{
    private const int FROM = 1_798_761_600;

    private static function elect(int $at): TaxSettlementChange
    {
        return new TaxSettlementChange('TAX', TaxSettlement::Principal, Instant::of($at));
    }

    private static function revoke(int $at): TaxSettlementChange
    {
        return new TaxSettlementChange('TAX', TaxSettlement::Agent, Instant::of($at));
    }

    #[Test]
    public function aScheduledElectionIsWithdrawnAtItsOwnInstantBeforeItTakesEffect(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide(
            [self::elect(self::FROM)],
            self::revoke(self::FROM),
            Instant::of(self::FROM - 1),
        ));
    }

    #[Test]
    public function aScheduledRevocationIsWithdrawnTheSameWay(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide(
            [self::elect(self::FROM - 100), self::revoke(self::FROM)],
            self::elect(self::FROM),
            Instant::of(self::FROM - 1),
        ));
    }

    #[Test]
    public function aChangeThatHasTakenEffectCannotBeReplaced(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Tax code TAX last changed from 2027-01-01T00:00Z, which took effect by 2027-01-01T00:00Z; '
            . 'it can no longer be replaced.',
        );

        PrincipalTermsPolicy::decide([self::elect(self::FROM)], self::revoke(self::FROM), Instant::of(self::FROM));
    }

    #[Test]
    public function aReplacementNeedsTheInstantItIsDecidedAt(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must come after it');

        PrincipalTermsPolicy::decide([self::elect(self::FROM)], self::revoke(self::FROM));
    }

    #[Test]
    public function reinstatingAWithdrawnElectionAtTheSameInstantIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Tax code TAX was settled by the principal from 2027-01-01T00:00Z until that change was replaced at the '
            . 'same instant; it cannot be reinstated there. Record it from another instant.',
        );

        PrincipalTermsPolicy::decide(
            [self::elect(self::FROM), self::revoke(self::FROM)],
            self::elect(self::FROM),
            Instant::of(self::FROM - 1),
        );
    }

    #[Test]
    public function reinstatingIsRefusedWithoutAnInstantToo(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('it cannot be reinstated there');

        PrincipalTermsPolicy::decide([self::elect(self::FROM), self::revoke(self::FROM)], self::elect(self::FROM));
    }

    #[Test]
    public function aRedeliveredChangeThatStillStandsRecordsNothingEvenAfterLaterChanges(): void
    {
        $changes = [self::elect(self::FROM), self::revoke(self::FROM + 100), self::elect(self::FROM + 200)];

        self::assertFalse(PrincipalTermsPolicy::decide($changes, self::revoke(self::FROM + 100)));
    }

    #[Test]
    public function aChangeReplacedAtAnotherCodesInstantIsStillARedelivery(): void
    {
        $changes = [
            self::elect(self::FROM),
            new TaxSettlementChange('OTHER', TaxSettlement::Principal, Instant::of(self::FROM)),
            new TaxSettlementChange('OTHER', TaxSettlement::Agent, Instant::of(self::FROM)),
        ];

        self::assertFalse(PrincipalTermsPolicy::decide($changes, self::elect(self::FROM)));
    }

    #[Test]
    public function aChangeDatedBeforeTheDecisionIsRefusedAsBackdated(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A change to tax code TAX from 2027-01-01T00:00Z decided at 2027-01-01T00:00:01Z would be backdated; '
            . 'record terms changes before they take effect.',
        );

        PrincipalTermsPolicy::decide([], self::elect(self::FROM), Instant::of(self::FROM + 1));
    }

    #[Test]
    public function aChangeDecidedAtItsOwnInstantIsNotBackdated(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide([], self::elect(self::FROM), Instant::of(self::FROM)));
    }

    #[Test]
    public function aBackdatedRevocationIsRefusedToo(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('would be backdated');

        PrincipalTermsPolicy::decide(
            [self::elect(self::FROM)],
            self::revoke(self::FROM + 100),
            Instant::of(self::FROM + 101),
        );
    }

    #[Test]
    public function withoutADecisionInstantABackdatedChangeIsRecordedAsBefore(): void
    {
        self::assertTrue(PrincipalTermsPolicy::decide([self::elect(self::FROM)], self::revoke(self::FROM + 100)));
    }

    #[Test]
    public function aRedeliveryDecidedLaterIsStillARedelivery(): void
    {
        self::assertFalse(PrincipalTermsPolicy::decide(
            [self::elect(self::FROM)],
            self::elect(self::FROM),
            Instant::of(self::FROM + 500),
        ));
    }

    #[Test]
    public function aRedeliveredWithdrawalIsNotRecordedAgain(): void
    {
        $changes = [self::elect(self::FROM), self::revoke(self::FROM)];

        self::assertFalse(PrincipalTermsPolicy::decide(
            $changes,
            self::revoke(self::FROM),
            Instant::of(self::FROM - 1),
        ));
        self::assertFalse(PrincipalTermsPolicy::decide(
            $changes,
            self::revoke(self::FROM),
            Instant::of(self::FROM + 5),
        ));
    }

    #[Test]
    public function aChangeBeforeTheLatestIsStillRefusedWhenDecidedEarly(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must come after it');

        PrincipalTermsPolicy::decide(
            [self::elect(self::FROM)],
            self::revoke(self::FROM - 1),
            Instant::of(self::FROM - 100),
        );
    }

    #[Test]
    public function alternationIsJudgedAgainstTheReplacement(): void
    {
        $changes = [self::elect(self::FROM), self::revoke(self::FROM)];

        self::assertTrue(PrincipalTermsPolicy::decide($changes, self::elect(self::FROM + 10)));
    }

    #[Test]
    public function revokingAgainAfterAWithdrawalIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tax code TAX is already settled by the agent from ');

        PrincipalTermsPolicy::decide([
            self::elect(self::FROM),
            self::revoke(self::FROM),
        ], self::revoke(self::FROM + 10));
    }

    #[Test]
    public function aLaterDecisionInstantDoesNotLetAFutureChangeMoveBackwards(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('must come after it');

        PrincipalTermsPolicy::decide(
            [self::elect(self::FROM - 100), self::revoke(self::FROM)],
            self::elect(self::FROM - 50),
            Instant::of(self::FROM - 200),
        );
    }

    #[Test]
    public function theWithdrawalAnswersAtTheInstantItShares(): void
    {
        $changes = [self::elect(self::FROM), self::revoke(self::FROM)];

        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM),
        ));
        self::assertSame(TaxSettlement::Agent, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM + 100),
        ));
    }

    #[Test]
    public function aWithdrawnRevocationLeavesThePrincipalSettling(): void
    {
        $changes = [self::elect(self::FROM - 100), self::revoke(self::FROM), self::elect(self::FROM)];

        self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM + 100),
        ));
    }

    #[Test]
    public function aSameInstantTieAnswersWithTheLaterRecordedChangeAfterOlderOnes(): void
    {
        $changes = [self::revoke(self::FROM + 100), self::elect(self::FROM - 100), self::elect(self::FROM + 100)];

        self::assertSame(TaxSettlement::Principal, PrincipalTermsPolicy::settlementAt(
            $changes,
            'TAX',
            Instant::of(self::FROM + 200),
        ));
    }
}
