<?php
namespace Clemon\ExternalNat;

/** Admit declarations, then allocate their concrete endpoints. All keys include the StateStore '@' prefix. */
final class StaticAllocation
{
    public static function usage(array $records): array
    {
        $endpoints = $mappings = 0;
        foreach ($records as $row) {
            $mappings += (int)!isset($row['parent']);
            if (MappingAttempts::countsEndpoint($row['phase'], $row)) {
                ++$endpoints;
            }
        }
        return compact('mappings', 'endpoints');
    }

    public static function waiting(array $row, bool $early = false, ?int $now = null): bool
    {
        return ($row['entry']['addressType'] ?? '') !== 'Dynamic' && !$row['withdraw'] && ($early || RetryDelay::due($row, $now)) && (
            ($row['phase'] === 'Active' && $row['result'] === 'Failed') ||
            ($row['phase'] === 'Active' && $row['endpointVersion'] === null && in_array($row['reason'], ['CapacityExceeded', 'AdminConflict', 'EntryConflict', 'EvidenceIncomplete'], true))
            || ($row['phase'] === 'Paused' && in_array($row['reason'], ['BindingChanged', 'LinkDown', 'NoAddress', 'CapacityExceeded', 'AdminConflict', 'EvidenceIncomplete'], true))
        );
    }

    /** Negative prefilter only. Never choose an address or authorize a load here. */
    public static function mayExpand(array $state, array $early = []): bool
    {
        $slots = $state['maxEndpoints'];
        $candidate = false;
        $now = time();
        foreach ($state['records'] as $key => $row) {
            if (MappingAttempts::countsEndpoint($row['phase'], $row) && --$slots <= 0) {
                return false;
            }
            $candidate = $candidate || self::waiting($row, ($early[$key] ?? null) === $row, $now)
                || (DynamicRows::parent($row) && !in_array($row['phase'], ['Deleting', 'Stopped'], true));
        }
        return $slots > 0 && $candidate;
    }

    public static function eligibility(array $state, array $entry, ?array $facts, ?StaticSharing $sharing = null): ?string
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
        if ($entry['addressType'] === 'Dynamic' && $entry['externalAddress'] === '') {
            return $sharing?->supports($entry) ? null : 'UnsupportedProfile';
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
    public static function reloadable(array $state, array $records, array $facts, array $blocked, StaticSharing $sharing): bool
    {
        if (array_intersect_key($records, $blocked)) {
            return false;
        }
        foreach ($records as $key => $row) {
            if (($state['records'][$key] ?? null) !== $row || $row['device'] !== $facts['device']
                || $row['phase'] !== 'Active' || $row['withdraw'] || !in_array($row['result'], ['Pending', 'Succeeded'], true)
                || (isset($row['parent']) ? !DynamicFollow::reloadable($state, $row, $facts, $sharing)
                    : self::eligibility($state, $row['entry'], $facts) !== null)) {
                return false;
            }
        }
        return true;
    }

    /** Only the pairs actually present must survive expansion. Never use this gate for shrinkage. */
    public static function canExpand(array $state, ?array $pf, ?array $facts, array $blocked, StaticSharing $sharing): bool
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
        return self::reloadable($state, $pf['live'], $facts, $blocked, $sharing);
    }

