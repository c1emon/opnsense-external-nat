<?php

namespace Clemon\ExternalNat;

/** Resolve concrete ingress and target reservations before assigning any endpoint slots. */
final class EndpointAllocation
{
    public static function plan(array $records, StaticSharing $sharing, array $static, array $dynamic, int $slots): array
    {
        $prior = $open = $wait = [];
        foreach ($records as $key => $row) {
            if (DynamicRows::parent($row)) {
                continue;
            }
            // Static declarations own their reservation even while waiting for capacity.
            // A simultaneous collision remains unresolved until a contender leaves.
            if (isset($row['parent']) ? MappingAttempts::countsEndpoint($row['phase'], $row)
                : !isset($static[$key]) || $row['reason'] !== 'EntryConflict') {
                $prior[$key] = $row;
            }
        }
        $candidates = $static + $dynamic;
        $conflicts = $sharing->arbitrate($prior, array_diff_key($candidates, $prior), []);
        uasort($candidates, static fn($a, $b) => strcmp($a['mappingId'], $b['mappingId'])
            ?: strcmp(inet_pton($a['externalAddress']), inet_pton($b['externalAddress'])));
        foreach ($candidates as $key => $entry) {
            if (isset($conflicts[$key]) || $slots <= 0) {
                $wait[$key] = $conflicts[$key] ?? 'CapacityExceeded';
                continue;
            }
            $open[$key] = $entry;
            --$slots;
        }
        return compact('open', 'wait');
    }
}
