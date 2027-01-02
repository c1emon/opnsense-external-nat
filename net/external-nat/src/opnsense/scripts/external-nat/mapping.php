<?php

use Clemon\ExternalNat\ManagementRequest;
use Clemon\ExternalNat\MappingRequest;
use Clemon\ExternalNat\MappingService;
use Clemon\ExternalNat\StateStore;
use Clemon\ExternalNat\QueryDiagnostics;

require_once '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[1], ['observe', 'check', 'apply', 'resume', 'disable', 'enable', 'cleanup', 'retire', ...ManagementRequest::ACTIONS], true)
    || !preg_match('/^[0-9a-f]{32}$/D', $argv[2])) {
    exit(1);
}

[, $action, $nonce] = $argv;
QueryDiagnostics::guardOutput();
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
    $manage = in_array($action, ManagementRequest::ACTIONS, true);
    $limit = $manage ? ManagementRequest::LIMIT : MappingRequest::LIMIT;
    $raw = stream_get_contents($socket, $limit + 1);
    if (!is_string($raw) || strlen($raw) > $limit || !feof($socket) || stream_get_meta_data($socket)['timed_out']) {
        throw new RuntimeException();
    }
    $send = static function (array $result) use ($socket, $nonce, $action) {
        $reply = json_encode(compact('nonce', 'action', 'result'), JSON_THROW_ON_ERROR);
        if (fwrite($socket, $reply) !== strlen($reply) || !fclose($socket)) {
            throw new RuntimeException();
        }
    };
    $store = new StateStore();
    if ($manage) {
        $send(ManagementRequest::execute($store, $action, $raw));
    } else {
        if (!in_array($action, MappingRequest::MAINTENANCE, true)) {
            (new \Clemon\ExternalNat\GatewayAccess())->record();
        }
        (new MappingService($store))->dispatch($action, $raw, $send);
    }
} catch (Throwable $error) {
    QueryDiagnostics::log($action, $error);
    exit(1);
}
