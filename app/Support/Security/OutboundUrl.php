<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Addresses this server is asked to fetch (§14).
 *
 * Feed URLs, partner webhook URLs: each comes from a form or an API call,
 * and a server that will fetch `http://169.254.169.254/` or
 * `http://localhost:6379/` on request is a way into the network it sits
 * in. The check used to look at the first address only and then let the
 * HTTP client follow redirects — so a public URL that answered "302, go
 * to localhost" was fetched anyway.
 */
final class OutboundUrl
{
    public const MAX_REDIRECTS = 3;

    /**
     * A public http(s) address: resolves, and to nothing private.
     */
    public static function isPublic(string $url): bool
    {
        $ips = self::resolve($url);

        if ($ips === null || $ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Certainly not for us to call: not http(s), or pointing inside.
     *
     * Unlike isPublic(), a name that does not resolve is not "internal" —
     * the request will simply fail. For addresses that are stored now and
     * called later, when DNS may say something else.
     */
    public static function isInternal(string $url): bool
    {
        $ips = self::resolve($url);

        if ($ips === null) {
            return true;
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * GET a public address, following redirects only to other public ones.
     *
     * @param  array<string,string>  $headers
     *
     * @throws RuntimeException when any hop points inside, or there are too many
     */
    public static function get(string $url, array $headers = [], int $timeout = 20): Response
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! self::isPublic($url)) {
                throw new RuntimeException($hop === 0
                    ? 'The address must be a public http(s) address.'
                    : 'The address redirects somewhere that is not a public http(s) address.');
            }

            $response = Http::timeout($timeout)
                ->withHeaders($headers)
                ->withOptions(['allow_redirects' => false] + self::pinned($url))
                ->get($url);

            $location = (string) $response->header('Location');

            if (! $response->redirect() || $location === '') {
                return $response;
            }

            $url = self::absolute($location, $url);
        }

        throw new RuntimeException('The address redirects too many times.');
    }

    /**
     * Client options that make the request go to the address that was
     * just checked, and nowhere else.
     *
     * A name is looked up once to check it and again to connect; whoever
     * runs the DNS can answer "a public address" the first time and
     * "127.0.0.1" the second. Pinning the checked address to the
     * connection closes that gap.
     *
     * @return array<string,mixed>
     */
    public static function pinned(string $url): array
    {
        $parts = parse_url($url);
        $host = trim((string) ($parts['host'] ?? ''), '[]');
        $ips = self::resolve($url);

        if ($host === '' || $ips === null || $ips === [] || filter_var($host, FILTER_VALIDATE_IP) !== false || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }

        $port = (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? 'https')) === 'http' ? 80 : 443));

        return ['curl' => [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, $ips[0])]]];
    }

    /**
     * @return array<int,string>|null null when it is not an http(s) URL at all
     */
    protected static function resolve(string $url): ?array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }

        $host = trim((string) ($parts['host'] ?? ''), '[]');

        if ($host === '') {
            return null;
        }

        // A hostname is resolved first, so `internal.example.com` pointing
        // at 10.0.0.5 is caught alongside a literal address.
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : (array) (gethostbynamel($host) ?: []);
    }

    protected static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    protected static function absolute(string $location, string $base): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        return str_starts_with($location, '/')
            ? $origin.$location
            : $origin.rtrim(dirname($parts['path'] ?? '/'), '/').'/'.$location;
    }
}
