<?php

namespace App\Domain\Partners;

final class PartnerWebhookDestination
{
    /** @return array{url: string, secret: string, host: string}|null */
    public function settings(string $alias, string $organization): ?array
    {
        $destinations = config('partner_webhooks.destinations');
        $destination = is_array($destinations) ? ($destinations[$alias] ?? null) : null;
        if (! is_array($destination) || ($destination['organization'] ?? null) !== $organization) {
            return null;
        }
        $url = $destination['url'] ?? null;
        $secret = $destination['secret'] ?? null;
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! is_string($secret) || strlen($secret) < 32) {
            return null;
        }
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (($parts['scheme'] ?? null) !== 'https' || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)
            || str_ends_with($host, '.local') || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            return null;
        }

        return ['url' => $url, 'secret' => $secret, 'host' => $host];
    }

    /** @return array{url: string, secret: string, host: string, curl: array<int, list<string>>}|null */
    public function transport(string $alias, string $organization): ?array
    {
        $destination = $this->settings($alias, $organization);
        if (! $destination) {
            return null;
        }
        $host = $destination['host'];
        // This reserved suffix permits Http::fake() tests without touching DNS.
        if (app()->environment('testing') && str_ends_with($host, '.test')) {
            return [...$destination, 'curl' => []];
        }
        if (! extension_loaded('curl') || ! defined('CURLOPT_RESOLVE') || ! defined('FILTER_FLAG_GLOBAL_RANGE')) {
            return null;
        }
        // Pin a validated global address, preserving the original HTTPS host/SNI.
        // Do not let a second DNS query or a redirect select a different address.
        $addresses = gethostbynamel($host);
        if (! $addresses) {
            return null;
        }
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
        }

        return [...$destination, 'curl' => [CURLOPT_RESOLVE => ["$host:443:".$addresses[0]]]];
    }
}
