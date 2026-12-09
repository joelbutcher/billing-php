<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use JoelButcher\Billing\Contracts\Shared\Identifier;

/**
 * Names one withdrawal of unused balance inside a customer's balance stream. It is
 * not a stream of its own: the withdrawal lives on the balance, so reserving the
 * money and releasing it on failure are recorded in the same stream as every other
 * movement of that balance.
 *
 * Mint a fresh id for each withdrawal the customer asks for. Requesting again with
 * the same id is treated as a redelivery of the same request, and a retry after a
 * failed withdrawal is a new withdrawal with a new id.
 */
final readonly class WithdrawalId extends Identifier {}
