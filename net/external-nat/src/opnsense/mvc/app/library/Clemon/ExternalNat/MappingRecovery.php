<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Persist stops or hand off restrictions under the same lock. Never authorize a load from markers. */
final class MappingRecovery
{
    /** Reconcile newly observed restores first. True means expansion is blocked. */
    public static function refreshProtection(MappingOperation $run): bool
    {
        $signal = RestoreAudit::latest();
        if ($signal && $signal !== $run->state['audit']) {
            self::recoverStop($run, true, $signal);
        }
        return !empty($run->state['policyUnreadable']) || $run->stopped() || $run->state['incidents']
            || $run->state['rollbackId'] || empty($run->store->hint->get()['ready']);
    }

    public static function handoff(MappingOperation $run, bool $force = false): void
    {
        try {
            self::recoverStop($run);
        } catch (Throwable $error) {
            // A durable stop outlives its signal. Invalid handoff data must not strand residual rules.
            if ($force || $run->store->disabling()
                || ($error instanceof InvalidRollbackMarker && ($run->state['emergencyDisabled'] || $run->state['retiring']))) {
                foreach ($run->state['records'] as &$row) {
                    $row['withdraw'] = true;
                }
                unset($row);
                MappingWithdrawal::withdraw($run, save: false);
            } elseif ($error instanceof InvalidRollbackMarker) {
                self::withdrawPending($run);
            }
            throw $error;
        }
        if ($force || $run->store->disabling()) {
            self::stopAll($run, 'emergencyDisabled');
        }
    }

    /** Lock contention must not turn an emergency disable into a volatile-only request.
     * Keep the signal and any pending stop markers until a normal operation can drain PF.
     */
    public static function deferDisable(StateStore $store, bool $force = false): void
    {
        try {
            $store->locked(static function ($lock) use ($store, $force) {
                if (!$force && !$store->disabling()) {
                    return [];
                }
                $run = new MappingOperation($store, $lock, []);
                $run->state = $store->mappings(true);
                if (!$run->state['emergencyDisabled']) {
                    self::restrictAll($run, 'emergencyDisabled');
                    $run->saveDeclaration(cleanupOnly: true);
                }
                return [];
            });
        } catch (Throwable) {
            syslog(LOG_CRIT, 'External NAT disable not confirmed. Isolate before reboot.');
            return;
        }
        syslog(LOG_CRIT, 'External NAT disable pending firewall withdrawal. Verify isolation.');
    }

    private static function restrictAll(MappingOperation $run, string $flag): void
    {
        $run->state[$flag] = true;
        self::restrictRecords($run->state['records']);
    }

