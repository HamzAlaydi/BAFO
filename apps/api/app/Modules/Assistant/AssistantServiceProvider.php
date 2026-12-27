<?php

declare(strict_types=1);

namespace App\Modules\Assistant;

use App\Modules\Assistant\Contracts\ChatModel;
use App\Modules\Assistant\Services\AssistantManager;
use App\Modules\Assistant\Services\FakeChatModel;
use App\Modules\Assistant\Services\KnowledgeBase;
use App\Modules\Assistant\Services\MantleChatModel;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Assistant module: «مساعد بافو», the in-product help assistant for customers and visitors
 * (`POST /assistant/messages`, routes/app_v1/assistant.php). Stateless: no tables; the browser
 * keeps the transcript. The enterprise request-a-quote assistant stays in Billing.
 */
final class AssistantServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->singleton(AssistantManager::class);
        $this->app->singleton(KnowledgeBase::class);
        $this->app->singleton(FakeChatModel::class);
        $this->app->bind(ChatModel::class, fn (): ChatModel => $this->app->make(AssistantManager::class)->driverName() === AssistantManager::MANTLE
            ? MantleChatModel::fromConfig()
            : $this->app->make(FakeChatModel::class));
    }

    /**
     * The client's address for rate limiting: an IPv4 address as is, an IPv6 address as its /64.
     */
    public static function clientNetwork(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $packed = inet_pton($ip);

        return $packed === false ? $ip : bin2hex(substr($packed, 0, 8)).'/64';
    }

    public function boot(): void
    {
        parent::boot();

        // Each message may cost several model calls: per signed-in user, else per IP (an IPv6
        // client is counted per /64, which one home or phone holds whole), plus a budget shared by
        // all visitors that caps the spend without starving customers.
        RateLimiter::for('assistant', static function (Request $request): array {
            $user = $request->user('sanctum');
            $key = $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.self::clientNetwork((string) $request->ip());

            $limits = [
                Limit::perMinute((int) config('bafo.assistant.per_minute', 8))->by('assistant:minute:'.$key),
                Limit::perDay((int) config('bafo.assistant.per_day', 100))->by('assistant:day:'.$key),
            ];

            if ($user === null) {
                $limits[] = Limit::perMinute((int) config('bafo.assistant.visitors_per_minute', 60))->by('assistant:visitors:minute');
                $limits[] = Limit::perDay((int) config('bafo.assistant.visitors_per_day', 2000))->by('assistant:visitors:day');
            }

            return $limits;
        });
    }
}
