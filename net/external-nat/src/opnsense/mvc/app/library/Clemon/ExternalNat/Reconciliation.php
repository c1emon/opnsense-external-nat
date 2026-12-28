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
            $run->store->hint->set(['ready' => true] + $run->store->hint->get());
        }
        return compact('risks');
    }

    public static function inspect(MappingOperation $run): array
    {
        $failure = 'EvidenceIncomplete';
        try {
            self::recover($run);
            $view = RuntimeObservation::inspect($run);
            if (!$run->outage && $view['complete'] && !$view['risks']) {
                $failure = null;
            } elseif ($run->outage || !$view['independent'] || $view['risks']) {
                $run->followUp = false;
            }
            return ['risks' => $view['risks'], 'failure' => $failure];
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
            $run->store->hint->set(['checkedAt' => gmdate('c'), 'failure' => $failure] + $hint);
        }
    }

    public static function rebind(MappingOperation $run): array
    {
        MappingWithdrawal::withdraw($run);
        $run->early = array_filter($run->early, fn($row, $key) => ($run->state['records'][$key] ?? null) === $row,
            ARRAY_FILTER_USE_BOTH);
        if ($run->outage || MappingRecovery::refreshProtection($run)) {
            return ['risks' => $run->risks()];
        }
        if ($run->missing || $run->early) {
            MappingOpening::repair($run);
            if ($run->outage || MappingRecovery::refreshProtection($run)) {
                return ['risks' => $run->risks()];
            }
        }
        $pf = IncidentRecorder::inspectAndContain($run);
        $facts = OperationFacts::allocation($run, $pf);
        $sharing = DeviceCapabilities::sharing($run->state);
        $plan = StaticAllocation::plan($run->state, $facts, $pf, time(), $sharing, early: $run->early);
        foreach ($plan['open'] as $key => $_) {
            $row = $run->state['records'][$key];
            if (!StaticAllocation::waiting($row, ($run->early[$key] ?? null) === $row) || MappingRecovery::refreshProtection($run)) {
                continue;
            }
            $item = $row['entry'];
            // Do not journal a new attempt while the shared anchor cannot be reloaded.
            $pf = IncidentRecorder::inspectAndContain($run);
            $facts = OperationFacts::opening($run, $pf);
            $blocked = DeviceCapabilities::sharing($run->state)->blocked($run->state['records']);
            if (isset($blocked[$key])
                || StaticAllocation::eligibility($run->state, $item, $facts) !== null
                || !StaticAllocation::canExpand($run->state, $pf, $facts, $blocked)) {
                continue;
            }
            $row['device'] = $facts['device'];
            $row['phase'] = 'Active';
            $row['result'] = 'Pending';
            $row['reason'] = $row['appliedAt'] = null;
            $row['endpointVersion'] = (string)((int)$run->state['revision'] + 1);
            if (!MappingOpening::open($run, $key, $row) && ($run->halt || $run->blocked)) {
                break;
            }
        }
        if (!$run->blocked && !$run->halt && array_filter($run->state['records'], DynamicRows::parent(...))) {
            DynamicFollow::expand($run, $pf, $facts);
        }
        return ['risks' => $run->risks()];
    }
}
