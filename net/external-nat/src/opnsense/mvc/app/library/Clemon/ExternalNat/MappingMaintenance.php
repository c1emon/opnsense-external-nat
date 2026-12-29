<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** Administrative reductions, event resolution and explicit cleanup under the operation lock. */
final class MappingMaintenance
{
    public static function perform(MappingOperation $run, string $action, object $body, bool $force): array
    {
        try {
            $run->state = $run->store->operationState();
        } catch (Throwable $error) {
            if ($action === 'disable' || $run->store->disabling()) {
                syslog(LOG_CRIT, 'External NAT disable cannot confirm storage. Isolate before reboot.');
            }
            throw $error;
        }
        $pending = $run->store->disabling();
        MappingRecovery::handoff($run, $force);
        if ($action !== 'disable' && ($pending || $body->expectedRevision !== $run->state['revision'])) {
            throw new \DomainException('RevisionConflict');
        }
        if ($action === 'cleanup') {
            self::cleanup($run, $body);
        } elseif ($action === 'retire') {
            if (!$run->state['retiring']) {
                self::checkRetirement($run);
            }
            MappingRecovery::stopAll($run, 'retiring');
        } elseif ($action === 'enable') {
            try {
                self::enable($run);
            } finally {
                if ($run->store->disabling()) {
                    MappingRecovery::handoff($run);
                    throw new \DomainException('RevisionConflict');
                }
            }
        }
        if ($run->store->disabling()) {
            MappingRecovery::handoff($run);
            if ($action === 'enable') {
                throw new \DomainException('RevisionConflict');
            }
        }
        return ['revision' => $run->state['revision'],
            'accepted' => $run->state['revision'] === null ? null : match ($action) {
                'disable' => $run->state['emergencyDisabled'],
                'enable' => !$run->state['emergencyDisabled'],
                'retire' => $run->state['retiring'],
                'cleanup' => true,
            }, 'protection' => $run->protection(), 'risks' => $run->risks()];
    }

    /** Resume closes permanently on retirement. Capture and contain drift before committing that flag. */
    private static function checkRetirement(MappingOperation $run): void
    {
        if ($run->state['incidents'] || $run->state['rollbackId']) {
            throw new \DomainException('PendingOperation');
        }
        if (!$run->state['registerAnchors']) {
            return;
        }
        try {
            // A registered but never mounted child rejects scoped reads on FreeBSD.
            if ($run->state['records'] || $run->state['orphans'] || !RuntimeReader::mountAbsent()) {
                IncidentRecorder::inspectAndContain($run, cleanup: true);
            }
        } catch (Throwable) {
            $run->store->promptInspection();
            throw new \DomainException('PendingOperation');
        } finally {
            if ($run->store->disabling()) {
                MappingRecovery::handoff($run);
                throw new \DomainException('RevisionConflict');
            }
        }
    }

    private static function cleanup(MappingOperation $run, object $body): void
    {
        $key = '@' . $body->mapping->mappingId;
        $row = $run->state['records'][$key] ?? null;
        if (!$run->state['emergencyDisabled'] || !$row || $row['mappingVersion'] !== $body->mappingVersion
            || !in_array($row['phase'], ['Stopped', 'Deleting'], true)
            || !MappingIdentity::sameNetwork($row['entry'], (array)$body->mapping)) {
            throw new \DomainException('IdentityConflict');
        }
        $row['phase'] = 'Deleting';
        $row['withdraw'] = !DynamicRows::parent($row);
        $run->state['records'][$key] = $row;
        $run->saveDeclaration(cleanupOnly: true);
        try {
            $pf = OperationFacts::samplePf($run, true);
            // Preserve the first finding even if a global reload races the next sample.
            try {
                IncidentRecorder::captureIncident($run, $pf);
            } catch (Throwable $error) {
                $run->store->promptInspection();
                if (StateStore::markers($run->lock) || $run->state !== $run->store->mappings(true)) {
                    throw $error;
                }
            }
            if (!$pf['complete']) {
                throw new RuntimeException('Unclassified rules');
            }
            // A provably absent target needs no rewrite of a peer still awaiting withdrawal.
            $tasks = [$key => $row] + DynamicRows::children($run->state['records'], $key);
            foreach ($tasks as $id => $_) {
                if (!empty($pf['reports'][$id]['runtime']['rules'])) {
                    MappingWithdrawal::withdraw($run, $tasks);
                    break;
                }
            }
            DynamicRows::remove($run->state['records'], $key);
            $run->saveDeclaration(cleanupOnly: true);
        } catch (Throwable) {
            $run->blockBatch();
            $run->store->promptInspection();
        }
    }

