<?php

declare(strict_types=1);

namespace App\Modules\Platform\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * APP_URL as the only source of the public scheme, host and port (infra/aws/ENV_CONTRACT.md).
 *
 * In production with an https APP_URL the API sits behind CloudFront → ALB, and the ALB → task leg
 * is plain HTTP: the ALB sends `X-Forwarded-Proto: http`, CloudFront may forward the client's own
 * X-Forwarded-* headers, and the Host may be the ALB's name. So:
 *
 * - pinRequest() (Platform's TrustProxies, first in the global middleware) gives every request the
 *   scheme, host and port of APP_URL and drops X-Forwarded-Proto/Host/Port/Prefix and Forwarded.
 *   Nothing a proxy or client sends can make a request http (secure session cookie, HSTS, signed
 *   URLs such as Livewire's upload and preview routes, used when its temporary upload disk is not
 *   S3: config/filesystems.php) or point generated URLs at another host.
 * - forceUrlGeneration() (AppServiceProvider) makes every generated URL start with APP_URL in
 *   https, in queued jobs and commands too.
 *
 * Elsewhere (local, testing, the hosted demo) nothing changes: the demo's proxy terminates TLS and
 * its X-Forwarded-Proto is trusted as before.
 */
final class AppUrl
{
    /**
     * Forwarded headers that describe the scheme, host, port or path prefix.
     */
    private const array FORWARDED_URL_HEADERS = ['X-Forwarded-Proto', 'X-Forwarded-Host', 'X-Forwarded-Port', 'X-Forwarded-Prefix', 'Forwarded'];

    public static function pinned(): bool
    {
        return app()->isProduction() && str_starts_with(self::url(), 'https://');
    }

    public static function pinRequest(Request $request): void
    {
        $host = parse_url(self::url(), PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return;
        }

        $port = parse_url(self::url(), PHP_URL_PORT);
        $hostHeader = is_int($port) && $port !== 443 ? $host.':'.$port : $host;

        foreach (self::FORWARDED_URL_HEADERS as $header) {
            $request->headers->remove($header);
        }

        $request->headers->set('Host', $hostHeader);
        $request->server->set('HTTP_HOST', $hostHeader);
        $request->server->set('SERVER_NAME', $host);
        $request->server->set('SERVER_PORT', is_int($port) ? $port : 443);
        $request->server->set('HTTPS', 'on');
        $request->server->set('REQUEST_SCHEME', 'https');
    }

    public static function forceUrlGeneration(): void
    {
        URL::forceRootUrl(rtrim(self::url(), '/'));
        URL::forceScheme('https');
    }

    private static function url(): string
    {
        $url = config('app.url');

        return is_string($url) ? $url : '';
    }
}
