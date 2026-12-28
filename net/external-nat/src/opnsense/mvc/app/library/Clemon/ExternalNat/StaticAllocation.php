<?php
namespace Clemon\ExternalNat;

/** One exact static endpoint per declaration. All keys include the StateStore '@' prefix. */
final class StaticAllocation
{
    public static function usage(array $records): array
    {
        $endpoints = 0;
        foreach ($records as $row) {
            if ($row['endpointVersion'] !== null && ($row['withdraw'] || $row['result'] === 'Pending'
                || ($row['phase'] === 'Active' && $row['result'] === 'Succeeded'))) {
                ++$endpoints;
            }
        }
        return ['mappings' => count($records), 'endpoints' => $endpoints];
    }

    public static function waiting(array $row, bool $early = false, ?int $now = null): bool
    {
        return !$row['withdraw'] && ($early || RetryDelay::due($row, $now)) && (
            ($row['phase'] === 'Active' && $row['result'] === 'Failed') ||
            ($row['phase'] === 'Active' && $row['endpointVersion'] === null && in_array($row['reason'], ['CapacityExceeded', 'AdminConflict', 'EvidenceIncomplete'], true))
            || ($row['phase'] === 'Paused' && in_array($row['reason'], ['BindingChanged', 'LinkDown', 'NoAddress', 'CapacityExceeded', 'AdminConflict', 'EvidenceIncomplete'], true))
        );
    }

    public static function eligibility(array $state, array $entry, ?array $facts): ?string
    {
        if (!empty($state['policyUnreadable'])) {
            return 'EvidenceIncomplete';
        }
        if ($reason = StaticPolicy::denial((object)$entry, $state)) {
            return $reason;
        }
        if (!$facts || !$state['registerAnchors']) {
            return 'EvidenceIncomplete';
        }
        if (in_array($entry['targetAddress'], $facts['local'], true)) {
            return 'LocalDenied';
        }
        $available = OperationFacts::entryAvailable($facts, $entry);
        if ($available === null) {
            return 'EvidenceIncomplete';
        }
        if (!$available) {
            return $facts['link'] === 'Down' ? 'LinkDown' : 'NoAddress';
        }
        return match (DnatConflict::forEntry($facts['nat'], $facts['device'], $entry)) {
            'Clear' => null,
            'AdminConflict' => 'AdminConflict',
            default => 'EvidenceIncomplete',
        };
    }

    /** Replacing an anchor must preserve the authorization and binding of every pair. */
    public static function reloadable(array $state, array $records, array $facts, array $blocked): bool
    {
        if (array_intersect_key($records, $blocked)) {
            return false;
        }
        foreach ($records as $key => $row) {
            if (($state['records'][$key] ?? null) !== $row || $row['device'] !== $facts['device']
                || $row['phase'] !== 'Active' || $row['withdraw'] || !in_array($row['result'], ['Pending', 'Succeeded'], true)
                || self::eligibility($state, $row['entry'], $facts) !== null) {
                return false;
            }
        }
        return true;
    }

    /** Only the pairs actually present must survive expansion. Never use this gate for shrinkage. */
    public static function canExpand(array $state, ?array $pf, ?array $facts, array $blocked): bool
    {
        if (!$facts || empty($pf['complete']) || empty($state['registerAnchors'])) {
            return false;
        }
        foreach ($pf['reports'] as $key => $report) {
            if ($report['runtime']['rules'] && (($pf['live'][$key]['result'] ?? null) !== 'Succeeded'
                || $pf['live'][$key]['confirming'])) {
                return false;
            }
        }
        return self::reloadable($state, $pf['live'], $facts, $blocked);
    }

    /** Reserve neither persisted quota nor PF here. Never break conflicts by request order. */
    public static function plan(
        array $state, ?array $facts, ?array $pf, int $now, StaticSharing $sharing,
        array $new = [], ?array $prior = null, array $restore = [], array $early = []
    ): array
    {
        $uncertain = $denied = $eligible = $wait = [];
        foreach ($new as $id => $entry) {
            $reason = self::eligibility($state, $entry, $facts);
            if ($reason === 'EvidenceIncomplete') {
                $uncertain[$id] = $reason;
            } elseif ($reason !== null) {
                $denied[$id] = $reason;
            }
        }
        $prior ??= $state['records'];
        if ($new) {
            $denied += $sharing->arbitrate($prior, array_diff_key($new, $denied), $uncertain);
        }
        // Remote admissions still respect the prior owners. An existing
        // waiter competes on the state after verified withdrawals.
        $blocked = $sharing->blocked($state['records']);
        $restoreBlocked = $restore && $prior !== $state['records'] ? $sharing->blocked($prior) : $blocked;
        $usage = self::usage($state['records']);
        $room = max(0, $state['maxMappings'] - $usage['mappings']);
        $candidates = array_diff_key($new, $denied);
        ksort($candidates, SORT_STRING);
        foreach ($candidates as $id => $_) {
            if ($room > 0) {
                $eligible[$id] = true;
                --$room;
            } else {
                $denied[$id] = 'CapacityExceeded';
            }
        }
        foreach ($state['records'] as $id => $row) {
            if (!self::waiting($row, isset($early[$id]), $now)) {
                continue;
            }
            $reason = isset($blocked[$id]) ? 'EvidenceIncomplete' : self::eligibility($state, $row['entry'], $facts);
            if ($reason === null) {
                $eligible[$id] = true;
            } else {
                $wait[$id] = $reason;
            }
        }
        // A stopped declaration still owns its logical slot and ingress reservation.
        foreach ($restore as $id => $entry) {
            $reason = isset($restoreBlocked[$id]) ? 'EvidenceIncomplete' : self::eligibility($state, $entry, $facts);
            if ($reason === null) {
                $eligible[$id] = true;
            } elseif (in_array($reason, ['NoAddress', 'LinkDown'], true)) {
                $wait[$id] = $reason;
            } else {
                $denied[$id] = $reason;
            }
        }
        ksort($eligible, SORT_STRING);
        $slots = max(0, $state['maxEndpoints'] - $usage['endpoints']);
        $open = array_slice($eligible, 0, $slots, true);
        foreach (array_diff_key($eligible, $open) as $id => $_) {
            $wait[$id] = 'CapacityExceeded';
        }
        // A declaration waiting for capacity needs no PF change. Only gate actual attempts.
        if ($open && !self::canExpand($state, $pf, $facts, $blocked)) {
            foreach ($open as $id => $_) {
                if (isset($new[$id]) || isset($restore[$id])) {
                    $denied[$id] = 'EvidenceIncomplete';
                } else {
                    $wait[$id] = 'EvidenceIncomplete';
                }
            }
            $open = [];
        }
        return compact('open', 'denied', 'wait', 'blocked');
    }
}
