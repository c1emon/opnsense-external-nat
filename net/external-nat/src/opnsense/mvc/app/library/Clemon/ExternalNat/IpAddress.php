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
