<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

use App\Support\Exceptions\ApiException;
use RuntimeException;
use Throwable;

/**
 * The help assistant cannot answer now (disabled, model unreachable, throttled upstream). The
 * endpoint answers 503 `assistant_unavailable`; the reason is only logged.
 */
final class AssistantUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Assistant unavailable: '.$reason, 0, $previous);
    }

    public function toApiException(): ApiException
    {
        return new AssistantUnavailableResponse($this);
    }
}
