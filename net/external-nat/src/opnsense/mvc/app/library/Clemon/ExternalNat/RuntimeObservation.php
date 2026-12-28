<?php

namespace Clemon\ExternalNat;

use Throwable;

/** Keep console reads separate from the two paths allowed to enforce findings. */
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
        return self::report($run, $facts, $local, enforce: true)['view'];
    }

    public static function snapshot(MappingOperation $run): array
    {
        return self::read($run, inspection: false)['view'];
    }

    /** Inspection already ran recovery. Never send its internal evidence gate on the wire. */
    public static function inspect(MappingOperation $run): array
    {
        $report = self::read($run, inspection: true);
        return ['complete' => $report['complete'], 'independent' => $report['independent'], 'risks' => $report['view']['risks']];
    }

    private static function read(MappingOperation $run, bool $inspection): array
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
        return self::report($run, $facts, $local, enforce: $inspection);
    }

    private static function report(MappingOperation $run, ?array $facts, ?array $local, bool $enforce): array
    {
        $pf = null;
        try {
            $pf = OperationFacts::samplePf($run);
            if ($enforce) {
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
        return ['view' => $view, 'complete' => $verified, 'independent' => $known && $projection['independent']
            && $view['protection']['complete'] && !$projection['sharingBlocked'] && !empty($pf['hooks'])];
    }
}
