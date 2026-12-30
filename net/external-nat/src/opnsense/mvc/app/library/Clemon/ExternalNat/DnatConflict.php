<?php

namespace Clemon\ExternalNat;

/** Main rules visible to a managed endpoint. Independent anchor contents are operator-managed. */
final class DnatConflict
{
    public static function forEntry(array $lines, string $device, array $entry): string
    {
        if (!StaticProfile::supports($entry) || !MappingEntry::valid((object)$entry)) {
            return 'Unknown';
        }
        return self::inspect($lines, $device, $entry['externalAddress'], $entry['externalPort'], $entry['protocol'],
            $entry['mode'] === 'Firewall');
    }

    public static function inspect(array $lines, string $device, string $address, int $port, string $protocol,
        bool $direct = false): string
    {
        $requested = IpAddress::family($address);
        if ($requested === null || !in_array($protocol, MappingEntry::PROTOCOLS, true)) {
            return 'Unknown';
        }
        $address = IpAddress::canonical($address);
        $pfFamily = $requested === 'IPv6' ? 'inet6' : 'inet';
        $expected = strtolower($protocol);
        $result = 'Clear';
        foreach ($lines as $line) {
            if (preg_match('/^(?:no )?(?:nat|nat-anchor) /', $line)) {
                continue;
            }
            // Skip only the call, never later evidence. Direct filters still need
            // both the pre-translation and post-translation checks below.
            if (str_starts_with($line, 'rdr-anchor ') && PfObservation::independentCall($line) === 'rdr-anchor') {
                continue;
            }
            if (preg_match('/^(?:no )?binat(?: on [a-zA-Z0-9_.-]+)? (inet6?) /', $line, $binat)
                && $binat[1] !== $pfFamily) {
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
                ($on !== '' && $on !== $device && preg_match('/[0-9]$/D', $on))
                || ($family !== '' && $family !== $pfFamily)
                || in_array($proto, ['carp', 'icmp', 'ipv6-icmp'], true)
                || (in_array($proto, ['tcp', 'udp'], true) && $proto !== $expected)
            ) {
                continue;
            }
            if (
                $kind !== 'rdr' || !in_array($proto, ['', $expected], true)
                || !preg_match('/^from (\S+) to (\S+)(?: port = (\d+)(?= |$))?(.*)$/D', $rest, $fields)
            ) {
                $result = 'Unknown';
                continue;
            }
            [, $src, $dst, $number, $suffix] = $fields;
            if ($direct) {
                // An untagged pass also matches traffic redirected from a different
                // public address or port. Exclude both overlaps before returning Clear.
                $destination = IpAddress::canonical($dst);
                $ingress = ($number === '' || (int)$number === $port)
                    && ($destination === null || $destination === $address);
                if ($no !== '' && !$ingress) {
                    continue;
                }
                if ($no !== '' || !preg_match('/^(?: tag [\w.-]+)? -> (\S+)(?: port (\d+))?$/D', $suffix, $translation)
                    || IpAddress::family($translation[1]) !== $requested) {
                    $result = 'Unknown';
                    continue;
                }
                $translatedPort = $translation[2] ?? $number;
                $translated = IpAddress::canonical($translation[1]) === $address
                    && ($translatedPort === '' || (int)$translatedPort === $port);
                if (!$ingress && !$translated) {
                    continue;
                }
                if (($on !== '' && $on !== $device) || ($dst !== 'any' && IpAddress::family($dst) !== $requested)
                    || ($src !== 'any' && IpAddress::family($src) !== $requested)) {
                    $result = 'Unknown';
                    continue;
                }
                return 'AdminConflict';
            }
            if ($number !== '' && (int)$number !== $port) {
                continue;
            }
            $destination = IpAddress::canonical($dst);
            if ($destination !== null && $destination !== $address
                && ($family === '' || IpAddress::family($destination) === $requested)) {
                continue;
            }
            if (
                ($on !== '' && $on !== $device) || $no !== '' || ($dst !== 'any' && $destination !== $address)
                || ($src !== 'any' && IpAddress::family($src) !== $requested)
                || !preg_match('/^ -> (\S+)(?: port \d+)?$/D', $suffix, $translation)
                || IpAddress::family($translation[1]) !== $requested
            ) {
                $result = 'Unknown';
                continue;
            }
            return 'AdminConflict';
        }
        return $result;
    }
}
