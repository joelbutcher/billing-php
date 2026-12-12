<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProcessType::class)]
#[CoversClass(ProcessStateKey::class)]
final class ProcessIdentityTest extends TestCase
{
    #[Test]
    public function aProcessTypeCarriesItsStableName(): void
    {
        $type = ProcessType::fromString('order_settlement');

        self::assertSame('order_settlement', $type->value);
        self::assertSame('order_settlement', $type->toString());
    }

    /**
     * @return iterable<non-empty-string, array{string}>
     */
    public static function malformedNames(): iterable
    {
        yield 'empty' => [''];
        yield 'leading underscore' => ['_order_settlement'];
        yield 'trailing underscore' => ['order_settlement_'];
        yield 'uppercase' => ['OrderSettlement'];
        yield 'dotted' => ['order.settlement'];
        yield 'digits' => ['order2'];
        yield 'hyphenated' => ['order-settlement'];
        yield 'spaced' => ['order settlement'];
        yield 'trailing newline, which a `$` anchor lets through' => ["order_settlement\n"];
    }

    #[Test]
    #[DataProvider('malformedNames')]
    public function aProcessTypeNameMustBeLowerSnakeCase(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Process type \"{$name}\" must be a lower_snake_case name.");

        ProcessType::fromString($name);
    }

    #[Test]
    public function aSingleWordProcessTypeIsWellFormed(): void
    {
        self::assertSame('refund', ProcessType::fromString('refund')->value);
    }

    #[Test]
    public function processTypesCompareByName(): void
    {
        $type = ProcessType::fromString('order_settlement');

        self::assertTrue($type->equals(ProcessType::fromString('order_settlement')));
        self::assertFalse($type->equals(ProcessType::fromString('refund')));
    }

    private static function key(string $tenant, string $correlation, ?string $scope = null): ProcessStateKey
    {
        return new ProcessStateKey(
            ProcessType::fromString('order_settlement'),
            TenantId::fromString($tenant),
            CorrelationId::fromString($correlation),
            $scope,
        );
    }

    #[Test]
    public function aStateKeyIsScopedByProcessTypeTenantAndCorrelation(): void
    {
        // Length-prefixed, so no component's content can be mistaken for a
        // separator. The exact encoding is pinned because it is a storage key:
        // changing it orphans every live process.
        self::assertSame('16:order_settlement4:acme6:corr-10:', self::key('acme', 'corr-1')->key());
    }

    #[Test]
    public function aScopeDiscriminatesInstancesWithinOneWorkflow(): void
    {
        // A lender advance paying for several orders reaches one settlement process per order,
        // all under the same correlation id.
        self::assertSame('16:order_settlement4:acme6:corr-17:order-1', self::key('acme', 'corr-1', 'order-1')->key());
        self::assertFalse(self::key('acme', 'corr-1', 'order-1')->equals(self::key('acme', 'corr-1', 'order-2')));
        self::assertFalse(self::key('acme', 'corr-1', 'order-1')->equals(self::key('acme', 'corr-1')));
    }

    /**
     * Component values that a naive `a:b:c` join would make ambiguous. Each pair
     * carries the SAME characters across a different component boundary.
     *
     * @return iterable<non-empty-string, array{ProcessStateKey, ProcessStateKey}>
     */
    public static function adversarialPairs(): iterable
    {
        yield 'colon shifted from tenant into correlation' => [
            self::key('a:b', 'c'),
            self::key('a', 'b:c'),
        ];
        yield 'colon shifted from correlation into scope' => [
            self::key('acme', 'a:b', 'c'),
            self::key('acme', 'a', 'b:c'),
        ];
        yield 'separator embedded in the tenant' => [
            self::key('acme4:evil', 'corr-1'),
            self::key('acme', '4:evil6:corr-1'),
        ];
        yield 'scope absorbed into the correlation' => [
            self::key('acme', 'corr-1order-1'),
            self::key('acme', 'corr-1', 'order-1'),
        ];
    }

    #[Test]
    #[DataProvider('adversarialPairs')]
    public function distinctComponentsCanNeverEncodeToTheSameKey(ProcessStateKey $left, ProcessStateKey $right): void
    {
        // A collision here is a cross-tenant data leak: one tenant's messages
        // would advance another tenant's process state.
        self::assertNotSame($left->key(), $right->key());
        self::assertFalse($left->equals($right));
        self::assertFalse($right->equals($left));
    }

    #[Test]
    public function stateKeysOfDifferentTenantsNeverCollide(): void
    {
        self::assertFalse(self::key('acme', 'corr-1')->equals(self::key('globex', 'corr-1')));
    }

    #[Test]
    public function stateKeysCompareOnEveryComponent(): void
    {
        $key = self::key('acme', 'corr-1', 'order-1');

        self::assertTrue($key->equals(self::key('acme', 'corr-1', 'order-1')));
        self::assertFalse($key->equals(self::key('acme', 'corr-2', 'order-1')));
        self::assertFalse($key->equals(
            new ProcessStateKey(
                ProcessType::fromString('refund'),
                TenantId::fromString('acme'),
                CorrelationId::fromString('corr-1'),
                'order-1',
            ),
        ));
    }

    #[Test]
    public function anEmptyScopeIsRejectedRatherThanTreatedAsAbsent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A process scope cannot be an empty string; omit it instead.');

        self::key('acme', 'corr-1', '');
    }

    #[Test]
    public function aWorkflowKeyCanBeNarrowedToOneInstance(): void
    {
        // How a runner turns a route's scopes into per-instance keys.
        $workflow = self::key('acme', 'corr-1');

        self::assertSame(self::key('acme', 'corr-1', 'order-2')->key(), $workflow->withScope('order-2')->key());
        self::assertTrue($workflow->scope->isNone(), 'narrowing leaves the original untouched');
    }

    #[Test]
    public function aScopedKeyReportsItsScope(): void
    {
        self::assertSame('order-1', self::key('acme', 'corr-1', 'order-1')->scope->unwrapOr(null));
        self::assertTrue(self::key('acme', 'corr-1')->scope->isNone());
    }
}
