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

    /** Hook generation checks ownership only. The real main rules are verified after loading. */
    public static function mountable(): bool
    {
        // FreeBSD fails scoped reads for an absent anchor, including on first boot.
        if (self::nameAvailable()) {
            return true;
        }
        $anchor = ['/sbin/pfctl', '-a', 'external-nat'];
        if (self::read([...$anchor, '-s', 'Anchors'], true) !== '') {
            return false;
        }
        $nat = self::read([...$anchor, '-Psn'], true);
        $filter = self::read([...$anchor, '-Psr'], true);
        if ($nat === '' && $filter === '') {
            return true;
        }
        $records = (new StateStore())->mappings()['records'];
        $owned = array_filter($records, static fn($row) => $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
            && !$row['withdraw'] && !$row['confirming']);
        $pairs = StaticAnchor::reconcile($owned, [
            'stable' => true, 'children' => [], 'hooks' => true, 'nat' => [],
            'rdrRules' => PfObservation::lines($nat), 'filterRules' => PfObservation::lines($filter),
        ]);
        // Keep both call points reachable while an old binding is being withdrawn.
        foreach ($pairs['reports'] as $key => $report) {
            if ($report['runtime']['rules'] && !isset($pairs['live'][$key])) {
                return false;
            }
        }
        return $pairs['complete'] && !empty($pairs['live']);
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
