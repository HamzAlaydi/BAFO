<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\Assistant;

use App\Support\Exceptions\ApiException;
use Throwable;

/**
 * 503 `assistant_unavailable`: «مساعد بافو» cannot answer right now (the driver is disabled, the key
 * is missing, or the model API failed). The visitor gets the generic message and the form; the
 * cause (`reason`, and the SDK exception as `previous`) is logged where it happens, never returned.
 * Not reported again: an outage of the model is expected, not a bug of ours.
 */
final class AssistantUnavailable extends ApiException
{
    public function __construct(public readonly string $reason = 'disabled', ?Throwable $previous = null)
    {
        parent::__construct(
            'assistant_unavailable',
            messageKey: 'billing.errors.assistant_unavailable',
            status: 503,
            previous: $previous,
        );
    }

    public function shouldReport(): bool
    {
        return false;
    }
}
