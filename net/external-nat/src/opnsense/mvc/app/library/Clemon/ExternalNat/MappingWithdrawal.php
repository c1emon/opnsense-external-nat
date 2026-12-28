<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Shrink only. Persistence failure must not keep a known unsafe rule live. */
final class MappingWithdrawal
{
    /** Only retain proven live pairs. Never require WAN readiness for a withdrawal. */
    public static function withdraw(MappingOperation $run, ?array $tasks = null, bool $save = true, ?string $unexecuted = null): ?array
    {
        $pf = OperationFacts::samplePf($run, true);
        $firstDevice = $device = $tasks === null ? OperationFacts::binding($run) : null;
        $facts = $observed = null;
        if ($device !== null && $run->state['records']) {
            try {
                $facts = OperationFacts::interfaceFacts($run, withdrawing: true, observed: $observed);
                $device = $facts['device'];
            } catch (Throwable) {
                // A confirmed rebind remains actionable even if address evidence is unavailable.
            }
        }
        try {
            $local = $run->state['records'] ? OperationFacts::localAddresses($run) : [];
        } catch (Throwable) {
            // A read failure bars expansion but cannot establish a new violation.
            $local = [];
        }
        $before = $run->state;
        if ($tasks === null) {
            // A later read can fail or miss an observed loss. Consume the poll
            // once for restrictions only. Never use it to authorize an opening.
            if ($run->sample !== null) {
                DynamicFollow::restrict($run->state, $run->sample, $local, $run->sample['device'], true);
                $run->sample = null;
            }
            if ($device !== $firstDevice) {
                DynamicFollow::restrict($run->state, null, $local, $firstDevice, false);
            }
            // A failed continuity write can still leave a confirmed loss.
            DynamicFollow::restrict($run->state, $observed, $local, $device, false);
        }
        $plan = self::selectRetained($run, $pf, $tasks, $device, $facts, $local);
        if ($tasks === null) {
            self::refreshWaiting($run, $pf, $facts, $local);
        }
        $pf = self::shrink($run, $before, $pf, $plan, $tasks, $save);
        if (!$save) {
            return null;
        }
        self::settle($run, $pf, $tasks, $unexecuted);
        return $facts && $local ? $facts + ['local' => $local] : null;
    }

