<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(RequestRefund::class)]
final class RequestRefundTest extends TestCase
{
    private function charge(): RefundedCharge
    {
        return RefundedCharge::of(
            PaymentId::fromString('pay-1'),
            TransactionId::fromString('txn-ch-1'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
        );
    }

    private function refundability(): ChargeRefundability
    {
        return new ChargeRefundability(Money::of('100.00', 'GBP'), Money::of('0.00', 'GBP'));
    }

    #[Test]
    public function itCarriesEveryFieldNeededToRequestARefund(): void
    {
        $command = new RequestRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('42.00', 'GBP'),
            RefundReason::CustomerRequest,
            $this->refundability(),
            RefundRoute::toGateway(),
        );

        self::assertTrue($command->refundId->equals(RefundId::fromString('refund-1')));
        self::assertSame('ch_1', $command->charge->chargeReference->id);
        self::assertTrue($command->amount->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertSame(RefundReason::CustomerRequest, $command->reason);
        self::assertTrue($command->refundability->capturedAmount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertSame(RefundDestination::Gateway, $command->route->destination);
        // A refund against the charge as a whole reverses no particular line.
        self::assertTrue($command->line->isNone());
        // Nor does it state any tax, or carry a line's position to bound it.
        self::assertSame([], $command->taxes);
        self::assertTrue($command->position->isNone());
    }

    #[Test]
    public function aSingleItemReturnNamesTheLineItReverses(): void
    {
        $command = new RequestRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('30.00', 'GBP'),
            RefundReason::CustomerRequest,
            $this->refundability(),
            RefundRoute::toGateway(),
            Some(LineId::fromString('line-2')),
        );

        self::assertTrue($command->line->isSomeAnd(static fn(LineId $line): bool => $line->equals(LineId::fromString(
            'line-2',
        ))));
    }

    #[Test]
    public function aRefundToBalanceCarriesTheBalanceItWillSettleOnto(): void
    {
        $command = new RequestRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('42.00', 'GBP'),
            RefundReason::CustomerRequest,
            $this->refundability(),
            RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1')),
        );

        self::assertSame(RefundDestination::CustomerBalance, $command->route->destination);
        self::assertTrue(
            $command
                ->route
                ->customerBalance
                ->isSomeAnd(static fn(CustomerBalanceId $id): bool => $id->equals(CustomerBalanceId::fromString(
                    'cust-1',
                ))),
        );
    }

    /**
     * @param Option<LineId> $line
     * @param list<TaxTotal> $taxes
     * @param Option<CreditableLine> $position
     */
    private function taxed(Option $line, array $taxes, Option $position): RequestRefund
    {
        return new RequestRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('12.00', 'GBP'),
            RefundReason::CustomerRequest,
            $this->refundability(),
            RefundRoute::toGateway(),
            $line,
            $taxes,
            $position,
        );
    }

    private static function positionOf(string $line): CreditableLine
    {
        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString($line), Instant::of(500)),
            Money::of('100.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            [],
        );
    }

    #[Test]
    public function aRefundStatingTaxCarriesItWithTheLinesPosition(): void
    {
        $vat = [new TaxTotal('VAT', Money::of('2.00', 'GBP'))];
        $command = $this->taxed(Some(LineId::fromString('line-1')), $vat, Some(self::positionOf('line-1')));

        self::assertSame($vat, $command->taxes);
        self::assertTrue($command->position->isSomeAnd(static fn(CreditableLine $position): bool => $position
            ->credits
            ->line
            ->equals(LineId::fromString('line-1'))));
    }

    #[Test]
    public function taxStatedWithoutTheLineItRelievesIsMalformed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A refund that states tax must name the line it reverses.');

        $this->taxed(None(), [new TaxTotal('VAT', Money::of('2.00', 'GBP'))], None());
    }

    #[Test]
    public function aPositionWithoutTheLineItBelongsToIsMalformed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A refund that passes a line position must name the line it reverses.');

        $this->taxed(None(), [], Some(self::positionOf('line-1')));
    }

    #[Test]
    public function aPositionForAnotherLineIsMalformed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The position passed is for line line-2, but the refund reverses line line-1.');

        $this->taxed(Some(LineId::fromString('line-1')), [], Some(self::positionOf('line-2')));
    }
}
