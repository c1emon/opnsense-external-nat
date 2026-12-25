<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

/** One exact IPv4 TCP endpoint per mapping in the static lab. */
final class MappingService
{
    private array $state;
    private $lock;
    private bool $halt = false;
    private bool $blocked = false;

    public function __construct(private StateStore $store)
    {
    }

    public function execute(string $action, object $body): array
    {
        return $this->store->locked(function ($lock) use ($action, $body) {
            $this->lock = $lock;
            $this->halt = $this->blocked = false;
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
            if ($action !== 'check') {
                $this->recoverStop();
            }
            if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
                $response = ['error' => ['code' => 'RevisionConflict']];
            } else {
                $response = match ($action) {
                    'check' => $this->check($body->candidates),
                    'observe' => $this->observe(),
                    'apply' => $this->apply($body),
                    'rebind' => $this->rebind(),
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
            $this->blocked = false;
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
            $this->saveDeclaration((bool)$affected);
            return ['committed' => true, 'affected' => $affected] + $this->finishWithdrawals(false);
        });
    }

    public function retryWithdrawals(): array
    {
        return $this->store->locked(function ($lock) {
            $this->lock = $lock;
            $this->blocked = false;
            $this->state = $this->store->mappings();
            $this->recoverStop();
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
        return !$this->halt && !$this->blocked && in_array('Paused', array_column($this->state['records'], 'phase'), true);
    }

    // The lock inode survives request workers, not reboot. On a storage outage
    // its only purpose is to bar reopening until SQLite confirms the stop.
    private function recoverStop(): void
    {
        $raw = stream_get_contents($this->lock, 256, 0);
        if ($raw === '') {
            return;
        }
        [$key, $version] = json_decode($raw, true, 3, JSON_THROW_ON_ERROR);
        $row = $this->state['records'][$key] ?? null;
        if (!$row || $row['endpointVersion'] !== $version) {
            throw new RuntimeException('Unresolved stop marker');
        }
        if ($row['phase'] === 'Active' && $row['result'] === 'Succeeded') {
            $this->state['records'][$key]['phase'] = 'Stopped';
            $this->state['records'][$key]['reason'] = 'RecoveryBlocked';
            $this->state['records'][$key]['withdraw'] = true;
            $this->persist();
        }
        if (!ftruncate($this->lock, 0)) {
            throw new RuntimeException('Cannot clear stop marker');
        }
    }

    private function denial(object $item): ?string
    {
        $old = $this->state['records']['@' . $item->mappingId] ?? null;
        if ($old) {
            $saved = $old['entry'];
            $candidate = (array)$item;
            ksort($saved);
            ksort($candidate);
            if ($saved !== $candidate) {
                return 'IdMismatch';
            }
        }
        return StaticPolicy::denial($item, $this->state);
    }

    private function check(array $items): array
    {
        $results = [];
        try {
            $local = RuntimeReader::localAddresses();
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
            if ($row['withdraw'] || $row['result'] === 'Pending') {
                $ids[] = $row['entry']['mappingId'];
            }
        }
        $risks = $ids ? [['scope' => 'Mappings', 'mappingIds' => $ids, 'reason' => 'PendingOperation', 'deviations' => []]] : [];
        if ($this->blocked) {
            $risks[] = ['scope' => 'Gateway', 'mappingIds' => [], 'reason' => 'EvidenceIncomplete', 'deviations' => []];
        }
        return $risks;
    }

    private function binding(): ?string
    {
        try {
            return InterfaceFacts::binding('/conf/config.xml', $this->state['interface'])['device'];
        } catch (Throwable) {
            return null;
        }
    }

    private function device(array $addresses): string
    {
        $facts = InterfaceFacts::current($this->state['interface']);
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
                    $this->withdraw(null, false);
                }
                throw $unconfirmed;
            }
            if ($this->state !== $expected) {
                throw $error;
            }
        }
    }

    private function read(): array
    {
        $pf = StaticAnchor::read($this->state['records']);
        if (!$pf['complete']) {
            throw new RuntimeException('Unclassified rules');
        }
        return $pf;
    }

