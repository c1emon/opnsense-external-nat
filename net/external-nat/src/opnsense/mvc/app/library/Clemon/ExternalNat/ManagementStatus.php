<?php

namespace Clemon\ExternalNat;

/** One declaration revision and its disposable evidence. No live PF or recovery work. */
final class ManagementStatus
{
    public static function read(StateStore $store): array
    {
        [$state, $markers, $disabling, $hint, $sample] = $store->locked(static function ($lock) use ($store) {
            $state = $store->mappings(true);
            return [$state, StateStore::markers($lock), $store->disabling(), $store->hint->get(),
                ManagementEvidence::read($store, $state)];
        });
        $data = Snapshot::summary($state, $markers, $disabling, DeviceCapabilities::build());
        [$header, $rows] = ManagementMappings::project($state, $markers, $disabling, $sample);
        $runtime = $header['fresh'] ? ['Match' => 0, 'Mismatch' => 0, 'Missing' => 0] : null;
        $risks = ['Withdraw' => 0, 'Deviation' => 0, 'Restricted' => 0, 'Waiting' => 0, 'Unknown' => 0];
        foreach ($rows as $row) {
            foreach ($row['risks'] as $risk) {
                ++$risks[$risk];
            }
            if ($runtime !== null) {
                foreach ($row['endpoints'] as $endpoint) {
                    ++$runtime[$endpoint['runtime']['result']];
                }
            }
        }
        $nextRetry = null;
        foreach ($state['records'] as $record) {
            if (isset($record['retry'])) {
                $nextRetry = min($nextRetry ?? PHP_INT_MAX, $record['retry']['due']);
            }
        }
        $orphans = $state['orphans'];
        foreach ($markers['orphans'] ?? [] as $orphan) {
            if (!in_array($orphan, $orphans, true)) {
                $orphans[] = $orphan;
            }
        }
        $inspection = [
            'intervalMinutes' => InspectionWorker::intervalMinutes($state),
            'checkedAt' => ManagementMappings::timestamp($hint['checkedAt'] ?? null) ? $hint['checkedAt'] : null,
            'lastSuccess' => ManagementMappings::timestamp($hint['lastSuccess'] ?? null) ? $hint['lastSuccess'] : null,
            'failure' => isset($hint['failure']) ? 'EvidenceIncomplete' : null,
            'pfUnavailable' => !empty($hint['pfUnavailable']) ? true : ($header['fresh'] ? false : null),
        ];
        $inspection['fresh'] = !isset($hint['pendingInspection']) && $inspection['failure'] === null && $inspection['lastSuccess'] !== null
            && $inspection['lastSuccess'] === $inspection['checkedAt'] && is_int($hint['lastSuccessTick'] ?? null)
            && ManagementEvidence::timely(strtotime($inspection['lastSuccess']), $hint['lastSuccessTick'], $inspection['intervalMinutes']);
        $capabilities = Snapshot::capabilities($data);
        $deviceCombinations = $capabilities['compatibility'] === 'Full' ? VerifiedBuild::COMBINATIONS : [];
        $ready = $inspection['fresh'] && $header['fresh'] && !$risks['Unknown']
            && ($hint['ready'] ?? null) === true && $capabilities['profiles'];
        $health = Snapshot::health($data + compact('inspection'), $ready);
        if ($orphans || $risks['Deviation'] || $risks['Waiting'] || $risks['Restricted'] || $risks['Withdraw']) {
            $health = 'Degraded';
        }
        // Incident evidence has no occurrence timestamp. Never substitute the page or sample time.
        foreach ($data['incidents'] as $i => $event) {
            $data['incidents'][$i]['at'] = null;
        }
        return $header + $capabilities + compact('inspection', 'risks', 'runtime', 'nextRetry', 'health', 'deviceCombinations') + [
            // RuntimeObservation publishes only when both hooks are verified.
            'mounted' => $header['fresh'] ? true : null, 'orphanCount' => count($orphans),
        ] + array_intersect_key($data, array_flip(['maxMappings', 'maxEndpoints', 'usage', 'interface',
            'registerAnchors', 'authorized', 'combinations', 'inspectionMinutes', 'incidents', 'rollbackId', 'policyUnreadable',
            'saveFailed', 'disabling', 'emergencyDisabled', 'retiring', 'pending']));
    }
}
