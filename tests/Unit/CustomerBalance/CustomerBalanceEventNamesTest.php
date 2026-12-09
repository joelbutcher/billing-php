<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayApplicationIngested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceMirrorDiscrepancyDetected;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;

#[CoversClass(CustomerBalanceEventNames::class)]
final class CustomerBalanceEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryBalanceEventToItsStableSerializedName(): void
    {
        self::assertSame(
            [
                BalanceCredited::class => 'billing.balance.credited',
                BalanceDebited::class => 'billing.balance.debited',
                BalanceAppliedToOrder::class => 'billing.balance.applied_to_order',
                BalanceApplicationReversed::class => 'billing.balance.application_reversed',
                BalanceGatewayCreditPushed::class => 'billing.balance.gateway_credit_pushed',
                BalanceGatewayApplicationIngested::class => 'billing.balance.gateway_application_ingested',
                BalanceMirrorDiscrepancyDetected::class => 'billing.balance.mirror_discrepancy_detected',
                BalanceWithdrawalRequested::class => 'billing.balance.withdrawal_requested',
                BalanceWithdrawalSubmitted::class => 'billing.balance.withdrawal_submitted',
                BalanceWithdrawalPaid::class => 'billing.balance.withdrawal_paid',
                BalanceWithdrawalFailed::class => 'billing.balance.withdrawal_failed',
                BalanceChargebackRecovered::class => 'billing.balance.chargeback_recovered',
                BalanceChargebackRecoveryRestored::class => 'billing.balance.chargeback_recovery_restored',
                BalanceChargebackOwedSettled::class => 'billing.balance.chargeback_owed_settled',
                BalanceChargebackOwedPaidElsewhere::class => 'billing.balance.chargeback_owed_paid_elsewhere',
                BalanceChargebackOwedWrittenOff::class => 'billing.balance.chargeback_owed_written_off',
                BalanceShortfallSettlementEnabled::class => 'billing.balance.shortfall_settlement_enabled',
                BalanceShortfallSettlementDisabled::class => 'billing.balance.shortfall_settlement_disabled',
                BalanceShortfallRecorded::class => 'billing.balance.shortfall_recorded',
                BalanceShortfallReleased::class => 'billing.balance.shortfall_released',
                BalanceShortfallWrittenOff::class => 'billing.balance.shortfall_written_off',
            ],
            CustomerBalanceEventNames::MAP,
        );
    }

    #[Test]
    public function everyBalanceEventIsMappedExactlyOnce(): void
    {
        self::assertCount(21, CustomerBalanceEventNames::MAP);
        self::assertCount(21, Dict\unique(CustomerBalanceEventNames::MAP));
    }

    #[Test]
    public function theMapMergesCleanlyThroughTheSharedEventNamesValidator(): void
    {
        self::assertSame(CustomerBalanceEventNames::MAP, EventNames::merge(CustomerBalanceEventNames::MAP));
    }
}
