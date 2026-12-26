<?php

use Clemon\ExternalNat\MappingRequest;
use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\StateStore;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[1], ['observe', 'check', 'apply', 'resume', 'disable', 'enable', 'cleanup', 'retire'], true)
    || !preg_match('/^[0-9a-f]{32}$/D', $argv[2])) {
    exit(1);
}

foreach (['MappingRequest', 'MappingService', 'StateStore', 'StaticPolicy', 'StaticAnchor',
          'InterfaceFacts', 'RuntimeReader', 'DnatConflict', 'PfObservation'] as $class) {
    require_once "/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/$class.php";
}

[, $action, $nonce] = $argv;
try {
    $directory = "/tmp/external-nat-$nonce";
    $path = "$directory/$action";
    $parent = lstat($directory);
    $endpoint = lstat($path);
    if (($parent['mode'] ?? 0) !== 0040700 || (($endpoint['mode'] ?? 0) & 0170000) !== 0140000
        || $parent['uid'] !== 0 || $endpoint['uid'] !== 0) {
        throw new RuntimeException();
    }
    $socket = stream_socket_client("unix://$path", $errno, $message, 2);
    stream_set_timeout($socket, 5);
    $raw = stream_get_contents($socket, MappingRequest::LIMIT + 1);
    if (!is_string($raw) || !feof($socket) || stream_get_meta_data($socket)['timed_out']) {
        throw new RuntimeException();
    }
    $body = MappingRequest::parse($action, $raw);
    $service = new MappingService(new StateStore());
    if (in_array($action, MappingRequest::MAINTENANCE, true)) {
        try {
            $result = $service->maintenance($action, $raw);
        } catch (DomainException $error) {
            $result = ['error' => ['code' => $error->getMessage()]];
        }
    } else {
        $result = $service->execute($action, $body);
    }
    fwrite($socket, json_encode(compact('nonce', 'action', 'result'), JSON_THROW_ON_ERROR));
    fclose($socket);
    // A separate operation re-reads the state and binding under a new lock.
    if (in_array($action, ['observe', 'apply'], true) && $service->needsRebind()) {
        $service->execute('rebind', (object)[]);
    }
} catch (Throwable $error) {
    syslog(LOG_ERR, 'External NAT mapping operation unconfirmed');
    exit(1);
}
