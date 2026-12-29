<?php

namespace Clemon\ExternalNat;

/** Boot recovery, inspection and independent recalculation after taking a fresh lock. */
final class Reconciliation
{
    public static function recover(MappingOperation $run): array
    {
        MappingWithdrawal::withdraw($run);
        $before = $run->state['records'];
        $run->state['records'] = array_filter($before, static fn($row) => $row['phase'] !== 'Deleting');
        if ($before !== $run->state['records']) {
            $run->saveDeclaration(cleanupOnly: true);
        }
        $risks = $run->risks();
        if (!$risks) {
            $hint = $run->store->hint->get();
            if (($hint['ready'] ?? null) !== true) {
                $run->store->hint->set(['ready' => true] + $hint);
            }
        }
        return compact('risks');
    }

    public static function inspect(MappingOperation $run): array
    {
        $failure = 'EvidenceIncomplete';
        try {
            $poll = $run->sample;
            self::recover($run);
            if ($poll !== null && ($run->missing || $run->state['rollbackId'] || !self::idleDynamic($run->state['records']))) {
                $poll = null;
            }
            $view = RuntimeObservation::inspect($run, $poll);
            if (!$run->outage && $view['complete'] && !$view['risks']) {
                $failure = null;
            } elseif ($run->outage || !$view['independent'] || $view['risks']) {
                $run->followUp = false;
            }
        } catch (PfUnavailable $error) {
            $run->outage = true;
            throw $error;
        } finally {
            $hint = $run->store->hint->get();
            if ($run->outage) {
                $hint['outage'] = [];
                foreach ($run->state['records'] as $key => $row) {
                    if ($row['phase'] === 'Active' && !$row['withdraw'] && !RetryDelay::due($row)) {
                        $hint['outage'][$key] = RetryDelay::identity($row);
                    }
                }
            } elseif (!$failure && !empty($hint['outage'])) {
                foreach ($run->state['records'] as $key => $row) {
                    if (isset($row['retry']) && $row['phase'] === 'Active' && !$row['withdraw']
                        && ($hint['outage'][$key] ?? null) === RetryDelay::identity($row)) {
                        $run->early[$key] = $row;
                    }
                }
                unset($hint['outage']);
            }
            if ($failure) {
                $hint['token'] = null;
            }
            $checkedAt = gmdate('c');
            if (!$failure) {
                $hint['lastSuccess'] = $checkedAt;
                $hint['lastSuccessTick'] = intdiv(hrtime(true), 1000000000);
            }
            $run->store->hint->set(['checkedAt' => $checkedAt, 'failure' => $failure] + $hint);
        }
        // Outage recovery above can give a failed attempt an early retry.
        if (!$failure && $view['steady'] && !$run->early && empty($hint['failure'])) {
            $signal = RestoreAudit::latest();
            if (!$signal || $signal === $run->state['audit']) {
                $run->followUp = false;
            }
        }
        return ['risks' => $view['risks'], 'failure' => $failure];
    }

    private static function idleDynamic(array $records): bool
    {
        $dynamic = false;
        foreach ($records as $row) {
            if (isset($row['retry']) || isset($row['reset']) || isset($row['exiting'])) {
                return false;
            }
            $dynamic = $dynamic || DynamicRows::parent($row);
        }
        return $dynamic;
    }

    public static function rebind(MappingOperation $run): array
    {
        MappingWithdrawal::withdraw($run);
        $run->early = array_filter($run->early, fn($row, $key) => ($run->state['records'][$key] ?? null) === $row,
            ARRAY_FILTER_USE_BOTH);
        if ($run->outage || MappingRecovery::refreshProtection($run)) {
            return ['risks' => $run->risks()];
        }
        if ($run->missing) {
            MappingOpening::repair($run);
            if ($run->deferred || $run->outage || MappingRecovery::refreshProtection($run)) {
                return ['risks' => $run->risks()];
            }
        }
        // Withdrawal tolerates missing evidence. Rebind must still report it at full capacity.
        $pf = IncidentRecorder::inspectAndContain($run);
        $facts = OperationFacts::allocation($run, $pf);
        if (!StaticAllocation::mayExpand($run->state, $run->early)) {
            return ['risks' => $run->risks()];
        }
        $sharing = DeviceCapabilities::sharing($run->state);
        $plan = StaticAllocation::plan($run->state, $facts, $pf, time(), $sharing, early: $run->early);
        foreach ($plan['open'] as $key => $entry) {
            if ($run->halt || $run->blocked || $run->outage || MappingRecovery::refreshProtection($run)
                || $run->deferExpansion()) {
                break;
            }
            // Each attempt needs fresh evidence and a place in the current mixed queue.
            $pf = IncidentRecorder::inspectAndContain($run);
            $facts = OperationFacts::opening($run, $pf);
            $sharing = DeviceCapabilities::sharing($run->state);
            $current = StaticAllocation::plan($run->state, $facts, $pf, time(), $sharing, early: $run->early);
            if (($current['open'][$key] ?? null) !== $entry) {
                continue;
            }
            if ($entry['addressType'] === 'Dynamic') {
                if ($run->state['records']['@' . $entry['mappingId']]['phase'] !== 'Active') {
                    continue;
                }
                $row = DynamicFollow::attempt($run->state, $entry, $facts);
            } else {
                $row = $run->state['records'][$key];
            }
            $row['device'] = $facts['device'];
            $row['phase'] = 'Active';
            $row['result'] = 'Pending';
            $row['reason'] = $row['appliedAt'] = null;
            $row['endpointVersion'] = (string)((int)$run->state['revision'] + 1);
            if ($run->deferExpansion()) {
                break;
            }
            $run->beginExpansion($key);
            if (!MappingOpening::open($run, $key, $row) && ($run->halt || $run->blocked)) {
                break;
            }
        }
        return ['risks' => $run->risks()];
    }
}
