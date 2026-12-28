<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

/** The local switches describe exact profiles, never grants or mapping identities. */
final class StaticSharing
{
    private const MODES = ['Addresses', 'Ports', 'Combined'];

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
                || ($profile['mode'] ?? null) !== 'DNAT' || ($profile['addressType'] ?? null) !== 'Static'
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
            $targets[MappingIdentity::reservations($entry)[1]][] = $entry;
        }
        foreach ($targets as $entries) {
            $key = self::key($entries[0]);
            if (isset($reduced[$key]) && !self::permits($entries, $after)) {
                $blocked[] = $key . ' [' . implode(', ', array_column($entries, 'mappingId')) . ']';
            }
        }
        if ($blocked) {
            throw new \DomainException('Sharing in use by ' . implode(', ', $blocked));
        }
        return $raised;
    }
}