    private static function enable(MappingOperation $run): void
    {
        if (!$run->state['emergencyDisabled'] || $run->risks()
            || array_filter($run->state['records'], static fn($row) =>
                !in_array($row['phase'], ['Stopped', 'Deleting'], true))) {
            throw new \DomainException('PendingOperation');
        }
        if (!$run->state['registerAnchors']) {
            // Before registration FreeBSD rejects reads scoped to the absent child.
            // Never accept a mounted anchor here, even when it appears empty.
            if ($run->state['records'] || $run->state['incidents'] || $run->state['rollbackId']
                || $run->state['retiring']) {
                throw new \DomainException('PendingOperation');
            }
            try {
                $clear = RuntimeReader::mountAbsent();
            } catch (Throwable) {
                $clear = false;
            }
        } else {
            $pf = OperationFacts::samplePf($run, true);
            try {
                IncidentRecorder::captureIncident($run, $pf);
            } catch (Throwable) {
                $run->store->promptInspection();
                throw new \DomainException('PendingOperation');
            }
            $clear = $pf['complete'] && !array_filter($pf['reports'], static fn($r) => $r['runtime']['rules']);
        }
        if (!$clear || $run->store->disabling()) {
            throw new \DomainException('PendingOperation');
        }
        $run->state['emergencyDisabled'] = false;
        $run->saveDeclaration();
    }

    public static function resume(MappingOperation $run, string $eventId): array
    {
        $outcome = 'Rejected';
        $event = $run->state['incidents'][$eventId] ?? null;
        if ($event && !$run->state['retiring'] && !$run->state['rollbackId']
            && empty($run->state['policyUnreadable']) && !StateStore::markers($run->lock)) {
            try {
                $pf = OperationFacts::samplePf($run);
                try {
                    IncidentRecorder::captureIncident($run, $pf, allowKnown: true);
                } catch (Throwable $error) {
                    MappingWithdrawal::withdraw($run, save: !StateStore::markers($run->lock));
                    throw $error;
                }
                if (IncidentResolution::resolved($run->state, $event, $pf) && !$run->store->disabling()) {
                    unset($run->state['incidents'][$eventId]);
                    $outcome = 'Unknown';
                    $run->state = $run->store->saveMappings($run->state, $eventId);
                    $outcome = 'Resolved';
                }
            } catch (Throwable) {
                $run->state = $run->store->mappings(true);
            }
        }
        $protection = $run->protection();
        if ($outcome === 'Resolved' && !$protection['complete']) {
            $outcome = 'Unknown';
        }
        return compact('eventId', 'outcome', 'protection');
    }

