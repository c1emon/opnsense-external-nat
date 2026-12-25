<?php

namespace Clemon\ExternalNat;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/StaticAllocation.php';

/** One exact IPv4 TCP endpoint per mapping in the static lab. */
final class MappingService
{
    private array $state;
    private array $priorVersions = [];
    private $lock;
    private bool $followUp = false;
    private bool $halt = false;
    private bool $blocked = false;

    public function __construct(private StateStore $store)
    {
    }

    public function execute(string $action, object $body): array
    {
        return $this->store->locked(function ($lock) use ($action, $body) {
            $this->lock = $lock;
            $this->followUp = $action === 'observe';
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
            if ($action === 'mappings') {
                $this->blocked = stream_get_contents($lock, 1, 0) !== '';
            } elseif ($action !== 'check') {
                $this->recoverStop();
            }
            if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
                $response = ['error' => ['code' => 'RevisionConflict']];
            } else {
                $response = match ($action) {
                    'check' => $this->check($body->candidates),
                    'observe', 'mappings' => $this->observe($action === 'mappings'),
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
            $this->followUp = $this->halt = $this->blocked = false;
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
        return $this->followUp && !$this->halt && !$this->blocked
            && StaticAllocation::usage($this->state['records'])['endpoints'] < $this->state['maxEndpoints']
            && (bool)array_filter($this->state['records'], StaticAllocation::waiting(...));
    }

    // Volatile handoff under the same operation lock. Never use it to authorize a load.
    private function markStops(array $changes): void
    {
        syslog(LOG_CRIT, 'External NAT stop unconfirmed. Isolate gateway before reboot.');
        try {
            $raw = stream_get_contents($this->lock, -1, 0);
            $pending = $raw === '' ? [] : json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
            $marker = json_encode($pending + $changes, JSON_THROW_ON_ERROR);
            if (!rewind($this->lock) || fwrite($this->lock, $marker) !== strlen($marker) || !fflush($this->lock)) {
                throw new RuntimeException('Stop marker write failed');
            }
        } catch (Throwable) {
            syslog(LOG_CRIT, 'Cannot share stop marker. Isolate gateway immediately.');
        }
    }

    private function recoverStop(): void
    {
        $raw = stream_get_contents($this->lock, -1, 0);
        if ($raw === '') {
            return;
        }
        $before = $this->state;
        foreach (json_decode($raw, true, 12, JSON_THROW_ON_ERROR) as $key => $change) {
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
            $this->persist();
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
    private function withdraw(?array $tasks = null, bool $save = true): ?array
    {
        $pf = StaticAnchor::read($this->state['records']);
        $device = $tasks === null ? $this->binding() : null;
        $facts = null;
        if ($device !== null && $this->state['records']) {
            try {
                $facts = InterfaceFacts::current($this->state['interface']);
                $device = $facts['device'];
            } catch (Throwable) {
                // A confirmed rebind remains actionable even if address evidence is unavailable.
            }
        }
        try {
            $local = $this->state['records'] ? RuntimeReader::localAddresses() : [];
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
            $running = $row['phase'] === 'Active' && $row['result'] === 'Succeeded';
            if (($rules && !isset($pf['live'][$key])) || (($rules || $running) && $report['conflict'] === 'AdminConflict')) {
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
            if (!$pf['complete']) {
                throw new RuntimeException('Cannot safely replace unclassified rules');
            }
            if (!$load) {
                break;
            }
            StaticAnchor::load($keep, $this->lock);
            $pf = $this->verify($keep);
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
        return $facts && $local ? $facts + ['local' => $local] : null;
    }

    private function observe(bool $readOnly): array
    {
        $pf = $facts = $local = null;
        if ($readOnly) {
            try {
                $local = RuntimeReader::localAddresses();
            } catch (Throwable) {
                // Independent of ingress evidence.
            }
            try {
                $facts = InterfaceFacts::current($this->state['interface']);
            } catch (Throwable) {
                // A known local target remains actionable even without ingress data.
            }
        } else {
            try {
                $facts = $this->withdraw();
                $local = $facts['local'] ?? null;
            } catch (Throwable) {
                $this->blocked = true;
                $this->state = $this->store->mappings();
            }
        }
        try {
            $pf = StaticAnchor::read($this->state['records']);
        } catch (Throwable) {
            $this->blocked = true;
        }
        if ($facts && $this->binding() !== $facts['device']) {
            $facts = null;
        }
        $evidence = $facts && $local !== null && isset($pf['nat']) ? $facts + ['local' => $local, 'nat' => $pf['nat']] : null;
        $available = $evidence ? StaticAllocation::plan($this->state, [], $this->state['records'], $evidence)['open'] : [];
        $runtimeKnown = true;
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
        return [
            'changeToken' => null, 'mappings' => $mappings, 'risks' => $this->risks(),
            'protection' => ['complete' => false, 'emergencyDisabled' => null, 'retiring' => null, 'incidents' => []],
            'coverage' => ['declarations' => true, 'runtime' => $complete && $runtimeKnown,
                'risks' => $complete, 'reasons' => $complete && $runtimeKnown ? [] : ['EvidenceIncomplete']],
        ];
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
                    $this->markStops([$key => ['phase' => 'Stopped', 'reason' => 'RecoveryBlocked'] + self::restriction($row)]);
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

    private function plan(array $new, array $prior): array
    {
        try {
            $facts = InterfaceFacts::current($this->state['interface']);
            $facts['local'] = RuntimeReader::localAddresses();
            $facts['nat'] = $this->read()['nat'];
        } catch (Throwable $error) {
            if (!$new) {
                throw $error;
            }
            $facts = null;
        }
        return StaticAllocation::plan($this->state, $new, $prior, $facts);
    }

    /** Always runs under a fresh operation lock, never as part of the original receipt. */
    private function rebind(): array
    {
        $this->withdraw();
        $plan = $this->plan([], $this->state['records']);
        foreach ($plan['open'] as $key => $_) {
            $row = $this->state['records'][$key];
            $item = $row['entry'];
            $device = $this->device([$item['externalAddress']]);
            if (in_array($item['targetAddress'], RuntimeReader::localAddresses(), true)
                || DnatConflict::inspect($this->read()['nat'], $device, $item['externalAddress'], $item['externalPort']) !== 'Clear') {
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

    private function create(object $item, string $base, array $plan): array
    {
        $id = $item->mappingId;
        $key = '@' . $id;
        if (isset($plan['denied'][$key])) {
            return $this->result($id, 'Create', 'Rejected', $plan['denied'][$key]);
        }
        if (empty($item->metadata)) {
            unset($item->metadata);
        }
        if (in_array($item->targetAddress, RuntimeReader::localAddresses(), true)) {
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
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [],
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
