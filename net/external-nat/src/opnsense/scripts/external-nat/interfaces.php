<?php

use Clemon\ExternalNat\InterfaceQuery;
use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\QueryDiagnostics;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

QueryDiagnostics::guardOutput();
try {
    (new \Clemon\ExternalNat\GatewayAccess())->record();
    $data = InterfaceQuery::snapshot(new StateStore());
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    QueryDiagnostics::log('gateway interfaces', $error);
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
