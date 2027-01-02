<?php
namespace Clemon\ExternalNat;

/** One coalesced prompt. Caller owns the worker lock and handles boot and retry limits. */
final class InspectionWorker
{
    public const PENDING = '/var/run/external-nat.pending';

    public static function notify(): void
    {
        // Publish before dispatch so even a lost configctl request wakes the next tick.
        $mask = umask(0077);
        try {
            if (!@touch(self::PENDING)) {
                syslog(LOG_ERR, 'External NAT cannot retain inspection prompt.');
            }
        } finally {
            umask($mask);
        }
        exec('/usr/local/sbin/configctl -d external-nat inspect >/dev/null 2>&1', $output, $status);
        if ($status !== 0) {
            syslog(LOG_ERR, 'External NAT inspection notification failed.');
        }
    }

    public static function intervalMinutes(array $state): int
    {
        foreach ($state['records'] as $row) {
            if (DynamicRows::parent($row)) {
                return 1;
            }
        }
        return $state['inspectionMinutes'];
    }

    /** Cron alone consults the interval. Pending prompts and interrupted cycles always take priority. */
    public static function tick(
        StateStore $store,
        string $pending,
        $worker,
        int $minute,
        ?InspectionAttempt $attempt = null
    ): void {
        $attempt ??= new InspectionAttempt();
        $attempt->stage = 'schedule';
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
        if (!touch($pending)) {
            throw new \RuntimeException('Cannot schedule inspection');
        }
        self::inspect($store, $pending, $worker, minute: $minute, attempt: $attempt);
    }

    private static function betweenInspections(StateStore $store, int $elapsed): bool
    {
        return $store->firewallLocked(static function ($lock) use ($store, $elapsed) {
            $state = $store->operationState();
            if ($elapsed >= self::intervalMinutes($state) || $store->disabling() || StateStore::markers($lock)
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
                if ($row['withdraw'] || $row['confirming']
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

    private static function discoveryOnly(StateStore $store, array $state): bool
    {
        return !$state['registerAnchors'] && !$state['records'] && !$store->disabling()
            && !$state['retiring'] && !$state['emergencyDisabled'];
    }

    public static function inspect(
        StateStore $store,
        string $pending,
        $worker,
        int $waitMs = 3000,
        ?int $minute = null,
        ?InspectionAttempt $attempt = null
    ): void {
        $attempt ??= new InspectionAttempt();
        // The generator signals before pfctl starts. A new reload can race the idle check,
        // so service operations must independently acquire the shared lock.
        try {
            $attempt->stage = 'filter-idle';
            $store->awaitFilter($waitMs);
            $attempt->stage = 'prompt';
            // Invalidate the interval before consuming the prompt. On interruption cron
            // sees either the prompt or an empty stamp. Immediate runs preserve cadence.
            $stamp = $minute === null ? stream_get_contents($worker, -1, 0) : (string)$minute;
            if ($stamp === false || !ftruncate($worker, 0) || !rewind($worker) || !unlink($pending)) {
                throw new \RuntimeException('Cannot consume inspection prompt');
            }
            $attempt->stage = 'storage';
            $state = $store->recoverStorage($attempt);
            $polled = false;
            if (self::discoveryOnly($store, $state)) {
                $attempt->stage = 'discovery';
                // Registration or a disable request may arrive while acquiring both locks.
                [$polled] = $store->firewallLocked(static function () use ($store) {
                    $current = $store->operationState();
                    if (!self::discoveryOnly($store, $current)) {
                        return [false];
                    }
                    $store->stability->poll($current, InterfaceFacts::current(...));
                    return [true];
                }, attempt: $attempt);
            }
            if (!$polled) {
                (new MappingService($store))->inspectCycle($attempt);
            }
            $attempt->stage = 'stamp';
            if (fwrite($worker, $stamp) !== strlen($stamp) || !fflush($worker)) {
                throw new \RuntimeException('Cannot record inspection interval');
            }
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
