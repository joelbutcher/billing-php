<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Core\Ordering\OrderMutationPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversClass(OrderMutationPolicy::class)]
final class OrderMutationPolicyTest extends TestCase
{
    #[Test]
    public function assertDraftedPassesWhenDrafted(): void
    {
        OrderMutationPolicy::assertDrafted(OrderState::Drafted, 'add a line to');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonDraftedStates')]
    public function assertDraftedThrowsForEveryNonDraftedState(OrderState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            "Cannot add a line to an order in the {$state->value} state; lines are frozen once placed.",
        );

        OrderMutationPolicy::assertDrafted($state, 'add a line to');
    }

    /** @return iterable<string, array{OrderState}> */
    public static function nonDraftedStates(): iterable
    {
        foreach (OrderState::cases() as $state) {
            if ($state === OrderState::Drafted) {
                continue;
            }

            yield $state->value => [$state];
        }
    }

    #[Test]
    public function assertCurrencyMatchesPassesWhenCodesMatch(): void
    {
        OrderMutationPolicy::assertCurrencyMatches(
            Money::of('1.00', 'GBP')->getCurrency(),
            Money::of('2.00', 'GBP')->getCurrency(),
            'allocation',
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertCurrencyMatchesThrowsWithNounAndOrderCodeWhenTheyDiffer(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocation currency must match the order currency GBP.');

        OrderMutationPolicy::assertCurrencyMatches(
            Money::of('1.00', 'GBP')->getCurrency(),
            Money::of('1.00', 'EUR')->getCurrency(),
            'allocation',
        );
    }

    #[Test]
    public function assertLineAllowedPassesForUnsignedLineInMatchingCurrency(): void
    {
        OrderMutationPolicy::assertLineAllowed(
            $this->line('10.00'),
            OrderOrigin::Checkout,
            Money::of('0.00', 'GBP')->getCurrency(),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertLineAllowedThrowsWhenLineCurrencyDiffers(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The order line currency must match the order currency GBP.');

        OrderMutationPolicy::assertLineAllowed(
            $this->line('10.00', 'EUR'),
            OrderOrigin::Checkout,
            Money::of('0.00', 'GBP')->getCurrency(),
        );
    }

    #[Test]
    public function assertLineAllowedRejectsSignedLineOnANonCorrectiveOrigin(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Signed (negative) order lines are only permitted on corrective documents — a recurring invoice, an adjustment or a credit note.',
        );

        OrderMutationPolicy::assertLineAllowed(
            $this->line('-10.00'),
            OrderOrigin::Checkout,
            Money::of('0.00', 'GBP')->getCurrency(),
        );
    }

    #[Test]
    #[DataProvider('correctiveOrigins')]
    public function assertLineAllowedPermitsSignedLineOnEveryCorrectiveDocument(OrderOrigin $origin): void
    {
        OrderMutationPolicy::assertLineAllowed($this->line('-10.00'), $origin, Money::of('0.00', 'GBP')->getCurrency());
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{OrderOrigin}> */
    public static function correctiveOrigins(): iterable
    {
        yield 'recurring invoice' => [OrderOrigin::RecurringInvoice];
        yield 'adjustment' => [OrderOrigin::Adjustment];
        yield 'credit note' => [OrderOrigin::CreditNote];
    }

    private function line(string $total, string $currency = 'GBP'): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-1'),
            None(),
            'Widget',
            1,
            Money::of($total, $currency),
            [],
            [],
            Money::of($total, $currency),
        );
    }
}
