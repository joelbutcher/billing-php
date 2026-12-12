<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Payments\StoredCredential;
use JoelButcher\Billing\Contracts\Payments\StoredCredentialInitiator;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(StoredCredential::class)]
#[CoversClass(StoredCredentialInitiator::class)]
final class StoredCredentialTest extends TestCase
{
    private function network(string $id = 'ntid_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'network_transaction', $id);
    }

    #[Test]
    public function theInitiatorPinsEveryStableWireValue(): void
    {
        self::assertSame(
            ['customer', 'merchant'],
            Vec\map(StoredCredentialInitiator::cases(), static fn(StoredCredentialInitiator $i): string => $i->value),
        );
    }

    #[Test]
    public function theInitialTransactionIsCustomerInitiatedAndReferencesNothingYet(): void
    {
        $credential = StoredCredential::initial();

        self::assertSame(StoredCredentialInitiator::Customer, $credential->initiator);
        self::assertTrue($credential->initialNetworkTransaction->isNone());
    }

    #[Test]
    public function aMerchantInitiatedTransactionCarriesTheInitialNetworkReference(): void
    {
        $credential = StoredCredential::merchantInitiated($this->network());

        self::assertSame(StoredCredentialInitiator::Merchant, $credential->initiator);
        self::assertTrue($credential->initialNetworkTransaction->isSomeAnd(fn(ExternalRef $ref): bool => $ref->equals(
            $this->network(),
        )));
    }

    #[Test]
    public function aLaterCustomerInitiatedUseAlsoReferencesTheInitialTransaction(): void
    {
        // Card-on-file checkout: the cardholder is present, but the credential was stored
        // earlier and the scheme still wants the chain.
        $credential = StoredCredential::customerInitiated($this->network());

        self::assertSame(StoredCredentialInitiator::Customer, $credential->initiator);
        self::assertTrue($credential->initialNetworkTransaction->isSome());
    }

    #[Test]
    public function aMerchantInitiatedTransactionWithNoInitialReferenceIsRejected(): void
    {
        // Without the chain the scheme declines the transaction or strips the liability
        // shift, so an MIT that cannot name its initial transaction is not constructible.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A merchant-initiated transaction must reference the initial transaction it was agreed in.',
        );

        new StoredCredential(StoredCredentialInitiator::Merchant, None());
    }

    #[Test]
    public function aCustomerInitiatedTransactionMayReferenceNothing(): void
    {
        self::assertTrue(
            new StoredCredential(StoredCredentialInitiator::Customer, None())->initialNetworkTransaction->isNone(),
        );
    }

    #[Test]
    public function aCredentialCarryingAReferenceKeepsIt(): void
    {
        self::assertTrue(new StoredCredential(
            StoredCredentialInitiator::Merchant,
            Some($this->network('ntid_9')),
        )->initialNetworkTransaction->isSomeAnd(fn(ExternalRef $ref): bool => $ref->equals($this->network('ntid_9'))));
    }
}
