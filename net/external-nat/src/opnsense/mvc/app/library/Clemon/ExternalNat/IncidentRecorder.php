<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Record drift before it can disappear. Verification may trigger bounded containment. */
final class IncidentRecorder
{
    public static function inspectAndContain(
        MappingOperation $run,
        bool $cleanup = false,
        bool $save = true,
        ?array $tasks = null,
        ?string $unexecuted = null
    ): array {
        $pf = OperationFacts::samplePf($run, $cleanup);
        try {
            self::captureIncident($run, $pf, $save, $tasks);
        } catch (Throwable $error) {
            if ($tasks === null) {
                $run->containDrift($save, $unexecuted);
            }
            throw $error;
        }
        if (!$pf['complete']) {
            throw new RuntimeException('Unclassified rules');
        }
        return $pf;
    }

    public static function verifyLoaded(
        MappingOperation $run, array $wanted, bool $cleanup = false, bool $save = true, ?array $tasks = null
    ): array {
        $pf = self::inspectAndContain($run, $cleanup, $save, $tasks);
        ksort($wanted);
        ksort($pf['live']);
        if ($wanted !== $pf['live']) {
            throw new RuntimeException('Unexpected live rules');
        }
        foreach ($pf['reports'] as $key => $report) {
            if (!isset($wanted[$key]) && $report['runtime']['rules']) {
                throw new RuntimeException('Residual rules');
            }
        }
        return $pf;
    }

    /** Store a positive finding before a later sample can lose it. */
    public static function captureIncident(MappingOperation $run, ?array $pf, bool $save = true, ?array $tasks = null, bool $allowKnown = false,
        bool $detectResidual = true, bool $observation = false, array $local = []): void
    {
        $before = $run->state;
        $changes = $batch = [];
        // Local ownership is independent of PF availability and of having any attempted endpoint.
        if ($observation && $local) {
            foreach ($run->state['records'] as $key => $row) {
                if (($tasks !== null && !isset($tasks[$key])) || !in_array($row['phase'], ['Active', 'Paused'], true)
                    || !in_array($row['entry']['targetAddress'], $local, true)) {
                    continue;
                }
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
                $row['withdraw'] = $row['endpointVersion'] !== null;
                $changes[$key] = MappingRecovery::restriction($row);
                $run->state['records'][$key] = $row;
            }
        }
        $orphanChange = $pf !== null && $tasks === null && self::rememberOrphans($run, $pf, $batch);
        foreach ($pf['reports'] ?? [] as $key => $report) {
            $row = $run->state['records'][$key];
            $rules = $report['runtime']['rules'];
            if ($tasks !== null && !isset($tasks[$key])) {
                continue;
            }
            // The shrink loop handles conflicts itself, including its own verification samples.
            if ($observation && $report['conflict'] === 'AdminConflict' && $row['phase'] === 'Active'
                && $row['result'] === 'Succeeded') {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'AdminConflict';
                $row['withdraw'] = true;
                $changes[$key] = MappingRecovery::restriction($row);
                $run->state['records'][$key] = $row;
            }
            if (!$rules || $report['runtime']['result'] === 'Unknown') {
                continue;
            }
            if (isset($pf['live'][$key]) || PfObservation::ordinaryMissing($report)) {
                if ($detectResidual && in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                    $row['withdraw'] = true;
                    $changes[$key] = MappingRecovery::restriction($row);
                    $run->state['records'][$key] = $row;
                }
                continue;
            }
            $reason = self::incident($run, $row, $rules, $batch) ?? 'VerifyFailed';
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = $reason;
            }
            $row['withdraw'] = true;
            $row['deviations'] = IncidentEvidence::deviations($row, $rules);
            $changes[$key] = MappingRecovery::restriction($row);
            $run->state['records'][$key] = $row;
        }
        if (!$changes && !$orphanChange) {
            return;
        }
        if ($before === $run->state) {
            if ($allowKnown) {
                return;
            }
            throw new RuntimeException('Persistent deviation');
        }
        if (!$save) {
            MappingRecovery::markStops($run, $changes);
            throw new RuntimeException('Unconfirmed incident during cleanup');
        }
        try {
            $run->persist(cleanupOnly: true);
        } catch (Throwable) {
            MappingRecovery::markStops($run, $changes);
        }
        throw new RuntimeException('Deviation during verification');
    }

    public static function rememberOrphans(MappingOperation $run, array $pf, ?array &$batch = null): bool
    {
        $before = $run->state['orphans'];
        $device = $batch !== null && !empty($pf['foreign']) ? OperationFacts::binding($run) : null;
        $observed = IncidentEvidence::foreign($pf, $run->state, $device, $batch !== null);
        foreach ($observed['findings'] as [$type, $evidence]) {
            self::recordEvidence($run, $type, $evidence, $batch);
        }
        $run->state['orphans'] = $observed['orphans'];
        return $batch || $before !== $run->state['orphans'];
    }

    /** Batch only newly confirmed evidence from this sample, independently per reason. */
    public static function incident(MappingOperation $run, array $row, array $rules, array &$batch): ?string
    {
        ['reason' => $reason, 'findings' => $findings] = IncidentEvidence::associated($row, $rules);
        foreach ($findings as [$type, $evidence]) {
            self::recordEvidence($run, $type, $evidence, $batch);
        }
        return $reason;
    }

    private static function recordEvidence(MappingOperation $run, string $type, array $evidence, array &$batch): void
    {
        $events = &$run->state['incidents'];
        $events += StateStore::markersForStopEvidence($run->lock)['incidents'] ?? [];
        foreach ($events as $event) {
            if ($event['reason'] === $type && in_array($evidence, $event['items'], true)) {
                return;
            }
        }
        $id = $batch[$type] ??= bin2hex(random_bytes(16));
        $events[$id]['reason'] = $type;
        $events[$id]['items'][] = $evidence;
    }
}
