<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

use App\Modules\Billing\Contracts\EInvoicing;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/**
 * Resolves EInvoicing drivers by name (ARCHITECTURE §13.7, §15.1), `bafo.billing.einvoicing.driver`
 * (env EINVOICING_DRIVER):
 *
 * - `phase1`: ZATCA phase 1 (generation), the production default;
 * - `fake`: development only. Production refuses it (EInvoicingNotConfigured), the way
 *   PaymentGatewayManager refuses the fake gateway: invoices are held, never faked as cleared.
 */
final readonly class EInvoicingManager
{
    /**
     * @var array<string, class-string<EInvoicing>>
     */
    public const array DRIVERS = [
        Phase1EInvoicing::NAME => Phase1EInvoicing::class,
        FakeEInvoicing::NAME => FakeEInvoicing::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * The configured driver; without one, `phase1` in production and `fake` elsewhere.
     */
    public function defaultName(): string
    {
        $driver = config('bafo.billing.einvoicing.driver');

        if (is_string($driver) && trim($driver) !== '') {
            return trim($driver);
        }

        return $this->isProduction() ? Phase1EInvoicing::NAME : FakeEInvoicing::NAME;
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, self::DRIVERS);
    }

    /**
     * @throws EInvoicingNotConfigured an unknown driver, or the fake driver in production
     */
    public function driver(?string $name = null): EInvoicing
    {
        $name ??= $this->defaultName();

        if (! $this->has($name)) {
            throw new EInvoicingNotConfigured($name, EInvoicingNotConfigured::UNKNOWN);
        }

        // The fake driver marks every invoice `cleared` with made-up ids: a development tool,
        // never a tax invoice.
        if ($name === FakeEInvoicing::NAME && $this->isProduction()) {
            throw new EInvoicingNotConfigured($name);
        }

        /** @var EInvoicing $driver */
        $driver = $this->container->make(self::DRIVERS[$name]);

        return $driver;
    }

    private function isProduction(): bool
    {
        return $this->container->make(Application::class)->isProduction();
    }
}
