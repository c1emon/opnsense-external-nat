<?php

namespace Clemon\ExternalNat;

/** One declaration revision and its disposable evidence. No live PF or recovery work. */
final class ManagementStatus
{
    private static function capabilities(array $data): array
    {
        return isset($data['pluginVersion'], $data['platformVersion']) ? Snapshot::capabilities($data) : [
            'pluginVersion' => null, 'platformVersion' => null, 'compatibility' => null, 'profiles' => [],
        ];
    }

    public static function console(StateStore $store): array
    {
        $data = Snapshot::local($store, true);
        return [
            'rollbackId' => $data['rollbackId'],
            'inspection' => $data['inspection'],
            'retries' => $data['retries'],
            'apiVersion' => 'v1', 'revision' => $data['revision'], 'interface' => $data['interface'],
            'registerAnchors' => $data['registerAnchors'], 'limits' => Snapshot::limits($data),
        ] + self::capabilities($data) + Snapshot::status($data);
    }

    public static function read(StateStore $store): array
    {
        [$state, $markers, $disabling, $hint, $sample] = $store->locked(static function ($lock) use ($store) {
            $state = $store->mappings(true);
            return [$state, StateStore::markers($lock), $store->disabling(), $store->hint->get(),
                ManagementEvidence::read($store, $state)];
        }, waitForRead: true);
        $build = DeviceCapabilities::managementBuild();
        $platformCoverage = $build ? DeviceCapabilities::platformCoverage($build) : 'unavailable';
        $platformBaseline = 'OPNsense ' . DeviceCapabilities::BASELINE_PLATFORM . ' CE Nano amd64';
        $data = Snapshot::summary($state, $markers, $disabling, $build);
        [$header, $rows] = ManagementProjection::project($state, $markers, $disabling, $sample);
        $runtime = $header['fresh'] ? ['Match' => 0, 'Missing' => 0] : null;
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
            'checkedAt' => ManagementProjection::timestamp($hint['checkedAt'] ?? null) ? $hint['checkedAt'] : null,
            'lastSuccess' => ManagementProjection::timestamp($hint['lastSuccess'] ?? null) ? $hint['lastSuccess'] : null,
            'failure' => isset($hint['failure']) ? 'EvidenceIncomplete' : null,
            'pfUnavailable' => !empty($hint['pfUnavailable']) ? true : ($header['fresh'] ? false : null),
        ];
        $inspection['fresh'] = !isset($hint['pendingInspection']) && $inspection['failure'] === null && $inspection['lastSuccess'] !== null
            && $inspection['lastSuccess'] === $inspection['checkedAt'] && is_int($hint['lastSuccessTick'] ?? null)
            && ManagementEvidence::timely(strtotime($inspection['lastSuccess']), $hint['lastSuccessTick'], $inspection['intervalMinutes']);
        $capabilities = self::capabilities($data);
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
        return $header + $capabilities + compact('platformCoverage', 'platformBaseline',
            'inspection', 'risks', 'runtime', 'nextRetry', 'health', 'deviceCombinations') + [
            // RuntimeObservation publishes only when both hooks are verified.
            'mounted' => $header['fresh'] ? true : null, 'orphanCount' => count($orphans),
        ] + array_intersect_key($data, array_flip(['maxMappings', 'maxEndpoints', 'usage', 'interface',
            'registerAnchors', 'authorized', 'combinations', 'inspectionMinutes', 'incidents', 'rollbackId', 'policyUnreadable',
            'saveFailed', 'disabling', 'emergencyDisabled', 'retiring', 'pending']));
    }
}
