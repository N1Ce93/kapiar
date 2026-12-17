<?php

namespace App\Services\Monitoring;

use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

class SiteHttp
{
    public static function validUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';

        return in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['port']) && ! str_contains($url, '\\')
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && preg_match('/\.[a-z][a-z0-9-]+$/iD', $host)
            && ! preg_match('/\.(?:localhost|local|internal)$/iD', $host);
    }

    public static function request(): PendingRequest
    {
        // The transport runs for every redirect, feed and article, after Laravel's HTTP fakes.
        return Http::withHeaders(UrlHelper::crawlerHeaders())->setHandler(static function (RequestInterface $request, array $options) {
            $uri = $request->getUri();
            if (! self::validUrl((string) $uri)) {
                throw new RuntimeException('A public HTTP(S) website is required.');
            }

            $host = $uri->getHost();
            $port = $uri->getScheme() === 'https' ? 443 : 80;
            $addresses = gethostbynamel($host) ?: [];
            $public = array_filter($addresses, static fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE));
            if (! $public || count($public) !== count($addresses)) {
                throw new RuntimeException('Website does not resolve to a public address.');
            }

            // Pin the validated IPs so a second DNS lookup cannot change the destination.
            $options['proxy'] = '';
            $options['curl'][CURLOPT_PROXY] = '';
            $options['curl'][CURLOPT_RESOLVE] = ["$host:$port:".implode(',', $public)];

            return (new CurlHandler)($request, $options);
        });
    }
}
