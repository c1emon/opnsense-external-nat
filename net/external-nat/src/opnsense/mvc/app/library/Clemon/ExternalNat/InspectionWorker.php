<?php
namespace Clemon\ExternalNat;

/** One coalesced prompt. Caller owns the worker lock and handles boot and retry limits. */
final class InspectionWorker
{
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
