<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

/** The local switches describe exact profiles, never grants or mapping identities. */
final class StaticSharing
{
    private const MODES = ['Addresses', 'Ports', 'Combined'];
    private readonly array $settings;

    /** Only effective profiles from device discovery can grant sharing. */
    public function __construct(array $profiles = [])
    {
        $settings = [];
        foreach ($profiles as $profile) {
            $settings[self::key($profile)] = $profile['multipleExternalEntries'];
        }
        $this->settings = $settings;
    }

    /** A qualified single-owner profile has an empty list of sharing modes. */
    public function supports(array $entry): bool
    {
        return isset($this->settings[self::key($entry)]);
    }

    public static function key(array $entry): string
    {
        return implode('/', [$entry['family'], $entry['mode'], $entry['protocol'], $entry['addressType']]);
    }

    /** Index only validated DNAT switches. Unknown or repeated settings fail as a unit. */
    public static function index(mixed $sharing): array
    {
        if (!is_array($sharing) || !array_is_list($sharing)) {
            throw new InvalidArgumentException('Invalid sharing list');
        }
        $index = [];
        foreach ($sharing as $profile) {
            if (!is_array($profile) || count($profile) !== 5
                || ($profile['mode'] ?? null) !== 'DNAT' || !in_array($profile['addressType'] ?? null, ['Static', 'Dynamic'], true)
                || !in_array($profile['family'] ?? null, ['IPv4', 'IPv6'], true)
                || !in_array($profile['protocol'] ?? null, ['TCP', 'UDP'], true)
                || !is_array($profile['multipleExternalEntries'] ?? null) || !array_is_list($profile['multipleExternalEntries'])
                || isset($index[self::key($profile)])) {
                throw new InvalidArgumentException('Invalid sharing profile');
            }
            $modes = $profile['multipleExternalEntries'];
            $selected = [];
            foreach ($modes as $mode) {
                if (!in_array($mode, self::MODES, true) || isset($selected[$mode])) {
                    throw new InvalidArgumentException('Invalid sharing mode');
                }
                $selected[$mode] = true;
            }
            $index[self::key($profile)] = array_values(array_intersect(self::MODES, $modes));
        }
        return $index;
    }

    public static function intersection(array $local, array $verified): array
    {
        $qualified = self::index($verified);
        $result = [];
        foreach (self::index($local) as $key => $modes) {
            $tested = $qualified[$key] ?? [];
            // Combined covers both pure shapes. Preserve the explicit Combined token
            // when both sides provide it. Two pure modes never imply mixed use.
            $result[$key] = match (true) {
                in_array('Combined', $modes, true) && !in_array('Combined', $tested, true) => $tested,
                in_array('Combined', $tested, true) && !in_array('Combined', $modes, true) => $modes,
                default => array_values(array_intersect($modes, $tested)),
            };
        }
        return $result;
    }

    /** All entries have the same target reservation. Direct and repeated ingress are exclusive. */
    public static function permits(array $entries, array $settings): bool
    {
        if (count($entries) < 2) {
            return true;
        }
        $profile = self::key(reset($entries));
        $modes = $settings[$profile] ?? [];
        if (!$modes) {
            return false;
        }
        $addresses = $ports = $outside = [];
        foreach ($entries as $entry) {
            $key = MappingIdentity::reservations($entry)[0];
            if (self::key($entry) !== $profile || isset($outside[$key])) {
                return false;
            }
            $outside[$key] = $addresses[$entry['externalAddress']] = $ports[$entry['externalPort']] = true;
        }
        return in_array('Combined', $modes, true)
            || (count($ports) === 1 && in_array('Addresses', $modes, true))
            || (count($addresses) === 1 && in_array('Ports', $modes, true));
    }

    private static function shapes(array $modes): array
    {
        return in_array('Combined', $modes, true) ? self::MODES : $modes;
    }

    /** Evaluate all owners together, including inactive or unresolved declarations. */
    public function blocked(array $records): array
    {
        // Static and Direct owners reserve the same keys in both views.
        $logical = $actual = $records;
        foreach ($records as $id => $row) {
            if (isset($row['parent'])) {
                unset($logical[$id]);
                if (!MappingAttempts::countsEndpoint($row['phase'], $row)) {
                    unset($actual[$id]);
                }
            } elseif (DynamicRows::parent($row)) {
                unset($actual[$id]);
            }
        }
        $blocked = $this->conflicts($logical);
        return $logical === $actual ? $blocked : $blocked + $this->conflicts($actual);
    }

