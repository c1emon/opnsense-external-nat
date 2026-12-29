<?php

namespace Clemon\ExternalNat;

/** Decide the authorized set before attempting any expansion. All actions run under the store lock. */
final class DynamicFollow
{
    /** The declaration fixes interface and family. Each attempt or reset already owns its canonical address. */
    private static function binding(array $facts): array
    {
        return [$facts['boot'], $facts['device']];
    }

    public static function bindingChanged(array $row, ?array $facts): bool
    {
        return isset($facts['boot'], $facts['device'])
            && $row['binding'] !== self::binding($facts);
    }

    /** Mutate only the supplied copy for observation, or the durable owner during reconciliation. */
    public static function select(array $state, array &$owner, ?array $facts, array $local, bool $sampled = false): ?array
    {
        if (in_array($owner['phase'], ['Deleting', 'Stopped'], true)) {
            return [];
        }
        $entry = $owner['entry'];
        $family = $entry['family'];
        $grants = DynamicPolicy::grants($state, $entry);
        if ((!$grants && empty($state['policyUnreadable'])) || in_array($entry['targetAddress'], $local, true)) {
            $owner['phase'] = 'Stopped';
            $owner['reason'] = 'LocalDenied';
            return [];
        }
        $set = DynamicPolicy::candidates($grants, $entry, $facts);
        if ($set === null || !empty($state['policyUnreadable'])) {
            if (isset($owner['reset'])) {
                $owner['reset'] = true;
            }
            return null;
        }
        if ($facts['link'] === 'Down') {
            $owner['phase'] = 'Paused';
            $owner['reason'] = 'LinkDown';
            if (isset($owner['reset'])) {
                $owner['reset'] = true;
            }
            return [];
        }
        $owner['phase'] = 'Active';
        $owner['reason'] = null;
        if ($family === 'IPv4' && count($set) > 1) {
            $owner['reason'] = 'AddressAmbiguous';
            $owner['reset'] = true;
            return [];
        }
        if (!$set) {
            $owner['reason'] = 'WaitingForAddress';
            if (isset($owner['reset'])) {
                $owner['reset'] = true;
            }
            return [];
        }
        if (isset($owner['reset'])) {
            $ip = array_key_first($set);
            $reset = $owner['reset'];
            if ($reset === true || $reset['address'] !== $ip || $reset['binding'] !== self::binding($facts)
                || $reset['since'] > $facts['monotonic']) {
                $reset = ['address' => $ip, 'binding' => self::binding($facts), 'since' => $facts['monotonic']];
                $owner['reset'] = $sampled ? $reset : true;
            }
            if (!$sampled || $facts['monotonic'] - $reset['since'] < $state['stabilitySeconds'] * 1000 || $set[$ip] !== 'Available') {
                $set[$ip] = 'Stabilizing';
            } else {
                unset($owner['reset']);
            }
        }
        if (in_array('Stabilizing', $set, true)) {
            $owner['reason'] = 'Stabilizing';
        }
        return $set;
    }

    /** Mark old responsibilities before PF shrink. Unknown observations never prove loss. */
    public static function restrict(array &$state, ?array $facts, array $local, ?string $device, bool $sampled): void
    {
        $records = &$state['records'];
        $children = [];
        foreach ($records as $id => $row) {
            if (isset($row['parent'])) {
                $children[$row['parent']][] = $id;
            }
        }
        foreach ($records as $key => $owner) {
            if (!DynamicRows::parent($owner)) {
                continue;
            }
            $entry = $owner['entry'];
            $selected = self::select($state, $owner, $facts, $local, $sampled);
            if (in_array($owner['phase'], ['Deleting', 'Stopped'], true)) {
                $records[$key] = $owner;
                continue;
            }
            // A known selection already applied the address policy. When the
            // family is unreadable, a known revocation still requires withdrawal.
            $grants = $selected === null && empty($state['policyUnreadable'])
                ? DynamicPolicy::grants($state, $entry) : null;
            // A confirmed reboot or device reassignment invalidates the old
            // rules even when this family's address set is unreadable.
            foreach ($children[$key] ?? [] as $id) {
                $child = $records[$id];
                $ip = $child['entry']['externalAddress'];
                $changed = ($device !== null && $device !== $child['device'])
                    || self::bindingChanged($child, $facts);
                if ($changed && ($facts['link'] ?? null) !== 'Down') {
                    $owner['phase'] = 'Paused';
                    $owner['reason'] = 'BindingChanged';
                }
                if ($changed || ($selected !== null && !isset($selected[$ip]))
                    || ($grants !== null && !DynamicPolicy::allows($grants, $entry, $ip))) {
                    $records[$id]['withdraw'] = $records[$id]['exiting'] = true;
                }
            }
            $records[$key] = $owner;
        }
        DynamicRows::sync($records);
    }

