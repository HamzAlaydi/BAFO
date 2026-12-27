<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Gateways;

use App\Modules\Billing\Contracts\PaymentGateway;
use App\Modules\Billing\Models\Payment;
use App\Support\Exceptions\ApiException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Resolves PaymentGateway drivers by name (ARCHITECTURE §13.6, §15.1). New checkouts use the
 * configured driver (`bafo.billing.gateway.driver`); an existing payment is always handled by
 * the driver recorded in `payments.gateway`.
 *
 * When payments cannot be taken (the fake driver in production, SECURITY_REVIEW S-10; PayTabs or
 * Moyasar without keys; an unknown driver name), the payment endpoints answer 503
 * `payments_unavailable` (infra/aws/ENV_CONTRACT.md) and nothing else is affected: the trial, the
 * plans and the existing records keep working.
 */
final readonly class PaymentGatewayManager
{
    public const string UNAVAILABLE = 'payments_unavailable';

    /**
     * @var array<string, class-string<PaymentGateway>>
     */
    public const array DRIVERS = [
        FakePaymentGateway::NAME => FakePaymentGateway::class,
        MoyasarPaymentGateway::NAME => MoyasarPaymentGateway::class,
        PayTabsPaymentGateway::NAME => PayTabsPaymentGateway::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * 503 `payments_unavailable` with the localized "online payment is not available" message.
     */
    public static function unavailable(): ApiException
    {
        return new ApiException(self::UNAVAILABLE, 'billing.errors.gateway_not_configured', 503);
    }

    public function defaultName(): string
    {
        $driver = config('bafo.billing.gateway.driver', FakePaymentGateway::NAME);

        return is_string($driver) && $driver !== '' ? $driver : FakePaymentGateway::NAME;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, self::DRIVERS);
    }

    public function driver(?string $name = null): PaymentGateway
    {
        $name ??= $this->defaultName();

        if (! $this->has($name)) {
            throw new InvalidArgumentException("Unknown payment gateway [{$name}].");
        }

        // The fake gateway is a development tool: production refuses it rather than open
        // checkouts nobody can pay (SECURITY_REVIEW S-10).
        if ($name === FakePaymentGateway::NAME && $this->container->make(Application::class)->isProduction()) {
            throw self::unavailable();
        }

        /** @var PaymentGateway $driver */
        $driver = $this->container->make(self::DRIVERS[$name]);

        return $driver;
    }

    public function for(Payment $payment): PaymentGateway
    {
        return $this->driver($payment->gateway);
    }

    /**
     * Called by the checkout actions before a payment that needs the gateway is created, so a
     * deployment without payment keys refuses cleanly instead of leaving failed payments behind.
     *
     * @throws ApiException payments_unavailable (503)
     */
    public function ensureAvailable(?string $name = null): void
    {
        $name ??= $this->defaultName();

        if (! $this->has($name)) {
            Log::error('Payments unavailable: unknown payment gateway configured.', ['gateway' => $name]);

            throw self::unavailable();
        }

        if (! $this->driver($name)->available()) {
            Log::warning('Payments unavailable: the payment gateway is not configured.', ['gateway' => $name]);

            throw self::unavailable();
        }
    }
}
