<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Read-only system probes. No shell, credentials or raw command errors in responses. */
final class RuntimeReader
{
    public static function interfacePair(string $device): string
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $device)) {
            throw new RuntimeException('Invalid device');
        }
        return self::read(['/usr/local/libexec/external-nat-ifprobe', '--pair', $device], limit: 2097152);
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
        if (PfObservation::lines($anchors) === null) {
            throw new RuntimeException('Incomplete anchor list');
        }
        return self::nameUnused($anchors);
    }

    private static function nameUnused(string $anchors): bool
    {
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

    private static function requireEnabled(): void
    {
        $pf = ['/sbin/pfctl'];
        $status = self::read([...$pf, '-si']);
        if (str_starts_with($status, 'Status: Disabled')) {
            throw new PfUnavailable('PF disabled');
        }
        if (!str_starts_with($status, 'Status: Enabled ')) {
            throw new RuntimeException('PF unavailable');
        }
    }

    /** Management only. Never substitute an absent name for a child rule read on the data path. */
    public static function mountAbsent(): bool
    {
        $read = static function (): array {
            self::requireEnabled();
            $main = self::collect([
                'nat' => ['/sbin/pfctl', '-Psn'],
                'filter' => ['/sbin/pfctl', '-Psr'],
                'names' => ['/sbin/pfctl', '-s', 'Anchors'],
            ]);
            foreach ($main as $key => $raw) {
                $main[$key] = PfObservation::lines($raw) ?? throw new RuntimeException('Incomplete mount probe');
            }
            return $main;
        };
        $first = $read();
        $last = $read();
        if (!PfObservation::bothHooksAbsent(['stable' => $first === $last] + $last)) {
            return false;
        }
        foreach ($last['names'] as $name) {
            if (trim($name) === '' || !self::nameUnused($name)) {
                return false;
            }
        }
        return true;
    }

    public static function pf(): array
    {
        self::requireEnabled();
        $pf = ['/sbin/pfctl'];
        $anchor = ['/sbin/pfctl', '-a', 'external-nat'];
        // Only the five independent reads within this pass may overlap.
        // PfObservation starts its second pass after all of these have exited.
        return self::collect([
            'nat' => [...$pf, '-Psn'],
            'filter' => [...$pf, '-Psr'],
            'children' => [...$anchor, '-s', 'Anchors'],
            'rdrRules' => [...$anchor, '-Psn'],
            'filterRules' => [...$anchor, '-Psr'],
        ]);
    }

    private static function read(array $command, bool $mount = false, int $limit = 1048576): string
    {
        return self::collect([$command], $mount, $limit)[0] ?? throw new RuntimeException('Incomplete probe');
    }

    /** A failed command is unknown (null), never a successful empty list (''). */
    private static function collect(array $commands, bool $mount = false, int $limit = 1048576): array
    {
        $processes = $streams = $owners = [];
        $output = array_fill_keys(array_keys($commands), null);
        try {
            foreach ($commands as $key => $command) {
                $process = proc_open(
                    ['/bin/timeout', '-k', $mount ? '0.1' : '1', $mount ? '0.25' : '2', ...$command],
                    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    ['LC_ALL' => 'C']
                );
                if (!is_resource($process)) {
                    continue;
                }
                $processes[$key] = $process;
                $output[$key] = '';
                foreach ($pipes as $fd => $pipe) {
                    if (!stream_set_blocking($pipe, false)) {
                        $output[$key] = null;
                        fclose($pipe);
                        continue;
                    }
                    $streams[(int)$pipe] = $pipe;
                    $owners[(int)$pipe] = [$key, $fd];
                }
            }
            self::drain($streams, $owners, $output, $limit);
        } finally {
            foreach ($streams as $pipe) {
                fclose($pipe);
            }
            foreach ($processes as $key => $process) {
                if (proc_close($process) !== 0) {
                    $output[$key] = null;
                }
            }
        }
        return $output;
    }

    // Drain both pipes for every process. Waiting on a single child can
    // leave another blocked on a full pipe until its timeout expires.
    private static function drain(array &$streams, array $owners, array &$output, int $limit): void
    {
        while ($streams) {
            $ready = $streams;
            $write = $except = null;
            if (stream_select($ready, $write, $except, null) === false) {
                foreach ($streams as $pipe) {
                    $output[$owners[(int)$pipe][0]] = null;
                }
                break;
            }
            foreach ($ready as $pipe) {
                [$key, $fd] = $owners[(int)$pipe];
                $chunk = fread($pipe, 65536);
                if ($chunk === false || ($fd === 2 && $chunk !== '')) {
                    $output[$key] = null;
                } elseif ($output[$key] !== null && $fd === 1) {
                    $output[$key] .= $chunk;
                    if (strlen($output[$key]) > $limit) {
                        $output[$key] = null;
                    }
                }
                if ($output[$key] === null || feof($pipe)) {
                    unset($streams[(int)$pipe]);
                    fclose($pipe);
                }
            }
        }
    }
}
