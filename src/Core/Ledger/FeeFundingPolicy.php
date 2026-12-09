<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\SegregatedAgencyChart;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * Says what the operating account owes the money held for others after a gateway
 * fee, on a {@see SegregatedAgencyChart}.
 *
 * A gateway nets its fee out of the payout, so the customer-money or principal-money
 * account receives less than you owe the people whose money it is. You make the
 * difference good from your own money, and take back a fee the gateway hands
 * back. Ask after recording each fee: the `fee` and `fee_reversal` transactions a
 * settlement records, and the `dispute_fee` your payments flow records when a
 * dispute is opened.
 *
 * - a `fee` or `dispute_fee` is due **from** the operating account (`transfer_from_operating`);
 * - a `fee_reversal` is due **to** the operating account (`transfer_to_operating`);
 * - money held on the `Own` basis needs nothing, since the fee came out of your
 *   own money; any other transaction needs nothing either.
 *
 * The transfer's counterparty is the fee's gateway, and the policy refuses when the
 * chart's holding basis routing would post the transfer on a different basis from
 * the fee. Your payout bank routing must also place the transfer in the same bank
 * reference as that gateway's payouts; the policy cannot check that, because a fee
 * has no bank leg.
 *
 * **Fund only the fees you bear.** Whether a counterparty bears gateway fees
 * instead is your agreement, and this policy does not record it.
 */
final class FeeFundingPolicy
{
    /**
     * @return Option<OperatingTransferDue>
     *
     * @throws UnroutablePayout when the chart has no basis for the fee's gateway, or would post the transfer on another basis (programmer error)
     */
    public static function dueFor(Transaction $recorded, SegregatedAgencyChart $chart): Option
    {
        $transfer = match (true) {
            $recorded->type instanceof Fee, $recorded->type instanceof DisputeFee => [
                new TransferFromOperating(),
                'gateway_fee',
            ],
            $recorded->type instanceof FeeReversal => [new TransferToOperating(), 'gateway_fee_returned'],
            default => null,
        };

        if ($transfer === null) {
            return None();
        }

        $basis = $chart->basisFor($recorded);

        if ($basis === HoldingBasis::Own) {
            return None();
        }

        [$type, $reason] = $transfer;

        $due = new OperatingTransferDue(
            TransactionId::fromString("{$recorded->id->toString()}:funding"),
            $type,
            $recorded->externalRef->provider,
            $recorded->money,
            $reason,
        );

        // Ask the routing about the transfer as it will be posted, so a routing that
        // places it on another basis refuses now, before any money moves.
        $transferBasis = $chart->basisFor($due->confirmed($recorded->id->toString(), $recorded->occurredAt));

        if ($transferBasis !== $basis) {
            throw UnroutablePayout::transferHeldOnAnotherBasis(
                $recorded->type->wireName(),
                $basis,
                $type->wireName(),
                $transferBasis,
            );
        }

        return Some($due);
    }
}