    private static function selectRetained(
        MappingOperation $run, array $pf, ?array $tasks, ?string $device, ?array $facts, array $local
    ): array {
        $batch = $keep = [];
        if ($tasks === null) {
            IncidentRecorder::rememberOrphans($run, $pf, $batch);
        }
        // A matching name cannot establish an exclusive reservation before activation.
        $removeForeign = $tasks === null && $run->state['registerAnchors']
            && !empty($pf['hooks']) && !empty($pf['removable']);
        $load = $removeForeign;
        foreach ($pf['reports'] as $key => $report) {
            $row = $run->state['records'][$key];
            $rules = $report['runtime']['rules'];
            if ($rules && $row['phase'] === 'Stopped') {
                $run->residual[$key] = true;
            }
            $localTarget = in_array($row['entry']['targetAddress'], $local, true);
            if ($tasks !== null && !isset($tasks[$key])) {
                if ($rules) {
                    if ($localTarget || !isset($pf['live'][$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded'
                        || $report['conflict'] === 'AdminConflict'
                        || (empty($run->state['policyUnreadable']) && StaticPolicy::denial((object)$row['entry'], $run->state))) {
                        throw new RuntimeException('Unsafe unrelated rule');
                    }
                    $keep[$key] = $row;
                }
                continue;
            }
            $row = self::applyRestrictions($row, $run->state['incidents']);
            $running = $row['phase'] === 'Active' && $row['result'] === 'Succeeded';
            $partial = $running && PfObservation::ordinaryMissing($report) && $rules;
            if (($rules && !$partial && !isset($pf['live'][$key])) || (($rules || $running) && $report['conflict'] === 'AdminConflict')) {
                $incident = IncidentRecorder::incident($run, $row, $rules, $batch);
                if (!in_array($row['phase'], ['Deleting', 'Stopped'], true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = $incident ?? ($report['conflict'] === 'AdminConflict' ? 'AdminConflict' : 'VerifyFailed');
                }
                $row['withdraw'] = true;
                $row['deviations'] = IncidentEvidence::deviations($row, $rules);
            } elseif ($localTarget && in_array($row['phase'], ['Active', 'Paused'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
                $row['withdraw'] = true;
            } elseif (!isset($row['parent']) && $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && (($device !== null && $device !== $row['device'])
                    || OperationFacts::entryAvailable($facts, $row['entry']) === false)) {
                $row['phase'] = 'Paused';
                $row['reason'] = $device !== $row['device'] ? 'BindingChanged'
                    : ($facts['link'] === 'Down' ? 'LinkDown' : 'NoAddress');
                $row['withdraw'] = true;
            }
            if ($row['phase'] === 'Active' && !$row['withdraw'] && $row['result'] === 'Succeeded') {
                if (isset($pf['live'][$key])) {
                    $keep[$key] = $row;
                } elseif (PfObservation::ordinaryMissing($report)) {
                    if ($report['conflict'] === 'Clear' && (RetryDelay::due($row) || isset($run->early[$key]))) {
                        $run->missing[$key] = true;
                    }
                    // Shrink away a lone exact translation. Never complete a pair during deletion.
                    $load = $load || $partial;
                }
            } elseif ($rules) {
                $load = true;
                $row['withdraw'] = true;
            }
            $run->state['records'][$key] = $row;
        }
        DynamicRows::sync($run->state['records']);
        foreach ($keep as $key => $_) {
            if ($run->state['records'][$key]['withdraw']) {
                unset($keep[$key]);
                $load = true;
            }
        }
        return compact('keep', 'load', 'removeForeign');
    }

    private static function applyRestrictions(array $row, array $incidents): array
    {
        foreach ($incidents as $event) {
            foreach ($event['items'] as $item) {
                if ($item['mappingId'] === $row['entry']['mappingId']
                    && $item['mappingVersion'] === $row['mappingVersion']
                    && $item['endpointVersion'] === $row['endpointVersion']
                    && !in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = $event['reason'];
                    $row['withdraw'] = true;
                }
            }
        }
        if ($row['confirming']) {
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'RecoveryBlocked';
            }
            $row['confirming'] = false;
            $row['withdraw'] = true;
        }
        return $row;
    }

    // Unattempted declarations have no PF report. Refresh them even at zero capacity.
    private static function refreshWaiting(MappingOperation $run, array $pf, ?array $facts, array $local): void
    {
        $full = StaticAllocation::usage($run->state['records'])['endpoints'] >= $run->state['maxEndpoints'];
        $current = $facts && $local ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
        foreach ($run->state['records'] as $key => $row) {
            if (!StaticAllocation::waiting($row)) {
                continue;
            }
            if (in_array($row['entry']['targetAddress'], $local, true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
            } elseif ($current && empty($run->state['policyUnreadable'])) {
                $reason = StaticAllocation::eligibility($run->state, $row['entry'], $current);
                // A recovered candidate still needs the shared reload check. Leave its last
                // journal entry intact until a new attempt or a confirmed restriction.
                if ($reason === null && (!$full || $row['reason'] === 'EntryConflict')) {
                    continue;
                }
                if (in_array($reason, ['NoAddress', 'LinkDown'], true)) {
                    $row['phase'] = 'Paused';
                } elseif ($row['endpointVersion'] === null) {
                    $row['phase'] = 'Active';
                }
                $row['reason'] = $reason ?? 'CapacityExceeded';
            }
            $run->state['records'][$key] = $row;
        }
    }

    private static function shrink(
        MappingOperation $run, array $before, array $pf, array $plan, ?array $tasks, bool $save
    ): array {
        ['keep' => $keep, 'load' => $load, 'removeForeign' => $removeForeign] = $plan;
        // Each further pass removes at least one retained pair. Never expand the set.
        $failure = null;
        while (true) {
            if ($before !== $run->state) {
                if ($save && !$failure) {
                    try {
                        $run->persist(cleanupOnly: true);
                    } catch (Throwable $error) {
                        $failure = $error;
                    }
                }
                if (!$save || $failure) {
                    $changes = [];
                    foreach ($run->state['records'] as $key => $row) {
                        if ($row === $before['records'][$key]) {
                            continue;
                        }
                        if (isset($row['exiting']) || (DynamicRows::parent($row) && isset($row['reset']))) {
                            // A lost exit must not be repaired as an ordinary missing rule.
                            $changes[$key] = ['phase' => 'Stopped', 'reason' => 'VerifyFailed']
                                + MappingRecovery::restriction($row);
                        } elseif (in_array($row['phase'], ['Paused', 'Stopped', 'Deleting'], true)) {
                            $changes[$key] = MappingRecovery::restriction($row);
                        }
                    }
                    if ($changes || $before['incidents'] !== $run->state['incidents']
                        || $before['orphans'] !== $run->state['orphans']) {
                        MappingRecovery::markStops($run, $changes);
                    }
                }
            }
            if (!$pf['complete'] && !$removeForeign) {
                throw new RuntimeException('Cannot safely replace unclassified rules');
            }
            if (!$load) {
                break;
            }
            StaticAnchor::load($keep, $run->lock, filterLock: $run->filterLock);
            $pf = IncidentRecorder::verifyLoaded($run, $keep, cleanup: true, save: $save && !$failure, tasks: $tasks);
            $before = $run->state;
            $load = false;
            foreach ($keep as $key => $row) {
                if ($pf['reports'][$key]['conflict'] !== 'AdminConflict') {
                    continue;
                }
                if ($tasks !== null) {
                    throw new RuntimeException('Conflict outside manual withdrawal');
                }
                unset($keep[$key]);
                $run->state['records'][$key]['phase'] = 'Stopped';
                $run->state['records'][$key]['reason'] = 'AdminConflict';
                $run->state['records'][$key]['withdraw'] = true;
                $load = true;
            }
            if ($load) {
                DynamicRows::sync($run->state['records']);
                foreach ($keep as $id => $_) {
                    if ($run->state['records'][$id]['withdraw']) {
                        unset($keep[$id]);
                    }
                }
            }
        }
        if ($failure) {
            throw $failure;
        }
        return $pf;
    }

    private static function settle(MappingOperation $run, array $pf, ?array $tasks, ?string $unexecuted): void
    {
        $before = $run->state;
        if ($tasks === null) {
            $run->state['orphans'] = [];
        }
        foreach ($run->state['incidents'] as &$event) {
            foreach ($event['items'] as &$evidence) {
                $key = '@' . $evidence['mappingId'];
                if (isset($run->state['records'][$key]) && DynamicRows::parent($run->state['records'][$key])) {
                    $key .= '/' . $evidence['expected']['address'];
                }
                if (($tasks === null || isset($tasks[$key])) && empty($pf['reports'][$key]['runtime']['rules'])) {
                    $evidence['verified'] = true;
                }
            }
        }
        unset($event, $evidence);
        foreach ($run->state['records'] as $key => $row) {
            if ($tasks !== null && !isset($tasks[$key])) {
                continue;
            }
            if (isset($row['exiting'])) {
                if (!empty($pf['reports'][$key]['runtime']['rules'])) {
                    throw new RuntimeException('Dynamic withdrawal unconfirmed');
                }
                if ($row['phase'] !== 'Stopped') {
                    unset($run->state['records'][$key]);
                    continue;
                }
                unset($row['exiting']);
            }
            if (isset($row['retry']) && $row['retry']['due'] > time() + RetryDelay::seconds($row['retry']['failures'])) {
                // Clock moved backwards. Wait the current tier from this observation.
                $row['retry']['due'] = time() + RetryDelay::seconds($row['retry']['failures']);
            }
            if ($row['result'] === 'Pending') {
                $row['result'] = 'Failed';
                $row['reason'] ??= 'VerifyFailed';
                if ($row['phase'] === 'Active' && $unexecuted !== $key) {
                    RetryDelay::failed($row);
                }
            }
            // Repair failure or verified hook loss after a committed Dynamic opening.
            // Settle the duty and its retry tier in the same transaction, also after restart.
            if ($row['withdraw'] && $row['phase'] === 'Active' && $row['result'] === 'Succeeded') {
                RetryDelay::failed($row);
            }
            $row['withdraw'] = false;
            foreach ($row['deviations'] as $i => $deviation) {
                $row['deviations'][$i]['withdrawal'] = 'Verified';
            }
            $run->state['records'][$key] = $row;
        }
        if ($before !== $run->state) {
            $run->persist(cleanupOnly: true);
        }
    }
}
