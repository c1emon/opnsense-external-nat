<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;
use RuntimeException;

final class MappingChannel
{
    public static function request(string $action, string $raw): array
    {
        $nonce = bin2hex(random_bytes(16));
        $directory = "/tmp/external-nat-$nonce";
        $path = "$directory/$action";
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException();
        }
        try {
            $listener = stream_socket_server("unix://$path", $errno, $message);
            if (!$listener) {
                throw new RuntimeException();
            }
            $backend = (new Backend())->configdStream("external-nat $action $nonce", false, 3);
            if (!is_resource($backend) || !($socket = stream_socket_accept($listener, 6))) {
                throw new RuntimeException();
            }
        } finally {
            if (isset($listener) && is_resource($listener)) {
                fclose($listener);
                unlink($path);
            }
            rmdir($directory);
        }
        stream_set_timeout($socket, 45);
        if (fwrite($socket, $raw) !== strlen($raw) || !stream_socket_shutdown($socket, STREAM_SHUT_WR)) {
            throw new RuntimeException();
        }
        $response = json_decode(stream_get_contents($socket), true, 20, JSON_THROW_ON_ERROR);
        if (!feof($socket) || stream_get_meta_data($socket)['timed_out']) {
            throw new RuntimeException();
        }
        $result = $response['result'] ?? null;
        if (($response['nonce'] ?? null) !== $nonce || ($response['action'] ?? null) !== $action
            || ($result['apiVersion'] ?? null) !== 'v1' || !(is_string($result['revision'] ?? null)
                || (in_array($action, ['apply', 'check'], true) && array_key_exists('revision', $result) && $result['revision'] === null))
            || !(isset($result[$action === 'observe' ? 'mappings' : 'results'])
                || ($result['error']['code'] ?? null) === 'RevisionConflict')) {
            throw new RuntimeException();
        }
        return $result;
    }
}
