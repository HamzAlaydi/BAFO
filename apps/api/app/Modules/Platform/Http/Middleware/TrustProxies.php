<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Platform\Support\AppUrl;
use Closure;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's TrustProxies (replaced in bootstrap/app.php) for the AWS topology of
 * infra/aws/ENV_CONTRACT.md: CloudFront → ALB → task.
 *
 * - In production with an https APP_URL the request is first pinned to APP_URL (AppUrl): its
 *   scheme, host and port never come from X-Forwarded-Proto/Host/Port (the ALB → task leg is
 *   plain HTTP).
 * - `bafo.platform.proxy.hops` (TRUSTED_PROXY_HOPS) = n: the immediate peer and the last n - 1
 *   X-Forwarded-For entries are the proxies, and the client address is the entry before them, so
 *   a client cannot pick its own address (rate limits, audit log) by sending X-Forwarded-For.
 *   Unset: Laravel's `*` from bootstrap/app.php (every address trusted: the first entry), as on
 *   the hosted demo.
 */
final class TrustProxies extends BaseTrustProxies
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (AppUrl::pinned()) {
            AppUrl::pinRequest($request);
        }

        return parent::handle($request, $next);
    }

    /**
     * The number of proxies in front of the app, or null to trust every address.
     */
    public static function hops(): ?int
    {
        $hops = config('bafo.platform.proxy.hops');

        if (! is_numeric($hops) || (int) $hops < 1) {
            return null;
        }

        return (int) $hops;
    }

    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $hops = self::hops();

        if ($hops === null) {
            parent::setTrustedProxyIpAddresses($request);

            return;
        }

        $forwardedFor = array_map(trim(...), explode(',', implode(',', $request->headers->all('X-Forwarded-For'))));
        $proxies = [(string) $request->server->get('REMOTE_ADDR'), ...array_slice($forwardedFor, -($hops - 1), $hops - 1)];

        $request::setTrustedProxies(
            array_values(array_filter($proxies, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)),
            $this->getTrustedHeaderNames(),
        );
    }
}
