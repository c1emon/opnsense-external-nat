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
    foreach (['StaticPolicy', 'MappingRequest', 'InterfaceQuery'] as $class) {
        require_once $lib . $class . '.php';
    }
    $state = $store->mappings();
    $data = \Clemon\ExternalNat\InterfaceQuery::discover($state, InterfaceFacts::current(...));
    if ($store->snapshot()['revision'] !== $data['revision']) {
        throw new RuntimeException();
    }
    echo json_encode($data, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT interface evidence unavailable');
    echo '{"error":"EvidenceIncomplete"}', PHP_EOL;
}
