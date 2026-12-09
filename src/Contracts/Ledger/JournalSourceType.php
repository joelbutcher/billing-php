<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

enum JournalSourceType: string
{
    case Transaction = 'transaction';
    case Event = 'event';
}
