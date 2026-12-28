<?php

namespace Clemon\ExternalNat;

/** An event is resolvable only against a complete sample with no overlapping duty. */
final class IncidentResolution
{
    public static function resolved(array $state, array $event, array $pf): bool
    {
        if ($state['orphans'] || !$pf['complete'] || !$pf['hooks']) {
            return false;
        }
        // The complete dedicated inventory excludes residual unassociated rules, even after deletion.
        foreach ($event['items'] as $item) {
            if (!$item['verified'] || self::overlapsResidual($state, $item, $pf)) {
                return false;
            }
            if ($item['mappingId'] === null) {
                continue;
            }
            $key = '@' . $item['mappingId'];
            if (isset($state['records'][$key]) && DynamicRows::parent($state['records'][$key])) {
                $key .= '/' . $item['expected']['address'];
            }
            $row = $state['records'][$key] ?? null;
            if ($row && ($row['mappingVersion'] !== $item['mappingVersion']
                || $row['endpointVersion'] !== $item['endpointVersion'] || $row['phase'] !== 'Stopped'
                || $row['confirming'] || $row['withdraw'] || $row['result'] === 'Pending'
                || !empty($pf['reports'][$key]['runtime']['rules']))) {
                return false;
            }
        }
        return true;
    }

    private static function overlapsResidual(array $state, array $item, array $pf): bool
    {
        $expected = $item['expected'];
        $observed = $item['observed'];
        $target = $observed['translation'] ?? ['address' => $observed['destination'], 'port' => $observed['destinationPort']];
        // Older events may not carry a protocol. Keep both in scope in that case.
        $entrances = $targets = [];
        foreach (MappingEntry::PROTOCOLS as $protocol) {
            if (($observed['protocol'] ?? $protocol) === $protocol) {
                $entrances[] = [$protocol, $observed['destination'], $observed['destinationPort']];
                $targets[] = [$protocol, $target['address'], $target['port']];
            }
            if (isset($expected['address']) && ($expected['protocol'] ?? $protocol) === $protocol) {
                $entrances[] = [$protocol, $expected['address'], $expected['port']];
                $targets[] = [$protocol, $expected['target'], $expected['targetPort']];
            }
        }
        // A PF shrink can finish before its verification is committed.
        foreach ($state['records'] as $row) {
            $entry = $row['entry'];
            if (($row['withdraw'] || $row['confirming'] || $row['result'] === 'Pending')
                && (in_array([$entry['protocol'], $entry['externalAddress'], $entry['externalPort']], $entrances, true)
                    || in_array([$entry['protocol'], $entry['targetAddress'], $entry['targetPort']], $targets, true))) {
                return true;
            }
            foreach ($row['deviations'] as $d) {
                if ($d['withdrawal'] !== 'Verified' && (in_array([$d['protocol'], $d['address'], $d['externalPort']], $entrances, true)
                    || in_array([$d['protocol'], $d['targetAddress'], $d['targetPort']], $targets, true))) {
                    return true;
                }
            }
        }
        foreach ($pf['reports'] as $key => $report) {
            $row = $state['records'][$key];
            if (isset($pf['live'][$key]) && $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && !$row['withdraw'] && !$row['confirming'] && $report['conflict'] === 'Clear') {
                continue;
            }
            foreach ($report['runtime']['rules'] as $rule) {
                if (!isset($rule['destination'], $rule['protocol'])) {
                    return true;
                }
                $actual = [$rule['protocol'], $rule['destination'], $rule['destinationPort']];
                if (($rule['kind'] === 'Rdr' || IncidentEvidence::standalone($rule)) && in_array($actual, $entrances, true)) {
                    return true;
                }
                if ($rule['kind'] === 'Rdr') {
                    $actual = [$rule['protocol'], $rule['translation']['address'], $rule['translation']['port']];
                }
                if (in_array($actual, $targets, true)) {
                    return true;
                }
            }
        }
        return false;
    }
}
