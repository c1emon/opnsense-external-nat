<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Open a new version or repair an existing success with the same authorization checks. */
final class MappingOpening
{
    /** One synchronous recheck. Never write the tentative success over a newer database. */
    public static function open(MappingOperation $run, string $key, array $row, array &$effects = []): bool
    {
        $run->state['records'][$key] = $row;
        $run->saveDeclaration();
        $row = $run->state['records'][$key];
        $effects = ['MappingSaved', 'OpeningStarted', 'RevisionAdvanced'];
        $expected = null;
        $executed = false;
        try {
            $pf = IncidentRecorder::inspectAndContain($run, unexecuted: $key);
            $wanted = $pf['live'] + [$key => $row];
            foreach ($pf['reports'] as $k => $report) {
                if ($report['runtime']['rules'] && !isset($pf['live'][$k])) {
                    throw new RuntimeException('Drift during open');
                }
            }
            self::assertOpen($run, $wanted, $pf, $key);
            StaticAnchor::load($wanted, $run->lock, $executed, $run->store->disabling(...), $run->filterLock);
            self::assertOpen($run, $wanted, IncidentRecorder::verifyLoaded($run, $wanted), $key);
            $run->state['records'][$key]['result'] = 'Succeeded';
            unset($run->state['records'][$key]['retry']);
            $run->state['records'][$key]['appliedAt'] = gmdate('c');
            $run->state['records'][$key]['confirming'] = true;
            $expected = $run->state;
            // saveDeclaration performs one independent confirmation on a lost commit reply.
            $run->saveDeclaration();
            $confirmed = array_replace($wanted, [$key => $run->state['records'][$key]]);
            if (!self::confirm($run, $key, $confirmed)) {
                return false;
            }
            $run->state['records'][$key]['confirming'] = false;
            try {
                $run->persist();
            } catch (Throwable) {
                $released = $run->state;
                $released['revision'] = (string)((int)$released['revision'] + 1);
                try {
                    $run->state = $run->store->mappings();
                } catch (Throwable) {
                    // The original success is certain. A later reader decides by the durable guard.
                    $run->state['revision'] = null;
                    $run->blocked = true;
                    $effects[] = 'CommitSaved';
                    return false;
                }
                if (!MappingRecord::confirms($run->state, $released)) {
                    throw new RuntimeException('Release unconfirmed');
                }
            }
            $confirmed[$key] = $run->state['records'][$key];
            return self::confirm($run, $key, $confirmed);
        } catch (Throwable $failure) {
            $run->halt = true;
            try {
                $attempt = $run->state;
                $run->state = $run->store->mappings();
                $current = $run->state['records'][$key] ?? null;
                if (!$current || $current['endpointVersion'] !== $row['endpointVersion']) {
                    throw new RuntimeException('Attempt changed');
                }
                if ($failure instanceof PfUnavailable && $failure->getCode() === PfUnavailable::VERIFIED_DETACHMENT
                    && MappingRecord::confirms($run->state, $attempt)) {
                    // Replace the success guard with a durable withdrawal duty. A crash
                    // can only resume shrinkage until a fresh child read proves absence.
                    $run->state['records'][$key]['confirming'] = false;
                    $run->state['records'][$key]['withdraw'] = true;
                    $run->persist();
                    $expected = null;
                } elseif ($current['result'] === 'Succeeded' && !in_array($current['phase'], ['Stopped', 'Deleting'], true)) {
                    $run->state['records'][$key]['phase'] = 'Stopped';
                    $run->state['records'][$key]['reason'] = 'RecoveryBlocked';
                    $run->state['records'][$key]['withdraw'] = true;
                    $run->persist();
                    $effects[] = 'RecoveryBlocked';
                }
                MappingWithdrawal::withdraw($run, unexecuted: $executed ? null : $key);
                $effects[] = 'WithdrawalVerified';
                // A verified dynamic exit removes the attempt instead of recording a retry.
                if (!isset($run->state['records'][$key])) {
                    return false;
                }
                if ($executed && $expected === null && !$run->outage && !MappingRecovery::refreshProtection($run)
                    && $run->state['records'][$key]['result'] === 'Failed') {
                    $run->halt = false;
                }
            } catch (Throwable $error) {
                if ($expected !== null) {
                    MappingRecovery::markStops($run, [
                        $key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + MappingRecovery::restriction($row),
                    ]);
                }
                // Under the same exclusive lock, remove our attempt even on a storage outage.
                if (isset($run->state['records'][$key])) {
                    $run->state['records'][$key]['withdraw'] = true;
                }
                MappingWithdrawal::withdraw($run, save: false);
                $effects[] = 'WithdrawalVerified';
                throw $error;
            }
            return false;
        }
    }

    private static function confirm(MappingOperation $run, string $key, array $records): bool
    {
        $dynamic = isset($records[$key]['parent']);
        // A cleanup read can still verify the entire child inventory while both
        // parents are absent. It can authorize withdrawal only, never success.
        $pf = IncidentRecorder::verifyLoaded($run, $records, cleanup: $dynamic);
        if (self::assertOpen($run, $records, $pf, $key, confirmDynamic: $dynamic)) {
            return true;
        }
        // The exit was journaled under this lock. Release the confirmation guard
        // only with withdrawal still mandatory, then shrink before any more opens.
        $run->halt = true;
        if ($run->state['records'][$key]['confirming']) {
            $run->state['records'][$key]['confirming'] = false;
            $run->persist();
        }
        MappingWithdrawal::withdraw($run);
        return false;
    }

