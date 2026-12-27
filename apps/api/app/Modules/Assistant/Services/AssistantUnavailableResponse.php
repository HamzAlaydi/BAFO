<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

use App\Support\Exceptions\ApiException;
use Throwable;

/**
 * 503 `assistant_unavailable`. Expected (disabled, busy, upstream throttle, a slow model): the cause
 * is already logged where it happened, so the response is not reported again as an error (it must
 * not trip the error-log alarms from anonymous traffic).
 */
final class AssistantUnavailableResponse extends ApiException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('assistant_unavailable', 'assistant.errors.unavailable', 503, previous: $previous);
    }

    public function shouldReport(): bool
    {
        return false;
    }
}
