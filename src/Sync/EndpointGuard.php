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
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }

        // Work on the binary form, so every spelling of an address is judged the same.
        if (strlen($packed) === 16) {
            $head = substr($packed, 0, 12);

            // IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible (::a.b.c.d) and NAT64 (64:ff9b::/96)
            // all reach the IPv4 address in the last four bytes.
            if ($head === str_repeat("\0", 10) . "\xff\xff" || $head === "\x00\x64\xff\x9b" . str_repeat("\0", 8) || ($head === str_repeat("\0", 12) && substr($packed, 12) !== "\0\0\0\0" && substr($packed, 12) !== "\0\0\0\1")) {
                $packed = substr($packed, 12);
            }
        }

        $address = (string) inet_ntop($packed);

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            // Carrier-grade NAT is not covered by the flags.
            $long = ip2long($address);

            return !($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'));
        }

        // Unique-local (fc00::/7), link-local (fe80::/10), site-local (fec0::/10) and multicast (ff00::/8)
        $first = ord($packed[0]);

        return !(($first & 0xfe) === 0xfc || $first === 0xfe || $first === 0xff);
    }
}