    /** False denotes only confirmed address exits after a successful save and exact PF readback. */
    private static function assertOpen(
        MappingOperation $run, array $records, array $pf, ?string $opening = null, bool $confirmDynamic = false
    ): bool
    {
        $detached = $confirmDynamic && !empty($pf['detached']) && !$pf['hooks'];
        if (($run->outage && !$detached) || MappingRecovery::refreshProtection($run) || StateStore::markers($run->lock)) {
            throw new RuntimeException('Recovery blocked');
        }
        $facts = OperationFacts::opening($run, $pf);
        $sharing = DeviceCapabilities::sharing($run->state);
        // An independent repair retains its successful version. Only new attempts require fresh qualification.
        if ($opening !== null && !$sharing->supports($records[$opening]['entry'])) {
            throw new RuntimeException('Unqualified opening');
        }
        $blocked = $sharing->blocked($run->state['records']);
        $exiting = false;
        if ($confirmDynamic) {
            foreach ($records as $id => $row) {
                $entry = $row['entry'];
                if (isset($row['parent'], $facts['dynamic'][$entry['family']]) && !isset($blocked[$id])
                    && ($run->state['records'][$id] ?? null) === array_replace($row, ['withdraw' => true, 'exiting' => true])
                    && ($pf['reports'][$id]['conflict'] ?? null) === 'Clear'
                    && !in_array($entry['targetAddress'], $facts['local'], true)
                    && DeviceCapabilities::dynamic($run->state, $entry)) {
                    unset($records[$id]);
                    $exiting = true;
                }
            }
        }
        if (!StaticAllocation::reloadable($run->state, $records, $facts, $blocked)) {
            throw new RuntimeException('Cannot confirm authorization');
        }
        if ($detached) {
            if ($run->blocked || $exiting || array_filter($pf['reports'], static fn($report) => $report['conflict'] !== 'Clear')) {
                throw new RuntimeException('Cannot isolate hook loss');
            }
            throw new PfUnavailable('Both hooks absent after load', PfUnavailable::VERIFIED_DETACHMENT);
        }
        return !$exiting;
    }

    public static function repair(MappingOperation $run): void
    {
        $blocked = DeviceCapabilities::sharing($run->state)->blocked($run->state['records']);
        // Only keys survive withdrawal. Recheck each candidate against the current anchor.
        foreach (array_keys(array_intersect_key($run->state['records'], $run->missing)) as $key) {
            // Withdrawal during a previous repair can also retire another address.
            $row = $run->state['records'][$key] ?? null;
            if (!$row || isset($blocked[$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded' || $row['withdraw']
                || $row['confirming'] || (!isset($run->early[$key]) && !RetryDelay::due($row)) || MappingRecovery::refreshProtection($run)) {
                continue;
            }
            if ($run->deferExpansion()) {
                return;
            }
            $pf = IncidentRecorder::inspectAndContain($run);
            $report = $pf['reports'][$key];
            if (!PfObservation::ordinaryMissing($report) || $report['conflict'] !== 'Clear') {
                continue;
            }
            if ($run->deferExpansion()) {
                return;
            }
            foreach ($pf['reports'] as $other => $evidence) {
                if ($other !== $key && $evidence['runtime']['rules'] && !isset($pf['live'][$other])) {
                    throw new RuntimeException('Concurrent drift during repair');
                }
            }
            $wanted = $pf['live'] + [$key => $row];
            self::assertOpen($run, $wanted, $pf);
            if ($run->deferExpansion()) {
                return;
            }
            $run->beginExpansion($key);
            $run->store->hint->sample($run->state['revision'], 'runtime', null);
            $executed = false;
            try {
                StaticAnchor::load($wanted, $run->lock, $executed, $run->store->disabling(...), $run->filterLock);
                self::assertOpen($run, $wanted, IncidentRecorder::verifyLoaded($run, $wanted));
            } catch (Throwable $error) {
                if (!$executed) {
                    throw $error;
                }
                // Do not keep a newly restored pair whose post-load authorization was not verified.
                $run->state['records'][$key]['withdraw'] = true;
                try {
                    $run->persist();
                } catch (Throwable $storage) {
                    MappingRecovery::markStops($run, [
                        $key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + MappingRecovery::restriction($row),
                    ]);
                    MappingWithdrawal::withdraw($run, save: false);
                    throw $storage;
                }
                MappingWithdrawal::withdraw($run);
                $current = $run->state['records'][$key] ?? null;
                if (!$current) {
                    return;
                }
                $pf = IncidentRecorder::inspectAndContain($run);
                if ($current['phase'] !== 'Active' || $current['withdraw'] || MappingRecovery::refreshProtection($run) || $run->outage) {
                    return;
                }
                if (PfObservation::ordinaryMissing($pf['reports'][$key]) && $pf['reports'][$key]['conflict'] === 'Clear') {
                    self::assertOpen($run, $pf['live'] + [$key => $current], $pf);
                    continue;
                }
                throw $error;
            }
            if (isset($row['retry'])) {
                unset($run->state['records'][$key]['retry']);
                $run->saveDeclaration();
            }
        }
    }
}
