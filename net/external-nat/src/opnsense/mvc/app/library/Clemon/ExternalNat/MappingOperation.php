<?php

namespace Clemon\ExternalNat;

use Throwable;

/** Lock-scoped state, dispatch, commit confirmation and result boundaries. */
final class MappingOperation
{
    public array $state;
    public bool $followUp = false;
    public bool $halt = false;
    public bool $blocked = false;
    public bool $missing = false;
    public bool $outage = false;
    public bool $saveFailed = false;
    public array $unshared = [];
    public array $residual = [];
    private bool $handlingDrift = false;

    public function __construct(
        public readonly StateStore $store,
        public readonly mixed $lock,
        public array $early
    ) {
    }

    public function execute(string $action, object $body): array
    {
        $this->followUp = in_array($action, ['observe', 'inspect'], true);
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
            $this->blocked = stream_get_contents($this->lock, 1, 0) !== '';
        } elseif ($action !== 'check') {
            try {
                MappingRecovery::handoff($this);
            } catch (Throwable $error) {
                if ($action !== 'observe') {
                    throw $error;
                }
                $this->blocked = true;
                $this->state = $this->store->mappings(true);
                return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + RuntimeObservation::snapshot($this);
            }
        }
        if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
            $response = ['error' => ['code' => 'RevisionConflict']];
        } else {
            try {
                $response = match ($action) {
                    'check' => (new MappingBatch($this))->check($body->candidates),
                    'observe' => RuntimeObservation::observe($this),
                    'mappings' => RuntimeObservation::snapshot($this),
                    'apply' => (new MappingBatch($this))->apply($body),
                    'resume' => MappingMaintenance::resume($this, $body->eventId),
                    'rebind' => Reconciliation::rebind($this),
                    'recover' => Reconciliation::recover($this),
                    'inspect' => Reconciliation::inspect($this),
                };
            } catch (Throwable $error) {
                if (!in_array($action, ['check', 'mappings'], true) && $this->store->disabling()) {
                    $this->state = $this->store->mappings(true);
                    MappingRecovery::handoff($this);
                }
                throw $error;
            }
        }
        if (!in_array($action, ['check', 'mappings'], true) && $this->store->disabling()) {
            try {
                $this->state = $this->store->mappings(true);
                MappingRecovery::handoff($this);
            } catch (Throwable) {
                $this->blockBatch();
            }
            if ($action === 'resume' && isset($response['outcome'])) {
                $response['protection'] = $this->protection();
                if ($response['outcome'] === 'Resolved') {
                    $response['outcome'] = 'Unknown';
                }
            } elseif ($action === 'observe') {
                $response = RuntimeObservation::snapshot($this);
            } elseif (isset($response['risks'])) {
                $response['risks'] = $this->risks();
            }
        }
        return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $response;
    }

    public function needsRebind(): bool
    {
        return $this->followUp && !$this->halt && !$this->blocked
            && ($this->early || $this->missing || (StaticAllocation::usage($this->state['records'])['endpoints'] < $this->state['maxEndpoints']
            && (bool)array_filter($this->state['records'], StaticAllocation::waiting(...))));
    }

    public function stopped(): bool
    {
        return $this->state['emergencyDisabled'] || $this->state['retiring'] || $this->store->disabling();
    }

    public function risks(): array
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

    public function protection(): array
    {
        $markers = $this->unshared + StateStore::markers($this->lock);
        $known = $this->state['revision'] !== null;
        return ['complete' => $known && !$this->saveFailed && !$markers && !$this->store->disabling(),
            'emergencyDisabled' => $known ? $this->state['emergencyDisabled'] : null,
            'retiring' => $known ? $this->state['retiring'] : null,
            'incidents' => StateStore::publicIncidents($this->state['incidents'] + ($markers['incidents'] ?? []))];
    }

    public function blockBatch(): void
    {
        $this->blocked = true;
        try {
            $this->state = $this->store->mappings(true);
        } catch (Throwable) {
            // Preserve earlier results even when no fresh revision is available.
            $this->state['revision'] = null;
        }
    }

    public function persist(): void
    {
        $this->state = $this->store->saveMappings($this->state);
    }

    // Declaration and deletion transactions have no intervening PF writer.
    public function saveDeclaration(bool $revoking = false): void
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
                            $changes[$key] = MappingRecovery::restriction($row);
                        }
                    }
                    if ($changes) {
                        MappingRecovery::markStops($this, $changes);
                    }
                    MappingWithdrawal::withdraw($this, save: false);
                }
                throw $unconfirmed;
            }
            if (!MappingRecord::confirms($this->state, $expected)) {
                throw $error;
            }
        }
    }

    public function plan(array $new, array $prior, array $restore = []): array
    {
        try {
            $facts = OperationFacts::interfaceFacts($this);
            $facts['local'] = OperationFacts::localAddresses($this);
            $facts['nat'] = IncidentRecorder::inspectAndContain($this)['nat'];
        } catch (Throwable $error) {
            if (!$new && !$restore) {
                throw $error;
            }
            $facts = null;
        }
        return StaticAllocation::plan($this->state, $new, $prior, $facts, $this->early, $restore);
    }

    public static function sameNetwork(array $a, array $b): bool
    {
        unset($a['metadata'], $b['metadata']);
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    /** At most one additional shrink for drift discovered during a verification read. */
    public function containDrift(bool $save, ?string $unexecuted): void
    {
        if ($this->handlingDrift) {
            return;
        }
        $this->handlingDrift = true;
        try {
            MappingWithdrawal::withdraw($this, null, $save && !StateStore::markers($this->lock), $unexecuted);
        } finally {
            $this->handlingDrift = false;
        }
    }
}
