<?php

namespace Clemon\ExternalNat;

use Throwable;

/** Keep console reads separate from observations allowed to enforce findings. */
final class RuntimeObservation
{
    public static function observe(MappingOperation $run): array
    {
        $facts = $local = null;
        try {
            $facts = MappingWithdrawal::withdraw($run);
            $local = $facts['local'] ?? null;
            if (!$run->state['records']) {
                $facts = OperationFacts::interfaceFacts($run);
                $local = OperationFacts::localAddresses($run);
            }
        } catch (Throwable) {
            $run->blocked = true;
            $run->state = $run->store->mappings(true);
        }
        return self::report($run, $facts, $local, 'observe')['view'];
    }

    public static function snapshot(MappingOperation $run): array
    {
        return self::read($run, 'snapshot')['view'];
    }

    public static function verify(MappingOperation $run, bool &$incident): ?string
    {
        return self::read($run, 'manual', $incident)['sampleId'];
    }

    /** Inspection already ran recovery. Never send its internal evidence gate on the wire. */
    public static function inspect(MappingOperation $run, ?array $poll): array
    {
        // Recovery has already sampled PF and invalidated stale hints. Only the
        // final report below can issue a new token during this inspection.
        $previous = $poll === null ? null : $run->store->hint->token($run->state['revision']);
        $report = self::read($run, 'inspection');
        $view = $report['view'];
        $steady = $previous !== null && $previous === $view['changeToken'] && !$report['allocationPending']
            && OperationFacts::bindingSample($poll) === OperationFacts::bindingSample($report['facts'])
            && self::settled($view);
        return ['complete' => $report['complete'], 'independent' => $report['independent'],
            'risks' => $view['risks'], 'steady' => $steady];
    }

    private static function settled(array $view): bool
    {
        $protection = $view['protection'];
        if (!$protection['complete'] || $protection['emergencyDisabled'] || $protection['retiring'] || $protection['incidents']) {
            return false;
        }
        foreach ($view['mappings'] as $mapping) {
            if ($mapping['phase'] !== 'Active' || $mapping['reasons'] || $mapping['deviations']
                || !empty($mapping['waiting']) || !$mapping['endpoints']) {
                return false;
            }
            foreach ($mapping['endpoints'] as $endpoint) {
                if ($endpoint['commit']['result'] !== 'Succeeded' || $endpoint['runtime']['result'] !== 'Match') {
                    return false;
                }
            }
        }
        return true;
    }

    private static function read(MappingOperation $run, string $source, bool &$incident = false): array
    {
        $facts = $local = null;
        try {
            $local = OperationFacts::localAddresses($run);
        } catch (Throwable) {
            // Independent of ingress evidence.
        }
        try {
            $facts = OperationFacts::interfaceFacts($run);
        } catch (Throwable) {
            // A known local target remains actionable even without ingress data.
        }
        return self::report($run, $facts, $local, $source, $incident);
    }

    private static function report(MappingOperation $run, ?array $facts, ?array $local, string $source,
        bool &$incident = false): array
    {
        $pf = null;
        try {
            $pf = OperationFacts::samplePf($run);
        } catch (Throwable) {
            $run->blocked = true;
            $run->state = $run->store->mappings(true);
        }
        try {
            if ($source === 'manual') {
                try {
                    IncidentRecorder::captureIncident($run, $pf, !StateStore::markers($run->lock),
                        observation: true, local: $local ?? []);
                } catch (Throwable $error) {
                    $incident = true;
                    if ($run->saveFailed) {
                        $run->containDrift(false, null);
                    }
                    throw $error;
                }
            } elseif ($pf !== null && $source !== 'snapshot') {
                try {
                    IncidentRecorder::captureIncident($run, $pf, observation: true);
                } catch (Throwable) {
                    MappingWithdrawal::withdraw($run, save: !StateStore::markers($run->lock));
                    $run->state = $run->store->mappings(true);
                    $pf = OperationFacts::samplePf($run);
                    // Do not loop on a changing anchor. Hand new findings to the next worker.
                    try {
                        IncidentRecorder::captureIncident($run, $pf, !StateStore::markers($run->lock), allowKnown: true, observation: true);
                    } catch (Throwable $error) {
                        if ($run->saveFailed) {
                            // No worker can reconstruct an incomplete handoff. Shrink while the plan is still known.
                            MappingWithdrawal::withdraw($run, save: false);
                        } else {
                            $run->store->promptInspection();
                        }
                        throw $error;
                    }
                }
            }
        } catch (Throwable) {
            $run->blocked = true;
            $run->state = $run->store->mappings(true);
        }
        if ($facts && OperationFacts::binding($run, $facts['device']) !== $facts['device']) {
            $facts = null;
        }
        if ($pf) {
            IncidentRecorder::rememberOrphans($run, $pf);
        }
        $pending = $run->unshared + StateStore::markers($run->lock);
        $sharing = DeviceCapabilities::sharing($run->state);
        $projection = MappingView::project($run->state, $pf, $facts, $local, $pending, $run->store->disabling(), time(), $sharing);
        $run->blocked = $run->blocked || $projection['blocked'];
        $runtimeKnown = $projection['runtimeKnown'];
        $mappings = $projection['mappings'];
        $complete = !$run->blocked && ($pf['complete'] ?? false);
        $view = [
            'changeToken' => null, 'mappings' => $mappings, 'risks' => $run->risks(),
            'protection' => $run->protection(),
            'coverage' => ['declarations' => true, 'runtime' => $complete && $runtimeKnown,
                'risks' => $complete, 'reasons' => $complete && $runtimeKnown ? [] : ['EvidenceIncomplete']],
        ];
        // A lost sharing qualification invalidates the gateway hint. Independent
        // owners can still be checked and re-evaluated against fresh evidence.
        $known = $complete && !$pending && $facts && $local && empty($run->state['policyUnreadable']);
        $verified = $known && $runtimeKnown;
        $view['changeToken'] = $run->store->hint->sample($run->state['revision'], 'runtime',
            $verified && !$projection['sharingBlocked'] ? MappingView::sample($view, $facts, $local, $pf) : null);
        $sampleId = null;
        if ($view['changeToken'] !== null && !empty($pf['hooks'])) {
            $sampleId = ManagementEvidence::publish($run->store, $run->state['revision'], $source, $view);
        }
        return ['view' => $view, 'facts' => $facts, 'allocationPending' => $projection['allocationPending'],
            'sampleId' => $sampleId, 'complete' => $verified, 'independent' => $known && $projection['independent']
            && $view['protection']['complete'] && !$projection['sharingBlocked'] && !empty($pf['hooks'])];
    }
}
