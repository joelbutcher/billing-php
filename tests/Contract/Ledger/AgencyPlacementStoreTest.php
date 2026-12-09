<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Testing\Contract\AgencyPlacementStoreTestCase;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\JsonRoundTripMessageRepository;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\VersionCheckingMessageRepository;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * Runs the shipped store contract against a repository that refuses a stale
 * version, and checks that it fails one that does not.
 */
#[CoversNothing]
final class AgencyPlacementStoreTest extends AgencyPlacementStoreTestCase
{
    protected function messageRepository(): MessageRepository
    {
        return new JsonRoundTripMessageRepository(new VersionCheckingMessageRepository());
    }

    #[Test]
    public function aRepositoryThatAppendsRegardlessFailsTheContract(): void
    {
        $appendsRegardless = new class('aReversalPersistedFromAStaleReadIsRefused') extends
            AgencyPlacementStoreTestCase {
            protected function messageRepository(): MessageRepository
            {
                return new InMemoryMessageRepository();
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('persisted a second reversal over a version the stream already held');

        $appendsRegardless->aReversalPersistedFromAStaleReadIsRefused();
    }

    #[Test]
    public function aRepositoryThatLosesWhoSettlesEachTaxCodeFailsTheContract(): void
    {
        $lossy = new class('aTaxedPlacementKeepsWhoSettlesEachCode') extends AgencyPlacementStoreTestCase {
            protected function messageRepository(): MessageRepository
            {
                return new JsonRoundTripMessageRepository(new VersionCheckingMessageRepository(), 'tax_settlements');
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('lost who settles tax code 20');

        $lossy->aTaxedPlacementKeepsWhoSettlesEachCode();
    }
}
