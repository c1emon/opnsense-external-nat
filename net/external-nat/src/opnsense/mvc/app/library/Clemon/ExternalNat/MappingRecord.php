<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** SQLite v7 stores a declaration and its optional current attempt separately. */
final class MappingRecord
{
    private const ATTEMPT = ['endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null];

    public static function decode(string $key, array $data, array $state): array
    {
        $row = json_decode($data['payload'], true, 12, JSON_THROW_ON_ERROR);
        $attempt = $data['attempt'] === null ? self::ATTEMPT : json_decode($data['attempt'], true, 12, JSON_THROW_ON_ERROR);
        if ($data['endpoint_version'] !== (isset($attempt['endpointVersion']) ? (int)$attempt['endpointVersion'] : null)
            || ($row['mappingVersion'] ?? null) !== (string)$data['mapping_version']
            || array_intersect_key($row, self::ATTEMPT) || array_diff_key($attempt, self::ATTEMPT)
            || ($data['attempt'] !== null) !== isset($attempt['endpointVersion'])) {
            throw new RuntimeException('Invalid mapping identity');
        }
        $row += $attempt;
        self::validate($key, $row, $state);
        return $row;
    }

    public static function encode(string $key, array $row, array $state): array
    {
        self::validate($key, $row, $state);
        $pieces = [array_diff_key($row, self::ATTEMPT)];
        if ($row['endpointVersion'] !== null) {
            $pieces[] = array_intersect_key($row, self::ATTEMPT);
        }
        return $pieces;
    }

    /** Compare a fresh read with the planned state. Preserve types and all list ordering. */
    public static function confirms(array $actual, array $expected): bool
    {
        if ($actual === $expected) {
            return true;
        }
        // A JOIN appends the attempt fields. With no attempt, their nulls come from
        // ATTEMPT in schema order. Ignore only the field order of each joined row.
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
    private static function validate(string $key, array $row, array $state): void
    {
        $entry = $row['entry'] ?? [];
        if (!MappingRequest::id($entry['mappingId'] ?? null) || $key !== '@' . $entry['mappingId']
            || count($entry) !== 10 + (int)isset($entry['metadata'])
            || (isset($entry['metadata']) && (!$entry['metadata'] || MappingRequest::metadata($entry['metadata']) !== $entry['metadata']))
            || !is_int($entry['externalPort'] ?? null) || !is_int($entry['targetPort'] ?? null)
            || ($entry['interface'] ?? null) !== $state['interface'] || StaticPolicy::invalid((object)$entry)
            || IpAddress::canonical($entry['externalAddress']) !== $entry['externalAddress']
            || IpAddress::canonical($entry['targetAddress']) !== $entry['targetAddress']
            || !self::version($row['mappingVersion'] ?? null) || !self::version($row['baseRevision'] ?? null)
            || $row['baseRevision'] >= $row['mappingVersion'] || $row['mappingVersion'] > $state['revision']
            || !in_array($row['phase'] ?? null, ['Active', 'Paused', 'Stopped', 'Deleting'], true)
            || !array_key_exists('reason', $row) || ($row['reason'] !== null && !is_string($row['reason']))
            || ($row['phase'] === 'Stopped' && !$row['reason'])
            || !is_bool($row['confirming'] ?? null)
            || (array_key_exists('retry', $row) && (!is_int($row['retry']['failures'] ?? null)
                || $row['retry']['failures'] < 1 || !is_int($row['retry']['due'] ?? null) || $row['retry']['due'] < 1))
            || ($row['confirming'] && $row['result'] !== 'Succeeded')
            || !is_bool($row['withdraw'] ?? null) || array_diff_key(self::ATTEMPT, $row)) {
            throw new RuntimeException('Invalid declaration');
        }
        self::validateDeviations($row);
        if ($row['endpointVersion'] === null) {
            if (array_filter(array_intersect_key($row, self::ATTEMPT), static fn($v) => $v !== null)) {
                throw new RuntimeException('Unexpected attempt evidence');
            }
            return;
        }
        if (!self::version($row['endpointVersion']) || $row['endpointVersion'] < $row['mappingVersion']
            || $row['endpointVersion'] > $state['revision']
            || !is_string($row['device']) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $row['device'])
            || !in_array($row['result'], ['Pending', 'Failed', 'Succeeded'], true)
            || ($row['result'] === 'Succeeded' ? !is_string($row['appliedAt']) : $row['appliedAt'] !== null)) {
            throw new RuntimeException('Invalid attempt');
        }
    }
}
