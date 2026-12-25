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
    private bool $handlingDrift = false;

    public function __construct(private StateStore $store)
    {
    }

    private function protectedGateway(): bool
    {
        $signal = RestoreAudit::latest();
        if ($signal && $signal !== $this->state['audit']) {
            $this->recoverStop(true, $signal);
        }
        return $this->state['incidents'] || $this->state['rollbackId'] || empty($this->store->hint->get()['ready']);
    }

    public function acknowledgeRollback(string $revision, string $event): array
    {
        $incident = false;
        try {
            return $this->store->locked(function ($lock) use ($revision, $event, &$incident) {
                $this->lock = $lock;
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
                    $this->captureIncident($pf);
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
            $this->lock = $lock;
            $this->outage = false;
            if ($action !== 'rebind') {
                $this->early = [];
            }
            $this->followUp = in_array($action, ['observe', 'inspect'], true);
            $this->missing = $this->halt = $this->blocked = false;
            try {
                $this->state = $this->store->mappings();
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
                    $this->recoverStop();
                } catch (Throwable $error) {
                    if ($action !== 'observe') {
                        throw $error;
                    }
                    $this->blocked = true;
                    $this->state = $this->store->mappings();
                    return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $this->observe(true);
                }
            }
            if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
                $response = ['error' => ['code' => 'RevisionConflict']];
            } else {
                $response = match ($action) {
                    'check' => $this->check($body->candidates),
                    'observe', 'mappings' => $this->observe($action === 'mappings'),
                    'apply' => $this->apply($body),
                    'rebind' => $this->rebindOnce(),
                    'recover' => $this->recover(),
                    'inspect' => $this->inspect(),
                };
            }
            return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $response;
        });
    }

    /** Console only. A preview never consumes a recovery marker or writes PF. */
    public function configure(array $config, bool $preview): array
    {
        return $this->store->locked(function ($lock) use ($config, $preview) {
            $this->lock = $lock;
            $this->missing = $this->followUp = $this->halt = $this->blocked = false;
            $this->state = $this->store->mappings();
            if ($config['revision'] !== $this->state['revision']) {
                throw new \DomainException('Stale revision');
            }
            if ($this->state['records'] && $config['interface'] !== $this->state['interface']) {
                throw new \DomainException('Clear declarations before changing interface');
            }
            if (!$preview) {
                $this->recoverStop();
                if ($config['revision'] !== $this->state['revision']) {
                    throw new \DomainException('Revision advanced during recovery');
                }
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
            $this->lock = $lock;
            $this->followUp = $this->halt = $this->blocked = false;
            $this->state = $this->store->mappings();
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
            $pending = StateStore::markers($this->lock);
            if ($this->state['rollbackId']) {
                $pending['rollback'] = ['audit' => $this->state['audit'], 'rollbackId' => $this->state['rollbackId']];
            }
            if ($this->state['incidents']) {
                $pending['incidents'] = ($pending['incidents'] ?? []) + $this->state['incidents'];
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
            $marker = json_encode($pending, JSON_THROW_ON_ERROR);
            if (!rewind($this->lock) || fwrite($this->lock, $marker) !== strlen($marker)
                || !ftruncate($this->lock, strlen($marker)) || !fflush($this->lock)) {
                throw new RuntimeException('Stop marker write failed');
            }
        } catch (Throwable) {
            syslog(LOG_CRIT, 'Cannot share stop marker. Isolate gateway immediately.');
        }
    }

    private function recoverStop(bool $manual = false, ?string $signal = null, bool $retry = false): void
    {
        $pending = StateStore::markers($this->lock);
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
        unset($pending['incidents']);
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

    /** Only a new Create can proceed to admission. Existing identity takes precedence over policy. */
    private function existing(object $op): ?array
    {
        $item = $op->mapping;
        $id = $item->mappingId;
        $key = '@' . $id;
        $old = $this->state['records'][$key] ?? null;
        if (!$old) {
            return $op->intent === 'Update' ? $this->result($id, 'Update', 'Rejected', 'NotFound') : null;
        }
        $entry = $old['entry'];
        $candidate = (array)$item;
        $metadata = $entry['metadata'] ?? [];
        unset($entry['metadata'], $candidate['metadata']);
        ksort($entry);
        ksort($candidate);
        if ($candidate !== $entry) {
            return $this->result($id, $op->intent, 'Rejected', 'IdMismatch');
        }
        if ($old['phase'] === 'Deleting') {
            return $this->result($id, $op->intent, 'Rejected', 'PendingOperation');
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
        if (StateStore::markers($this->lock)) {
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
                $this->state = $this->store->mappings();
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
            $this->store->hint->sample($this->state['revision'], $part, $data);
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
    private function captureIncident(array $pf, bool $save = true, ?array $tasks = null): void
    {
        $changes = [];
        foreach ($pf['reports'] as $key => $report) {
            $row = $this->state['records'][$key];
            $rules = $report['runtime']['rules'];
            if (($tasks !== null && !isset($tasks[$key])) || !$rules || isset($pf['live'][$key])
                || self::ordinaryMissing($report) || $report['runtime']['result'] === 'Unknown') {
                continue;
            }
            $reason = $this->incident($row, $rules) ?? 'VerifyFailed';
            if ($row['phase'] !== 'Deleting') {
                $row['phase'] = 'Stopped';
                $row['reason'] = $reason;
            }
            $row['withdraw'] = true;
            self::deviations($row, $rules);
            $changes[$key] = self::restriction($row);
            $this->state['records'][$key] = $row;
        }
        if (!$changes) {
            return;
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

    private function incident(array $row, array $rules): ?string
    {
        $item = $row['entry'];
        $reason = null;
        foreach ($rules as $rule) {
            if ($rule['kind'] !== 'Rdr') {
                continue;
            }
            if ($rule['destinationPort'] !== $item['externalPort']) {
                $reason = 'PortViolation';
                break;
            }
            if ($rule['destination'] !== $item['externalAddress'] || $rule['device'] !== $row['device']) {
                $reason = 'IsolationViolation';
            }
        }
        if (!$reason) {
            return null;
        }
        $event = [
            'reason' => $reason, 'mappingId' => $item['mappingId'], 'mappingVersion' => $row['mappingVersion'],
            'endpointVersion' => $row['endpointVersion'], 'expected' => ['device' => $row['device'],
                'address' => $item['externalAddress'], 'port' => $item['externalPort']], 'observed' => $rules,
        ];
        $this->state['incidents'] += StateStore::markers($this->lock)['incidents'] ?? [];
        if (!in_array($event, $this->state['incidents'], true)) {
            $this->state['incidents'][bin2hex(random_bytes(16))] = $event;
        }
        return $reason;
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
        $keep = [];
        // A matching name cannot establish an exclusive reservation before activation.
        $removeForeign = $tasks === null && $this->state['registerAnchors']
            && !empty($pf['hooks']) && !empty($pf['removable']);
        $load = $removeForeign;
        foreach ($pf['reports'] as $key => $report) {
            $row = $this->state['records'][$key];
            $rules = $report['runtime']['rules'];
            $localTarget = in_array($row['entry']['targetAddress'], $local, true);
            if ($tasks !== null && !isset($tasks[$key])) {
                if ($rules) {
                    if ($localTarget || !isset($pf['live'][$key]) || $row['phase'] !== 'Active' || $row['result'] !== 'Succeeded'
                        || $report['conflict'] === 'AdminConflict' || StaticPolicy::denial((object)$row['entry'], $this->state)) {
                        throw new RuntimeException('Unsafe unrelated rule');
                    }
                    $keep[$key] = $row;
                }
                continue;
            }
            foreach ($this->state['incidents'] as $event) {
                if ($event['mappingId'] === $row['entry']['mappingId']
                    && $event['mappingVersion'] === $row['mappingVersion']
                    && $event['endpointVersion'] === $row['endpointVersion']
                    && !in_array($row['phase'], ['Stopped', 'Deleting'], true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = $event['reason'];
                    $row['withdraw'] = true;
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
                $incident = $this->incident($row, $rules);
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
                } elseif ($current) {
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
                    if ($changes) {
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
            if ($rule['kind'] !== 'Rdr') {
                continue;
            }
            $deviation = [
                'address' => $rule['destination'], 'endpointVersion' => $row['endpointVersion'],
                'protocol' => 'TCP', 'externalPort' => $rule['destinationPort'],
                'targetAddress' => $rule['translation']['address'], 'targetPort' => $rule['translation']['port'],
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
                $this->state = $this->store->mappings();
            }
        }
        try {
            $pf = $this->samplePf();
            if (!$readOnly || $inspection) {
                try {
                    $this->captureIncident($pf);
                } catch (Throwable) {
                    $this->withdraw(null, !StateStore::markers($this->lock));
                    $this->state = $this->store->mappings();
                    $pf = $this->samplePf();
                }
            }
        } catch (Throwable) {
            $this->blocked = true;
            $this->state = $this->store->mappings();
        }
        if ($facts && $this->binding() !== $facts['device']) {
            $facts = null;
        }
        $evidence = $facts && $local !== null && isset($pf['nat']) ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
        $available = $evidence ? StaticAllocation::plan($this->state, [], $this->state['records'], $evidence)['open'] : [];
        $pending = StateStore::markers($this->lock);
        $runtimeKnown = !$pending;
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
            'protection' => ['complete' => false, 'emergencyDisabled' => null, 'retiring' => null,
                'incidents' => StateStore::publicIncidents($this->state['incidents'] + ($pending['incidents'] ?? []))],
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
            $complete && $runtimeKnown && !$pending && $facts && $local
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
            StaticAnchor::load($wanted, $this->lock, $executed);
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

    private function plan(array $new, array $prior): array
    {
        try {
            $facts = $this->interfaceFacts();
            $facts['local'] = $this->localAddresses();
            $facts['nat'] = $this->read()['nat'];
        } catch (Throwable $error) {
            if (!$new) {
                throw $error;
            }
            $facts = null;
        }
        return StaticAllocation::plan($this->state, $new, $prior, $facts, $this->early);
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
                StaticAnchor::load($wanted, $this->lock, $executed);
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

    private function create(object $item, string $base, array $plan): array
    {
        $id = $item->mappingId;
        if ($this->outage || $this->protectedGateway()) {
            return $this->result($id, 'Create', 'Rejected', 'ExecutionBlocked');
        }
        $key = '@' . $id;
        if (isset($plan['denied'][$key])) {
            return $this->result($id, 'Create', 'Rejected', $plan['denied'][$key]);
        }
        if (empty($item->metadata)) {
            unset($item->metadata);
        }
        if (in_array($item->targetAddress, $this->localAddresses(), true)) {
            return $this->result($id, 'Create', 'Rejected', 'LocalDenied');
        }
        try {
            $device = $this->device([$item->externalAddress]);
        } catch (Throwable) {
            return $this->result($id, 'Create', 'Rejected', 'EvidenceIncomplete');
        }
        $pf = $this->read();
        $conflict = DnatConflict::inspect($pf['nat'], $device, $item->externalAddress, $item->externalPort);
        if ($conflict !== 'Clear') {
            return $this->result($id, 'Create', 'Rejected', $conflict === 'AdminConflict' ? $conflict : 'EvidenceIncomplete');
        }
        $version = (string)((int)$this->state['revision'] + 1);
        $row = [
            'entry' => (array)$item, 'baseRevision' => $base, 'mappingVersion' => $version,
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [], 'confirming' => false,
            'endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null,
        ];
        if (!isset($plan['open'][$key])) {
            $row['reason'] = 'CapacityExceeded';
            $this->state['records'][$key] = $row;
            $this->saveDeclaration();
            return $this->result($id, 'Create', 'Accepted', 'CapacityExceeded', ['MappingSaved', 'RevisionAdvanced'], $version);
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
        return $this->result($id, 'Create', 'Accepted', $success ? null : 'VerifyFailed', $effects, $version);
    }

    private function blockBatch(): void
    {
        $this->blocked = true;
        try {
            $this->state = $this->store->mappings();
        } catch (Throwable) {
            // Preserve earlier results even when no fresh revision is available.
            $this->state['revision'] = null;
        }
    }

    private function apply(object $body): array
    {
        $this->priorVersions = array_map(static fn($row) => $row['mappingVersion'], $this->state['records']);
        $prior = $this->state['records'];
        $results = $new = $versions = [];
        foreach ($body->upsert as $op) {
            $key = '@' . $op->mapping->mappingId;
            if ($op->intent === 'Create' && !isset($prior[$key])) {
                $new[$key] = (array)$op->mapping;
            }
        }
        $this->followUp = (bool)($new || $body->delete);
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
        $plan = $new && !$this->blocked ? $this->plan($new, $prior) : [];
        foreach ($body->upsert as $op) {
            $item = $op->mapping;
            if ($this->halt || $this->blocked) {
                $results[] = $this->result($item->mappingId, $op->intent, 'Rejected', 'ExecutionBlocked');
                continue;
            }
            try {
                $results[] = $this->existing($op) ?? $this->create($item, $body->expectedRevision, $plan);
            } catch (Throwable) {
                $this->blockBatch();
                $results[] = $this->result($item->mappingId, $op->intent, 'Unknown', 'EvidenceIncomplete');
            }
        }
        return ['results' => $results, 'risks' => $this->risks()];
    }
}
