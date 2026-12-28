<?php
namespace Clemon\ExternalNat;

/** Read only, inside OPNsense's exclusive filter generation lock. Never wait for a worker here. */
final class FirewallRegistration
{
    public static function register(object $fw, StateStore $store, callable $read): string
    {
        try {
            $state = $store->mappings();
        } catch (\Throwable) {
            return 'StorageUnavailable';
        }
        if (!$state['registerAnchors']) {
            return 'Disabled';
        }
        try {
            $sample = $read();
            if ($sample['children'] !== '') {
                return 'UnexpectedChildren';
            }
            $rdr = PfObservation::lines($sample['rdrRules'] ?? null);
            $filter = PfObservation::lines($sample['filterRules'] ?? null);
            if ($rdr === null || $filter === null) {
                return 'ProbeUnavailable';
            }
            if ($rdr || $filter) {
                $reason = self::refusal($state['records'], $rdr, $filter);
                if ($reason !== null) {
                    return $reason;
                }
                // A reload can make a previously detached child reachable before inspection runs.
                if ($state['emergencyDisabled'] || $state['retiring']) {
                    return 'GatewayStopped';
                }
                if ($store->registerBlocked()) {
                    return 'ProtectionPending';
                }
                // Emergency stop may persist while core holds the filter lock, even
                // when publishing the volatile disable signal itself failed.
                if ($store->snapshot()['revision'] !== $state['revision']) {
                    return 'StateChanged';
                }
                if ($store->disabling()) {
                    return 'DisablePending';
                }
            }
        } catch (\Throwable) {
            return 'ProbeUnavailable';
        }

        $fw->registerAnchor('external-nat', 'rdr', 0, 'tail');
        $fw->registerAnchor('external-nat', 'fw', 0, 'tail');
        return 'Registered';
    }

    private static function refusal(array $records, array $rdr, array $filter): ?string
    {
        // Compare the complete contents first. A known tag alone cannot authorize a mount.
        $pairs = StaticAnchor::reconcile($records, [
            'stable' => true, 'children' => [], 'hooks' => true, 'nat' => [],
            'rdrRules' => $rdr, 'filterRules' => $filter,
        ]);
        if (!$pairs['complete'] || !$pairs['live']) {
            return 'UnownedRules';
        }
        foreach ($pairs['reports'] as $key => $report) {
            if ($report['runtime']['rules'] && !isset($pairs['live'][$key])) {
                return 'UnownedRules';
            }
        }
        // Only present rules will become reachable. Leave interrupted operations to recovery.
        foreach ($pairs['live'] as $row) {
            if ($row['phase'] !== 'Active' || $row['result'] !== 'Succeeded' || $row['withdraw'] || $row['confirming']) {
                return 'UnsettledRules';
            }
        }
        return null;
    }
}
