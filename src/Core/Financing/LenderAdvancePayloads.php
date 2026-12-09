<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\Vector;
use Psl\Collection\VectorInterface;
use Psl\Type;
use Psl\Vec;

/**
 * Encodes and decodes the values inside lender-advance event payloads, as
 * {@see \JoelButcher\Billing\Core\Shared\PayloadValues} does for Brick types.
 *
 * Every lender-advance event goes through these helpers, so each stored shape is
 * defined in one place. These shapes are written into stored events, so they must
 * not change.
 *
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 */
final class LenderAdvancePayloads
{
    /**
     * @return ExternalRefShape
     */
    public static function externalRef(ExternalRef $ref): array
    {
        return ['provider' => $ref->provider->value, 'type' => $ref->type, 'id' => $ref->id];
    }

    public static function externalRefFrom(mixed $payload): ExternalRef
    {
        $shape = Type\shape([
            'provider' => Type\non_empty_string(),
            'type' => Type\string(),
            'id' => Type\string(),
        ])->coerce($payload);

        return new ExternalRef(Provider::fromString($shape['provider']), $shape['type'], $shape['id']);
    }

    public static function lenderFrom(mixed $payload): Provider
    {
        return Provider::fromString(Type\non_empty_string()->coerce($payload));
    }

    /**
     * @param VectorInterface<OrderId> $orderIds
     *
     * @return list<non-empty-string>
     */
    public static function orderIds(VectorInterface $orderIds): array
    {
        return Vec\map($orderIds, static fn(OrderId $orderId): string => $orderId->value);
    }

    /**
     * @return VectorInterface<OrderId>
     */
    public static function orderIdsFrom(mixed $payload): VectorInterface
    {
        return new Vector(Vec\map(Type\vec(Type\non_empty_string())->coerce($payload), OrderId::fromString(...)));
    }
}
