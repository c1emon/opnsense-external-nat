<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** A DNAT tag owns a pair. A separate Direct label owns one filter only. */
trait StaticAnchorRules
{
    private static function tag(array $row): string
    {
        $entry = $row['entry'];
        if (isset($row['parent'], $row['binding']) && $entry['addressType'] === 'Dynamic') {
            $entry['addressType'] = 'Static';
        }
        if (!MappingEntry::validV8($entry)) {
            throw new RuntimeException('Unsupported anchor profile');
        }
        // Preserve the v7 ownership tag across refactors and normal reboots.
        $prefix = $row['entry']['mode'] === 'Firewall' ? 'enat_fw_' : 'enat_';
        return $prefix . substr(hash('sha256', $row['entry']['mappingId'] . ':' . $row['entry']['externalAddress'] . ':' . $row['endpointVersion']), 0, 16);
    }

    public static function render(array $records): string
    {
        $nat = $filter = '';
        foreach ($records as $row) {
            $item = $row['entry'];
            $tag = self::tag($row);
            // Recognizing an old tag does not authorize rendering it again.
            if (isset($row['parent'], $row['binding']) && $item['addressType'] === 'Dynamic') {
                $item['addressType'] = 'Static';
            }
            if (StaticPolicy::invalid((object)$item) !== null) {
                throw new RuntimeException('Invalid anchor address');
            }
            $family = $item['family'] === 'IPv6' ? 'inet6' : 'inet';
            $match = "on {$row['device']} $family proto " . strtolower($item['protocol']) . " from any to ";
            $vip = "{$item['targetAddress']} port {$item['targetPort']}";
            if ($item['mode'] === 'Firewall') {
                $flags = $item['protocol'] === 'TCP' ? ' flags S/SA' : '';
                $filter .= "pass in quick {$match}$vip$flags keep state label \"$tag\"\n";
                continue;
            }
            $nat .= "rdr {$match}{$item['externalAddress']} port {$item['externalPort']} tag $tag -> $vip\n";
            $filter .= "pass in quick {$match}$vip tagged $tag keep state label \"$tag\"\n";
        }
        return $nat . $filter;
    }

    /** Returns a subset of records actually present, and the evidence for each attempt. */
    public static function reconcile(array $records, array $sets): array
    {
        if (!$sets['stable'] || $sets['children'] || !isset($sets['rdrRules'], $sets['filterRules'])) {
            throw new RuntimeException('Unstable or nested anchor');
        }
        $records = array_filter($records, static fn($row) => $row['endpointVersion'] !== null);
        $complete = true;
        $foreign = [];
        $tags = $expected = $pairs = $live = $reports = [];
        foreach ($records as $key => $row) {
            if ($row['entry']['addressType'] === 'Dynamic' && !isset($row['parent'])) {
                // Only the PF comparison uses the concrete DNAT tuple. The original
                // row remains Dynamic and cannot pass render() or static admission.
                if (!MappingEntry::valid((object)$row['entry'])) {
                    throw new RuntimeException('Invalid dynamic declaration');
                }
                $row['entry']['addressType'] = 'Static';
                $row['entry']['externalAddress'] = $row['address'] ?? null;
            }
            $tag = self::tag($row);
            if (isset($tags[$tag])) {
                throw new RuntimeException('Ambiguous identity');
            }
            $tags[$tag] = $key;
            $expected[$key] = [$row['entry']['externalAddress'], $tag];
            $pairs[$key] = ['rdrRules' => [], 'filterRules' => []];
        }
        foreach (['rdrRules' => 'Rdr', 'filterRules' => 'Filter'] as $group => $kind) {
            foreach ($sets[$group] as $line) {
                $rule = PfObservation::parse($line, $kind);
                if (isset($tags[$rule['tagged'] ?? ''], $tags[$rule['label'] ?? ''])
                    && $rule['tagged'] !== $rule['label']) {
                    // A crossed filter cannot prove exclusive ownership. Still retain
                    // its actual tagged match as evidence for incident classification.
                    $complete = false;
                }
                // A lost DNAT tagged condition can still identify a deviation by
                // label. Only the expected mode can decide whether it matches.
                $key = $tags[$rule['tag'] ?? $rule['tagged'] ?? $rule['label'] ?? ''] ?? null;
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
            [$address, $tag] = $expected[$key];
            $report = PfObservation::compare(
                $pairs[$key] + $sets, $row['device'], $address, $item['externalPort'],
                $item['targetAddress'], $item['targetPort'], $tag, $item['protocol'], $item['mode'] === 'Firewall'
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
