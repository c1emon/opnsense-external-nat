<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** The existing PF executor works per attempt. Only the parent owns the logical lifecycle. */
final class DynamicRows
{
    private const HEADER = ['entry' => null, 'baseRevision' => null, 'mappingVersion' => null,
        'phase' => null, 'reason' => null];
    private const EMPTY = ['withdraw' => false, 'deviations' => [], 'confirming' => false] + MappingRecord::ATTEMPT;

    public static function parent(array $row): bool
    {
        return ($row['entry']['addressType'] ?? '') === 'Dynamic' && $row['entry']['externalAddress'] === '';
    }

    public static function key(array $entry): string
    {
        return '@' . $entry['mappingId'] . '/' . $entry['externalAddress'];
    }

    public static function children(array $records, string $key): array
    {
        return array_filter($records, static fn($row) => ($row['parent'] ?? null) === $key);
    }

    public static function remove(array &$records, string $key): void
    {
        if (isset($records[$key]) && self::parent($records[$key])) {
            foreach (self::children($records, $key) as $id => $_) {
                unset($records[$id]);
            }
        }
        unset($records[$key]);
    }

    public static function expand(array $declarations): array
    {
        $records = $children = [];
        foreach ($declarations as $key => $declaration) {
            if ($declaration['entry']['addressType'] !== 'Dynamic') {
                $records[$key] = MappingDeclaration::toStatic($declaration);
                continue;
            }
            $attempts = $declaration['attempts'];
            unset($declaration['attempts']);
            $records[$key] = $declaration + self::EMPTY;
            foreach ($attempts as $attempt) {
                if (!isset($attempt['binding'])) {
                    throw new RuntimeException('Missing dynamic binding');
                }
                $actual = array_intersect_key($declaration, self::HEADER);
                $actual['entry']['externalAddress'] = $attempt['address'];
                unset($attempt['address']);
                $children[self::key($actual['entry'])] = $actual + ['parent' => $key] + $attempt;
            }
        }
        return $records + $children;
    }

    /** Fold an incident on one address into a stop of the entire mapping before saving or shrinking. */
    public static function sync(array &$records): void
    {
        $parents = $children = [];
        foreach ($records as $id => $row) {
            if (!isset($row['parent'])) {
                $parents[$id] = $row;
            } else {
                $children[$id] = $row;
            }
        }
        foreach ($children as $id => $row) {
            $key = $row['parent'];
            $owner = $parents[$key] ?? null;
            $entry = ['externalAddress' => ''] + $row['entry'];
            if (!$owner || !self::parent($owner) || $owner['mappingVersion'] !== $row['mappingVersion']
                || $owner['baseRevision'] !== $row['baseRevision'] || $id !== self::key($row['entry'])
                || !MappingIdentity::sameNetwork($entry, $owner['entry'])) {
                throw new RuntimeException('Unbound dynamic attempt');
            }
            if ($row['phase'] === 'Stopped' && !in_array($owner['phase'], ['Stopped', 'Deleting'], true)) {
                $parents[$key]['phase'] = 'Stopped';
                $parents[$key]['reason'] = $row['reason'];
            }
        }
        foreach ($children as $id => $row) {
            $owner = $parents[$row['parent']];
            if ($owner['phase'] !== 'Active' && ($row['phase'] !== $owner['phase'] || $row['result'] === 'Pending')) {
                $row['withdraw'] = true;
            }
            $row['phase'] = $owner['phase'];
            $row['reason'] = $owner['reason'];
            $row['entry'] = array_replace($owner['entry'], ['externalAddress' => $row['entry']['externalAddress']]);
            $children[$id] = $row;
        }
        $records = $parents;
        foreach ($children as $id => $row) {
            $grouped[$row['parent']][$id] = $row;
        }
        foreach ($parents as $key => $_) {
            $records += $grouped[$key] ?? [];
        }
    }

    public static function collapse(array $records, array $state): array
    {
        $out = [];
        foreach ($records as $id => $row) {
            if (isset($row['parent'])) {
                $attempt = ['address' => $row['entry']['externalAddress']] + array_diff_key($row, self::HEADER, ['parent' => null]);
                $out[$row['parent']]['attempts'][] = $attempt;
            } elseif (self::parent($row)) {
                if (array_filter(array_intersect_key($row, MappingRecord::ATTEMPT), static fn($v) => $v !== null)
                    || $row['deviations'] || $row['confirming'] || $row['withdraw']) {
                    throw new RuntimeException('Unexpected logical evidence');
                }
                $out[$id] = array_diff_key($row, self::EMPTY) + ['attempts' => []];
            } else {
                $out[$id] = MappingDeclaration::fromStatic($id, $row, $state);
            }
        }
        return $out;
    }
}
