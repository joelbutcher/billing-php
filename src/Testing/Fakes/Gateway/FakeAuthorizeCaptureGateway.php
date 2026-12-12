<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsAuthorizationReversal;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsAuthorizeCapture;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsIncrementalAuthorization;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * A fake covering the whole two-phase flow: authorize, (partial) capture, void,
 * increment and partial reversal. Each call acks by default (or declines when
 * configured) and is recorded for assertion.
 *
 * It implements all three authorization capabilities, which a real adapter may well not
 * — plenty of providers offer auth/capture without increments, or voiding without
 * partial reversal. That is the point of them being separate interfaces, and a consumer
 * asking "can this gateway do X" must ask the capability, never the provider name.
 */
final class FakeAuthorizeCaptureGateway extends RecordingGateway implements
    SupportsAuthorizationReversal,
    SupportsAuthorizeCapture,
    SupportsIncrementalAuthorization
{
    /** @var list<AuthorizeRequest> */
    private array $authorizations = [];

    /** @var list<RecordedCapture> */
    private array $captures = [];

    /** @var list<ExternalRef> */
    private array $voids = [];

    /** @var list<RecordedAuthorizationAdjustment> */
    private array $increments = [];

    /** @var list<RecordedAuthorizationAdjustment> */
    private array $authorizationReversals = [];

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function authorize(AuthorizeRequest $request): Result
    {
        $this->authorizations[] = $request;

        return $this->settle('authorization');
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function capture(ExternalRef $authorization, Money $amount): Result
    {
        $this->captures[] = new RecordedCapture($authorization, $amount);

        return $this->settle('capture');
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function void(ExternalRef $authorization): Result
    {
        $this->voids[] = $authorization;

        return $this->settle('void');
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function incrementAuthorization(ExternalRef $authorization, Money $additionalAmount): Result
    {
        $this->increments[] = new RecordedAuthorizationAdjustment($authorization, $additionalAmount);

        return $this->settle('authorization');
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function reverseAuthorization(ExternalRef $authorization, Money $amount): Result
    {
        $this->authorizationReversals[] = new RecordedAuthorizationAdjustment($authorization, $amount);

        return $this->settle('authorization_reversal');
    }

    /**
     * @return list<RecordedAuthorizationAdjustment>
     */
    public function increments(): array
    {
        return $this->increments;
    }

    /**
     * @return list<RecordedAuthorizationAdjustment>
     */
    public function authorizationReversals(): array
    {
        return $this->authorizationReversals;
    }

    /**
     * @return list<AuthorizeRequest>
     */
    public function authorizations(): array
    {
        return $this->authorizations;
    }

    /**
     * @return list<RecordedCapture>
     */
    public function captures(): array
    {
        return $this->captures;
    }

    /**
     * @return list<ExternalRef>
     */
    public function voids(): array
    {
        return $this->voids;
    }
}
