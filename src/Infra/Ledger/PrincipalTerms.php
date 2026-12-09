<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Ledger;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use JoelButcher\Billing\Core\Ledger\PrincipalTermsPolicy;
use JoelButcher\Billing\Core\Ledger\TaxSettlementChange;

/**
 * The EventSauce aggregate root behind {@see PrincipalTermsAggregateRoot}.
 *
 * It holds every change to the terms in the order recorded, and asks
 * {@see PrincipalTermsPolicy} both whether a new change may be recorded and which
 * change answers for an instant. There is no creating command: retrieve the
 * principal's stream and record against it, empty or not.
 */
final class PrincipalTerms implements PrincipalTermsAggregateRoot
{
    /** @use AggregateRootBehaviour<PrincipalTermsId> */
    use AggregateRootBehaviour;

    /** @var list<TaxSettlementChange> */
    private array $changes = [];

    public function electTaxPassThrough(string $code, Instant $effectiveFrom, ?Instant $asOf = null): void
    {
        $change = new TaxSettlementChange($code, TaxSettlement::Principal, $effectiveFrom);

        if (!PrincipalTermsPolicy::decide($this->changes, $change, $asOf)) {
            return;
        }

        $this->recordThat(new TaxPassThroughElected($change->code, $effectiveFrom));
    }

    public function revokeTaxPassThrough(string $code, Instant $effectiveFrom, ?Instant $asOf = null): void
    {
        $change = new TaxSettlementChange($code, TaxSettlement::Agent, $effectiveFrom);

        if (!PrincipalTermsPolicy::decide($this->changes, $change, $asOf)) {
            return;
        }

        $this->recordThat(new TaxPassThroughRevoked($change->code, $effectiveFrom));
    }

    public function taxSettlementAt(string $code, Instant $at): TaxSettlement
    {
        return PrincipalTermsPolicy::settlementAt($this->changes, $code, $at);
    }

    protected function applyTaxPassThroughElected(TaxPassThroughElected $event): void
    {
        $this->changes[] = new TaxSettlementChange($event->code, TaxSettlement::Principal, $event->effectiveFrom);
    }

    protected function applyTaxPassThroughRevoked(TaxPassThroughRevoked $event): void
    {
        $this->changes[] = new TaxSettlementChange($event->code, TaxSettlement::Agent, $event->effectiveFrom);
    }
}