    /** Shared with isolated restore preparation. No PF or persistence side effects. */
    public static function restrictRecords(array &$records): void
    {
        foreach ($records as &$row) {
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'RecoveryBlocked';
            }
            $row['withdraw'] = $row['endpointVersion'] !== null;
        }
        unset($row);
    }

    public static function stopAll(MappingOperation $run, string $flag): void
    {
        self::restrictAll($run, $flag);
        $plan = $run->state;
        try {
            $run->saveDeclaration(revoking: $flag === 'retiring', cleanupOnly: true);
        } catch (Throwable $error) {
            $run->saveFailed = true;
            syslog(LOG_CRIT, 'External NAT stop not confirmed. Isolate immediately.');
            if ($flag === 'emergencyDisabled') {
                $run->state = $plan;
                MappingWithdrawal::withdraw($run, save: false);
            }
            throw $error;
        }
        if ($flag === 'emergencyDisabled') {
            $run->store->consumeDisable();
        }
        try {
            MappingWithdrawal::withdraw($run);
        } catch (Throwable) {
            $run->blockBatch();
        }
    }

    /** Shrink only registered tasks. Leave the declaration and the handoff pending for a verified recovery. */
    private static function withdrawPending(MappingOperation $run): void
    {
        $tasks = array_filter($run->state['records'], static fn($row) => $row['withdraw']);
        if ($tasks) {
            MappingWithdrawal::withdraw($run, $tasks, false);
        }
    }

    public static function recoverStop(MappingOperation $run, bool $manual = false, ?string $signal = null, bool $retry = false): void
    {
        try {
            $pending = StateStore::markers($run->lock, $run->state['records']);
        } catch (InvalidRollbackMarker $error) {
            if ($retry) {
                self::withdrawPending($run);
            }
            throw $error;
        }
        if (isset($pending['incomplete'])) {
            throw new RuntimeException('Stop marker incomplete. Isolate gateway.');
        }
        $hadMarker = (bool)$pending;
        $before = $run->state;
        if (isset($pending['rollback'])) {
            $run->state = array_replace($run->state, $pending['rollback']);
            unset($pending['rollback']);
        }
        $signal ??= RestoreAudit::latest();
        if ($signal && $signal !== $run->state['audit']) {
            $run->state['audit'] = $signal;
            $run->state['rollbackId'] = bin2hex(random_bytes(16));
            syslog(LOG_CRIT, 'External NAT detected native configuration restore. Isolate and review gateway.');
        }
        if (!$hadMarker && $run->state === $before) {
            return;
        }
        $run->state['incidents'] += $pending['incidents'] ?? [];
        foreach ($pending['orphans'] ?? [] as $orphan) {
            if (!in_array($orphan, $run->state['orphans'], true)) {
                $run->state['orphans'][] = $orphan;
            }
        }
        unset($pending['incidents'], $pending['orphans']);
        foreach ($pending as $key => $change) {
            $row = $run->state['records'][$key] ?? null;
            if (!$row || !MappingRecord::matchesMarker($row, $change)) {
                throw new RuntimeException('Unresolved stop marker');
            }
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                if ($change['reason'] === 'RecoveryBlocked' && $row['result'] !== 'Succeeded') {
                    continue;
                }
                // An unconfirmed delete never substitutes for a committed intent.
                $row['phase'] = $change['phase'] === 'Paused' ? 'Paused' : 'Stopped';
                $row['reason'] = $change['reason'] ?? 'VerifyFailed';
            }
            $row['withdraw'] = $row['endpointVersion'] !== null;
            $row['deviations'] = $change['deviations'];
            $run->state['records'][$key] = $row;
        }
        if ($before !== $run->state) {
            try {
                $run->persist(cleanupOnly: true);
            } catch (Throwable $error) {
                if ($run->state['rollbackId']) {
                    self::markStops($run, []);
                }
                if (!$manual) {
                    MappingWithdrawal::withdraw($run, save: false);
                } elseif ($retry) {
                    self::withdrawPending($run);
                }
                throw $error;
            }
        }
        if (!ftruncate($run->lock, 0)) {
            throw new RuntimeException('Cannot clear stop marker');
        }
    }

    // Volatile handoff under the same operation lock. Never use it to authorize a load.
    public static function markStops(MappingOperation $run, array $changes): void
    {
        syslog(LOG_CRIT, 'External NAT stop unconfirmed. Isolate gateway before reboot.');
        try {
            $pending = $run->unshared + StateStore::markersForStopEvidence($run->lock);
            if ($run->state['rollbackId'] && StateStore::validRollbackMarker($pending)) {
                $pending['rollback'] = ['audit' => $run->state['audit'], 'rollbackId' => $run->state['rollbackId']];
            }
            if ($run->state['incidents']) {
                $pending['incidents'] = ($pending['incidents'] ?? []) + $run->state['incidents'];
            }
            if ($run->state['orphans']) {
                foreach ($run->state['orphans'] as $orphan) {
                    if (!in_array($orphan, $pending['orphans'] ?? [], true)) {
                        $pending['orphans'][] = $orphan;
                    }
                }
            }
            foreach ($changes as $key => $change) {
                if (!isset($pending[$key]) || $pending[$key]['phase'] === 'Paused') {
                    $pending[$key] = $change;
                }
                foreach ($change['deviations'] as $d) {
                    if (!in_array($d, $pending[$key]['deviations'], true)) {
                        $pending[$key]['deviations'][] = $d;
                    }
                }
            }
            if (isset($pending['incomplete'])) {
                $run->unshared = $pending;
                $run->saveFailed = $run->blocked = $run->halt = true;
                return;
            }
            $marker = json_encode($pending, JSON_THROW_ON_ERROR);
            // Retry a short write once on the same locked inode, with the full evidence.
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                if (rewind($run->lock) && fwrite($run->lock, $marker) === strlen($marker)
                    && ftruncate($run->lock, strlen($marker)) && fflush($run->lock)) {
                    return;
                }
            }
        } catch (Throwable) {
            // No reliable per-mapping handoff remains.
        }
        $run->saveFailed = $run->blocked = $run->halt = true;
        syslog(LOG_CRIT, 'Cannot share stop marker. Isolate gateway immediately.');
        $run->unshared = $pending ?? $run->unshared;
        // Preserve an explicit unresolved boundary even on a zero-byte write. This
        // cannot be cleared by enable or by a later inspection of an empty anchor.
        $stat = fstat($run->lock);
        if (!$stat || !ftruncate($run->lock, $stat['size'] + 1)) {
            $run->store->requestDisable();
        }
    }

    public static function restriction(array $row): array
    {
        return array_intersect_key($row, array_flip(['mappingVersion', 'endpointVersion', 'phase', 'reason', 'deviations']));
    }
}
