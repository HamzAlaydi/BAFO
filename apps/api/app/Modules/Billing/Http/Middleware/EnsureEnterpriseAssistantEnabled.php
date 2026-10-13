<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Middleware;

use App\Modules\Billing\Services\Assistant\AssistantUnavailable;
use App\Modules\Billing\Services\Assistant\EnterpriseAssistantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The «مساعد بافو» endpoints answer 503 `assistant_unavailable` while the driver is disabled
 * (`bafo.ai.driver`), before any validation or lookup: the web then shows the form.
 */
final readonly class EnsureEnterpriseAssistantEnabled
{
    public function __construct(private EnterpriseAssistantManager $assistants) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->assistants->enabled()) {
            throw new AssistantUnavailable('disabled');
        }

        return $next($request);
    }
}
