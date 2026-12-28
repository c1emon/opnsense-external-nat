<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Exact, independently tagged pairs. Never infer that a foreign rule is ours. */
trait StaticAnchorRules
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
            if (StaticPolicy::invalid((object)$item) !== null
                || IpAddress::canonical($item['externalAddress']) !== $item['externalAddress']
                || IpAddress::canonical($item['targetAddress']) !== $item['targetAddress']) {
                throw new RuntimeException('Invalid anchor address');
            }
            $family = $item['family'] === 'IPv6' ? 'inet6' : 'inet';
            $match = "on {$row['device']} $family proto " . strtolower($item['protocol']) . " from any to ";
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
                $item['targetAddress'], $item['targetPort'], self::tag($row), $item['protocol']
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
}
