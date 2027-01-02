<?php

use Clemon\ExternalNat\InspectionAttempt;
use Clemon\ExternalNat\QueryDiagnostics;
use Clemon\ExternalNat\InspectionWorker;
use Clemon\ExternalNat\StateStore;

$tick = $argc === 2 && $argv[1] === 'tick';
if (PHP_SAPI !== 'cli' || (!$tick && $argc !== 1)) {
    exit(1);
}

umask(0077);
require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';
QueryDiagnostics::guardOutput();
$pending = InspectionWorker::PENDING;
$worker = fopen('/var/run/external-nat.worker', 'c+e');
if ((!$tick && !touch($pending)) || !$worker) {
    syslog(LOG_ERR, 'External NAT inspection cannot signal worker');
    exit(1);
}
if (!flock($worker, LOCK_EX | LOCK_NB)) {
    exit;
}
$store = new StateStore();
$previous = '';
for ($round = 0; $round < 2; ++$round) {
    // Concurrent prompts coalesce. Cron also retries after a lost prompt or an interrupted worker.
    clearstatcache();
    if (!$tick && !file_exists($pending)) {
        break;
    }
    $attempt = new InspectionAttempt();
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
        if ($tick) {
            InspectionWorker::tick($store, $pending, $worker, intdiv(hrtime(true), 60000000000), $attempt);
            $tick = false;
        } else {
            InspectionWorker::inspect($store, $pending, $worker, attempt: $attempt);
        }
    } catch (Throwable $error) {
        if ($store->disabling()) {
            syslog(LOG_CRIT, 'External NAT disable still pending. Isolate before reboot.');
        }
        if (!$round) {
            $previous = $attempt->diagnostic($error, 1);
            usleep(500000);
            continue;
        }
        $attempt->logFailure($error, $previous);
        exit(1);
    }
}
