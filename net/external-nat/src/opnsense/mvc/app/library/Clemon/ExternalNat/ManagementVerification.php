<?php

namespace Clemon\ExternalNat;

use Throwable;

final class ManagementVerification
{
    /** A manual sample never runs recovery, allocation writes or a post-reply rebind. */
    public static function verify(StateStore $store): array
    {
        $incident = false;
        $containment = 'None';
        try {
            $result = $store->firewallLocked(static function ($lock, $filter) use ($store, &$incident) {
                $run = new MappingOperation($store, $lock, [], $filter);
                $run->state = $store->operationState();
                $revision = $run->state['revision'];
                $run->blocked = (bool)StateStore::markers($lock);
                $sampleId = RuntimeObservation::verify($run, $incident);
                $sample = $sampleId !== null && $revision === $store->snapshot()['revision']
                    ? ManagementEvidence::read($store, $run->state) : null;
                $fresh = $sample && $sample['fresh'] && $sample['source'] === 'manual'
                    && $sample['sampleId'] === $sampleId;
                return ['checkedAt' => $fresh ? $sample['checkedAt'] : null,
                    'fresh' => $fresh, 'complete' => $fresh, 'revision' => $revision];
            });
        } finally {
            // Reacquire both locks and re-read responsibility before attempting containment.
            if ($incident) {
                $containment = 'Pending';
                try {
                    if (!(new MappingService($store))->retryWithdrawals()['risks']) {
                        $containment = 'Confirmed';
                    }
                } catch (Throwable) {
                    syslog(LOG_CRIT, 'External NAT verification containment pending. Isolate and retry.');
                }
                if ($containment === 'Pending') {
                    $store->promptInspection();
                }
            }
        }
        return $result + compact('containment');
    }
}
