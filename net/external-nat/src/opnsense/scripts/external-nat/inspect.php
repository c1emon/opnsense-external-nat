<?php

use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

umask(0077);
$pending = '/var/run/external-nat.pending';
$worker = fopen('/var/run/external-nat.worker', 'c+e');
if (!$worker || !touch($pending)) {
    syslog(LOG_ERR, 'External NAT inspection cannot signal worker');
    exit(1);
}
if (!flock($worker, LOCK_EX | LOCK_NB)) {
    exit;
}
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';
$store = new StateStore();
$service = new MappingService($store);
for ($round = 0; $round < 2; ++$round) {
    // Concurrent prompts coalesce. Cron also retries after a lost prompt or an interrupted worker.
    clearstatcache();
    if (!file_exists($pending)) {
        break;
    }
    unlink($pending);
    try {
        $boot = @fopen('/var/run/booting', 're');
        if (!$boot && file_exists('/var/run/booting')) {
            throw new RuntimeException();
        }
        if ($boot && !flock($boot, LOCK_SH | LOCK_NB)) {
            exit;
        }
        if ($boot) {
            fclose($boot);
        }
        $state = $store->recoverStorage();
        if (!$state['registerAnchors'] && !$state['records'] && !$store->disabling()
            && !$state['retiring'] && !$state['emergencyDisabled']) {
            // Keep observing authorized addresses even before PF anchor registration.
            $store->locked(static function () use ($store) {
                $store->stability->poll($store->operationState(), \Clemon\ExternalNat\InterfaceFacts::current(...));
                return [];
            });
            exit;
        }
        $service->inspectCycle();
    } catch (Throwable) {
        touch($pending);
        if ($store->disabling()) {
            syslog(LOG_CRIT, 'External NAT disable still pending. Isolate before reboot.');
        }
        if (!$round) {
            usleep(500000);
            continue;
        }
        syslog(LOG_ERR, 'External NAT inspection incomplete. Check storage and actual firewall rules.');
        exit(1);
    }
}
