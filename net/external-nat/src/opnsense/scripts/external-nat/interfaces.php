<?php

use Clemon\ExternalNat\InterfaceQuery;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

try {
    (new \Clemon\ExternalNat\GatewayAccess())->record();
    $data = InterfaceQuery::snapshot(new StateStore());
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT interface evidence unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
