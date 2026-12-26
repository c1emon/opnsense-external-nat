<?php
namespace Clemon\ExternalNat;

require_once __DIR__ . '/RetryDelay.php';

/** One exact IPv4/TCP endpoint per declaration. All keys include the StateStore '@' prefix. */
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

    public static function waiting(array $row, bool $early = false): bool
    {
        return !$row['withdraw'] && ($early || RetryDelay::due($row)) && (
            ($row['phase'] === 'Active' && $row['result'] === 'Failed') ||
            ($row['phase'] === 'Active' && $row['endpointVersion'] === null && in_array($row['reason'], ['CapacityExceeded', 'AdminConflict', 'EvidenceIncomplete'], true))
            || ($row['phase'] === 'Paused' && in_array($row['reason'], ['BindingChanged', 'LinkDown', 'NoAddress', 'CapacityExceeded', 'AdminConflict', 'EvidenceIncomplete'], true))
        );
    }

    private static function keys(array $entry): array
    {
        return [
            'external:' . $entry['externalAddress'] . ':' . $entry['externalPort'],
            'target:' . $entry['targetAddress'] . ':' . $entry['targetPort'],
        ];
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
        if (!in_array($entry['externalAddress'], $facts['addresses'], true)) {
            return $facts['link'] === 'Down' ? 'LinkDown' : 'NoAddress';
        }
        return match (DnatConflict::inspect($facts['nat'], $facts['device'], $entry['externalAddress'], $entry['externalPort'])) {
            'Clear' => null,
            'AdminConflict' => 'AdminConflict',
            default => 'EvidenceIncomplete',
        };
    }

    /** Reserve neither persisted quota nor PF here. Never break conflicts by request order. */
    public static function plan(array $state, array $new, array $prior, ?array $facts, array $early = [], array $restore = []): array
    {
        $occupied = $groups = $denied = $eligible = [];
        foreach ($prior as $row) {
            foreach (self::keys($row['entry']) as $key) {
                $occupied[$key] = true;
            }
        }
        foreach ($new as $id => $entry) {
            $reason = self::eligibility($state, $entry, $facts);
            if ($reason && $reason !== 'EvidenceIncomplete') {
                $denied[$id] = $reason;
                continue;
            }
            [$outside, $inside] = self::keys($entry);
            if (isset($occupied[$outside]) || isset($occupied[$inside])) {
                $denied[$id] = 'EntryConflict';
                continue;
            }
            $groups[$outside][$id] = $groups[$inside][$id] = $reason;
            if ($reason) {
                $denied[$id] = $reason;
            }
        }
        foreach ($groups as $group) {
            if (count($group) > 1) {
                $reason = in_array('EvidenceIncomplete', $group, true) ? 'EvidenceIncomplete' : 'EntryConflict';
                foreach ($group as $id => $_) {
                    $denied[$id] ??= $reason;
                }
            }
        }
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
            if (self::waiting($row, isset($early[$id])) && !self::eligibility($state, $row['entry'], $facts)) {
                $eligible[$id] = true;
            }
        }
        // A stopped declaration already owns its logical slot and both exclusive keys.
        foreach ($restore as $id => $entry) {
            $reason = self::eligibility($state, $entry, $facts);
            if ($reason === null) {
                $eligible[$id] = true;
            } elseif (!in_array($reason, ['NoAddress', 'LinkDown'], true)) {
                $denied[$id] = $reason;
            }
        }
        ksort($eligible, SORT_STRING);
        $slots = max(0, $state['maxEndpoints'] - $usage['endpoints']);
        $open = array_slice($eligible, 0, $slots, true);
        return compact('open', 'denied');
    }
}
