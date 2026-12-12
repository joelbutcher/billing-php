<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;

/**
 * Builds a {@see PostingContext} over the default chart for a transaction of
 * the type under test, so each type's test reads as the account codes it posts.
 */
trait PostsAgainstTheDefaultChart
{
    /**
     * @param non-empty-string $provider
     * @param non-empty-string $residency
     */
    private static function context(
        TransactionType $type,
        string $provider = 'stripe',
        string $residency = 'internal',
        PayoutBankRouting $banks = new SingleBank(),
        ChartOfAccounts $chart = new DefaultChartOfAccounts(),
    ): PostingContext {
        return new PostingContext(
            new Transaction(
                TransactionId::fromString('txn-1'),
                $type,
                Money::of('42.00', 'GBP'),
                new ExternalRef(Provider::fromString($provider), 'ref', 'ref_1'),
                new Provenance(ProvenanceType::Payment, 'pay_1'),
                Instant::of(1_750_000_000),
            ),
            $chart,
            $banks,
            $residency,
        );
    }

    /** The pair as the type actually posts it, asked the way every caller must ask. */
    private static function posted(PostingContext $context): AccountPair
    {
        return $context->postingPair();
    }
}
