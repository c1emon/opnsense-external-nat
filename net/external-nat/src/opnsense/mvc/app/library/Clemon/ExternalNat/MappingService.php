<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/StaticAllocation.php';
require_once __DIR__ . '/InterfaceQuery.php';
require_once __DIR__ . '/RetryDelay.php';
require_once __DIR__ . '/PfUnavailable.php';

/** One exact IPv4 TCP endpoint per mapping in the static lab. */
final class MappingService
{
    private array $state;
    private array $priorVersions = [];
    private $lock;
    private bool $followUp = false;
    private bool $halt = false;
    private bool $blocked = false;
    private bool $missing = false;
    private array $early = [];
    private bool $outage = false;
    private bool $saveFailed = false;
    private array $unshared = [];
    private array $residual = [];
    private bool $handlingDrift = false;

    public function __construct(private StateStore $store)
    {
    }

    private function beginOperation($lock): void
    {
        $this->lock = $lock;
        $this->unshared = [];
        $this->saveFailed = $this->outage = false;
    }

    private function protectedGateway(): bool
    {
        $signal = RestoreAudit::latest();
        if ($signal && $signal !== $this->state['audit']) {
            $this->recoverStop(true, $signal);
        }
        return !empty($this->state['policyUnreadable']) || $this->stopped() || $this->state['incidents'] || $this->state['rollbackId'] || empty($this->store->hint->get()['ready']);
    }

    private function stopped(): bool
    {
        return $this->state['emergencyDisabled'] || $this->state['retiring'] || $this->store->disabling();
    }

