<?php

namespace Clemon\ExternalNat;

use DomainException;
use InvalidArgumentException;

/** Read declarations and the last observation together. Never run the allocator or probe PF. */
final class ManagementMappings
{
    private const FILTERS = [
        'phase' => ['Active', 'Paused', 'Stopped', 'Deleting'],
        'family' => StaticProfile::FAMILIES, 'protocol' => StaticProfile::PROTOCOLS,
        'mode' => StaticProfile::RULE_FIELDS['modes'], 'addressType' => StaticProfile::RULE_FIELDS['addressTypes'],
        'risk' => ['Withdraw', 'Deviation', 'Restricted', 'Waiting', 'Unknown', 'None'],
    ];
    private const SORT = ['mappingId', 'owner', 'interface', 'family', 'protocol', 'mode', 'addressType',
        'phase', 'risk', 'externalPort'];
    private const REASONS = ['AddressAmbiguous', 'AdminConflict', 'BindingChanged', 'CapacityExceeded',
        'EntryConflict', 'EvidenceIncomplete', 'ExecutionBlocked', 'IsolationViolation', 'LinkDown', 'LocalDenied',
        'NoAddress', 'PendingOperation', 'PolicyUnreadable', 'PortViolation', 'RecoveryBlocked', 'Stabilizing',
        'UnsupportedProfile', 'VerifyFailed', 'WaitingForAddress'];

    public static function query(StateStore $store, string $action, string $raw): array
    {
        $query = self::parse($action, $raw);
        [$state, $markers, $disabling, $sample] = $store->locked(static function ($lock) use ($store, $query) {
            $state = $store->mappings(true);
            if (isset($query['mappingId'])) {
                if ($query['revision'] !== $state['revision']) {
                    throw new DomainException('StaleRevision');
                }
                if (!isset($state['records']['@' . $query['mappingId']])) {
                    throw new DomainException('MappingNotFound');
                }
            }
            return [$state, StateStore::markers($lock), $store->disabling(), ManagementEvidence::read($store, $state)];
        });
        [$header, $projection] = self::project($state, $markers, $disabling, $sample, $query['mappingId'] ?? null);
        $rows = [];
        foreach ($projection as $row) {
            if ($action === 'detail') {
                return $header + compact('row');
            }
            if (self::matches($row, $query)) {
                $rows[] = ['endpointCount' => count($row['endpoints'])] + array_intersect_key($row,
                    array_flip(['mapping', 'phase', 'risks', 'restrictions', 'mappingVersion']));
            }
        }
        $sort = $query['sort'];
        $direction = $query['order'] === 'asc' ? 1 : -1;
        usort($rows, static function ($a, $b) use ($sort, $direction) {
            $left = self::value($a, $sort);
            $right = self::value($b, $sort);
            $difference = is_int($left) ? $left <=> $right : strcmp($left, $right);
            return $direction * $difference ?: strcmp($a['mapping']['mappingId'], $b['mapping']['mappingId']);
        });
        $total = count($rows);
        $size = $query['size'];
        $page = min($query['page'], max(1, (int)ceil($total / $size)));
        $rows = array_slice($rows, ($page - 1) * $size, $size);
        return $header + compact('rows', 'total', 'page', 'size');
    }

