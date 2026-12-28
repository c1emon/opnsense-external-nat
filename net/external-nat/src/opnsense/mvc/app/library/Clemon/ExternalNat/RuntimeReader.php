<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Read-only system probes. No shell, credentials or raw command errors in responses. */
final class RuntimeReader
{
    public static function interface(string $device): string
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $device)) {
            throw new RuntimeException('Invalid device');
        }
        return self::read(['/usr/local/libexec/external-nat-ifprobe', $device]);
    }

    public static function localAddresses(): array
    {
        $raw = self::read(['/usr/local/libexec/external-nat-ifprobe', '--local']);
        $addresses = json_decode($raw, false, 3, JSON_THROW_ON_ERROR);
        if (!is_array($addresses) || !$addresses) {
            throw new RuntimeException('Missing local addresses');
        }
        foreach ($addresses as $i => $address) {
            if (!is_string($address) || ($addresses[$i] = IpAddress::canonical($address)) === null) {
                throw new RuntimeException('Invalid local address');
            }
        }
        sort($addresses, SORT_STRING);
        return $addresses;
    }

    public static function nameAvailable(): bool
    {
        $anchors = self::read(['/sbin/pfctl', '-s', 'Anchors'], true);
        return preg_match('~^\h*/?external-nat(?:/|\s|$)~m', $anchors) === 0;
    }

    /** Read only the child during generation. The new main rules do not exist yet. */
    public static function anchor(): array
    {
        // FreeBSD rejects scoped reads of an absent anchor on first boot.
        if (self::nameAvailable()) {
            return ['children' => '', 'rdrRules' => '', 'filterRules' => ''];
        }
        $anchor = ['/sbin/pfctl', '-a', 'external-nat'];
        return [
            'children' => self::read([...$anchor, '-s', 'Anchors'], true),
            'rdrRules' => self::read([...$anchor, '-Psn'], true),
            'filterRules' => self::read([...$anchor, '-Psr'], true),
        ];
    }

    public static function pf(): array
    {
        $pf = ['/sbin/pfctl'];
        $status = self::read([...$pf, '-si']);
        if (str_starts_with($status, 'Status: Disabled')) {
            throw new PfUnavailable('PF disabled');
        }
        if (!str_starts_with($status, 'Status: Enabled ')) {
            throw new RuntimeException('PF unavailable');
        }
        $anchor = ['/sbin/pfctl', '-a', 'external-nat'];
        $sets = [];
        foreach ([
            'nat' => [...$pf, '-Psn'],
            'filter' => [...$pf, '-Psr'],
            'children' => [...$anchor, '-s', 'Anchors'],
            'rdrRules' => [...$anchor, '-Psn'],
            'filterRules' => [...$anchor, '-Psr'],
        ] as $key => $command) {
            try {
                $sets[$key] = self::read($command);
            } catch (RuntimeException $error) {
                $sets[$key] = null;
            }
        }
        return $sets;
    }

    private static function read(array $command, bool $mount = false): string
    {
        $proc = proc_open(
            ['/bin/timeout', '-k', $mount ? '0.1' : '1', $mount ? '0.25' : '2', ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['LC_ALL' => 'C']
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Probe unavailable');
        }
        $output = stream_get_contents($pipes[1], 1048577);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2], 1);
        fclose($pipes[2]);
        if (proc_close($proc) !== 0 || $error !== '' || $output === false || strlen($output) > 1048576) {
            throw new RuntimeException('Incomplete probe');
        }
        return $output;
    }
}
