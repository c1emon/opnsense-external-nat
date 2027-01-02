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
        }, waitForRead: true);
        [$header, $projection] = ManagementProjection::project($state, $markers, $disabling, $sample, $query['mappingId'] ?? null);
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
}
