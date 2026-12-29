<?php

namespace Clemon\ExternalNat;

use Throwable;

/** One request and its original versions. Delete first, then arbitrate and admit. */
final class MappingBatch
{
    private array $priorVersions = [];

    public function __construct(private readonly MappingOperation $run)
    {
    }

    public function check(array $items): array
    {
        $run = $this->run;
        $results = [];
        $sharing = DeviceCapabilities::sharing($run->state);
        try {
            $local = OperationFacts::localAddresses($run);
        } catch (Throwable) {
            $local = null;
        }
        foreach ($items as $item) {
            if (!empty($run->state['policyUnreadable'])) {
                $results[] = ['mappingId' => $item->mappingId, 'decision' => 'Unknown', 'reason' => 'PolicyUnreadable'];
                continue;
            }
            $reason = StaticPolicy::denial($item, $run->state);
            if (!$reason && !$sharing->supports((array)$item)) {
                $reason = 'UnsupportedProfile';
            }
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

    public function apply(object $body): array
    {
        $run = $this->run;
        $this->priorVersions = array_map(static fn($row) => $row['mappingVersion'], $run->state['records']);
        $prior = $run->state['records'];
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
        $run->followUp = (bool)($new || $restore || $body->delete);
        $registered = $verified = false;
        try {
            foreach ($body->delete as $id) {
                $key = '@' . $id;
                if (isset($run->state['records'][$key])) {
                    $versions[$key] = $run->state['records'][$key]['mappingVersion'];
                    $run->state['records'][$key]['phase'] = 'Deleting';
                    $run->state['records'][$key]['withdraw'] = !DynamicRows::parent($run->state['records'][$key]);
                }
            }
            if ($body->delete) {
                $run->saveDeclaration((bool)$versions, cleanupOnly: true);
                $registered = true;
            }
            if ($run->followUp) {
                MappingWithdrawal::withdraw($run);
            }
            $verified = true;
            foreach ($body->delete as $id) {
                DynamicRows::remove($run->state['records'], '@' . $id);
            }
            if ($versions) {
                $run->saveDeclaration(cleanupOnly: true);
            }
        } catch (Throwable) {
            $run->blockBatch();
        }
        foreach ($body->delete as $id) {
            $version = $versions['@' . $id] ?? null;
            $effects = $registered ? ['RevisionAdvanced'] : [];
            if ($registered && $version !== null) {
                $effects[] = 'RecoveryBlocked';
            }
            if ($verified) {
                $effects[] = 'WithdrawalVerified';
                if (!$run->blocked && $version !== null) {
                    $effects[] = 'DeclarationRemoved';
                }
            }
            $results[] = $run->blocked
                ? $this->result($id, 'Delete', 'Unknown', 'PendingOperation', $effects)
                : $this->result($id, 'Delete', 'Deleted', null, $effects);
        }
        $plan = [];
        if (($new || $restore) && !$run->blocked) {
            try {
                $pf = IncidentRecorder::inspectAndContain($run);
                $facts = OperationFacts::allocation($run, $pf);
            } catch (Throwable) {
                $pf = $facts = null;
            }
            $sharing = DeviceCapabilities::sharing($run->state);
            $plan = StaticAllocation::plan($run->state, $facts, $pf, time(), $sharing, $new, $prior, $restore, $run->early);
            $new = array_diff_key($new, $plan['denied']);
            $restore = array_diff_key($restore, $plan['denied']);
        }
        foreach ($body->upsert as $op) {
            $item = $op->mapping;
            if ($run->halt || $run->blocked || $run->stopped() || !empty($run->state['policyUnreadable'])) {
                $results[] = $this->result($item->mappingId, $op->intent, 'Rejected', 'ExecutionBlocked');
                continue;
            }
            try {
                $results[] = $this->existing($op) ?? $this->admit($op, $body->expectedRevision, $plan, $new, $restore);
                unset($new['@' . $item->mappingId], $restore['@' . $item->mappingId]);
            } catch (Throwable) {
                $run->blockBatch();
                $results[] = $this->result($item->mappingId, $op->intent, 'Unknown', 'EvidenceIncomplete');
            }
        }
        return ['results' => $results, 'risks' => $run->risks()];
    }

    /** Only a new Create or a stopped Restore can proceed to admission. Existing identity takes precedence over policy. */
    private function existing(object $op): ?array
    {
        $run = $this->run;
        $item = $op->mapping;
        $id = $item->mappingId;
        $key = '@' . $id;
        $old = $run->state['records'][$key] ?? null;
        if (!$old) {
            return $op->intent === 'Create' ? null : $this->result($id, $op->intent, 'Rejected', 'NotFound');
        }
        $entry = $old['entry'];
        $candidate = (array)$item;
        $metadata = $entry['metadata'] ?? [];
        if (!MappingIdentity::sameNetwork($entry, $candidate)) {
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
            $run->state['records'][$key]['entry']['metadata'] = $item->metadata;
        } else {
            unset($run->state['records'][$key]['entry']['metadata']);
        }
        $run->saveDeclaration();
        return $this->result($id, 'Update', 'Updated', null, ['MetadataSaved', 'RevisionAdvanced']);
    }

    private function admit(object $op, string $base, array $plan, array $new, array $restore): array
    {
        $run = $this->run;
        $intent = $op->intent;
        $item = $op->mapping;
        $id = $item->mappingId;
        if ($run->outage || MappingRecovery::refreshProtection($run)) {
            return $this->result($id, $intent, 'Rejected', 'ExecutionBlocked');
        }
        $key = '@' . $id;
        if (isset($plan['denied'][$key])) {
            return $this->result($id, $intent, 'Rejected', $plan['denied'][$key]);
        }
        if ($intent === 'Restore') {
            if (!isset($restore[$key]) || isset($run->residual[$key]) || $restore[$key] !== $run->state['records'][$key]['entry']
                || $run->state['records'][$key]['withdraw'] || $run->risks()) {
                return $this->result($id, $intent, 'Rejected', 'PendingOperation');
            }
            $item = (object)$restore[$key];
        }
        if (empty($item->metadata)) {
            unset($item->metadata);
        }
        try {
            $pf = IncidentRecorder::inspectAndContain($run);
        } catch (Throwable) {
            $run->blockBatch();
            return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
        }
        try {
            $facts = OperationFacts::opening($run, $pf);
        } catch (Throwable) {
            return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
        }
        if ($intent === 'Restore' && !empty($pf['reports'][$key]['runtime']['rules'])) {
            return $this->result($id, $intent, 'Rejected', 'PendingOperation');
        }
        // Recheck against the actual preceding admissions, including capacity-only
        // declarations. No attempt may proceed on the strength of a stale batch plan.
        $owners = [$key => ['entry' => (array)$item]] + $run->state['records'];
        $sharing = DeviceCapabilities::sharing($run->state);
        $blocked = $sharing->blocked($owners);
        if (isset($blocked[$key])) {
            return $this->result($id, $intent, 'Rejected', 'EntryConflict');
        }
        if (!$sharing->supports((array)$item)) {
            return $this->result($id, $intent, 'Rejected', 'UnsupportedProfile');
        }
        $wait = StaticAllocation::eligibility($run->state, (array)$item, $facts, $sharing);
        if (in_array($wait, ['LinkDown', 'NoAddress'], true)) {
            if ($intent !== 'Restore') {
                return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
            }
            // An offline Restore still may not reserve an administrator's entry.
            $conflict = DnatConflict::forEntry($pf['nat'], $facts['device'], (array)$item);
            if ($conflict !== 'Clear') {
                return $this->result($id, $intent, 'Rejected', $conflict === 'AdminConflict' ? $conflict : 'EvidenceIncomplete');
            }
        } elseif ($wait !== null) {
            return $this->result($id, $intent, 'Rejected', $wait);
        } elseif ($item->addressType === 'Dynamic') {
            // Reserve the declaration first. Actual candidates compete after the entire batch.
            if (!$pf['complete'] || $run->risks()) {
                return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
            }
        } elseif (in_array($plan['wait'][$key] ?? null, ['CapacityExceeded', 'EntryConflict'], true)) {
            $wait = $plan['wait'][$key];
        } else {
            // Keep the batch decision as an upper bound. Include the remaining declarations
            // when a fresh sample makes another address eligible before this static write.
            $current = StaticAllocation::plan($run->state, $facts, $pf, time(), $sharing,
                $new, restore: $restore, early: $run->early);
            if (isset($current['wait'][$key])) {
                $wait = $current['wait'][$key];
            } elseif (!isset($plan['open'][$key], $current['open'][$key])) {
                return $this->result($id, $intent, 'Rejected', 'EvidenceIncomplete');
            }
        }
        $version = (string)((int)$run->state['revision'] + 1);
        $row = [
            'entry' => (array)$item, 'baseRevision' => $base, 'mappingVersion' => $version,
            'phase' => 'Active', 'reason' => null, 'withdraw' => false, 'deviations' => [], 'confirming' => false,
            'endpointVersion' => null, 'device' => null, 'result' => null, 'appliedAt' => null,
        ];
        if ($item->addressType === 'Dynamic') {
            foreach (DynamicRows::children($run->state['records'], $key) as $child => $old) {
                if (!empty($pf['reports'][$child]['runtime']['rules']) || isset($run->residual[$child])
                    || MappingAttempts::countsEndpoint($old['phase'], $old)) {
                    return $this->result($id, $intent, 'Rejected', 'PendingOperation');
                }
            }
            DynamicRows::remove($run->state['records'], $key);
            DynamicFollow::select($run->state, $row, $facts, $facts['local']);
            $run->state['records'][$key] = $row;
            $run->saveDeclaration();
            return $this->result($id, $intent, 'Accepted', $row['reason'], ['MappingSaved', 'RevisionAdvanced'], $version);
        }
        if ($wait !== null) {
            $row['phase'] = in_array($wait, ['CapacityExceeded', 'EntryConflict'], true) ? 'Active' : 'Paused';
            $row['reason'] = $wait;
            $run->state['records'][$key] = $row;
            $run->saveDeclaration();
            return $this->result($id, $intent, 'Accepted', $row['reason'], ['MappingSaved', 'RevisionAdvanced'], $version);
        }
        $row['endpointVersion'] = $version;
        $row['device'] = $facts['device'];
        $row['result'] = 'Pending';
        $effects = [];
        try {
            $success = MappingOpening::open($run, $key, $row, $effects);
        } catch (Throwable $error) {
            if (!$effects) {
                throw $error;
            }
            $run->blockBatch();
            $success = false;
        }
        if ($run->state['revision'] !== null && ($run->state['records'][$key]['result'] ?? null) === 'Succeeded') {
            $effects[] = 'CommitSaved';
        }
        return $this->result($id, $intent, 'Accepted', $success ? null : 'VerifyFailed', $effects, $version);
    }

    private function result(string $id, string $operation, string $outcome, ?string $reason = null,
        array $effects = [], ?string $acceptedVersion = null): array
    {
        // Only a confirmed admission may use a version allocated during this batch.
        $version = $outcome === 'Accepted' ? $acceptedVersion : ($this->priorVersions['@' . $id] ?? null);
        return ['mappingId' => $id, 'mappingVersion' => $version, 'operation' => $operation,
            'outcome' => $outcome, 'reason' => $reason, 'effects' => $effects];
    }
}
