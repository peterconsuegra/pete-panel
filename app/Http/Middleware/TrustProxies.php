<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A proxy in front of the panel says who the visitor is in X-Forwarded-* headers. Anyone can send
 * those headers, and the login limits count by IP, so only the proxies listed in
 * PETE_TRUSTED_PROXIES are believed. X-Forwarded-Proto is always read: it only decides whether the
 * visitor's own links start with https, and a panel behind Cloudflare may need it.
 */
class TrustProxies extends Middleware
{
    protected $proxies = '*';

    protected $headers =
        Request::HEADER_X_FORWARDED_FOR   |
        Request::HEADER_X_FORWARDED_HOST  |
        Request::HEADER_X_FORWARDED_PORT  |
        Request::HEADER_X_FORWARDED_PROTO;

    public function handle(Request $request, Closure $next)
    {
        if (! $this->comesFromKnownProxy($request)) {
            foreach (['X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Port'] as $header) {
                $request->headers->remove($header);
            }
        }

        return parent::handle($request, $next);
    }

    private function comesFromKnownProxy(Request $request): bool
    {
        $proxies = array_filter(array_map('trim', explode(',', (string) config('pete.trusted_proxies'))));

        return $proxies !== [] && IpUtils::checkIp((string) $request->server->get('REMOTE_ADDR'), $proxies);
    }
}