    /** Reserve neither persisted quota nor PF here. Never break conflicts by request order. */
    public static function plan(
        array $state, ?array $facts, ?array $pf, int $now, StaticSharing $sharing,
        array $new = [], ?array $prior = null, array $restore = [], array $early = []
    ): array
    {
        $uncertain = $denied = $eligible = $wait = [];
        foreach ($new as $id => $entry) {
            $reason = self::eligibility($state, $entry, $facts, $sharing);
            if ($reason === 'EvidenceIncomplete') {
                $uncertain[$id] = $reason;
            } elseif ($reason !== null) {
                $denied[$id] = $reason;
            }
        }
        $prior ??= $state['records'];
        if ($new) {
            // Exclude concrete Dynamic collisions before competing for logical targets.
            $occupied = [];
            foreach ($prior as $row) {
                if (isset($row['parent']) && MappingAttempts::countsEndpoint($row['phase'], $row)) {
                    $occupied[MappingIdentity::reservations($row['entry'])[0]] = true;
                }
            }
            foreach ($new as $id => $entry) {
                if (isset($occupied[MappingIdentity::reservations($entry)[0]])) {
                    $denied[$id] ??= 'EntryConflict';
                }
            }
            $logical = array_filter($prior, static fn($row) => !isset($row['parent']));
            $denied += $sharing->arbitrate($logical, array_diff_key($new, $denied), $uncertain);
        }
        // Remote admissions still respect the prior owners. An existing
        // waiter competes on the state after verified withdrawals.
        $blocked = $sharing->blocked($state['records']);
        $restoreBlocked = $restore && $prior !== $state['records'] ? $sharing->blocked($prior) : $blocked;
        $usage = self::usage($state['records']);
        $room = max(0, $state['maxMappings'] - $usage['mappings']);
        $projected = $state;
        $candidates = array_diff_key($new, $denied);
        ksort($candidates, SORT_STRING);
        foreach ($candidates as $id => $entry) {
            if (!$sharing->supports($entry)) {
                $denied[$id] = 'UnsupportedProfile';
            } elseif ($room > 0) {
                if ($entry['addressType'] !== 'Dynamic') {
                    $eligible[$id] = $entry;
                } else {
                    $projected['records'][$id] = ['entry' => $entry, 'phase' => 'Active', 'reason' => null, 'endpointVersion' => null];
                }
                --$room;
            } else {
                $denied[$id] = 'CapacityExceeded';
            }
        }
        foreach ($state['records'] as $id => $row) {
            if (!self::waiting($row, ($early[$id] ?? null) === $row, $now)) {
                continue;
            }
            if (!$sharing->supports($row['entry'])) {
                // Losing permission to open a new version does not erase the current PF observation.
                $blocked[$id] = true;
            }
            $reason = isset($blocked[$id]) ? 'EvidenceIncomplete' : self::eligibility($state, $row['entry'], $facts);
            if ($reason === null) {
                $eligible[$id] = $row['entry'];
            } else {
                $wait[$id] = $reason;
            }
        }
        // A stopped declaration still owns its logical slot and ingress reservation.
        foreach ($restore as $id => $entry) {
            if (!$sharing->supports($entry)) {
                $denied[$id] = 'UnsupportedProfile';
                continue;
            }
            if ($entry['addressType'] === 'Dynamic') {
                $projected['records'][$id] = ['entry' => $entry, 'phase' => 'Active', 'reason' => null, 'endpointVersion' => null];
                continue;
            }
            $reason = isset($restoreBlocked[$id]) ? 'EvidenceIncomplete' : self::eligibility($state, $entry, $facts);
            if ($reason === null) {
                $eligible[$id] = $entry;
            } elseif (in_array($reason, ['NoAddress', 'LinkDown'], true)) {
                $wait[$id] = $reason;
            } else {
                $denied[$id] = $reason;
            }
        }
        $dynamic = DynamicFollow::candidates($projected, $facts, $blocked, $sharing, $now, $early);
        $allocation = EndpointAllocation::plan($projected['records'], $sharing, $eligible,
            $dynamic['entries'], $state['maxEndpoints'] - $usage['endpoints']);
        $open = $allocation['open'];
        $wait += $allocation['wait'];
        // A declaration waiting for capacity needs no PF change. Only gate actual attempts.
        if ($open && !self::canExpand($state, $pf, $facts, $blocked, $sharing)) {
            foreach ($open as $id => $_) {
                if (isset($new[$id]) || isset($restore[$id])) {
                    $denied[$id] = 'EvidenceIncomplete';
                } else {
                    $wait[$id] = 'EvidenceIncomplete';
                }
            }
            $open = [];
        }
        return compact('open', 'denied', 'wait', 'blocked', 'dynamic');
    }
}
