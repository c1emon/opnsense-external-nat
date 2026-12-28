<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Validate the executor projection and stored evidence independently of current grants. */
final class MappingRecord
{
    public const ATTEMPT = ['endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null];

    /** Reject duplicate JSON keys before converting stored objects into associative rows. */
    public static function payload(string $json): array
    {
        // A duplicate object member cannot survive a byte-identical JSON round trip.
        // Other encodings still need the full duplicate-key check.
        $decoded = json_decode($json, false, 10, JSON_THROW_ON_ERROR);
        $row = (array)(is_object($decoded) && json_encode($decoded) === $json
            ? $decoded : MappingRequest::decode($json));
        if (isset($row['deviations']) && !is_array($row['deviations'])) {
            throw new RuntimeException('Invalid stored deviation list');
        }
        // Preserve the JSON array requirement before numeric object keys become list indexes.
        if (is_object($row['binding'] ?? null) || is_object($row['reset']->binding ?? null)) {
            throw new RuntimeException('Invalid binding');
        }
        return self::asArray($row);
    }

    private static function asArray(array|object $fields): array
    {
        $row = (array)$fields;
        foreach ($row as $key => $value) {
            if (is_object($value) || is_array($value)) {
                $row[$key] = self::asArray($value);
            }
        }
        return $row;
    }

    /** Compare a fresh read with the planned state. Preserve types and all list ordering. */
    public static function confirms(array $actual, array $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        // Ignore only field order within individual projected records.
        foreach ($expected['records'] as $key => $row) {
            if (!isset($actual['records'][$key])) {
                return false;
            }
            if ($actual['records'][$key] !== $row) {
                ksort($actual['records'][$key], SORT_STRING);
                ksort($expected['records'][$key], SORT_STRING);
            }
        }
        return $actual === $expected;
    }

    public static function version(mixed $value): bool
    {
        return is_string($value) && ctype_digit($value) && (string)(int)$value === $value;
    }

    /** The caller has already looked up the row by mapping ID. */
    public static function matchesMarker(array $row, array $marker): bool
    {
        return $row['mappingVersion'] === ($marker['mappingVersion'] ?? null)
            && array_key_exists('endpointVersion', $marker) && $row['endpointVersion'] === $marker['endpointVersion'];
    }

    /** Both a declaration and its pending stop marker can supply deviation evidence. */
    public static function validateDeviations(array $row): void
    {
        if (!is_array($row['deviations'] ?? null) || !array_is_list($row['deviations'])) {
            throw new RuntimeException('Invalid deviation list');
        }
        foreach ($row['deviations'] as $item) {
            if (!self::version($row['endpointVersion'] ?? null)
                || !IncidentEvidence::validDeviation($item, $row['endpointVersion'])) {
                throw new RuntimeException('Invalid deviation');
            }
        }
    }

    /** Validate identity and history independently of present authorization and limits. */
    public static function validateStatic(string $key, array $row, array $state): void
    {
        self::validateHeader($key, $row, $state);
        if (count($row) !== 12 + (int)isset($row['retry'])) {
            throw new RuntimeException('Unexpected static record fields');
        }
        if (!MappingEntry::validConcrete($row['entry'])) {
            throw new RuntimeException('Invalid mapping entry');
        }
        self::validateEvidence($row, $row['mappingVersion'], $state);
    }

    /** Shared identity and lifecycle checks. Static and Dynamic declarations validate their own network fields. */
    public static function validateHeader(string $key, array $row, array $state): void
    {
        $entry = $row['entry'] ?? null;
        if (!is_array($entry) || !MappingRequest::id($entry['mappingId'] ?? null) || $key !== '@' . $entry['mappingId']
            || count($entry) !== 10 + (int)isset($entry['metadata'])
            || (isset($entry['metadata']) && (!is_array($entry['metadata']) || !$entry['metadata']
                || MappingRequest::metadata($entry['metadata']) !== $entry['metadata']))
            || ($entry['interface'] ?? null) !== $state['interface']
            || !self::version($row['mappingVersion'] ?? null) || !self::version($row['baseRevision'] ?? null)
            || $row['baseRevision'] >= $row['mappingVersion'] || $row['mappingVersion'] > $state['revision']
            || !in_array($row['phase'] ?? null, ['Active', 'Paused', 'Stopped', 'Deleting'], true)
            || !array_key_exists('reason', $row) || ($row['reason'] !== null && !is_string($row['reason']))
            || ($row['phase'] === 'Stopped' && !$row['reason'])) {
            throw new RuntimeException('Invalid declaration');
        }
    }

    public static function validateEvidence(array $row, string $mappingVersion, array $state): void
    {
        if (array_diff_key(self::ATTEMPT, $row) || !is_bool($row['confirming'] ?? null)
            || (array_key_exists('retry', $row) && (!is_array($row['retry']) || count($row['retry']) !== 2
                || !is_int($row['retry']['failures'] ?? null)
                || $row['retry']['failures'] < 1 || !is_int($row['retry']['due'] ?? null) || $row['retry']['due'] < 1))
            || ($row['confirming'] && $row['result'] !== 'Succeeded')
            || !is_bool($row['withdraw'] ?? null)) {
            throw new RuntimeException('Invalid attempt evidence');
        }
        self::validateDeviations($row);
        if ($row['endpointVersion'] === null) {
            if (array_filter(array_intersect_key($row, self::ATTEMPT), static fn($v) => $v !== null)) {
                throw new RuntimeException('Unexpected attempt evidence');
            }
            return;
        }
        if (!self::version($row['endpointVersion']) || $row['endpointVersion'] < $mappingVersion
            || $row['endpointVersion'] > $state['revision']
            || !is_string($row['device']) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $row['device'])
            || !in_array($row['result'], ['Pending', 'Failed', 'Succeeded'], true)
            || ($row['result'] === 'Succeeded' ? !is_string($row['appliedAt']) : $row['appliedAt'] !== null)) {
            throw new RuntimeException('Invalid attempt');
        }
    }
}
