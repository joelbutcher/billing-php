<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the two permanent strings principal terms add: the stream id's prefix and
 * the stored settlement values.
 */
#[CoversClass(PrincipalTermsId::class)]
final class PrincipalTermsIdTest extends TestCase
{
    #[Test]
    public function aPrincipalsTermsLiveUnderAFixedPrefix(): void
    {
        self::assertSame(
            'principal_terms:acme',
            PrincipalTermsId::forPrincipal(Provider::fromString('acme'))->toString(),
        );
    }

    #[Test]
    public function eachSettlementIsStoredUnderAPermanentValue(): void
    {
        self::assertSame(['agent', 'principal'], [TaxSettlement::Agent->value, TaxSettlement::Principal->value]);
    }
}