    private function stopAll(string $flag): void
    {
        $this->state[$flag] = true;
        foreach ($this->state['records'] as &$row) {
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'RecoveryBlocked';
            }
            $row['withdraw'] = $row['endpointVersion'] !== null;
        }
        unset($row);
        $plan = $this->state;
        try {
            $this->saveDeclaration(revoking: $flag === 'retiring');
        } catch (Throwable $error) {
            $this->saveFailed = true;
            syslog(LOG_CRIT, 'External NAT stop not confirmed. Isolate immediately.');
            if ($flag === 'emergencyDisabled') {
                $this->state = $plan;
                $this->withdraw(null, false);
            }
            throw $error;
        }
        if ($flag === 'emergencyDisabled') {
            $this->store->consumeDisable();
        }
        try {
            $this->withdraw();
        } catch (Throwable) {
            $this->blockBatch();
        }
    }

    private function handoff(bool $force = false): void
    {
        try {
            $this->recoverStop();
        } catch (Throwable $error) {
            if ($force || $this->store->disabling()) {
                foreach ($this->state['records'] as &$row) {
                    $row['withdraw'] = true;
                }
                unset($row);
                $this->withdraw(null, false);
            }
            throw $error;
        }
        if ($force || $this->store->disabling()) {
            $this->stopAll('emergencyDisabled');
        }
    }

    public function maintenance(string $action, string $raw): array
    {
        if (!in_array($action, MappingRequest::MAINTENANCE, true)) {
            throw new \InvalidArgumentException();
        }
        $body = MappingRequest::parse($action, $raw);
        $force = $action === 'disable' && !$this->store->requestDisable();
        return $this->store->locked(function ($lock) use ($action, $body, $force) {
            $this->beginOperation($lock);
            $this->followUp = $this->halt = $this->blocked = false;
            try {
                $this->state = $this->store->operationState();
            } catch (Throwable $error) {
                if ($action === 'disable' || $this->store->disabling()) {
                    syslog(LOG_CRIT, 'External NAT disable cannot confirm storage. Isolate before reboot.');
                }
                throw $error;
            }
            $pending = $this->store->disabling();
            $this->handoff($force);
            if ($action !== 'disable' && ($pending || $body->expectedRevision !== $this->state['revision'])) {
                throw new \DomainException('RevisionConflict');
            }
            if ($action === 'cleanup') {
                $this->cleanup($body);
            } elseif ($action === 'retire') {
                $this->stopAll('retiring');
            } elseif ($action === 'enable') {
                try {
                    $this->enable();
                } finally {
                    if ($this->store->disabling()) {
                        $this->handoff();
                        throw new \DomainException('RevisionConflict');
                    }
                }
            }
            if ($this->store->disabling()) {
                $this->handoff();
                if ($action === 'enable') {
                    throw new \DomainException('RevisionConflict');
                }
            }
            return ['revision' => $this->state['revision'],
                'accepted' => $this->state['revision'] === null ? null : match ($action) {
                    'disable' => $this->state['emergencyDisabled'],
                    'enable' => !$this->state['emergencyDisabled'],
                    'retire' => $this->state['retiring'],
                    'cleanup' => true,
                }, 'protection' => $this->protection(), 'risks' => $this->risks()];
        });
    }

    private function cleanup(object $body): void
    {
        $key = '@' . $body->mapping->mappingId;
        $row = $this->state['records'][$key] ?? null;
        if (!$this->state['emergencyDisabled'] || !$row || $row['mappingVersion'] !== $body->mappingVersion
            || !in_array($row['phase'], ['Stopped', 'Deleting'], true)
            || !self::sameNetwork($row['entry'], (array)$body->mapping)) {
            throw new \DomainException('IdentityConflict');
        }
        $row['phase'] = 'Deleting';
        $row['withdraw'] = true;
        $this->state['records'][$key] = $row;
        $this->saveDeclaration();
        try {
            $pf = $this->samplePf(true);
            // Preserve the first finding even if a global reload races the next sample.
            try {
                $this->captureIncident($pf);
            } catch (Throwable $error) {
                $this->store->promptInspection();
                if (StateStore::markers($this->lock) || $this->state !== $this->store->mappings(true)) {
                    throw $error;
                }
            }
            if (!$pf['complete']) {
                throw new RuntimeException('Unclassified rules');
            }
            // A provably absent target needs no rewrite of a peer still awaiting withdrawal.
            if (!empty($pf['reports'][$key]['runtime']['rules'])) {
                $this->withdraw([$key => $row]);
            }
            unset($this->state['records'][$key]);
            $this->saveDeclaration();
        } catch (Throwable) {
            $this->blockBatch();
            $this->store->promptInspection();
        }
    }

    private static function sameNetwork(array $a, array $b): bool
    {
        unset($a['metadata'], $b['metadata']);
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    private function enable(): void
    {
        if (!$this->state['emergencyDisabled'] || $this->risks()
            || array_filter($this->state['records'], static fn($row) =>
                !in_array($row['phase'], ['Stopped', 'Deleting'], true))) {
            throw new \DomainException('PendingOperation');
        }
        $pf = $this->samplePf(true);
        try {
            $this->captureIncident($pf);
        } catch (Throwable) {
            $this->store->promptInspection();
            throw new \DomainException('PendingOperation');
        }
        if (!$pf['complete'] || array_filter($pf['reports'], static fn($r) => $r['runtime']['rules'])
            || $this->store->disabling()) {
            throw new \DomainException('PendingOperation');
        }
        $this->state['emergencyDisabled'] = false;
        $this->saveDeclaration();
    }

    private function protection(): array
    {
        $markers = $this->unshared + StateStore::markers($this->lock);
        $known = $this->state['revision'] !== null;
        return ['complete' => $known && !$this->saveFailed && !$markers && !$this->store->disabling(),
            'emergencyDisabled' => $known ? $this->state['emergencyDisabled'] : null,
            'retiring' => $known ? $this->state['retiring'] : null,
            'incidents' => StateStore::publicIncidents($this->state['incidents'] + ($markers['incidents'] ?? []))];
    }

    private function resume(string $eventId): array
    {
        $outcome = 'Rejected';
        $event = $this->state['incidents'][$eventId] ?? null;
        if ($event && !$this->state['retiring'] && !$this->state['rollbackId']
            && empty($this->state['policyUnreadable']) && !StateStore::markers($this->lock)) {
            try {
                $pf = $this->samplePf();
                try {
                    $this->captureIncident($pf, allowKnown: true);
                } catch (Throwable $error) {
                    $this->withdraw(null, !StateStore::markers($this->lock));
                    throw $error;
                }
                if ($this->resolved($event, $pf) && !$this->store->disabling()) {
                    unset($this->state['incidents'][$eventId]);
                    $outcome = 'Unknown';
                    $this->state = $this->store->saveMappings($this->state, $eventId);
                    $outcome = 'Resolved';
                }
            } catch (Throwable) {
                $this->state = $this->store->mappings(true);
            }
        }
        $protection = $this->protection();
        if ($outcome === 'Resolved' && !$protection['complete']) {
            $outcome = 'Unknown';
        }
        return compact('eventId', 'outcome', 'protection');
    }

    private function resolved(array $event, array $pf): bool
    {
        if ($this->state['orphans'] || !$pf['complete'] || !$pf['hooks']) {
            return false;
        }
        // The complete dedicated inventory excludes residual unassociated rules, even after deletion.
        foreach ($event['items'] as $item) {
            if (!$item['verified'] || $this->overlapsResidual($item, $pf)) {
                return false;
            }
            if ($item['mappingId'] === null) {
                continue;
            }
            $key = '@' . $item['mappingId'];
            $row = $this->state['records'][$key] ?? null;
            if ($row && ($row['mappingVersion'] !== $item['mappingVersion']
                || $row['endpointVersion'] !== $item['endpointVersion'] || $row['phase'] !== 'Stopped'
                || $row['confirming'] || $row['withdraw'] || $row['result'] === 'Pending'
                || !empty($pf['reports'][$key]['runtime']['rules']))) {
                return false;
            }
        }
        return true;
    }

    private function overlapsResidual(array $item, array $pf): bool
    {
        $expected = $item['expected'];
        $observed = $item['observed'];
        $target = $observed['translation'] ?? ['address' => $observed['destination'], 'port' => $observed['destinationPort']];
        $entrances = [[$observed['destination'], $observed['destinationPort']]];
        $targets = [[$target['address'], $target['port']]];
        if (isset($expected['address'])) {
            $entrances[] = [$expected['address'], $expected['port']];
            $targets[] = [$expected['target'], $expected['targetPort']];
        }
        // A PF shrink can finish before its verification is committed.
        foreach ($this->state['records'] as $row) {
            $entry = $row['entry'];
            if (($row['withdraw'] || $row['confirming'] || $row['result'] === 'Pending')
                && (in_array([$entry['externalAddress'], $entry['externalPort']], $entrances, true)
                    || in_array([$entry['targetAddress'], $entry['targetPort']], $targets, true))) {
                return true;
            }
            foreach ($row['deviations'] as $d) {
                if ($d['withdrawal'] !== 'Verified' && (in_array([$d['address'], $d['externalPort']], $entrances, true)
                    || in_array([$d['targetAddress'], $d['targetPort']], $targets, true))) {
                    return true;
                }
            }
        }
        foreach ($pf['reports'] as $key => $report) {
            $row = $this->state['records'][$key];
            if (isset($pf['live'][$key]) && $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && !$row['withdraw'] && !$row['confirming'] && $report['conflict'] === 'Clear') {
                continue;
            }
            foreach ($report['runtime']['rules'] as $rule) {
                if (!isset($rule['destination'])) {
                    return true;
                }
                $actual = [$rule['destination'], $rule['destinationPort']];
                if ($rule['kind'] === 'Rdr') {
                    if (in_array($actual, $entrances, true)) {
                        return true;
                    }
                    $actual = [$rule['translation']['address'], $rule['translation']['port']];
                }
                if (in_array($actual, $targets, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    public function acknowledgeRollback(string $revision, string $event): array
    {
        $incident = false;
        try {
            return $this->store->locked(function ($lock) use ($revision, $event, &$incident) {
                $this->beginOperation($lock);
                $this->state = $this->store->mappings();
                $this->recoverStop(true);
                if ($revision !== $this->state['revision'] || $event !== $this->state['rollbackId']
                    || StateStore::markers($lock) || $this->risks()) {
                    throw new \DomainException('Stale or unresolved rollback');
                }
                $facts = $this->interfaceFacts();
                $local = $this->localAddresses();
                if ($this->binding() !== $facts['device'] || !$local) {
                    throw new \DomainException('Incomplete device evidence');
                }
                $pf = !$this->state['registerAnchors'] && !$this->state['records'] && RuntimeReader::nameAvailable()
                    ? ['reports' => [], 'complete' => true] : $this->samplePf();
                try {
                    $this->captureIncident($pf, detectResidual: false);
                } catch (Throwable $error) {
                    $incident = true;
                    throw $error;
                }
                if (!$pf['complete']) {
                    throw new \DomainException('Incomplete rules');
                }
                foreach ($pf['reports'] as $key => $report) {
                    $row = $this->state['records'][$key];
                    if ($report['conflict'] === 'Unknown' || ($report['runtime']['rules']
                        && (!isset($pf['live'][$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded'
                            || $row['device'] !== $facts['device'] || $report['conflict'] !== 'Clear'
                            || !in_array($row['entry']['externalAddress'], $facts['addresses'], true)
                            || in_array($row['entry']['targetAddress'], $local, true)
                            || StaticPolicy::denial((object)$row['entry'], $this->state)))) {
                        throw new \DomainException('Unresolved runtime');
                    }
                }
                $this->state['rollbackId'] = null;
                $this->saveDeclaration();
                return ['revision' => $this->state['revision'], 'acknowledged' => $event];
            });
        } finally {
            // The acknowledgement never loads PF. Hand off only after releasing its lock.
            if ($incident) {
                try {
                    if ($this->retryWithdrawals()['risks']) {
                        throw new RuntimeException();
                    }
                } catch (Throwable) {
                    syslog(LOG_CRIT, 'External NAT incident withdrawal pending. Isolate and retry.');
                }
            }
        }
    }

    public function execute(string $action, object $body): array
    {
        return $this->store->locked(function ($lock) use ($action, $body) {
            $this->beginOperation($lock);
            $this->residual = [];
            if ($action !== 'rebind') {
                $this->early = [];
            }
            $this->followUp = in_array($action, ['observe', 'inspect'], true);
            $this->missing = $this->halt = $this->blocked = false;
            try {
                $this->state = $this->store->operationState();
            } catch (Throwable $error) {
                if ($action !== 'check') {
                    throw $error;
                }
                return ['apiVersion' => 'v1', 'revision' => null, 'results' => array_map(static fn($item) => [
                    'mappingId' => $item->mappingId, 'decision' => 'Unknown', 'reason' => 'PolicyUnreadable',
                ], $body->candidates)];
            }
            if ($action === 'mappings') {
                $this->blocked = stream_get_contents($lock, 1, 0) !== '';
            } elseif ($action !== 'check') {
                try {
                    $this->handoff();
                } catch (Throwable $error) {
                    if ($action !== 'observe') {
                        throw $error;
                    }
                    $this->blocked = true;
                    $this->state = $this->store->mappings(true);
                    return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $this->observe(true);
                }
            }
            if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
                $response = ['error' => ['code' => 'RevisionConflict']];
            } else {
                try {
                    $response = match ($action) {
                        'check' => $this->check($body->candidates),
                        'observe', 'mappings' => $this->observe($action === 'mappings'),
                        'apply' => $this->apply($body),
                        'resume' => $this->resume($body->eventId),
                        'rebind' => $this->rebindOnce(),
                        'recover' => $this->recover(),
                        'inspect' => $this->inspect(),
                    };
                } catch (Throwable $error) {
                    if (!in_array($action, ['check', 'mappings'], true) && $this->store->disabling()) {
                        $this->state = $this->store->mappings(true);
                        $this->handoff();
                    }
                    throw $error;
                }
            }
            if (!in_array($action, ['check', 'mappings'], true) && $this->store->disabling()) {
                try {
                    $this->state = $this->store->mappings(true);
                    $this->handoff();
                } catch (Throwable) {
                    $this->blockBatch();
                }
                if ($action === 'resume' && isset($response['outcome'])) {
                    $response['protection'] = $this->protection();
                    if ($response['outcome'] === 'Resolved') {
                        $response['outcome'] = 'Unknown';
                    }
                } elseif ($action === 'observe') {
                    $response = $this->observe(true);
                } elseif (isset($response['risks'])) {
                    $response['risks'] = $this->risks();
                }
            }
            return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $response;
        });
    }

    /** Console only. A preview never consumes a recovery marker or writes PF. */
    public function configure(array $config, bool $preview): array
    {
        return $this->store->locked(function ($lock) use ($config, $preview) {
            $this->beginOperation($lock);
            $this->missing = $this->followUp = $this->halt = $this->blocked = false;
            $this->state = $this->store->mappings();
            if (!$preview) {
                $this->handoff();
            }
            if ($config['revision'] !== $this->state['revision']) {
                throw new \DomainException('Stale revision');
            }
            if ($this->state['records'] && $config['interface'] !== $this->state['interface']) {
                throw new \DomainException('Clear declarations before changing interface');
            }
            $raised = $config['maxEndpoints'] > $this->state['maxEndpoints']
                || $config['maxMappings'] > $this->state['maxMappings'];
            if ($this->state['rollbackId'] && ($raised || $config['interface'] !== $this->state['interface']
                || array_filter($config['rules'], fn($rule) => $rule['enabled'] && !in_array($rule, $this->state['rules'], true)))) {
                throw new \DomainException('Rollback protection permits only confirmed reductions');
            }
            $this->state = array_replace($this->state, $config);
            $affected = [];
            foreach ($this->state['records'] as $key => $row) {
                if (in_array($row['phase'], ['Stopped', 'Deleting'], true)
                    || !StaticPolicy::denial((object)$row['entry'], $this->state)) {
                    continue;
                }
                $affected[] = $row['entry']['mappingId'];
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
                $row['withdraw'] = $row['endpointVersion'] !== null;
                $this->state['records'][$key] = $row;
            }
            if ($preview) {
                return ['revision' => $config['revision'], 'affected' => $affected];
            }
            $this->followUp = $raised || $affected || in_array(true, array_column($this->state['records'], 'withdraw'), true);
            $this->saveDeclaration((bool)$affected);
            return ['committed' => true, 'affected' => $affected] + $this->finishWithdrawals(false);
        });
    }

    public function retryWithdrawals(): array
    {
        return $this->store->locked(function ($lock) {
            $this->beginOperation($lock);
            $this->followUp = $this->halt = $this->blocked = false;
            $this->state = $this->store->operationState();
            $this->recoverStop(true, retry: true);
            return $this->finishWithdrawals(true);
        });
    }

    private function finishWithdrawals(bool $manual): array
    {
        $tasks = array_filter($this->state['records'], static fn($row) => $row['withdraw']);
        if ($tasks) {
            try {
                $this->withdraw($manual ? $tasks : null);
            } catch (Throwable) {
                $this->blockBatch();
            }
        }
        return ['revision' => $this->state['revision'], 'risks' => $this->risks()];
    }

    public function needsRebind(): bool
    {
        return $this->followUp && !$this->halt && !$this->blocked
            && ($this->early || $this->missing || (StaticAllocation::usage($this->state['records'])['endpoints'] < $this->state['maxEndpoints']
            && (bool)array_filter($this->state['records'], StaticAllocation::waiting(...))));
    }

    // Volatile handoff under the same operation lock. Never use it to authorize a load.
    private function markStops(array $changes): void
    {
        syslog(LOG_CRIT, 'External NAT stop unconfirmed. Isolate gateway before reboot.');
        try {
            $pending = $this->unshared + StateStore::markers($this->lock);
            if ($this->state['rollbackId']) {
                $pending['rollback'] = ['audit' => $this->state['audit'], 'rollbackId' => $this->state['rollbackId']];
            }
            if ($this->state['incidents']) {
                $pending['incidents'] = ($pending['incidents'] ?? []) + $this->state['incidents'];
            }
            if ($this->state['orphans']) {
                foreach ($this->state['orphans'] as $orphan) {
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
                $this->unshared = $pending;
                $this->saveFailed = $this->blocked = $this->halt = true;
                return;
            }
            $marker = json_encode($pending, JSON_THROW_ON_ERROR);
            // Retry a short write once on the same locked inode, with the full evidence.
            for ($attempt = 0; $attempt < 2; ++$attempt) {
                if (rewind($this->lock) && fwrite($this->lock, $marker) === strlen($marker)
                    && ftruncate($this->lock, strlen($marker)) && fflush($this->lock)) {
                    return;
                }
            }
        } catch (Throwable) {
            // No reliable per-mapping handoff remains.
        }
        $this->saveFailed = $this->blocked = $this->halt = true;
        syslog(LOG_CRIT, 'Cannot share stop marker. Isolate gateway immediately.');
        $this->unshared = $pending ?? $this->unshared;
        // Preserve an explicit unresolved boundary even on a zero-byte write. This
        // cannot be cleared by enable or by a later inspection of an empty anchor.
        $stat = fstat($this->lock);
        if (!$stat || !ftruncate($this->lock, $stat['size'] + 1)) {
            $this->store->requestDisable();
        }
    }

    private function recoverStop(bool $manual = false, ?string $signal = null, bool $retry = false): void
    {
        $pending = StateStore::markers($this->lock);
        if (isset($pending['incomplete'])) {
            throw new RuntimeException('Stop marker incomplete. Isolate gateway.');
        }
        $hadMarker = (bool)$pending;
        $before = $this->state;
        if (isset($pending['rollback'])) {
            $this->state = array_replace($this->state, $pending['rollback']);
            unset($pending['rollback']);
        }
        $signal ??= RestoreAudit::latest();
        if ($signal && $signal !== $this->state['audit']) {
            $this->state['audit'] = $signal;
            $this->state['rollbackId'] = bin2hex(random_bytes(16));
            syslog(LOG_CRIT, 'External NAT detected native configuration restore. Isolate and review gateway.');
        }
        if (!$hadMarker && $this->state === $before) {
            return;
        }
        $this->state['incidents'] += $pending['incidents'] ?? [];
        foreach ($pending['orphans'] ?? [] as $orphan) {
            if (!in_array($orphan, $this->state['orphans'], true)) {
                $this->state['orphans'][] = $orphan;
            }
        }
        unset($pending['incidents'], $pending['orphans']);
        foreach ($pending as $key => $change) {
            $row = $this->state['records'][$key] ?? null;
            if (!$row || $row['mappingVersion'] !== $change['mappingVersion']
                || $row['endpointVersion'] !== $change['endpointVersion']) {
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
            $this->state['records'][$key] = $row;
        }
        if ($before !== $this->state) {
            try {
                $this->persist();
            } catch (Throwable $error) {
                if ($this->state['rollbackId']) {
                    $this->markStops([]);
                }
                if (!$manual) {
                    $this->withdraw(null, false);
                } elseif ($retry) {
                    $tasks = array_filter($this->state['records'], static fn($row) => $row['withdraw']);
                    if ($tasks) {
                        $this->withdraw($tasks, false);
                    }
                }
                throw $error;
            }
        }
        if (!ftruncate($this->lock, 0)) {
            throw new RuntimeException('Cannot clear stop marker');
        }
    }

    private static function restriction(array $row): array
    {
        return array_intersect_key($row, array_flip(['mappingVersion', 'endpointVersion', 'phase', 'reason', 'deviations']));
    }

    /** Only a new Create or a stopped Restore can proceed to admission. Existing identity takes precedence over policy. */
    private function existing(object $op): ?array
    {
        $item = $op->mapping;
        $id = $item->mappingId;
        $key = '@' . $id;
        $old = $this->state['records'][$key] ?? null;
        if (!$old) {
            return $op->intent === 'Create' ? null : $this->result($id, $op->intent, 'Rejected', 'NotFound');
        }
        $entry = $old['entry'];
        $candidate = (array)$item;
        $metadata = $entry['metadata'] ?? [];
        if (!self::sameNetwork($entry, $candidate)) {
            return $this->result($id, $op->intent, 'Rejected', 'IdMismatch');
        }
        if ($old['phase'] === 'Deleting') {
            return $this->result($id, $op->intent, 'Rejected', 'PendingOperation');
        }
        if ($op->intent === 'Restore') {
            if (isset($item->metadata) && $item->metadata !== $metadata) {
                return $this->result($id, 'Restore', 'Rejected', 'MetadataMismatch');
            }
            return $old['phase'] === 'Stopped' ? null : $this->result($id, 'Restore', 'Unchanged');
        }
        if (!isset($item->metadata) || $item->metadata === $metadata) {
            return $this->result($id, $op->intent, 'Unchanged', null);
        }
        if ($op->intent === 'Create') {
            return $this->result($id, 'Create', 'Rejected', 'MetadataMismatch');
        }
        if ($item->metadata) {
            $this->state['records'][$key]['entry']['metadata'] = $item->metadata;
        } else {
            unset($this->state['records'][$key]['entry']['metadata']);
        }
        $this->saveDeclaration();
        return $this->result($id, 'Update', 'Updated', null, ['MetadataSaved', 'RevisionAdvanced']);
    }

    private function check(array $items): array
    {
        $results = [];
        try {
            $local = $this->localAddresses();
        } catch (Throwable) {
            $local = null;
        }
        foreach ($items as $item) {
            if (!empty($this->state['policyUnreadable'])) {
                $results[] = ['mappingId' => $item->mappingId, 'decision' => 'Unknown', 'reason' => 'PolicyUnreadable'];
                continue;
            }
            $reason = StaticPolicy::denial($item, $this->state);
            if (!$reason && $local === null) {
                $reason = 'EvidenceIncomplete';
            } elseif (!$reason && in_array($item->targetAddress, $local, true)) {
                $reason = 'LocalDenied';
            }
            $decision = $reason === 'EvidenceIncomplete' ? 'Unknown' : ($reason ? 'Deny' : 'Allow');
            $results[] = ['mappingId' => $item->mappingId, 'decision' => $decision, 'reason' => $reason];
        }
        return compact('results');
    }

    private function risks(): array
    {
        $ids = [];
        foreach ($this->state['records'] as $row) {
            if ($row['withdraw'] || $row['confirming'] || $row['result'] === 'Pending') {
                $ids[] = $row['entry']['mappingId'];
            }
        }
        $risks = $ids ? [['scope' => 'Mappings', 'mappingIds' => $ids, 'reason' => 'PendingOperation', 'deviations' => []]] : [];
        if (!empty($this->state['policyUnreadable'])) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'EvidenceIncomplete', 'deviations' => []];
        }
        $orphans = $this->state['orphans'];
        foreach ($this->unshared['orphans'] ?? StateStore::markers($this->lock)['orphans'] ?? [] as $orphan) {
            if (!in_array($orphan, $orphans, true)) {
                $orphans[] = $orphan;
            }
        }
        if ($orphans) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'EvidenceIncomplete',
                'deviations' => $orphans];
        }
        if ($this->store->disabling()) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'PendingOperation', 'deviations' => []];
        }
        if ($this->saveFailed || StateStore::markers($this->lock)) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'SaveFailed', 'deviations' => []];
        }
        if ($this->blocked) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'EvidenceIncomplete', 'deviations' => []];
        }
        return $risks;
    }

    private function binding(): ?string
    {
        try {
            $device = InterfaceFacts::binding('/conf/config.xml', $this->state['interface'])['device'];
        } catch (Throwable) {
            $device = null;
        }
        $this->track('device', $device === null ? null : [$device]);
        return $device;
    }

    private function device(array $addresses): string
    {
        $facts = $this->interfaceFacts();
        if (!$this->state['registerAnchors'] || $this->store->snapshot()['revision'] !== $this->state['revision']
            || array_diff($addresses, $facts['addresses'])) {
            throw new RuntimeException('Interface unavailable');
        }
        return $facts['device'];
    }

    private function persist(): void
    {
        $this->state = $this->store->saveMappings($this->state);
    }

    // Declaration and deletion transactions have no intervening PF writer.
    private function saveDeclaration(bool $revoking = false): void
    {
        $expected = $this->state;
        $expected['revision'] = (string)((int)$expected['revision'] + 1);
        try {
            $this->persist();
        } catch (Throwable $error) {
            try {
                $this->state = $this->store->mappings(!empty($expected['policyUnreadable']));
            } catch (Throwable $unconfirmed) {
                if ($revoking) {
                    // COMMIT may have succeeded. Shrink PF under the original lock, never
                    // reconstruct a database from the plan or claim a confirmed withdrawal.
                    syslog(LOG_CRIT, 'External NAT revocation unconfirmed. Isolate gateway and check storage.');
                    $changes = [];
                    foreach ($this->state['records'] as $key => $row) {
                        if ($row['withdraw'] && $row['endpointVersion'] !== null) {
                            $changes[$key] = self::restriction($row);
                        }
                    }
                    if ($changes) {
                        $this->markStops($changes);
                    }
                    $this->withdraw(null, false);
                }
                throw $unconfirmed;
            }
            if ($this->state !== $expected) {
                throw $error;
            }
        }
    }

    private function localAddresses(): array
    {
        $local = null;
        try {
            return $local = RuntimeReader::localAddresses();
        } finally {
            $this->track('local', $local);
        }
    }

    private function interfaceFacts(): array
    {
        $items = $facts = null;
        try {
            $facts = InterfaceFacts::current($this->state['interface']);
            $items = InterfaceQuery::discover($this->state, static fn() => $facts)['interfaces'];
            unset($items[0]['observedAt']);
            return $facts;
        } finally {
            $this->track('device', $facts ? [$facts['device']] : null);
            $this->track('interfaces', $items);
            unset($facts['observedAt'], $facts['local']);
            $this->track('binding', $facts);
        }
    }

    private function trackPf(array $pf): void
    {
        $reports = $pf['reports'];
        foreach ($reports as &$report) {
            unset($report['runtime']['checkedAt']);
        }
        unset($report);
        $this->track('pf', $pf['complete'] && ($pf['hooks'] ?? true) ? $reports : null);
    }

    private function track(string $part, ?array $data): void
    {
        try {
            $this->store->hint->sample($this->state['revision'], $part, $data, $this->outage);
        } catch (Throwable) {
            syslog(LOG_ERR, 'External NAT observation hint unavailable');
            $this->blocked = true;
        }
    }

    private function samplePf(bool $cleanup = false): array
    {
        try {
            $pf = StaticAnchor::read($this->state['records'], $cleanup);
        } catch (Throwable $error) {
            $this->outage = $this->outage || $error instanceof PfUnavailable;
            $this->trackPf(['reports' => [], 'complete' => false]);
            throw $error;
        }
        $this->outage = $this->outage || !($pf['hooks'] ?? true);
        $this->trackPf($pf);
        return $pf;
    }

    private function read(bool $cleanup = false, bool $save = true, ?array $tasks = null, ?string $unexecuted = null): array
    {
        $pf = $this->samplePf($cleanup);
        try {
            $this->captureIncident($pf, $save, $tasks);
        } catch (Throwable $error) {
            if (!$this->handlingDrift && $tasks === null) {
                $this->handlingDrift = true;
                try {
                    $this->withdraw(null, $save && !StateStore::markers($this->lock), $unexecuted);
                } finally {
                    $this->handlingDrift = false;
                }
            }
            throw $error;
        }
        if (!$pf['complete']) {
            throw new RuntimeException('Unclassified rules');
        }
        return $pf;
    }

    /** Store a positive finding before a later sample can lose it. */
    private function captureIncident(array $pf, bool $save = true, ?array $tasks = null, bool $allowKnown = false,
        bool $detectResidual = true, bool $observation = false): void
    {
        $before = $this->state;
        $changes = $batch = [];
        $orphanChange = $tasks === null && $this->rememberOrphans($pf, $batch);
        foreach ($pf['reports'] as $key => $report) {
            $row = $this->state['records'][$key];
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
                $changes[$key] = self::restriction($row);
                $this->state['records'][$key] = $row;
            }
            if (!$rules || $report['runtime']['result'] === 'Unknown') {
                continue;
            }
            if (isset($pf['live'][$key]) || self::ordinaryMissing($report)) {
                if ($detectResidual && in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                    $row['withdraw'] = true;
                    $changes[$key] = self::restriction($row);
                    $this->state['records'][$key] = $row;
                }
                continue;
            }
            $reason = $this->incident($row, $rules, $batch) ?? 'VerifyFailed';
            if (!in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = $reason;
            }
            $row['withdraw'] = true;
            self::deviations($row, $rules);
            $changes[$key] = self::restriction($row);
            $this->state['records'][$key] = $row;
        }
        if (!$changes && !$orphanChange) {
            return;
        }
        if ($before === $this->state) {
            if ($allowKnown) {
                return;
            }
            throw new RuntimeException('Persistent deviation');
        }
        if (!$save) {
            $this->markStops($changes);
            throw new RuntimeException('Unconfirmed incident during cleanup');
        }
        try {
            $this->persist();
        } catch (Throwable) {
            $this->markStops($changes);
        }
        throw new RuntimeException('Deviation during verification');
    }

    private function verify(array $wanted, bool $cleanup = false, bool $save = true, ?array $tasks = null): array
    {
        $pf = $this->read($cleanup, $save, $tasks);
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

    private function rememberOrphans(array $pf, ?array &$batch = null): bool
    {
        $before = $this->state['orphans'];
        $device = $batch !== null && !empty($pf['foreign']) ? $this->binding() : null;
        foreach ($pf['foreign'] ?? [] as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            if ($batch !== null && $rdr && $this->state['registerAnchors'] && $pf['hooks']) {
                $requested = array_filter($this->state['records'], static fn($row) =>
                    $row['entry']['externalPort'] === $rule['destinationPort']
                    && $row['entry']['externalAddress'] === $rule['destination']);
                foreach ($this->matchingPasses($rule, $pf['foreign']) as $pass) {
                    $pair = ['mappingId' => null, 'mappingVersion' => null, 'endpointVersion' => null,
                        'observed' => $rule, 'pass' => $pass, 'verified' => false];
                    if (!$requested) {
                        $this->recordEvidence('PortViolation', $pair + ['expected' => ['requested' => false]], $batch);
                    }
                    if ($device !== null && $rule['device'] !== $device) {
                        $this->recordEvidence('IsolationViolation', $pair + ['expected' => ['device' => $device]], $batch);
                    }
                }
            }
            $item = ['address' => $rdr ? $rule['destination'] : null, 'endpointVersion' => null,
                'protocol' => 'TCP', 'externalPort' => $rdr ? $rule['destinationPort'] : null,
                'targetAddress' => $rdr ? $rule['translation']['address'] : $rule['destination'],
                'targetPort' => $rdr ? $rule['translation']['port'] : $rule['destinationPort'],
                'withdrawal' => 'Unknown'];
            if (!in_array($item, $this->state['orphans'], true)) {
                $this->state['orphans'][] = $item;
            }
        }
        return $batch || $before !== $this->state['orphans'];
    }

    private function matchingPasses(array $rdr, array $rules): iterable
    {
        foreach ($rules as $pass) {
            if ($pass['kind'] === 'Filter' && isset($rdr['tag']) && $rdr['tag'] === $pass['tagged']
                && $pass['device'] === $rdr['device'] && $pass['quick']
                && ($pass['source'] === $rdr['source'] || $pass['source'] === 'any' || $rdr['source'] === 'any')
                && $pass['destination'] === $rdr['translation']['address']
                && $pass['destinationPort'] === $rdr['translation']['port']) {
                yield $pass;
            }
        }
    }

    /** Batch only newly confirmed evidence from this sample, independently per reason. */
    private function incident(array $row, array $rules, array &$batch): ?string
    {
        $item = $row['entry'];
        $reason = null;
        foreach ($rules as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            $types = [];
            if ($rdr && $rule['destinationPort'] !== $item['externalPort']) {
                $types[] = 'PortViolation';
            }
            if (($rdr && $rule['destination'] !== $item['externalAddress'])
                || (isset($rule['device']) && $rule['device'] !== $row['device'])) {
                $types[] = 'IsolationViolation';
            }
            if (!$rdr && isset($rule['destination']) && ($rule['destination'] !== $item['targetAddress']
                || $rule['destinationPort'] !== $item['targetPort'])) {
                $reason ??= 'TargetMismatch';
            }
            if ($rdr && ($rule['translation']['address'] !== $item['targetAddress']
                || $rule['translation']['port'] !== $item['targetPort'])) {
                $reason ??= 'TargetMismatch';
            }
            foreach ($types as $type) {
                if ($reason !== 'PortViolation') {
                    $reason = $type;
                }
                $evidence = [
                    'mappingId' => $item['mappingId'], 'mappingVersion' => $row['mappingVersion'],
                    'endpointVersion' => $row['endpointVersion'], 'expected' => ['device' => $row['device'],
                        'address' => $item['externalAddress'], 'port' => $item['externalPort'],
                        'target' => $item['targetAddress'], 'targetPort' => $item['targetPort']],
                    'observed' => $rule, 'verified' => false,
                ];
                $this->recordEvidence($type, $evidence, $batch);
            }
        }
        return $reason;
    }

    private function recordEvidence(string $type, array $evidence, array &$batch): void
    {
        $events = &$this->state['incidents'];
        $events += StateStore::markers($this->lock)['incidents'] ?? [];
        foreach ($events as $event) {
            if ($event['reason'] === $type && in_array($evidence, $event['items'], true)) {
                return;
            }
        }
        $id = $batch[$type] ??= bin2hex(random_bytes(16));
        $events[$id]['reason'] = $type;
        $events[$id]['items'][] = $evidence;
    }

    /** Only retain proven live pairs. Never require WAN readiness for a withdrawal. */
    private function withdraw(?array $tasks = null, bool $save = true, ?string $unexecuted = null): ?array
    {
        $pf = $this->samplePf(true);
        $device = $tasks === null ? $this->binding() : null;
        $facts = null;
        if ($device !== null && $this->state['records']) {
            try {
                $facts = $this->interfaceFacts();
                $device = $facts['device'];
            } catch (Throwable) {
                // A confirmed rebind remains actionable even if address evidence is unavailable.
            }
        }
        try {
            $local = $this->state['records'] ? $this->localAddresses() : [];
        } catch (Throwable) {
            // A read failure bars expansion but cannot establish a new violation.
            $local = [];
        }
        $before = $this->state;
        $batch = $keep = [];
        if ($tasks === null) {
            $this->rememberOrphans($pf, $batch);
        }
        // A matching name cannot establish an exclusive reservation before activation.
        $removeForeign = $tasks === null && $this->state['registerAnchors']
            && !empty($pf['hooks']) && !empty($pf['removable']);
        $load = $removeForeign;
        foreach ($pf['reports'] as $key => $report) {
            $row = $this->state['records'][$key];
            $rules = $report['runtime']['rules'];
            if ($rules && $row['phase'] === 'Stopped') {
                $this->residual[$key] = true;
            }
            $localTarget = in_array($row['entry']['targetAddress'], $local, true);
            if ($tasks !== null && !isset($tasks[$key])) {
                if ($rules) {
                    if ($localTarget || !isset($pf['live'][$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded'
                        || $report['conflict'] === 'AdminConflict'
                        || (empty($this->state['policyUnreadable']) && StaticPolicy::denial((object)$row['entry'], $this->state))) {
                        throw new RuntimeException('Unsafe unrelated rule');
                    }
                    $keep[$key] = $row;
                }
                continue;
            }
            foreach ($this->state['incidents'] as $event) {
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
            $running = $row['phase'] === 'Active' && $row['result'] === 'Succeeded';
            $partial = $running && self::ordinaryMissing($report) && $rules;
            if (($rules && !$partial && !isset($pf['live'][$key])) || (($rules || $running) && $report['conflict'] === 'AdminConflict')) {
                $incident = $this->incident($row, $rules, $batch);
                if (!in_array($row['phase'], ['Deleting', 'Stopped'], true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = $incident ?? ($report['conflict'] === 'AdminConflict' ? 'AdminConflict' : 'VerifyFailed');
                }
                $row['withdraw'] = true;
                self::deviations($row, $rules);
            } elseif ($localTarget && in_array($row['phase'], ['Active', 'Paused'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
                $row['withdraw'] = true;
            } elseif ($row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && (($device !== null && $device !== $row['device'])
                    || ($facts && !in_array($row['entry']['externalAddress'], $facts['addresses'], true)))) {
                $row['phase'] = 'Paused';
                $row['reason'] = $device !== $row['device'] ? 'BindingChanged'
                    : ($facts['link'] === 'Down' ? 'LinkDown' : 'NoAddress');
                $row['withdraw'] = true;
            }
            if ($row['phase'] === 'Active' && !$row['withdraw'] && $row['result'] === 'Succeeded') {
                if (isset($pf['live'][$key])) {
                    $keep[$key] = $row;
                } elseif (self::ordinaryMissing($report)) {
                    $this->missing = $this->missing || RetryDelay::due($row);
                    // Shrink away a lone exact translation. Never complete a pair during deletion.
                    $load = $load || $partial;
                }
            } elseif ($rules) {
                $load = true;
                $row['withdraw'] = true;
            }
            $this->state['records'][$key] = $row;
        }
        // Unattempted declarations have no PF report. Refresh their constraints even
        // at zero capacity. A confirmed local target is independent of ingress facts.
        if ($tasks === null) {
            $full = StaticAllocation::usage($this->state['records'])['endpoints'] >= $this->state['maxEndpoints'];
            $current = $facts && $local ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
            foreach ($this->state['records'] as $key => $row) {
                if (!StaticAllocation::waiting($row)) {
                    continue;
                }
                if (in_array($row['entry']['targetAddress'], $local, true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = 'LocalDenied';
                } elseif ($current && empty($this->state['policyUnreadable'])) {
                    $reason = StaticAllocation::eligibility($this->state, $row['entry'], $current);
                    if (in_array($reason, ['NoAddress', 'LinkDown'], true)) {
                        $row['phase'] = 'Paused';
                    } elseif ($row['endpointVersion'] === null) {
                        $row['phase'] = 'Active';
                    }
                    if ($row['endpointVersion'] === null || $reason !== null || $full) {
                        $row['reason'] = $reason ?? 'CapacityExceeded';
                    }
                }
                $this->state['records'][$key] = $row;
            }
        }
        // Each further pass removes at least one retained pair. Never expand the set.
        $failure = null;
        while (true) {
            if ($before !== $this->state) {
                if ($save && !$failure) {
                    try {
                        $this->persist();
                    } catch (Throwable $error) {
                        $failure = $error;
                    }
                }
                if (!$save || $failure) {
                    $changes = [];
                    foreach ($this->state['records'] as $key => $row) {
                        if ($row !== $before['records'][$key] && in_array($row['phase'], ['Paused', 'Stopped', 'Deleting'], true)) {
                            $changes[$key] = self::restriction($row);
                        }
                    }
                    if ($changes || $before['incidents'] !== $this->state['incidents']
                        || $before['orphans'] !== $this->state['orphans']) {
                        $this->markStops($changes);
                    }
                }
            }
            if (!$pf['complete'] && !$removeForeign) {
                throw new RuntimeException('Cannot safely replace unclassified rules');
            }
            if (!$load) {
                break;
            }
            StaticAnchor::load($keep, $this->lock);
            $pf = $this->verify($keep, true, $save && !$failure, $tasks);
            $before = $this->state;
            $load = false;
            foreach ($keep as $key => $row) {
                if ($pf['reports'][$key]['conflict'] !== 'AdminConflict') {
                    continue;
                }
                if ($tasks !== null) {
                    throw new RuntimeException('Conflict outside manual withdrawal');
                }
                unset($keep[$key]);
                $this->state['records'][$key]['phase'] = 'Stopped';
                $this->state['records'][$key]['reason'] = 'AdminConflict';
                $this->state['records'][$key]['withdraw'] = true;
                $load = true;
            }
        }
        if ($failure) {
            throw $failure;
        }
        if (!$save) {
            return null;
        }
        $before = $this->state;
        if ($tasks === null) {
            $this->state['orphans'] = [];
        }
        foreach ($this->state['incidents'] as &$event) {
            foreach ($event['items'] as &$evidence) {
                $key = '@' . $evidence['mappingId'];
                if (($tasks === null || isset($tasks[$key])) && empty($pf['reports'][$key]['runtime']['rules'])) {
                    $evidence['verified'] = true;
                }
            }
        }
        unset($event, $evidence);
        foreach ($this->state['records'] as $key => $row) {
            if ($tasks !== null && !isset($tasks[$key])) {
                continue;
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
            // Only an executed repair leaves Active/Succeeded with a withdrawal duty.
            // Settle the duty and its retry tier in the same transaction, also after restart.
            if ($row['withdraw'] && $row['phase'] === 'Active' && $row['result'] === 'Succeeded') {
                RetryDelay::failed($row);
            }
            $row['withdraw'] = false;
            foreach ($row['deviations'] as $i => $deviation) {
                $row['deviations'][$i]['withdrawal'] = 'Verified';
            }
            $this->state['records'][$key] = $row;
        }
        if ($before !== $this->state) {
            $this->persist();
        }
        return $facts && $local ? $facts + ['local' => $local] : null;
    }

    private static function deviations(array &$row, array $rules): void
    {
        foreach ($rules as $rule) {
            $rdr = $rule['kind'] === 'Rdr';
            if (!$rdr && (!isset($rule['destination']) || array_filter($rules, static fn($other) =>
                $other['kind'] === 'Rdr' && $other['translation']['address'] === $rule['destination']
                && $other['translation']['port'] === $rule['destinationPort']))) {
                continue;
            }
            $deviation = [
                'address' => $rdr ? $rule['destination'] : null, 'endpointVersion' => $row['endpointVersion'],
                'protocol' => 'TCP', 'externalPort' => $rdr ? $rule['destinationPort'] : null,
                'targetAddress' => $rdr ? $rule['translation']['address'] : $rule['destination'],
                'targetPort' => $rdr ? $rule['translation']['port'] : $rule['destinationPort'],
                'withdrawal' => 'Pending',
            ];
            $previous = array_search(array_replace($deviation, ['withdrawal' => 'Verified']), $row['deviations'], true);
            if ($previous !== false) {
                $row['deviations'][$previous] = $deviation;
            } elseif (!in_array($deviation, $row['deviations'], true)) {
                $row['deviations'][] = $deviation;
            }
        }
    }

    private function recover(): array
    {
        $this->withdraw();
        $before = $this->state['records'];
        $this->state['records'] = array_filter($before, static fn($row) => $row['phase'] !== 'Deleting');
        if ($before !== $this->state['records']) {
            $this->saveDeclaration();
        }
        $risks = $this->risks();
        if (!$risks) {
            $this->store->hint->set(['ready' => true] + $this->store->hint->get());
        }
        return compact('risks');
    }

    public function inspectCycle(): void
    {
        if ($this->execute('inspect', (object)[])['failure']) {
            throw new RuntimeException('Incomplete inspection');
        }
        if (!$this->needsRebind()) {
            return;
        }
        try {
            $result = $this->execute('rebind', (object)[]);
            if ($result['risks'] || $this->outage) {
                throw new RuntimeException('Incomplete recalculation');
            }
        } catch (Throwable $error) {
            $this->store->locked(function () {
                $hint = $this->store->hint;
                $hint->set(['failure' => 'EvidenceIncomplete', 'token' => null] + $hint->get());
                return [];
            });
            throw $error;
        }
    }

    private function inspect(): array
    {
        $failure = 'EvidenceIncomplete';
        try {
            $this->recover();
            $view = $this->observe(true, true);
            if (!$this->outage && $view['changeToken'] !== null && !$view['risks']) {
                $failure = null;
            }
            return ['risks' => $view['risks'], 'failure' => $failure];
        } catch (PfUnavailable $error) {
            $this->outage = true;
            throw $error;
        } finally {
            $hint = $this->store->hint->get();
            if ($this->outage) {
                $hint['outage'] = [];
                foreach ($this->state['records'] as $key => $row) {
                    if ($row['phase'] === 'Active' && !$row['withdraw'] && !RetryDelay::due($row)) {
                        $hint['outage'][$key] = RetryDelay::identity($row);
                    }
                }
            } elseif (!$failure && !empty($hint['outage'])) {
                foreach ($this->state['records'] as $key => $row) {
                    if (isset($row['retry']) && $row['phase'] === 'Active' && !$row['withdraw']
                        && ($hint['outage'][$key] ?? null) === RetryDelay::identity($row)) {
                        $this->early[$key] = $row;
                    }
                }
                unset($hint['outage']);
            }
            if ($failure) {
                $hint['token'] = null;
            }
            $this->store->hint->set(['checkedAt' => gmdate('c'), 'failure' => $failure] + $hint);
        }
    }

    private function observe(bool $readOnly, bool $inspection = false): array
    {
        $pf = $facts = $local = null;
        if ($readOnly) {
            try {
                $local = $this->localAddresses();
            } catch (Throwable) {
                // Independent of ingress evidence.
            }
            try {
                $facts = $this->interfaceFacts();
            } catch (Throwable) {
                // A known local target remains actionable even without ingress data.
            }
        } else {
            try {
                $facts = $this->withdraw();
                $local = $facts['local'] ?? null;
                if (!$this->state['records']) {
                    $facts = $this->interfaceFacts();
                    $local = $this->localAddresses();
                }
            } catch (Throwable) {
                $this->blocked = true;
                $this->state = $this->store->mappings(true);
            }
        }
        try {
            $pf = $this->samplePf();
            if (!$readOnly || $inspection) {
                try {
                    $this->captureIncident($pf, observation: true);
                } catch (Throwable) {
                    $this->withdraw(null, !StateStore::markers($this->lock));
                    $this->state = $this->store->mappings(true);
                    $pf = $this->samplePf();
                    // Do not loop on a changing anchor. Hand new findings to the next worker.
                    try {
                        $this->captureIncident($pf, !StateStore::markers($this->lock), allowKnown: true, observation: true);
                    } catch (Throwable $error) {
                        if ($this->saveFailed) {
                            // No worker can reconstruct an incomplete handoff. Shrink while the plan is still known.
                            $this->withdraw(null, false);
                        } else {
                            $this->store->promptInspection();
                        }
                        throw $error;
                    }
                }
            }
        } catch (Throwable) {
            $this->blocked = true;
            $this->state = $this->store->mappings(true);
        }
        if ($facts && $this->binding() !== $facts['device']) {
            $facts = null;
        }
        $evidence = $facts && $local !== null && isset($pf['nat']) ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
        $available = $evidence ? StaticAllocation::plan($this->state, [], $this->state['records'], $evidence)['open'] : [];
        if ($pf) {
            $this->rememberOrphans($pf);
        }
        $pending = $this->unshared + StateStore::markers($this->lock);
        $runtimeKnown = !$pending && !$this->store->disabling();
        $mappings = [];
        foreach ($this->state['records'] as $key => $row) {
            $localTarget = in_array($row['entry']['targetAddress'], $local ?? [], true);
            $report = $pf['reports'][$key] ?? null;
            $result = $report['runtime']['result'] ?? 'Unknown';
            if ($result === 'Different' || ($result === 'Missing' && $report['runtime']['rules'])) {
                $result = 'Mismatch';
            } elseif ($result === 'Match') {
                if ($localTarget || $report['conflict'] === 'AdminConflict') {
                    $result = 'Mismatch';
                } elseif (!$facts || $local === null || $report['conflict'] === 'Unknown') {
                    $result = 'Unknown';
                    $runtimeKnown = false;
                } elseif ($facts['device'] !== $row['device'] || !in_array($row['entry']['externalAddress'], $facts['addresses'], true)) {
                    $result = 'Mismatch';
                }
            }
            $violation = $row['phase'] === 'Active' && $row['result'] === 'Succeeded'
                && ($localTarget || ($report['conflict'] ?? null) === 'AdminConflict');
            if ($violation || $result === 'Mismatch' || (!empty($report['runtime']['rules'])
                && ($row['phase'] !== 'Active' || $row['result'] !== 'Succeeded' || $row['withdraw']))) {
                $this->blocked = true;
            }
            $reasons = array_values(array_filter([$row['reason']]));
            if (isset($pending[$key])) {
                $reasons = array_values(array_unique([$pending[$key]['reason'] ?? 'VerifyFailed', 'RecoveryBlocked']));
                $row['deviations'] = $pending[$key]['deviations'];
            }
            $waiting = [];
            if (StaticAllocation::waiting($row)) {
                $reason = $localTarget ? 'LocalDenied' : StaticAllocation::eligibility($this->state, $row['entry'], $evidence);
                if ($reason === 'EvidenceIncomplete') {
                    $runtimeKnown = false;
                } elseif ($reason === 'LocalDenied') {
                    $this->blocked = true;
                }
                $reasons = $reason ? [$reason] : $reasons;
                if (isset($available[$key])) {
                    $reasons = [];
                } elseif ($row['endpointVersion'] === null && in_array($reason, [null, 'AdminConflict'], true)) {
                    $reasons = [$reason ?? 'CapacityExceeded'];
                    $waiting['waiting'] = [['address' => $row['entry']['externalAddress'], 'reason' => $reasons[0]]];
                }
            }
            $mappings[] = $waiting + [
                'mapping' => $row['entry'], 'mappingVersion' => $row['mappingVersion'],
                'baseRevision' => $row['baseRevision'], 'phase' => $row['phase'],
                'reasons' => $reasons, 'deviations' => $row['deviations'],
                'endpoints' => $row['endpointVersion'] === null ? [] : [[
                    'address' => $row['entry']['externalAddress'], 'category' => StaticPolicy::category($row['entry']['externalAddress']),
                    'endpointVersion' => $row['endpointVersion'], 'reasons' => $result === 'Unknown' ? ['EvidenceIncomplete'] : $report['reasons'],
                    'commit' => ['result' => $row['result'], 'appliedAt' => $row['appliedAt']],
                    'runtime' => ['result' => $result, 'checkedAt' => $result === 'Unknown' ? null : $report['runtime']['checkedAt']],
                ]],
            ];
        }
        if (!($pf['complete'] ?? false)) {
            $this->blocked = true;
        }
        $complete = !$this->blocked && ($pf['complete'] ?? false);
        $view = [
            'changeToken' => null, 'mappings' => $mappings, 'risks' => $this->risks(),
            'protection' => $this->protection(),
            'coverage' => ['declarations' => true, 'runtime' => $complete && $runtimeKnown,
                'risks' => $complete, 'reasons' => $complete && $runtimeKnown ? [] : ['EvidenceIncomplete']],
        ];
        $sample = $view;
        foreach ($sample['mappings'] as &$mapping) {
            foreach ($mapping['endpoints'] as &$endpoint) {
                unset($endpoint['runtime']['checkedAt']);
            }
        }
        unset($mapping, $endpoint);
        unset($facts['observedAt'], $facts['local']);
        $view['changeToken'] = $this->store->hint->sample($this->state['revision'], 'runtime',
            $complete && $runtimeKnown && !$pending && $facts && $local && empty($this->state['policyUnreadable'])
                ? [$sample, $facts, $local, array_column($pf['reports'], 'conflict')] : null);
        return $view;
    }

    private function result(string $id, string $operation, string $outcome, ?string $reason = null,
        array $effects = [], ?string $acceptedVersion = null): array
    {
        // Only a confirmed admission may use a version allocated during this batch.
        $version = $outcome === 'Accepted' ? $acceptedVersion : ($this->priorVersions['@' . $id] ?? null);
        return ['mappingId' => $id, 'mappingVersion' => $version, 'operation' => $operation,
            'outcome' => $outcome, 'reason' => $reason, 'effects' => $effects];
    }

    private function assertOpen(array $records, array $pf): void
    {
        if ($this->outage || $this->protectedGateway() || StateStore::markers($this->lock)) {
            throw new RuntimeException('Recovery blocked');
        }
        $device = $this->device(array_column(array_column($records, 'entry'), 'externalAddress'));
        $local = $this->localAddresses();
        foreach ($records as $key => $row) {
            $item = $row['entry'];
            if (($this->state['records'][$key] ?? null) !== $row
                || !in_array($row['result'], ['Pending', 'Succeeded'], true)
                || in_array($item['targetAddress'], $local, true)
                || StaticPolicy::denial((object)$item, $this->state) || $row['device'] !== $device || $row['phase'] !== 'Active' || $row['withdraw']
                || DnatConflict::inspect($pf['nat'], $device, $item['externalAddress'], $item['externalPort']) !== 'Clear') {
                throw new RuntimeException('Cannot confirm authorization');
            }
        }
    }

    /** One synchronous recheck. Never write the tentative success over a newer database. */
    private function open(string $key, array $row, array &$effects = []): bool
    {
        $this->state['records'][$key] = $row;
        $this->saveDeclaration();
        $effects = ['MappingSaved', 'OpeningStarted', 'RevisionAdvanced'];
        $expected = null;
        $executed = false;
        try {
            $pf = $this->read(unexecuted: $key);
            $wanted = $pf['live'] + [$key => $row];
            foreach ($pf['reports'] as $k => $report) {
                if ($report['runtime']['rules'] && !isset($pf['live'][$k])) {
                    throw new RuntimeException('Drift during open');
                }
            }
            $this->assertOpen($wanted, $pf);
            StaticAnchor::load($wanted, $this->lock, $executed, $this->store->disabling(...));
            $this->assertOpen($wanted, $this->verify($wanted));
            $this->state['records'][$key]['result'] = 'Succeeded';
            unset($this->state['records'][$key]['retry']);
            $this->state['records'][$key]['appliedAt'] = gmdate('c');
            $this->state['records'][$key]['confirming'] = true;
            $expected = $this->state;
            // saveDeclaration performs one independent confirmation on a lost commit reply.
            $this->saveDeclaration();
            $confirmed = array_replace($wanted, [$key => $this->state['records'][$key]]);
            $this->assertOpen($confirmed, $this->verify($confirmed));
            $this->state['records'][$key]['confirming'] = false;
            try {
                $this->persist();
            } catch (Throwable) {
                $released = $this->state;
                $released['revision'] = (string)((int)$released['revision'] + 1);
                try {
                    $this->state = $this->store->mappings();
                } catch (Throwable) {
                    // The original success is certain. A later reader decides by the durable guard.
                    $this->state['revision'] = null;
                    $this->blocked = true;
                    $effects[] = 'CommitSaved';
                    return false;
                }
                if ($this->state !== $released) {
                    throw new RuntimeException('Release unconfirmed');
                }
            }
            $confirmed[$key] = $this->state['records'][$key];
            $this->assertOpen($confirmed, $this->verify($confirmed));
            return true;
        } catch (Throwable) {
            $this->halt = true;
            try {
                $this->state = $this->store->mappings();
                $current = $this->state['records'][$key] ?? null;
                if (!$current || $current['endpointVersion'] !== $row['endpointVersion']) {
                    throw new RuntimeException('Attempt changed');
                }
                if ($current['result'] === 'Succeeded' && !in_array($current['phase'], ['Stopped', 'Deleting'], true)) {
                    $this->state['records'][$key]['phase'] = 'Stopped';
                    $this->state['records'][$key]['reason'] = 'RecoveryBlocked';
                    $this->state['records'][$key]['withdraw'] = true;
                    $this->persist();
                    $effects[] = 'RecoveryBlocked';
                }
                $this->withdraw(null, true, $executed ? null : $key);
                $effects[] = 'WithdrawalVerified';
                if ($executed && $expected === null && !$this->outage && !$this->protectedGateway()
                    && $this->state['records'][$key]['result'] === 'Failed') {
                    $this->halt = false;
                }
            } catch (Throwable $error) {
                if ($expected !== null) {
                    $this->markStops([$key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + self::restriction($row)]);
                }
                // Under the same exclusive lock, remove our attempt even on a storage outage.
                $this->state['records'][$key]['withdraw'] = true;
                $this->withdraw(null, false);
                $effects[] = 'WithdrawalVerified';
                throw $error;
            }
            return false;
        }
    }

    private function plan(array $new, array $prior, array $restore = []): array
    {
        try {
            $facts = $this->interfaceFacts();
            $facts['local'] = $this->localAddresses();
            $facts['nat'] = $this->read()['nat'];
        } catch (Throwable $error) {
            if (!$new && !$restore) {
                throw $error;
            }
            $facts = null;
        }
        return StaticAllocation::plan($this->state, $new, $prior, $facts, $this->early, $restore);
    }

    private static function ordinaryMissing(array $report): bool
    {
        $rules = $report['runtime']['rules'];
        // PfObservation reports Missing only after exact comparison and ownership checks.
        return $report['runtime']['result'] === 'Missing' && ($report['anchorRisk'] ?? true) === false
            && (!$rules || (count($rules) === 1 && $rules[0]['kind'] === 'Rdr'));
    }

    private function repair(): void
    {
        foreach (array_keys($this->state['records']) as $key) {
            $row = $this->state['records'][$key];
            if ($row['phase'] !== 'Active' || $row['result'] !== 'Succeeded' || $row['withdraw']
                || $row['confirming'] || (!isset($this->early[$key]) && !RetryDelay::due($row)) || $this->protectedGateway()) {
                continue;
            }
            $pf = $this->read();
            $report = $pf['reports'][$key];
            if (!self::ordinaryMissing($report) || $report['conflict'] !== 'Clear') {
                continue;
            }
            foreach ($pf['reports'] as $other => $evidence) {
                if ($other !== $key && $evidence['runtime']['rules'] && !isset($pf['live'][$other])) {
                    throw new RuntimeException('Concurrent drift during repair');
                }
            }
            $wanted = $pf['live'] + [$key => $row];
            $this->assertOpen($wanted, $pf);
            $this->store->hint->sample($this->state['revision'], 'runtime', null);
            $executed = false;
            try {
                StaticAnchor::load($wanted, $this->lock, $executed, $this->store->disabling(...));
                $this->assertOpen($wanted, $this->verify($wanted));
            } catch (Throwable $error) {
                if (!$executed) {
                    throw $error;
                }
                // Do not keep a newly restored pair whose post-load authorization was not verified.
                $this->state['records'][$key]['withdraw'] = true;
                try {
                    $this->persist();
                } catch (Throwable $storage) {
                    $this->markStops([$key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + self::restriction($row)]);
                    $this->withdraw(null, false);
                    throw $storage;
                }
                $this->withdraw();
                $current = $this->state['records'][$key];
                $pf = $this->read();
                if ($current['phase'] !== 'Active' || $current['withdraw'] || $this->protectedGateway() || $this->outage) {
                    return;
                }
                if (self::ordinaryMissing($pf['reports'][$key]) && $pf['reports'][$key]['conflict'] === 'Clear') {
                    $this->assertOpen($pf['live'] + [$key => $current], $pf);
                    continue;
                }
                throw $error;
            }
            if (isset($row['retry'])) {
                unset($this->state['records'][$key]['retry']);
                $this->saveDeclaration();
            }
        }
    }

    /** Always runs under a fresh operation lock, never as part of the original receipt. */
    private function rebindOnce(): array
    {
        try {
            return $this->rebind();
        } finally {
            $this->early = [];
        }
    }

    private function rebind(): array
    {
        $this->withdraw();
        $this->early = array_filter($this->early, fn($row, $key) => ($this->state['records'][$key] ?? null) === $row,
            ARRAY_FILTER_USE_BOTH);
        if ($this->outage || $this->protectedGateway()) {
            return ['risks' => $this->risks()];
        }
        if ($this->missing || $this->early) {
            $this->repair();
            if ($this->outage || $this->protectedGateway()) {
                return ['risks' => $this->risks()];
            }
        }
        $plan = $this->plan([], $this->state['records']);
        foreach ($plan['open'] as $key => $_) {
            $row = $this->state['records'][$key];
            if (!StaticAllocation::waiting($row, ($this->early[$key] ?? null) === $row) || $this->protectedGateway()) {
                continue;
            }
            $item = $row['entry'];
            $device = $this->device([$item['externalAddress']]);
            if (in_array($item['targetAddress'], $this->localAddresses(), true)
                || DnatConflict::inspect($this->read()['nat'], $device, $item['externalAddress'], $item['externalPort']) !== 'Clear') {
                continue;
            }
            $row['device'] = $device;
            $row['phase'] = 'Active';
            $row['result'] = 'Pending';
            $row['reason'] = $row['appliedAt'] = null;
            $row['endpointVersion'] = (string)((int)$this->state['revision'] + 1);
            if (!$this->open($key, $row) && ($this->halt || $this->blocked)) {
                break;
            }
        }
        return ['risks' => $this->risks()];
    }

    private function admit(object $op, string $base, array $plan, array $restore): array
    {
        $intent = $op->intent;
        $item = $op->mapping;
        $id = $item->mappingId;
        if ($this->outage || $this->protectedGateway()) {
            return $this->result($id, $intent, 'Rejected', 'ExecutionBlocked');
        }
        $key = '@' . $id;
        if (isset($plan['denied'][$key])) {
            return $this->result($id, $intent, 'Rejected', $plan['denied'][$key]);
        }
        if ($intent === 'Restore') {
            if (!isset($restore[$key]) || isset($this->residual[$key]) || $restore[$key] !== $this->state['records'][$key]['entry']
                || $this->state['records'][$key]['withdraw'] || $this->risks()) {
                return $this->result($id, $intent, 'Rejected', 'PendingOperation');
            }
            $item = (object)$restore[$key];
        }
        if (empty($item->metadata)) {
            unset($item->metadata);
        }
        if (in_array($item->targetAddress, $this->localAddresses(), true)) {
            return $this->result($id, $intent, 'Rejected', 'LocalDenied');
        }
        try {
            $wait = null;
            $facts = $this->interfaceFacts();
            if (!in_array($item->externalAddress, $facts['addresses'], true)) {
                if ($intent !== 'Restore') {
                    return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
                }
                $wait = $facts['link'] === 'Down' ? 'LinkDown' : 'NoAddress';
            }
            $device = $facts['device'];
            if (!$this->state['registerAnchors'] || $this->store->snapshot()['revision'] !== $this->state['revision']) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
        }
        try {
            $pf = $this->read();
        } catch (Throwable) {
            $this->blockBatch();
            return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
        }
        if ($intent === 'Restore' && !empty($pf['reports'][$key]['runtime']['rules'])) {
            return $this->result($id, $intent, 'Rejected', 'PendingOperation');
        }
        $conflict = DnatConflict::inspect($pf['nat'], $device, $item->externalAddress, $item->externalPort);
        if ($conflict !== 'Clear') {
            return $this->result($id, $intent, 'Rejected', $conflict === 'AdminConflict' ? $conflict : 'EvidenceIncomplete');
        }
        $version = (string)((int)$this->state['revision'] + 1);
        $row = [
            'entry' => (array)$item, 'baseRevision' => $base, 'mappingVersion' => $version,
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [], 'confirming' => false,
            'endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null,
        ];
        if ($wait || !isset($plan['open'][$key])) {
            $row['phase'] = $wait ? 'Paused' : 'Active';
            $row['reason'] = $wait ?? 'CapacityExceeded';
            $this->state['records'][$key] = $row;
            $this->saveDeclaration();
            return $this->result($id, $intent, 'Accepted', $row['reason'], ['MappingSaved', 'RevisionAdvanced'], $version);
        }
        $row['endpointVersion'] = $version;
        $row['device'] = $device;
        $row['result'] = 'Pending';
        $effects = [];
        try {
            $success = $this->open($key, $row, $effects);
        } catch (Throwable $error) {
            if (!$effects) {
                throw $error;
            }
            $this->blockBatch();
            $success = false;
        }
        if ($this->state['revision'] !== null && ($this->state['records'][$key]['result'] ?? null) === 'Succeeded') {
            $effects[] = 'CommitSaved';
        }
        return $this->result($id, $intent, 'Accepted', $success ? null : 'VerifyFailed', $effects, $version);
    }

    private function blockBatch(): void
    {
        $this->blocked = true;
        try {
            $this->state = $this->store->mappings(true);
        } catch (Throwable) {
            // Preserve earlier results even when no fresh revision is available.
            $this->state['revision'] = null;
        }
    }

    private function apply(object $body): array
    {
        $this->priorVersions = array_map(static fn($row) => $row['mappingVersion'], $this->state['records']);
        $prior = $this->state['records'];
        $results = $new = $restore = $versions = [];
        foreach ($body->upsert as $op) {
            $key = '@' . $op->mapping->mappingId;
            if ($op->intent === 'Create' && !isset($prior[$key])) {
                $new[$key] = (array)$op->mapping;
            } elseif ($op->intent === 'Restore' && ($prior[$key]['phase'] ?? null) === 'Stopped'
                && !$prior[$key]['withdraw'] && !$prior[$key]['confirming'] && $prior[$key]['result'] !== 'Pending'
                && !$this->existing($op)) {
                $restore[$key] = $prior[$key]['entry'];
            }
        }
        $this->followUp = (bool)($new || $restore || $body->delete);
        $registered = $verified = false;
        try {
            foreach ($body->delete as $id) {
                $key = '@' . $id;
                if (isset($this->state['records'][$key])) {
                    $versions[$key] = $this->state['records'][$key]['mappingVersion'];
                    $this->state['records'][$key]['phase'] = 'Deleting';
                    $this->state['records'][$key]['withdraw'] = true;
                }
            }
            if ($body->delete) {
                $this->saveDeclaration((bool)$versions);
                $registered = true;
            }
            if ($this->followUp) {
                $this->withdraw();
            }
            $verified = true;
            foreach ($body->delete as $id) {
                unset($this->state['records']['@' . $id]);
            }
            if ($versions) {
                $this->saveDeclaration();
            }
        } catch (Throwable) {
            $this->blockBatch();
        }
        foreach ($body->delete as $id) {
            $version = $versions['@' . $id] ?? null;
            $effects = $registered ? ['RevisionAdvanced'] : [];
            if ($registered && $version !== null) {
                $effects[] = 'RecoveryBlocked';
            }
            if ($verified) {
                $effects[] = 'WithdrawalVerified';
                if (!$this->blocked && $version !== null) {
                    $effects[] = 'DeclarationRemoved';
                }
            }
            $results[] = $this->blocked
                ? $this->result($id, 'Delete', 'Unknown', 'PendingOperation', $effects)
                : $this->result($id, 'Delete', 'Deleted', null, $effects);
        }
        $plan = ($new || $restore) && !$this->blocked ? $this->plan($new, $prior, $restore) : [];
        foreach ($body->upsert as $op) {
            $item = $op->mapping;
            if ($this->halt || $this->blocked || $this->stopped() || !empty($this->state['policyUnreadable'])) {
                $results[] = $this->result($item->mappingId, $op->intent, 'Rejected', 'ExecutionBlocked');
                continue;
            }
            try {
                $results[] = $this->existing($op) ?? $this->admit($op, $body->expectedRevision, $plan, $restore);
            } catch (Throwable) {
                $this->blockBatch();
                $results[] = $this->result($item->mappingId, $op->intent, 'Unknown', 'EvidenceIncomplete');
            }
        }
        return ['results' => $results, 'risks' => $this->risks()];
    }
}
