<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

enum MethodFamily: string
{
    case Instant = 'instant';
    case AuthCapture = 'auth_capture';
    case Mandate = 'mandate';
    case Recurring = 'recurring';
}
