<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * How Allocation value objects are encoded in event payloads, as
 * {@see \JoelButcher\Billing\Core\Shared\PayloadValues} does for Brick types.
 *
 * Every Allocation event encodes through these helpers, so each stored shape is
 * defined in one place. The shapes are written into stored events and must not
 * change.
 *
 * @phpstan-type FundingSourceShape array{kind: non-empty-string, reference: non-empty-string}
 * @phpstan-type ObligationShape array{order: non-empty-string, line: non-empty-string|null}
 * @phpstan-type MoneyShape array{amount: non-empty-string, currency: non-empty-string}
 * @phpstan-type AllocatedAmountShape array{obligation: ObligationShape, amount: MoneyShape}
 */
final class AllocationPayloads
{
    /**
     * @return FundingSourceShape
     */
    public static function fundingSourceRef(FundingSourceRef $source): array
    {
        /** @var non-empty-string $reference */
        $reference = $source->reference;

        return ['kind' => $source->kind->value, 'reference' => $reference];
    }

    public static function fundingSourceRefFrom(mixed $payload): FundingSourceRef
    {
        $shape = Type\shape([
            'kind' => Type\non_empty_string(),
            'reference' => Type\non_empty_string(),
        ])->coerce($payload);

        return new FundingSourceRef(FundingSourceKind::from($shape['kind']), $shape['reference']);
    }

    /**
     * @return ObligationShape
     */
    public static function obligationRef(ObligationRef $obligation): array
    {
        return [
            'order' => $obligation->order->value,
            'line' => $obligation->line->mapOrElse(
                static fn(): ?string => null,
                static fn(LineId $line): string => $line->value,
            ),
        ];
    }

    public static function obligationRefFrom(mixed $payload): ObligationRef
    {
        $data = Type\dict(Type\string(), Type\mixed())->coerce($payload);
        $order = OrderId::fromString(Type\non_empty_string()->coerce($data['order'] ?? null));
        $line = $data['line'] ?? null;

        return $line === null
            ? ObligationRef::forOrder($order)
            : ObligationRef::forLine($order, LineId::fromString(Type\non_empty_string()->coerce($line)));
    }

    /**
     * @return AllocatedAmountShape
     */
    public static function allocatedAmount(AllocatedAmount $record): array
    {
        return [
            'obligation' => self::obligationRef($record->obligation),
            'amount' => PayloadValues::money($record->amount),
        ];
    }

    public static function allocatedAmountFrom(mixed $payload): AllocatedAmount
    {
        $data = Type\dict(Type\string(), Type\mixed())->coerce($payload);

        return new AllocatedAmount(
            self::obligationRefFrom($data['obligation'] ?? null),
            PayloadValues::moneyFrom($data['amount'] ?? null),
        );
    }
}
