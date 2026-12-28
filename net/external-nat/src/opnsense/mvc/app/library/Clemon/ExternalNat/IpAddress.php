<?php

namespace Clemon\ExternalNat;

/** Parse host literals independently of their policy eligibility (including observed drift). */
final class IpAddress
{
    private const PRIVATE = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
    private const SHARED = ['100.64.0.0/10'];
    private const RESERVED4 = ['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/3'];
    private const RESERVED6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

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
                self::contains(self::RESERVED6, $ip) => null,
                self::contains(['2000::/3'], $ip) => 'GlobalUnicast',
                default => null,
            };
        }
        return match (true) {
            self::contains(self::PRIVATE, $ip) => 'Private',
            self::contains(self::SHARED, $ip) => 'Shared',
            self::contains(self::RESERVED4, $ip) => null,
            default => 'GlobalUnicast',
        };
    }

    /** CIDRs are nested or disjoint. Split only at category boundaries or the excluded target. */
    public static function possible(string $cidr, array $categories, string $target): bool
    {
        [$ip, $bits] = explode('/', $cidr);
        $bits = (int)$bits;
        $bytes = inet_pton($ip);
        $width = 8 * strlen($bytes);
        $mask = str_pad(str_repeat("\xff", intdiv($bits, 8))
            . ($bits % 8 ? chr(256 - (1 << (8 - $bits % 8))) : ''), strlen($bytes), "\0");
        $low = $bytes & $mask;
        $first = inet_ntop($low);
        if ($first !== $target && in_array(self::category($first), $categories, true)) {
            return true;
        }
        if ($bits === $width) {
            return false;
        }
        $edges = $width === 32 ? [...self::PRIVATE, ...self::SHARED, ...self::RESERVED4]
            : ['2000::/3', ...self::RESERVED6];
        $split = $first === $target;
        foreach ($edges as $edge) {
            [$base, $length] = explode('/', $edge);
            if ($length > $bits && self::contains([$cidr], $base)) {
                $split = true;
                break;
            }
        }
        if (!$split) {
            return false;
        }
        $high = $low;
        $index = intdiv($bits, 8);
        $high[$index] = chr(ord($high[$index]) | (128 >> ($bits % 8)));
        $next = $bits + 1;
        return self::possible("$first/$next", $categories, $target)
            || self::possible(inet_ntop($high) . "/$next", $categories, $target);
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
