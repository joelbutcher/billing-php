<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Command\FailRefund;
use JoelButcher\Billing\Core\Refunds\Command\ReverseRefund;
use JoelButcher\Billing\Core\Refunds\Command\SubmitRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefund;
use JoelButcher\Billing\Core\Refunds\Command\SucceedRefundFromGateway;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\None;

#[CoversClass(SubmitRefund::class)]
#[CoversClass(SucceedRefund::class)]
#[CoversClass(SucceedRefundFromGateway::class)]
#[CoversClass(FailRefund::class)]
#[CoversClass(ReverseRefund::class)]
final class RefundOutcomeCommandsTest extends TestCase
{
    private static function refundId(): RefundId
    {
        return RefundId::fromString('ref-1');
    }

    private static function at(): Instant
    {
        return Instant::of(1_750_000_000);
    }

    #[Test]
    public function aSubmissionCarriesTheProvidersAcknowledgement(): void
    {
        $ack = new GatewayAck(new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'), self::at());

        $command = new SubmitRefund(self::refundId(), $ack);

        self::assertTrue($command->refundId->equals(self::refundId()));
        self::assertSame($ack, $command->ack);
    }

    #[Test]
    public function aSuccessCarriesTheTransactionAndWhenItSettled(): void
    {
        $command = new SucceedRefund(self::refundId(), TransactionId::fromString('txn-refund-1'), self::at());

        self::assertTrue($command->refundId->equals(self::refundId()));
        self::assertTrue($command->transactionId->equals(TransactionId::fromString('txn-refund-1')));
        self::assertTrue($command->occurredAt->isEqualTo(self::at()));
    }

    #[Test]
    public function aProvidersSuccessCarriesItsReferenceTheTransactionAndWhenItSettled(): void
    {
        $ref = new ExternalRef(Provider::fromString('acme'), 'refund', 're_1');

        $command = new SucceedRefundFromGateway(
            self::refundId(),
            $ref,
            TransactionId::fromString('txn-refund-1'),
            self::at(),
        );

        self::assertTrue($command->refundId->equals(self::refundId()));
        self::assertSame($ref, $command->providerRef);
        self::assertTrue($command->transactionId->equals(TransactionId::fromString('txn-refund-1')));
        self::assertTrue($command->occurredAt->isEqualTo(self::at()));
    }

    #[Test]
    public function aFailureCarriesTheProvidersErrorAndWhenItFailed(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'refund_rejected', 'Rejected.', false, new None());

        $command = new FailRefund(self::refundId(), $error, self::at());

        self::assertTrue($command->refundId->equals(self::refundId()));
        self::assertSame($error, $command->error);
        self::assertTrue($command->failedAt->isEqualTo(self::at()));
    }

    #[Test]
    public function aReversalCarriesTheProvidersErrorTheTransactionAndWhenItWasReversed(): void
    {
        $error = new GatewayError(Provider::fromString('stripe'), 'card_closed', 'Closed.', false, new None());

        $command = new ReverseRefund(self::refundId(), $error, TransactionId::fromString('txn-r'), self::at());

        self::assertTrue($command->refundId->equals(self::refundId()));
        self::assertSame($error, $command->error);
        self::assertTrue($command->transactionId->equals(TransactionId::fromString('txn-r')));
        self::assertTrue($command->reversedAt->isEqualTo(self::at()));
    }
}
