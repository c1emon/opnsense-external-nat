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
        if (($response['nonce'] ?? null) !== $nonce || ($response['action'] ?? null) !== $action || !is_array($result)) {
            throw new RuntimeException();
        }
        if (in_array($action, MappingRequest::MAINTENANCE, true)) {
            if ((count($result) === 1 && in_array($result['error']['code'] ?? null, ['PendingOperation', 'IdentityConflict', 'RevisionConflict'], true))
                || (!array_key_exists('error', $result) && is_string($result['revision'] ?? null)
                    && preg_match('/^(0|[1-9][0-9]*)$/D', $result['revision']) && is_bool($result['accepted'] ?? null)
                    && is_bool($result['protection']['complete'] ?? null)
                    && is_bool($result['protection']['emergencyDisabled'] ?? null)
                    && is_bool($result['protection']['retiring'] ?? null)
                    && is_array($result['protection']['incidents'] ?? null) && array_is_list($result['protection']['incidents'])
                    && is_array($result['risks'] ?? null) && array_is_list($result['risks']))) {
                return $result;
            }
            throw new RuntimeException();
        }
        if (($result['apiVersion'] ?? null) !== 'v1' || !(is_string($result['revision'] ?? null)
                || (in_array($action, ['apply', 'check'], true) && array_key_exists('revision', $result) && $result['revision'] === null))
            || !(isset($result[$action === 'observe' ? 'mappings' : 'results'])
                || ($result['error']['code'] ?? null) === 'RevisionConflict')) {
            throw new RuntimeException();
        }
        return $result;
    }
}