    private static function parse(string $action, string $raw): array
    {
        if (strlen($raw) > MappingRequest::LIMIT) {
            throw new InvalidArgumentException('InvalidRequest');
        }
        $query = (array)MappingRequest::decode($raw);
        if ($action === 'detail' && count($query) === 2 && MappingRequest::id($query['mappingId'] ?? null)
            && MappingRecord::version($query['revision'] ?? null)) {
            return $query;
        }
        $defaults = ['page' => 1, 'size' => 25, 'search' => '', 'sort' => 'mappingId', 'order' => 'asc'];
        $query += $defaults;
        if ($action !== 'mappings' || array_diff_key($query, $defaults + self::FILTERS)
            || !is_int($query['page']) || $query['page'] < 1 || !is_int($query['size']) || $query['size'] < 1
            || $query['size'] > 100 || !is_string($query['search']) || strlen($query['search']) > 256
            || preg_match('/\p{Cc}/u', $query['search']) || !in_array($query['sort'], self::SORT, true)
            || !in_array($query['order'], ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('InvalidRequest');
        }
        foreach (array_intersect_key($query, self::FILTERS) as $name => $value) {
            if ($value !== '' && !in_array($value, self::FILTERS[$name], true)) {
                throw new InvalidArgumentException('InvalidRequest');
            }
        }
        return $query;
    }

    private static function value(array $row, string $name): string|int
    {
        return match ($name) {
            'owner' => $row['mapping']['metadata']['owner'] ?? '',
            'phase' => $row['phase'],
            'risk' => $row['risks'][0] ?? 'None',
            default => $row['mapping'][$name],
        };
    }

    private static function matches(array $row, array $query): bool
    {
        $risks = $row['risks'] ?: ['None'];
        foreach (array_intersect_key($query, self::FILTERS) as $name => $value) {
            if ($value !== '' && !in_array($value, $name === 'risk' ? $risks : [self::value($row, $name)], true)) {
                return false;
            }
        }
        $terms = [...$risks, ...$row['reasons'], $row['mapping']['externalAddress'] ?? '',
            $row['mapping']['targetAddress'], $row['mapping']['targetPort'],
            ...array_column($row['endpoints'], 'address'), ...array_column($row['waiting'], 'address')];
        foreach (self::SORT as $name) {
            $terms[] = self::value($row, $name);
        }
        return stripos(implode("\n", $terms), trim($query['search'])) !== false;
    }

    /** Stream the same logical rows for Status and Mappings without retaining endpoint details. */
    public static function project(array $state, array $markers, bool $disabling, array $sample, ?string $mappingId = null): array
    {
        $fresh = $sample['fresh'] && !$markers && !$disabling && empty($state['policyUnreadable'])
            && self::consistent($state['records'], $sample['mappings']);
        $header = ['revision' => $state['revision'], 'checkedAt' => $sample['checkedAt'], 'fresh' => $fresh,
            'source' => $sample['source'], 'sampleId' => $sample['sampleId'] ?? null];
        $restrictions = array_keys(array_filter([
            'EmergencyDisabled' => $disabling || $state['emergencyDisabled'], 'Retiring' => $state['retiring'],
            'RollbackProtected' => $state['rollbackId'] !== null || isset($markers['rollback']),
            'Incident' => $state['incidents'] || isset($markers['incidents']),
            'RecoveryBlocked' => $markers, 'PolicyUnreadable' => !empty($state['policyUnreadable']),
        ]));
        return [$header, self::rows($state, $markers, $fresh ? $sample['mappings'] : [], $restrictions, $mappingId)];
    }

    private static function rows(array $state, array $markers, array $views, array $restrictions, ?string $mappingId): \Generator
    {
        $attempts = [];
        foreach ($state['records'] as $key => $record) {
            if (!DynamicRows::parent($record)) {
                $attempts[$record['parent'] ?? $key][$key] = $record;
            }
        }
        foreach ($state['records'] as $key => $record) {
            if (isset($record['parent']) || ($mappingId !== null && $mappingId !== $record['entry']['mappingId'])) {
                continue;
            }
            $view = $views[$key] ?? null;
            yield self::row($record, $attempts[$key] ?? [], $view, $restrictions, $markers);
        }
    }

    private static function validReasons(mixed $reasons): bool
    {
        if (!is_array($reasons) || !array_is_list($reasons)) {
            return false;
        }
        foreach ($reasons as $reason) {
            if (!in_array($reason, self::REASONS, true)) {
                return false;
            }
        }
        return true;
    }

    public static function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D', $value)
            && gmdate('c', (int)strtotime($value)) === $value;
    }

