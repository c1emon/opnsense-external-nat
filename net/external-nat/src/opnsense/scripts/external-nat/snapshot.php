<?php

use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

foreach (['StateStore', 'StaticPolicy', 'MappingRequest', 'StaticAllocation', 'Snapshot'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}

try {
    $snapshot = \Clemon\ExternalNat\Snapshot::local(new StateStore());
    echo json_encode($snapshot, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Exception $error) {
    // A handled failure must let configd finish and remove its script_output file.
    syslog(LOG_ERR, 'External NAT storage or version unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT snapshot execution failed');
    exit(1);
}