    /** Latch only losses, even if PF cannot be read or this operation never runs withdrawal. */
    public static function recordLoss(MappingOperation $run, array $facts): void
    {
        if (!array_filter($run->state['records'], DynamicRows::parent(...))) {
            return;
        }
        $observed = $run->state;
        self::restrict($observed, $facts, [], $facts['device'], false);
        $changes = [];
        foreach ($observed['records'] as $key => $row) {
            $current = $run->state['records'][$key];
            // Reads may invalidate an interval, never begin one or reactivate a parent.
            if (isset($row['exiting']) && !isset($current['exiting'])) {
                $run->state['records'][$key]['withdraw'] = $run->state['records'][$key]['exiting'] = true;
            } elseif (($row['reset'] ?? null) === true && ($current['reset'] ?? null) !== true) {
                $run->state['records'][$key]['reset'] = true;
            } else {
                continue;
            }
            $changes[$key] = ['phase' => 'Stopped', 'reason' => 'VerifyFailed'] + MappingRecovery::restriction($current);
        }
        if (!$changes) {
            return;
        }
        try {
            $run->saveDeclaration(cleanupOnly: true);
        } catch (\Throwable $error) {
            MappingRecovery::markStops($run, $changes);
            $run->halt = $run->blocked = true;
            throw $error;
        } finally {
            $run->store->promptInspection();
        }
    }

    public static function reloadable(array $state, array $row, array $facts, StaticSharing $sharing): bool
    {
        $owner = $state['records'][$row['parent']];
        $entry = $row['entry'];
        $ip = $entry['externalAddress'];
        $selected = self::select($state, $owner, $facts, $facts['local']);
        return ($selected[$ip] ?? null) === 'Available'
            && $row['binding'] === self::binding($facts)
            && $sharing->supports($entry)
            && DnatConflict::inspect($facts['nat'], $facts['device'], $ip, $entry['externalPort'], $entry['protocol']) === 'Clear';
    }

    /** Return eligible concrete entries and the evidence for owners that cannot compete. */
    public static function candidates(
        array $state, ?array $facts, array $blocked, StaticSharing $sharing, int $now, array $early = []
    ): array
    {
        $entries = $waiting = $reasons = $unknown = [];
        $records = $state['records'];
        foreach ($records as $id => $row) {
            if (!DynamicRows::parent($row) || in_array($row['phase'], ['Deleting', 'Stopped'], true)) {
                continue;
            }
            $entry = $row['entry'];
            $selected = self::select($state, $row, $facts, $facts['local'] ?? []);
            if ($selected === null || isset($blocked[$id]) || !$sharing->supports($entry)) {
                $reasons[$id] = 'EvidenceIncomplete';
                if ($selected === null) {
                    $unknown[$id] = true;
                }
                continue;
            }
            $reasons[$id] = $row['reason'];
            foreach ($selected as $ip => $status) {
                $actual = array_replace($entry, ['externalAddress' => $ip]);
                $key = DynamicRows::key($actual);
                $existing = $records[$key] ?? null;
                if ($status !== 'Available' || ($existing && ($existing['result'] !== 'Failed' || $existing['withdraw']
                    || (($early[$key] ?? null) !== $existing && !RetryDelay::due($existing, $now))))) {
                    continue;
                }
                $conflict = DnatConflict::inspect($facts['nat'], $facts['device'], $ip, $entry['externalPort'], $entry['protocol']);
                if ($conflict !== 'Clear') {
                    $reasons[$id] = $conflict === 'Unknown' ? 'EvidenceIncomplete' : 'AdminConflict';
                    if ($conflict === 'Unknown') {
                        $unknown[$id] = true;
                    }
                    if (!$existing && $conflict === 'AdminConflict') {
                        $waiting[$id][] = ['address' => $ip, 'reason' => 'AdminConflict'];
                    }
                    continue;
                }
                $entries[$key] = $actual;
            }
        }
        return compact('entries', 'reasons', 'waiting', 'unknown');
    }

    public static function attempt(array $state, array $entry, array $facts): array
    {
        $id = '@' . $entry['mappingId'];
        $previous = $state['records'][DynamicRows::key($entry)] ?? [];
        $row = ['entry' => $entry, 'parent' => $id, 'binding' => self::binding($facts)]
            + array_intersect_key($previous, ['retry' => null]) + $state['records'][$id];
        unset($row['reset']);
        return $row;
    }
}
