<?php

namespace GabeHirakawa\Fastdl\Sync;

use Closure;

/**
 * Checks a user-supplied S3 endpoint before the panel or an agent connects to it,
 * so a storage form cannot be used to reach services on the panel's own network.
 */
final class EndpointGuard
{
    /** @var Closure(string): string[] */
    private Closure $resolver;

    /**
     * @param  (Closure(string): string[])|null  $resolver  Returns the IP addresses of a host name
     */
    public function __construct(private readonly bool $allowPrivate = false, ?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $host): array {
            $addresses = [];
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $addresses[] = $record['ip'] ?? $record['ipv6'] ?? null;
            }

            return array_values(array_filter($addresses));
        };
    }

    /**
     * Returns null when the endpoint is acceptable, otherwise a short reason.
     */
    public function check(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
            return 'invalid';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return 'invalid';
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowPrivate)) {
            return 'scheme';
        }

        if ($this->allowPrivate) {
            return null;
        }

        $host = trim($parts['host'], '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);
        if ($addresses === []) {
            return 'unresolvable';
        }

        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                return 'private';
            }
        }

        return null;
    }

    public static function isPublicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }

        // IPv4-mapped IPv6 (::ffff:a.b.c.d) is judged as the IPv4 address it wraps.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $address, $matches)) {
            $address = $matches[1];
        }

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Carrier-grade NAT and IPv6 unique-local / link-local are not covered by the flags on every PHP build.
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($address);

            return !($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }

        $first = strtolower(substr($address, 0, 2));

        return !in_array($first, ['fc', 'fd', 'fe'], true);
    }
}
