<?php

declare(strict_types=1);

namespace App\Modules\Billing\Data;

/**
 * A verified gateway webhook (ARCHITECTURE §13.6): the gateway reference of the payment it is
 * about. The state itself is always re-read with `PaymentGateway::fetch()`, never taken from
 * the body. An authentic call about no payment of ours (e.g. Moyasar's webhook verification
 * event) has an empty reference: it is acknowledged and nothing else happens.
 */
final readonly class GatewayWebhook
{
    public function __construct(public string $reference) {}

    public static function none(): self
    {
        return new self('');
    }

    public function concernsPayment(): bool
    {
        return $this->reference !== '';
    }
}