    private function conflicts(array $records): array
    {
        $targets = $ingress = $blocked = [];
        foreach ($records as $id => $row) {
            [$outside, $inside] = MappingIdentity::reservations($row['entry']);
            if (isset($ingress[$outside])) {
                $blocked[$id] = $blocked[$ingress[$outside]] = true;
            }
            $ingress[$outside] = $id;
            $targets[$inside][$id] = $row['entry'];
        }
        foreach ($targets as $group) {
            if (!self::permits($group, $this->settings)) {
                $blocked += array_fill_keys(array_keys($group), true);
            }
        }
        return $blocked;
    }

    /** Prior reservations win. Evaluate simultaneous new contenders before either quota. */
    public function arbitrate(array $prior, array $new, array $uncertain): array
    {
        if (!$new) {
            return $uncertain;
        }
        $occupied = $owners = $ingress = $targets = $denied = [];
        foreach ($prior as $id => $row) {
            [$outside, $inside] = MappingIdentity::reservations($row['entry']);
            $occupied[$outside] = true;
            $owners[$inside][$id] = $row['entry'];
        }
        foreach ($new as $id => $entry) {
            [$outside, $inside] = MappingIdentity::reservations($entry);
            if (isset($occupied[$outside]) || !self::permits(($owners[$inside] ?? []) + [$id => $entry], $this->settings)) {
                $denied[$id] = 'EntryConflict';
                continue;
            }
            $ingress[$outside][$id] = true;
            $targets[$inside][$id] = $entry;
        }
        foreach ($targets as $key => $group) {
            // Exact ingress competitors are handled by their own group. Do not
            // let the repeated ingress alone disqualify a legal third entry.
            $unique = [];
            foreach ($group as $entry) {
                $unique[MappingIdentity::reservations($entry)[0]] = $entry;
            }
            if (self::permits(($owners[$key] ?? []) + $unique, $this->settings)) {
                unset($targets[$key]);
            }
        }
        foreach ($ingress + $targets as $group) {
            if (count($group) === 1) {
                continue;
            }
            $reason = array_intersect_key($group, $uncertain) ? 'EvidenceIncomplete' : 'EntryConflict';
            foreach ($group as $id => $_) {
                $denied[$id] ??= $reason;
            }
        }
        return $denied + $uncertain;
    }

    /** Reject a loss still in use and report whether the change grants any new shape. */
    public static function checkChange(array $state, array $sharing): bool
    {
        $before = self::index($state['sharing']);
        $after = self::index($sharing);
        $raised = false;
        $reduced = [];
        foreach (array_keys($before + $after) as $key) {
            $old = self::shapes($before[$key] ?? []);
            $new = self::shapes($after[$key] ?? []);
            $raised = $raised || (bool)array_diff($new, $old);
            if (array_diff($old, $new)) {
                $reduced[$key] = true;
            }
        }
        if (!$reduced) {
            return $raised;
        }
        // Stopped and deleting declarations reserve their targets until confirmed removal.
        $targets = $blocked = [];
        foreach ($state['records'] as $row) {
            $entry = $row['entry'];
            $group = MappingIdentity::reservations($entry)[1];
            if (!isset($row['parent'])) {
                $targets['logical/' . $group][] = $entry;
            }
            if (isset($row['parent']) && MappingAttempts::countsEndpoint($row['phase'], $row)) {
                $targets['actual/' . $group][] = $entry;
            }
        }
        foreach ($targets as $entries) {
            $key = self::key($entries[0]);
            if (isset($reduced[$key]) && !self::permits($entries, $after)) {
                $blocked[] = $key . ' [' . implode(', ', array_column($entries, 'mappingId')) . ']';
            }
        }
        if ($blocked) {
            throw new PolicyConflict('SharingInUse', 'Sharing in use by ' . implode(', ', $blocked));
        }
        return $raised;
    }
}
