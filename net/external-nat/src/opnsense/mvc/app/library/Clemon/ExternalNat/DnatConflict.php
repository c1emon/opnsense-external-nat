<?php

namespace Clemon\ExternalNat;

/** Earlier translations for a single IPv4 TCP endpoint with unrestricted sources. */
final class DnatConflict
{
    public static function forEntry(array $lines, string $device, array $entry): string
    {
        if (!StaticProfile::supports($entry)) {
            return 'Unknown';
        }
        return self::inspect($lines, $device, $entry['externalAddress'], $entry['externalPort']);
    }

    public static function inspect(array $lines, string $device, string $address, int $port): string
    {
        $result = 'Clear';
        foreach ($lines as $line) {
            if (preg_match('/^(?:no )?(?:nat|nat-anchor) /', $line)) {
                continue;
            }
            if (preg_match('/^(?:no )?binat(?: on [a-zA-Z0-9_.-]+)? inet6 /', $line)) {
                continue;
            }
            if (!preg_match(
                '/^(no )?(rdr(?:-anchor "[^"]+")?)(?: pass)?(?: log(?: \([a-z0-9, ]+\))?)?'
                . '(?: on ([a-zA-Z0-9_.-]+))?'
                . '(?: (inet6?))?(?: proto (\w+))? (.*)$/D',
                $line,
                $m
            )) {
                $result = 'Unknown';
                continue;
            }
            [, $no, $kind, $on, $family, $proto, $rest] = $m;
            if (
                // FreeBSD if_addgroup rejects names ending in an ASCII digit.
                ($on !== '' && $on !== $device && preg_match('/[0-9]$/D', $on)) || $family === 'inet6'
                || in_array($proto, ['udp', 'carp', 'icmp', 'ipv6-icmp'], true)
            ) {
                continue;
            }
            if (
                $kind !== 'rdr' || !in_array($proto, ['', StaticProfile::PF_PROTOCOL], true)
                || !preg_match('/^from (\S+) to (\S+)(?: port = (\d+))?(.*)$/D', $rest, $fields)
            ) {
                $result = 'Unknown';
                continue;
            }
            [, $src, $dst, $number, $suffix] = $fields;
            if ($number !== '' && (int)$number !== $port) {
                continue;
            }
            if ($dst !== 'any' && filter_var($dst, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $dst !== $address) {
                continue;
            }
            if (
                ($on !== '' && $on !== $device) || $no !== '' || !in_array($dst, ['any', $address], true)
                || ($src !== 'any' && !filter_var($src, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
                || !preg_match('/^ -> [0-9.]+(?: port \d+)?$/D', $suffix)
            ) {
                $result = 'Unknown';
                continue;
            }
            return 'AdminConflict';
        }
        return $result;
    }
}
