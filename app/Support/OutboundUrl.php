<?php

namespace App\Support;

class OutboundUrl
{
    public static function problem(string $url, array $allowedHosts): ?string
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (($parts['scheme'] ?? '') !== 'https' || $host === '') {
            return 'The endpoint must be a full https:// address.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The endpoint may not contain a username or password.';
        }

        if (! self::hostAllowed($host, $allowedHosts)) {
            return 'This endpoint host is not allowed. Allowed: '.(implode(', ', $allowedHosts) ?: 'none').'.';
        }

        foreach (self::addressesOf($host) as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'The endpoint points to a private or internal address.';
            }
        }

        return null;
    }

    /** @param  list<string>  $allowedHosts */
    protected static function hostAllowed(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowed) {
            $allowed = strtolower(trim($allowed, " .\t"));
            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The IPs a host resolves to (the host itself when it is an IP literal).
     * An unresolvable host returns none: the call would fail anyway.
     *
     * @return list<string>
     */
    protected static function addressesOf(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return $ips;
    }
}