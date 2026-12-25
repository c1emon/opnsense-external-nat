<?php

use Clemon\ExternalNat\InterfaceFacts;
use Clemon\ExternalNat\RuntimeReader;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 1) {
    exit(1);
}

$lib = '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/';
require_once $lib . 'StateStore.php';
require_once $lib . 'RuntimeReader.php';
require_once $lib . 'InterfaceFacts.php';

try {
    $store = new StateStore();
    $data = InterfaceFacts::collect(
        $store->snapshot(...),
        static fn() => InterfaceFacts::binding('/conf/config.xml'),
        RuntimeReader::interface(...)
    );
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT interface evidence unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
