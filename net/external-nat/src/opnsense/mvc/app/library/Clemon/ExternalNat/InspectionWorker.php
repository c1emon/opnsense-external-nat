<?php
namespace Clemon\ExternalNat;

/** One coalesced prompt. Caller owns the worker lock and handles boot and retry limits. */
final class InspectionWorker
{
    /** Cron alone consults the interval. Pending prompts and interrupted cycles always take priority. */
    public static function tick(StateStore $store, string $pending, $worker, int $minute): void
    {
        $last = stream_get_contents($worker, -1, 0);
        $elapsed = is_string($last) && preg_match('/^[0-9]+$/D', $last) ? $minute - (int)$last : -1;
        if ($elapsed >= 0 && !file_exists($pending)) {
            try {
                if (self::betweenInspections($store, $elapsed)) {
                    return;
                }
            } catch (\Throwable) {
                // A hot journal may require read/write recovery. Never defer on missing evidence.
            }
        }
        if (!touch($pending) || !ftruncate($worker, 0) || !rewind($worker)) {
            throw new \RuntimeException('Cannot schedule inspection');
        }
        self::inspect($store, $pending);
        if (fwrite($worker, (string)$minute) !== strlen((string)$minute) || !fflush($worker)) {
            throw new \RuntimeException('Cannot record inspection interval');
        }
    }

    private static function betweenInspections(StateStore $store, int $elapsed): bool
    {
        return $store->firewallLocked(static function ($lock) use ($store, $elapsed) {
            $state = $store->operationState();
            if ($elapsed >= $state['inspectionMinutes'] || $store->disabling() || StateStore::markers($lock)
                || $state['orphans'] || $state['retiring'] || $state['emergencyDisabled']
                || !empty($state['policyUnreadable']) || $state['rollbackId']) {
                return [false];
            }
            $signal = RestoreAudit::latest();
            if ($signal && $signal !== $state['audit']) {
                return [false];
            }
            $hint = $store->hint->get();
            if (empty($hint['ready']) || !empty($hint['failure']) || !empty($hint['pfUnavailable'])) {
                return [false];
            }
            foreach ($state['records'] as $row) {
                // Existing dynamic owners need the complete loss/withdrawal path with every sample.
                if (DynamicRows::parent($row) || $row['withdraw'] || $row['confirming']
                    || $row['result'] === 'Pending' || $row['phase'] === 'Deleting' || isset($row['retry'])) {
                    return [false];
                }
            }
            if (AddressStability::enabled($state)) {
                $store->stability->poll($state, InterfaceFacts::current(...));
            }
            return [true];
        })[0];
    }

    public static function inspect(StateStore $store, string $pending, int $waitMs = 3000): void
    {
        // The generator signals before pfctl starts. A new reload can race the idle check,
        // so service operations must independently acquire the shared lock.
        try {
            $store->awaitFilter($waitMs);
            if (!unlink($pending)) {
                throw new \RuntimeException('Cannot consume inspection prompt');
            }
            $state = $store->recoverStorage();
            if (!$state['registerAnchors'] && !$state['records'] && !$store->disabling()
                && !$state['retiring'] && !$state['emergencyDisabled']) {
                // Observe authorized addresses even before registration.
                $store->firewallLocked(static function () use ($store) {
                    $store->stability->poll($store->operationState(), InterfaceFacts::current(...));
                    return [];
                });
                return;
            }
            (new MappingService($store))->inspectCycle();
        } catch (\Throwable $error) {
            if (!touch($pending)) {
                syslog(LOG_ERR, 'External NAT cannot retain inspection prompt. Waiting for cron.');
            }
            if ($error instanceof FilterUnavailable && $store->disabling()) {
                MappingRecovery::deferDisable($store);
            }
            throw $error;
        }
    }
}
