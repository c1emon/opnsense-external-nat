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
    /** Missing repair candidates from this operation's withdrawal, never proof for a load. */
    public array $missing = [];
    public bool $outage = false;
    public bool $saveFailed = false;
    private bool $observing = false;
    public ?array $sample = null;
    public array $unshared = [];
    public array $residual = [];
    private bool $handlingDrift = false;
    private readonly int $expansionDeadline;
    private bool $attempted = false;
    public bool $deferred = false;

    public function __construct(
        public readonly StateStore $store,
        public readonly mixed $lock,
        public array $early,
        public readonly mixed $filterLock = null
    ) {
        // Include handoff, discovery, withdrawal and planning in the same lock budget.
        $this->expansionDeadline = hrtime(true) + 3000000000;
    }

    public function execute(string $action, object $body): array
    {
        $this->followUp = in_array($action, ['observe', 'inspect'], true);
        $this->observing = $action === 'observe';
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
                // A read can persist an exit even while the recovery handoff is blocked.
                $view = RuntimeObservation::snapshot($this);
                return ['apiVersion' => 'v1', 'revision' => $this->state['revision']] + $view;
            }
        }
        if (isset($body->expectedRevision) && $body->expectedRevision !== $this->state['revision']) {
            $response = ['error' => ['code' => 'RevisionConflict']];
        } else {
            try {
                if (in_array($action, ['inspect', 'recover', 'rebind'], true)
                    || ($action === 'apply' && array_filter($body->upsert,
                        static fn($op) => ($op->mapping->addressType ?? null) === 'Dynamic'
                            && in_array($op->intent, ['Create', 'Restore'], true)))) {
                    OperationFacts::sampleInterface($this);
                }
                $response = match ($action) {
                    'check' => (new MappingBatch($this))->check($body->candidates),
                    'observe' => RuntimeObservation::observe($this),
                    'mappings' => RuntimeObservation::snapshot($this),
                    'apply' => (new MappingBatch($this))->apply($body),
                    'resume' => MappingMaintenance::resume($this, $body->eventId),
                    'rebind' => Reconciliation::rebind($this),
                    // A read may repair Static only. Never poll here or act on a new Dynamic owner.
                    'rebindAfterObserve' => array_filter($this->state['records'], DynamicRows::parent(...))
                        ? [] : Reconciliation::rebind($this),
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
        return $this->followUp && !$this->halt && !$this->blocked && $this->hasRebindCandidate();
    }

    public function hasRebindCandidate(): bool
    {
        foreach ($this->state['records'] as $row) {
            if (DynamicRows::parent($row)) {
                return !$this->observing;
            }
        }
        return $this->early || $this->missing || StaticAllocation::mayExpand($this->state);
    }

    /** Let one eligible attempt progress even when preparation alone consumed the budget. */
    public function deferExpansion(): bool
    {
        if (!$this->attempted || hrtime(true) < $this->expansionDeadline) {
            return false;
        }
        // A fresh worker must recheck eligibility. Carry only unused retry identities.
        if ($this->early) {
            $hint = $this->store->hint->get();
            foreach ($this->early as $key => $row) {
                if (($this->state['records'][$key] ?? null) === $row && !RetryDelay::due($row)) {
                    $hint['outage'][$key] = RetryDelay::identity($row);
                }
            }
            $this->store->hint->set($hint);
        }
        return $this->deferred = true;
    }

    public function beginExpansion(string $key): void
    {
        unset($this->early[$key]);
        $this->attempted = true;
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
                $ids['@' . $row['entry']['mappingId']] = $row['entry']['mappingId'];
            }
        }
        $risks = $ids ? [['scope' => 'Mappings', 'mappingIds' => array_values($ids), 'reason' => 'PendingOperation', 'deviations' => []]] : [];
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

    public function persist(bool $cleanupOnly = false): void
    {
        $this->state = $this->store->saveMappings($this->state, cleanupOnly: $cleanupOnly);
    }

    // Declaration and deletion transactions have no intervening PF writer.
    public function saveDeclaration(bool $revoking = false, bool $cleanupOnly = false): void
    {
        DynamicRows::sync($this->state['records']);
        $expected = $this->state;
        $expected['revision'] = (string)((int)$expected['revision'] + 1);
        try {
            $this->persist($cleanupOnly);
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
