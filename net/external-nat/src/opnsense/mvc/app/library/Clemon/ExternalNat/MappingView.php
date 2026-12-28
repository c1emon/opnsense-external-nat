<?php

namespace Clemon\ExternalNat;

/** Project immutable observations into the gateway response and its time-independent hint. */
final class MappingView
{
    public static function project(
        array $state, ?array $pf, ?array $facts, ?array $local, array $pending, bool $disabling, int $now, StaticSharing $sharing
    ): array {
        $blocked = false;
        $evidence = $facts && $local !== null && isset($pf['nat']) ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
        $plan = StaticAllocation::plan($state, $evidence, $pf, $now, $sharing);
        $sharingBlocked = (bool)$plan['blocked'];
        $runtimeKnown = !$pending && !$disabling;
        $mappings = [];
        foreach ($state['records'] as $key => $row) {
            $localTarget = in_array($row['entry']['targetAddress'], $local ?? [], true);
            $report = $pf['reports'][$key] ?? null;
            $result = $report['runtime']['result'] ?? 'Unknown';
            if ($result === 'Different' || ($result === 'Missing' && $report['runtime']['rules'])) {
                $result = 'Mismatch';
            } elseif ($result === 'Match') {
                $addressAvailable = OperationFacts::entryAvailable($facts, $row['entry']);
                if ($localTarget || $report['conflict'] === 'AdminConflict') {
                    $result = 'Mismatch';
                } elseif ($addressAvailable === null || $local === null || $report['conflict'] === 'Unknown') {
                    $result = 'Unknown';
                    $runtimeKnown = false;
                } elseif ($facts['device'] !== $row['device'] || !$addressAvailable) {
                    $result = 'Mismatch';
                }
            }
            $violation = $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && ($localTarget || ($report['conflict'] ?? null) === 'AdminConflict');
            if ($violation || $result === 'Mismatch' || (!empty($report['runtime']['rules'])
                && ($row['phase'] !== 'Active' || $row['result'] !== 'Succeeded' || $row['withdraw']))) {
                $blocked = true;
            }
            $reasons = array_values(array_filter([$row['reason']]));
            if (isset($pending[$key]) && MappingRecord::matchesMarker($row, $pending[$key])) {
                $reasons = array_values(array_unique([$pending[$key]['reason'] ?? 'VerifyFailed', 'RecoveryBlocked']));
                $row['deviations'] = $pending[$key]['deviations'];
            }
            $waiting = [];
            if (isset($plan['open'][$key])) {
                $reasons = [];
            } elseif (isset($plan['wait'][$key])) {
                $reason = $localTarget ? 'LocalDenied' : $plan['wait'][$key];
                if ($reason === 'EvidenceIncomplete' && !isset($plan['blocked'][$key])) {
                    $runtimeKnown = false;
                } elseif ($reason === 'LocalDenied') {
                    $blocked = true;
                }
                $reasons = [$reason];
                if ($row['endpointVersion'] === null && in_array($reason, ['CapacityExceeded', 'AdminConflict'], true)) {
                    $waiting['waiting'] = [['address' => $row['entry']['externalAddress'], 'reason' => $reason]];
                }
            }
            if (isset($plan['blocked'][$key])) {
                // Losing permission to reload is not a missing PF observation.
                // A complete view still permits independent withdrawal by ID.
                if (empty($pf['complete']) || empty($pf['hooks']) || !$evidence || !empty($state['policyUnreadable'])
                    || OperationFacts::entryAvailable($facts, $row['entry']) === null
                    || ($row['endpointVersion'] !== null && ($result === 'Unknown' || $report['conflict'] === 'Unknown'))) {
                    $runtimeKnown = false;
                }
                $reasons = array_values(array_unique([...$reasons, 'EvidenceIncomplete']));
            }
            $mappings[] = $waiting + [
                'mapping' => $row['entry'], 'mappingVersion' => $row['mappingVersion'],
                'baseRevision' => $row['baseRevision'], 'phase' => $row['phase'],
                'reasons' => $reasons, 'deviations' => $row['deviations'],
                'endpoints' => $row['endpointVersion'] === null ? [] : [[
                    'address' => $row['entry']['externalAddress'], 'category' => StaticPolicy::category($row['entry']['externalAddress']),
                    'endpointVersion' => $row['endpointVersion'], 'reasons' => $result === 'Unknown' ? ['EvidenceIncomplete'] : $report['reasons'],
                    'commit' => ['result' => $row['result'], 'appliedAt' => $row['appliedAt']],
                    'runtime' => ['result' => $result, 'checkedAt' => $result === 'Unknown' ? null : $report['runtime']['checkedAt']],
                ]],
            ];
        }
        if (!($pf['complete'] ?? false)) {
            $blocked = true;
        }
        return compact('mappings', 'runtimeKnown', 'blocked', 'sharingBlocked');
    }

    public static function sample(array $view, array $facts, array $local, array $pf): array
    {
        $sample = $view;
        foreach ($sample['mappings'] as &$mapping) {
            foreach ($mapping['endpoints'] as &$endpoint) {
                unset($endpoint['runtime']['checkedAt']);
            }
        }
        unset($mapping, $endpoint);
        unset($facts['observedAt'], $facts['local'], $facts['monotonic'], $facts['deadlines']);
        return [$sample, $facts, $local, array_column($pf['reports'], 'conflict')];
    }
}
