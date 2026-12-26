<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Exact, independently tagged pairs. Never infer that a foreign rule is ours. */
final class StaticAnchor
{
    private static function tag(array $row): string
    {
        if (!StaticProfile::supports($row['entry'])) {
            throw new RuntimeException('Unsupported anchor profile');
        }
        // Preserve the v7 ownership tag across refactors and normal reboots.
        return 'enat_' . substr(hash('sha256', $row['entry']['mappingId'] . ':' . $row['entry']['externalAddress'] . ':' . $row['endpointVersion']), 0, 16);
    }

    public static function render(array $records): string
    {
        $nat = $filter = '';
        foreach ($records as $row) {
            $item = $row['entry'];
            $tag = self::tag($row);
            $match = "on {$row['device']} " . StaticProfile::PF_MATCH . " from any to ";
            $vip = "{$item['targetAddress']} port {$item['targetPort']}";
            $nat .= "rdr {$match}{$item['externalAddress']} port {$item['externalPort']} tag $tag -> $vip\n";
            $filter .= "pass in quick {$match}$vip tagged $tag keep state label \"$tag\"\n";
        }
        return $nat . $filter;
    }

    /** Returns a subset of records actually present, and the evidence for each declaration. */
    public static function reconcile(array $records, array $sets): array
    {
        if (!$sets['stable'] || $sets['children'] || !isset($sets['rdrRules'], $sets['filterRules'])) {
            throw new RuntimeException('Unstable or nested anchor');
        }
        $records = array_filter($records, static fn($row) => $row['endpointVersion'] !== null);
        $complete = true;
        $foreign = [];
        $tags = $pairs = $live = $reports = [];
        foreach ($records as $key => $row) {
            $tag = self::tag($row);
            if (isset($tags[$tag])) {
                throw new RuntimeException('Ambiguous identity');
            }
            $tags[$tag] = $key;
            $pairs[$key] = ['rdrRules' => [], 'filterRules' => []];
        }
        foreach (['rdrRules' => 'Rdr', 'filterRules' => 'Filter'] as $group => $kind) {
            foreach ($sets[$group] as $line) {
                $rule = PfObservation::parse($line, $kind);
                $key = $tags[$rule['tag'] ?? $rule['tagged'] ?? ''] ?? null;
                if ($key === null) {
                    // Never treat a parse failure or a conflicting ownership label as foreign.
                    if (!$rule || isset($tags[$rule['label'] ?? ''])) {
                        $complete = false;
                    } else {
                        $foreign[] = $rule;
                    }
                    continue;
                }
                $pairs[$key][$group][] = $line;
            }
        }
        foreach ($records as $key => $row) {
            $item = $row['entry'];
            $report = PfObservation::compare(
                $pairs[$key] + $sets, $row['device'], $item['externalAddress'], $item['externalPort'],
                $item['targetAddress'], $item['targetPort'], self::tag($row)
            );
            if ($report['runtime']['result'] === 'Match') {
                $live[$key] = $row;
            } elseif ($report['runtime']['result'] === 'Unknown') {
                $complete = false;
            }
            $reports[$key] = $report;
        }
        return compact('live', 'reports') + [
            'complete' => $complete && !$foreign,
            'removable' => $complete && $foreign && $sets['hooks'],
            'foreign' => $foreign,
        ];
    }

    public static function read(array $records, bool $cleanup = false): array
    {
        $sets = PfObservation::sample(RuntimeReader::pf(...));
        if ($sets && $sets['stable'] && !$sets['hooks'] && !$cleanup) {
            throw new PfUnavailable('Unverified hooks');
        }
        if (!$sets || (!$sets['hooks'] && !$cleanup)) {
            throw new RuntimeException('Unverified hooks');
        }
        // Compare the child rules independently for shrink-only operations.
        // A missing parent never proves absence and never qualifies an opening.
        $hooks = $sets['hooks'];
        if (!$hooks) {
            syslog(LOG_ERR, 'External NAT call points unavailable. Verify registration and coordinate firewall reload.');
            $sets['hooks'] = true;
        }
        $pf = self::reconcile($records, $sets);
        $pf['removable'] = $hooks && $pf['removable'];
        return $pf + [
            'hooks' => $hooks,
            'nat' => array_diff($sets['nat'], ['rdr-anchor "external-nat" all']),
        ];
    }

    public static function load(array $records, $lock, ?bool &$executed = null, ?callable $stop = null): void
    {
        $executed = false;
        $input = tmpfile();
        $text = self::render($records);
        if (!$input || fwrite($input, $text) !== strlen($text)) {
            throw new RuntimeException('Cannot prepare anchor');
        }
        foreach (['-nf', '-f'] as $mode) {
            if (!rewind($input)) {
                throw new RuntimeException('Cannot rewind anchor');
            }
            if ($mode === '-f' && $stop && $stop()) {
                throw new RuntimeException('Disable pending');
            }
            // Explicit fd 3 shares the operation lock even if the PHP parent is killed.
            $proc = proc_open(
                ['/sbin/pfctl', '-a', 'external-nat', $mode, '-'],
                [0 => $input, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => $lock],
                $pipes, null, ['LC_ALL' => 'C']
            );
            $executed = $mode === '-f' && is_resource($proc);
            if (!$proc || proc_close($proc) !== 0) {
                throw new RuntimeException('Cannot load anchor');
            }
        }
    }
}
