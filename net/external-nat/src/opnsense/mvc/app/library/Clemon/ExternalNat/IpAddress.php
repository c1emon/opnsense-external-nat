<?php

namespace Clemon\ExternalNat;

/** Parse host literals independently of their policy eligibility (including observed drift). */
final class IpAddress
{
    public static function canonical(string $ip): ?string
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP) || ($packed = @inet_pton($ip)) === false
            || str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return null;
        }
        return inet_ntop($packed);
    }

    public static function family(string $ip): ?string
    {
        return self::canonical($ip) === null ? null : (str_contains($ip, ':') ? 'IPv6' : 'IPv4');
    }

    /** Address classes recognized by v7. Apply any narrower grants in StaticPolicy. */
    public static function category(string $ip): ?string
    {
        $family = self::family($ip);
        if ($family === null) {
            return null;
        }
        if ($family === 'IPv6') {
            return match (true) {
                self::contains(['fc00::/7'], $ip) => 'ULA',
                // Exclude special-use, documentation and transition ranges from static grants.
                self::contains(['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'], $ip) => null,
                self::contains(['2000::/3'], $ip) => 'GlobalUnicast',
                default => null,
            };
        }
        return match (true) {
            self::contains(['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'], $ip) => 'Private',
            self::contains(['100.64.0.0/10'], $ip) => 'Shared',
            self::contains(['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24',
                '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24',
                '203.0.113.0/24', '224.0.0.0/3'], $ip) => null,
            default => 'GlobalUnicast',
        };
    }

    public static function cidr(string $value): bool
    {
        if (!preg_match('~^([^/]+)/(0|[1-9][0-9]{0,2})$~D', $value, $m)) {
            return false;
        }
        $family = self::family($m[1]);
        return $family !== null && (int)$m[2] <= ($family === 'IPv4' ? 32 : 128);
    }

    /** The ranges have already passed cidr(). Never match across families, including /0. */
    public static function contains(array $ranges, string $ip): bool
    {
        $address = inet_pton($ip);
        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $prefix = inet_pton($network);
            $bytes = intdiv((int)$bits, 8);
            $remaining = (int)$bits % 8;
            if (strlen($prefix) === strlen($address) && strncmp($address, $prefix, $bytes) === 0
                && (!$remaining || ((ord($address[$bytes]) ^ ord($prefix[$bytes])) >> (8 - $remaining)) === 0)) {
                return true;
            }
        }
        return false;
    }
}
