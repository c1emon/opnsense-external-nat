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

    public static function nameAvailable(): bool
    {
        $anchors = self::read(['/sbin/pfctl', '-s', 'Anchors'], true);
        return preg_match('~^\h*/?external-nat(?:/|\s|$)~m', $anchors) === 0;
    }

    /** M1.3 has no declarations. Never attach pre-existing rules, even with familiar tags. */
    public static function mountable(): bool
    {
        // FreeBSD fails scoped reads for an absent anchor, including on first boot.
        if (self::nameAvailable()) {
            return true;
        }
        $anchor = ['/sbin/pfctl', '-a', 'external-nat'];
        foreach ([['-s', 'Anchors'], ['-Psn'], ['-Psr']] as $args) {
            if (self::read([...$anchor, ...$args], true) !== '') {
                return false;
            }
        }
        return true;
    }

    public static function pf(): array
    {
        $pf = ['/sbin/pfctl'];
        if (!str_starts_with(self::read([...$pf, '-si']), 'Status: Enabled ')) {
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
