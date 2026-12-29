<?php

namespace Clemon\ExternalNat;

use OPNsense\Core\Backend;
use RuntimeException;

final class MappingChannel
{
    public static function validateResume(object $request, array $reply): void
    {
        $revision = $reply['revision'] ?? null;
        $protection = $reply['protection'] ?? null;
        $events = $protection['incidents'] ?? null;
        $outcome = $reply['outcome'] ?? null;
        if (($reply['apiVersion'] ?? null) !== 'v1' || ($reply['eventId'] ?? null) !== $request->eventId
            || !is_string($revision) || !ctype_digit($revision) || (string)(int)$revision !== $revision
            || $revision < $request->expectedRevision || !in_array($outcome, ['Resolved', 'Rejected', 'Unknown'], true)
            || !is_bool($protection['complete'] ?? null) || !is_bool($protection['emergencyDisabled'] ?? null)
            || !is_bool($protection['retiring'] ?? null) || !is_array($events) || !array_is_list($events)
            || array_key_exists('results', $reply) || array_key_exists('error', $reply)) {
            throw new RuntimeException('Invalid resume result');
        }
        $seen = [];
        foreach ($events as $event) {
            if (!MappingRequest::id($event['eventId'] ?? null) || isset($seen[$event['eventId']])
                || !in_array($event['reason'] ?? null, ['PortViolation', 'IsolationViolation'], true)
                || !is_array($event['mappingIds'] ?? null) || !array_is_list($event['mappingIds'])
                || array_filter($event['mappingIds'], static fn($id) => !MappingRequest::id($id))
                || array_unique($event['mappingIds']) !== $event['mappingIds']) {
                throw new RuntimeException('Invalid incident');
            }
            $seen[$event['eventId']] = true;
        }
        if ($outcome === 'Resolved' && (!$protection['complete'] || isset($seen[$request->eventId])
            || $revision <= $request->expectedRevision)) {
            throw new RuntimeException('Unconfirmed resolution');
        }
    }

    public static function request(string $action, string $raw): array
    {
        $result = self::exchange($action, $raw);
        return self::validate($result, $action, $raw);
    }

    public static function exchange(string $action, string $raw): array
    {
        if (!in_array($action, [...MappingRequest::MAINTENANCE, 'apply', 'check', 'observe', 'resume', ...ManagementRequest::ACTIONS], true)) {
            throw new RuntimeException();
        }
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
        return $result;
    }

    private static function validate(array $result, string $action, string $raw): array
    {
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
        if ($action === 'resume') {
            if (($result['error']['code'] ?? null) === 'RevisionConflict' && !isset($result['outcome'])
                && ($result['apiVersion'] ?? null) === 'v1' && is_string($result['revision'] ?? null)) {
                return $result;
            }
            self::validateResume(MappingRequest::parse('resume', $raw), $result);
            return $result;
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