    private function verify(array $wanted): array
    {
        $pf = $this->read();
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

    /** Only retain proven live pairs. Never require WAN readiness for a withdrawal. */
    private function withdraw(?array $tasks = null, bool $save = true): void
    {
        $pf = StaticAnchor::read($this->state['records']);
        $device = $tasks === null ? $this->binding() : null;
        try {
            $local = $pf['reports'] ? RuntimeReader::localAddresses() : [];
        } catch (Throwable) {
            // A read failure bars expansion but cannot establish a new violation.
            $local = [];
        }
        $before = $this->state;
        $keep = [];
        $load = false;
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
            if ($rules && (!isset($pf['live'][$key]) || $report['conflict'] === 'AdminConflict')) {
                if (!in_array($row['phase'], ['Deleting', 'Stopped'], true)) {
                    $row['phase'] = 'Stopped';
                    $row['reason'] = $report['conflict'] === 'AdminConflict' ? 'AdminConflict' : 'VerifyFailed';
                }
                $row['withdraw'] = true;
                foreach ($rules as $rule) {
                    if ($rule['kind'] === 'Rdr') {
                        $deviation = [
                            'address' => $rule['destination'], 'endpointVersion' => $row['endpointVersion'],
                            'protocol' => 'TCP', 'externalPort' => $rule['destinationPort'],
                            'targetAddress' => $rule['translation']['address'], 'targetPort' => $rule['translation']['port'],
                            'withdrawal' => 'Pending',
                        ];
                        $verified = array_replace($deviation, ['withdrawal' => 'Verified']);
                        $previous = array_search($verified, $row['deviations'], true);
                        if ($previous !== false) {
                            $row['deviations'][$previous] = $deviation;
                        } elseif (!in_array($deviation, $row['deviations'], true)) {
                            $row['deviations'][] = $deviation;
                        }
                    }
                }
            } elseif ($localTarget && in_array($row['phase'], ['Active', 'Paused'], true)) {
                $row['phase'] = 'Stopped';
                $row['reason'] = 'LocalDenied';
                $row['withdraw'] = true;
            } elseif ($device !== null && $device !== $row['device'] && $row['phase'] === 'Active'
                && $row['result'] === 'Succeeded') {
                $row['phase'] = 'Paused';
                $row['reason'] = 'BindingChanged';
                $row['withdraw'] = true;
            }
            if ($row['phase'] === 'Active' && !$row['withdraw'] && $row['result'] === 'Succeeded') {
                if (isset($pf['live'][$key])) {
                    $keep[$key] = $row;
                }
            } elseif ($rules) {
                $load = true;
                $row['withdraw'] = true;
            }
            $this->state['records'][$key] = $row;
        }
        if ($save && $before !== $this->state) {
            $this->persist();
        }
        if (!$pf['complete']) {
            throw new RuntimeException('Cannot safely replace unclassified rules');
        }
        if ($load) {
            StaticAnchor::load($keep, $this->lock);
            $this->verify($keep);
        }
        if (!$save) {
            return;
        }
        $before = $this->state;
        foreach ($this->state['records'] as $key => $row) {
            if ($tasks !== null && !isset($tasks[$key])) {
                continue;
            }
            if ($row['result'] === 'Pending') {
                $row['result'] = 'Failed';
                $row['reason'] ??= 'VerifyFailed';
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
    }

    private function observe(): array
    {
        $pf = null;
        try {
            $this->withdraw();
        } catch (Throwable) {
            $this->blocked = true;
            $this->state = $this->store->mappings();
        }
        $device = $this->binding();
        try {
            $pf = StaticAnchor::read($this->state['records']);
        } catch (Throwable) {
            $this->blocked = true;
        }
        if ($device === null || $this->binding() !== $device) {
            $device = null;
        }
        $mappings = [];
        foreach ($this->state['records'] as $key => $row) {
            $report = $pf['reports'][$key] ?? null;
            $result = $report['runtime']['result'] ?? 'Unknown';
            if ($result === 'Different' || ($result === 'Missing' && $report['runtime']['rules'])) {
                $result = 'Mismatch';
            } elseif ($result === 'Match' && $device !== $row['device']) {
                $result = $device === null ? 'Unknown' : 'Mismatch';
            }
            $reasons = array_values(array_filter([$row['reason']]));
            $mappings[] = [
                'mapping' => $row['entry'], 'mappingVersion' => $row['mappingVersion'],
                'baseRevision' => $row['baseRevision'], 'phase' => $row['phase'],
                'reasons' => $reasons, 'deviations' => $row['deviations'],
                'endpoints' => $row['endpointVersion'] === null ? [] : [[
                    'address' => $row['entry']['externalAddress'], 'category' => StaticPolicy::category($row['entry']['externalAddress']),
                    'endpointVersion' => $row['endpointVersion'], 'reasons' => $report['reasons'] ?? ['EvidenceIncomplete'],
                    'commit' => ['result' => $row['result'], 'appliedAt' => $row['appliedAt']],
                    'runtime' => ['result' => $result, 'checkedAt' => $report['runtime']['checkedAt'] ?? null],
                ]],
            ];
        }
        if (!($pf['complete'] ?? false)) {
            $this->blocked = true;
        }
        $complete = !$this->blocked && ($pf['complete'] ?? false);
        return [
            'changeToken' => null, 'mappings' => $mappings, 'risks' => $this->risks(),
            'protection' => ['complete' => false, 'emergencyDisabled' => null, 'retiring' => null, 'incidents' => []],
            'coverage' => ['declarations' => true, 'runtime' => $complete && $device !== null,
                'risks' => $complete, 'reasons' => $complete && $device !== null ? [] : ['EvidenceIncomplete']],
        ];
    }

    private function result(string $id, string $operation, string $outcome, ?string $reason = null,
        array $effects = [], ?string $version = null): array
    {
        return ['mappingId' => $id, 'mappingVersion' => $version, 'operation' => $operation,
            'outcome' => $outcome, 'reason' => $reason, 'effects' => $effects];
    }

    private function assertOpen(array $records, array $pf): void
    {
        $device = $this->device(array_column(array_column($records, 'entry'), 'externalAddress'));
        $local = RuntimeReader::localAddresses();
        foreach ($records as $row) {
            $item = $row['entry'];
            if (in_array($item['targetAddress'], $local, true)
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
        try {
            $pf = $this->read();
            $wanted = $pf['live'] + [$key => $row];
            foreach ($pf['reports'] as $k => $report) {
                if ($report['runtime']['rules'] && !isset($pf['live'][$k])) {
                    throw new RuntimeException('Drift during open');
                }
            }
            $this->assertOpen($wanted, $pf);
            StaticAnchor::load($wanted, $this->lock);
            $this->assertOpen($wanted, $this->verify($wanted));
            $this->state['records'][$key]['result'] = 'Succeeded';
            $this->state['records'][$key]['appliedAt'] = gmdate('c');
            $expected = $this->state;
            $expected['revision'] = (string)((int)$expected['revision'] + 1);
            $this->persist();
            return true;
        } catch (Throwable) {
            try {
                $this->state = $this->store->mappings();
                if ($expected === $this->state) {
                    $confirmed = array_replace($wanted, [$key => $this->state['records'][$key]]);
                    $this->assertOpen($confirmed, $this->verify($confirmed));
                    return true;
                }
            } catch (Throwable) {
                // Re-read only for protection below. Never try another success confirmation.
            }
            $this->halt = true;
            try {
                $this->state = $this->store->mappings();
                $current = $this->state['records'][$key] ?? null;
                if (!$current || $current['endpointVersion'] !== $row['endpointVersion']) {
                    throw new RuntimeException('Attempt changed');
                }
                if ($current['result'] === 'Succeeded') {
                    $this->state['records'][$key]['phase'] = 'Stopped';
                    $this->state['records'][$key]['reason'] = 'RecoveryBlocked';
                    $this->state['records'][$key]['withdraw'] = true;
                    $this->persist();
                    $effects[] = 'RecoveryBlocked';
                }
                $this->withdraw();
                $effects[] = 'WithdrawalVerified';
            } catch (Throwable $error) {
                if ($expected !== null) {
                    syslog(LOG_CRIT, 'External NAT stop unconfirmed. Isolate gateway before reboot.');
                    $marker = json_encode([$key, $row['endpointVersion']], JSON_THROW_ON_ERROR);
                    if (!rewind($this->lock) || fwrite($this->lock, $marker) !== strlen($marker) || !fflush($this->lock)) {
                        syslog(LOG_CRIT, 'Cannot share stop marker. Isolate gateway immediately.');
                    }
                }
                // Under the same exclusive lock, remove our attempt even on a storage outage.
                $pf = $this->read();
                $keep = $pf['live'];
                unset($keep[$key]);
                StaticAnchor::load($keep, $this->lock);
                $this->verify($keep);
                $effects[] = 'WithdrawalVerified';
                throw $error;
            }
            return false;
        }
    }

    private function rebind(): array
    {
        $this->withdraw();
        foreach ($this->state['records'] as $key => $row) {
            if ($row['phase'] !== 'Paused' || $row['reason'] !== 'BindingChanged') {
                continue;
            }
            $item = $row['entry'];
            if (StaticPolicy::denial((object)$item, $this->state) || !$this->hasRoom()
                || in_array($item['targetAddress'], RuntimeReader::localAddresses(), true)) {
                continue;
            }
            $device = $this->device([$item['externalAddress']]);
            if (DnatConflict::inspect($this->read()['nat'], $device, $item['externalAddress'], $item['externalPort']) !== 'Clear') {
                continue;
            }
            $row['device'] = $device;
            $row['phase'] = 'Active';
            $row['result'] = 'Pending';
            $row['reason'] = $row['appliedAt'] = null;
            $row['endpointVersion'] = (string)((int)$this->state['revision'] + 1);
            if (!$this->open($key, $row)) {
                break;
            }
        }
        return ['risks' => $this->risks()];
    }

    private function hasRoom(): bool
    {
        $used = array_filter($this->state['records'], static fn($row) => $row['withdraw']
            || $row['result'] === 'Pending' || ($row['phase'] === 'Active' && $row['result'] === 'Succeeded'));
        return count($used) < $this->state['maxEndpoints'];
    }

    private function create(object $item, string $base, bool $contested): array
    {
        $id = $item->mappingId;
        $key = '@' . $id;
        if ($reason = $this->denial($item)) {
            return $this->result($id, 'Create', 'Rejected', $reason);
        }
        if ($old = $this->state['records'][$key] ?? null) {
            return $this->result($id, 'Create', 'Unchanged', $old['reason'], [], $old['mappingVersion']);
        }
        foreach ($this->state['records'] as $row) {
            if ($row['entry']['externalPort'] === $item->externalPort
                || ($row['entry']['targetAddress'] === $item->targetAddress && $row['entry']['targetPort'] === $item->targetPort)) {
                $contested = true;
            }
        }
        if ($contested) {
            return $this->result($id, 'Create', 'Rejected', 'EntryConflict');
        }
        if (count($this->state['records']) >= $this->state['maxMappings']) {
            return $this->result($id, 'Create', 'Rejected', 'CapacityExceeded');
        }
        if (in_array($item->targetAddress, RuntimeReader::localAddresses(), true)) {
            return $this->result($id, 'Create', 'Rejected', 'LocalDenied');
        }
        $device = $this->device([$item->externalAddress]);
        $pf = $this->read();
        $conflict = DnatConflict::inspect($pf['nat'], $device, $item->externalAddress, $item->externalPort);
        if ($conflict !== 'Clear') {
            return $this->result($id, 'Create', 'Rejected', $conflict === 'AdminConflict' ? $conflict : 'EvidenceIncomplete');
        }
        $version = (string)((int)$this->state['revision'] + 1);
        $row = [
            'entry' => (array)$item, 'baseRevision' => $base, 'mappingVersion' => $version,
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [],
            'endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null,
        ];
        if (!$this->hasRoom()) {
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
        $results = $counts = $versions = [];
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
                $this->saveDeclaration();
                $registered = true;
            }
            $this->withdraw();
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
                ? $this->result($id, 'Delete', 'Unknown', 'PendingOperation', $effects, $version)
                : $this->result($id, 'Delete', 'Deleted', null, $effects, $version);
        }
        foreach ($body->upsert as $op) {
            if (!$this->denial($op->mapping)) {
                $port = $op->mapping->externalPort;
                $counts[$port] = ($counts[$port] ?? 0) + 1;
            }
        }
        foreach ($body->upsert as $op) {
            $item = $op->mapping;
            if ($this->halt || $this->blocked) {
                $results[] = $this->result($item->mappingId, 'Create', 'Rejected', 'ExecutionBlocked');
                continue;
            }
            try {
                $results[] = $this->create($item, $body->expectedRevision, ($counts[$item->externalPort] ?? 0) > 1);
            } catch (Throwable) {
                $this->blockBatch();
                $results[] = $this->result($item->mappingId, 'Create', 'Unknown', 'EvidenceIncomplete');
            }
        }
        return ['results' => $results, 'risks' => $this->risks()];
    }
}