    public static function acknowledgeRollback(MappingOperation $run, string $revision, string $event, bool &$incident): array
    {
        $run->state = $run->store->mappings();
        MappingRecovery::recoverStop($run, true);
        if ($revision !== $run->state['revision'] || $event !== $run->state['rollbackId']
            || StateStore::markers($run->lock) || $run->risks()) {
            throw new \DomainException('Stale or unresolved rollback');
        }
        $facts = OperationFacts::interfaceFacts($run);
        $local = OperationFacts::localAddresses($run);
        if (OperationFacts::binding($run, $facts['device']) !== $facts['device'] || !$local) {
            throw new \DomainException('Incomplete device evidence');
        }
        if (!$run->state['registerAnchors']) {
            // Scoped reads cannot prove the absence of an unregistered mount.
            if ($run->state['records'] || !RuntimeReader::mountAbsent()) {
                throw new \DomainException('Incomplete rules');
            }
            $pf = ['reports' => [], 'complete' => true, 'nat' => []];
        } else {
            $pf = OperationFacts::samplePf($run);
        }
        try {
            IncidentRecorder::captureIncident($run, $pf, detectResidual: false);
        } catch (Throwable $error) {
            $incident = true;
            throw $error;
        }
        if (!$pf['complete']) {
            throw new \DomainException('Incomplete rules');
        }
        if ($revision !== $run->state['revision'] || $run->risks()) {
            throw new \DomainException('Stale or unresolved rollback');
        }
        $sharing = DeviceCapabilities::sharing($run->state);
        $blocked = $sharing->blocked($run->state['records']);
        $facts += ['local' => $local, 'nat' => $pf['nat']];
        foreach ($pf['reports'] as $key => $report) {
            $row = $run->state['records'][$key];
            if ($report['conflict'] === 'Unknown' || ($report['runtime']['rules']
                && (isset($blocked[$key]) || !isset($pf['live'][$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded'
                    || $row['device'] !== $facts['device'] || $report['conflict'] !== 'Clear'
                    || !OperationFacts::entryAvailable($facts, $row['entry'])
                    || (isset($row['parent']) && !DynamicFollow::reloadable($run->state, $row, $facts, $sharing))
                    || in_array($row['entry']['targetAddress'], $local, true)
                    || StaticPolicy::denial((object)$row['entry'], $run->state)))) {
                throw new \DomainException('Unresolved runtime');
            }
        }
        $run->state['rollbackId'] = null;
        $run->saveDeclaration();
        return ['revision' => $run->state['revision'], 'acknowledged' => $event];
    }

    public static function configure(MappingOperation $run, array $config, bool $preview): array
    {
        $config = StaticPolicy::config($config);
        $run->state = $run->store->mappings();
        if (!$preview) {
            MappingRecovery::handoff($run);
        }
        if ($config['revision'] !== $run->state['revision']) {
            throw new PolicyConflict('StaleRevision', 'Stale revision');
        }
        if ($run->state['records'] && $config['interface'] !== $run->state['interface']) {
            throw new PolicyConflict('InterfaceInUse', 'Clear declarations before changing interface');
        }
        $raised = StaticSharing::checkChange($run->state, $config['sharing'])
            || $config['maxEndpoints'] > $run->state['maxEndpoints']
            || $config['maxMappings'] > $run->state['maxMappings'];
        $timingChanged = $config['stabilitySeconds'] !== $run->state['stabilitySeconds']
            || $config['inspectionMinutes'] !== $run->state['inspectionMinutes'];
        if ($run->state['rollbackId'] && ($timingChanged || $raised || $config['interface'] !== $run->state['interface']
            || array_filter($config['rules'], fn($rule) => $rule['enabled'] && !in_array($rule, $run->state['rules'], true)))) {
            throw new PolicyConflict('RollbackProtected', 'Rollback protection permits only confirmed reductions');
        }
        $run->state = array_replace($run->state, $config);
        $affected = $stopped = $withdrawals = [];
        foreach ($run->state['records'] as $key => $row) {
            if (isset($row['parent'])) {
                if ($row['phase'] === 'Active' && StaticPolicy::denial((object)$row['entry'], $run->state)) {
                    $affected[] = $withdrawals[] = $row['entry']['mappingId'];
                    $run->state['records'][$key]['withdraw'] = $run->state['records'][$key]['exiting'] = true;
                }
                continue;
            }
            if (in_array($row['phase'], ['Stopped', 'Deleting'], true)
                || !StaticPolicy::denial((object)$row['entry'], $run->state)) {
                continue;
            }
            $affected[] = $stopped[] = $row['entry']['mappingId'];
            $row['phase'] = 'Stopped';
            $row['reason'] = 'LocalDenied';
            $row['withdraw'] = $row['endpointVersion'] !== null;
            if ($row['withdraw']) {
                $withdrawals[] = $row['entry']['mappingId'];
            }
            $run->state['records'][$key] = $row;
        }
        $affected = array_values(array_unique($affected));
        $withdrawals = array_values(array_unique($withdrawals));
        $pending = in_array(true, array_column($run->state['records'], 'withdraw'), true);
        $followUp = $timingChanged || $raised || $affected || $pending
            || array_filter($run->state['records'], DynamicRows::parent(...));
        $impact = compact('affected', 'stopped', 'withdrawals');
        if ($preview) {
            // Withdrawing may free capacity or reveal missing entries. Never sample PF in preflight.
            return ['revision' => $config['revision'],
                'rebindRequired' => $pending ? null : ($followUp && $run->hasRebindCandidate())] + $impact;
        }
        $run->followUp = $followUp;
        $run->saveDeclaration((bool)$affected);
        $result = self::finishWithdrawals($run, false);
        $withdrawalCheck = !$pending ? 'NotRun' : ($result['risks'] || $run->outage ? 'Unconfirmed' : 'Checked');
        return ['committed' => true, 'withdrawalCheck' => $withdrawalCheck,
            'rebindRequired' => $run->needsRebind()] + $impact + $result;
    }

    public static function retryWithdrawals(MappingOperation $run): array
    {
        $run->state = $run->store->operationState();
        MappingRecovery::recoverStop($run, true, retry: true);
        return self::finishWithdrawals($run, true);
    }

    private static function finishWithdrawals(MappingOperation $run, bool $manual): array
    {
        $tasks = array_filter($run->state['records'], static fn($row) => $row['withdraw']);
        if ($tasks) {
            try {
                MappingWithdrawal::withdraw($run, $manual ? $tasks : null);
            } catch (Throwable) {
                $run->blockBatch();
            }
        }
        return ['revision' => $run->state['revision'], 'risks' => $run->risks()];
    }
}