    /** A partial or mismatched cache cannot establish current runtime, even for the requested page. */
    private static function consistent(array $records, array $views): bool
    {
        $parents = $expected = $seen = 0;
        foreach ($records as $key => $record) {
            $expected += (int)($record['endpointVersion'] !== null);
            if (isset($record['parent'])) {
                continue;
            }
            ++$parents;
            $view = $views[$key] ?? null;
            $waiting = $view['waiting'] ?? [];
            if (($view['mappingVersion'] ?? null) !== $record['mappingVersion']
                || ($view['phase'] ?? null) !== $record['phase'] || !self::validReasons($view['reasons'] ?? null)
                || !is_array($waiting) || !array_is_list($waiting)
                || !is_array($view['endpoints'] ?? null) || !array_is_list($view['endpoints'])) {
                return false;
            }
            foreach ($waiting as $item) {
                $ip = $item['address'] ?? null;
                if (!is_string($ip) || IpAddress::canonical($ip) !== $ip || count($item) !== 2
                    || IpAddress::family($ip) !== $record['entry']['family']
                    || !in_array($item['reason'] ?? null, self::REASONS, true)) {
                    return false;
                }
            }
            $addresses = [];
            foreach ($view['endpoints'] as $endpoint) {
                $ip = $endpoint['address'] ?? null;
                if (!is_string($ip) || isset($addresses[$ip])) {
                    return false;
                }
                $addresses[$ip] = true;
                $attempt = DynamicRows::parent($record) ? ($records["$key/$ip"] ?? null) : $record;
                $runtime = $endpoint['runtime'] ?? null;
                if (($attempt['entry']['externalAddress'] ?? null) !== $ip || !isset($attempt['endpointVersion'])
                    || ($endpoint['endpointVersion'] ?? null) !== $attempt['endpointVersion']
                    || !self::validReasons($endpoint['reasons'] ?? null) || !is_array($runtime) || count($runtime) !== 2
                    || !in_array($runtime['result'] ?? null, ['Match', 'Mismatch', 'Missing'], true)
                    || !self::timestamp($runtime['checkedAt'] ?? null)) {
                    return false;
                }
                ++$seen;
            }
        }
        return $parents === count($views) && $expected === $seen;
    }

    private static function row(array $record, array $attempts, ?array $view, array $restrictions, array $markers): array
    {
        $mapping = $record['entry'];
        unset($mapping['metadata']['description']);
        if (empty($mapping['metadata'])) {
            unset($mapping['metadata']);
        }
        if (DynamicRows::parent($record)) {
            unset($mapping['externalAddress']);
        }
        $phase = $record['phase'];
        if ($phase !== 'Active') {
            $restrictions[] = $phase;
        }
        $reasons = $view['reasons'] ?? array_values(array_filter([$record['reason']]));
        if (!self::validReasons($reasons)) {
            $reasons = ['EvidenceIncomplete'];
        }
        $waiting = $view['waiting'] ?? [];
        $observations = array_column($view['endpoints'] ?? [], null, 'address');
        $endpoints = $deviations = [];
        $unknown = !$view || in_array('EvidenceIncomplete', $reasons, true);
        $withdraw = $different = false;
        $pending = $phase === 'Active' && (!$attempts || $waiting || $reasons);
        foreach ($attempts as $key => $attempt) {
            $marked = isset($markers[$key]) && MappingRecord::matchesMarker($attempt, $markers[$key]);
            if ($marked) {
                $reasons[] = 'RecoveryBlocked';
            }
            array_push($deviations, ...($marked ? $markers[$key]['deviations'] : $attempt['deviations']));
            $withdraw = $withdraw || $attempt['withdraw'];
            $pending = $pending || $attempt['confirming'] || $attempt['result'] === 'Pending'
                || ($phase === 'Active' && $attempt['result'] !== 'Succeeded');
            if ($attempt['endpointVersion'] === null) {
                continue;
            }
            $address = $attempt['entry']['externalAddress'];
            $seen = $observations[$address] ?? null;
            $runtime = $seen['runtime'] ?? ['result' => 'Unknown', 'checkedAt' => null];
            $expected = $phase === 'Active' && !$attempt['withdraw'] && $attempt['result'] === 'Succeeded'
                ? 'Match' : 'Missing';
            if ($runtime['result'] === 'Unknown') {
                $unknown = true;
            } elseif ($runtime['result'] !== $expected) {
                $different = true;
            }
            $endpoints[] = [
                'address' => $address, 'category' => StaticPolicy::category($address),
                'endpointVersion' => $attempt['endpointVersion'], 'reasons' => $seen['reasons'] ?? ['EvidenceIncomplete'],
                'commit' => ['result' => $attempt['result'],
                    'appliedAt' => self::timestamp($attempt['appliedAt']) ? $attempt['appliedAt'] : null],
                'runtime' => $runtime, 'withdraw' => $attempt['withdraw'], 'retry' => $attempt['retry'] ?? null,
            ];
        }
        $risks = array_keys(array_filter(['Withdraw' => $withdraw, 'Deviation' => $different || $deviations,
            'Restricted' => $restrictions, 'Waiting' => $pending, 'Unknown' => $unknown]));
        $reasons = array_values(array_unique($reasons));
        return compact('mapping', 'phase', 'reasons', 'waiting', 'endpoints', 'deviations', 'withdraw', 'risks', 'restrictions')
            + ['mappingVersion' => $record['mappingVersion'], 'baseRevision' => $record['baseRevision'],
                'retry' => $record['retry'] ?? null];
    }
}
