<?php

use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\QueryDiagnostics;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

QueryDiagnostics::guardOutput();
try {
    (new \Clemon\ExternalNat\GatewayAccess())->record();
    $snapshot = \Clemon\ExternalNat\Snapshot::local(new StateStore());
    echo json_encode($snapshot, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Exception $error) {
    // A handled failure must let configd finish and remove its script_output file.
    QueryDiagnostics::log('gateway snapshot', $error);
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT snapshot execution failed');
    exit(1);
}
