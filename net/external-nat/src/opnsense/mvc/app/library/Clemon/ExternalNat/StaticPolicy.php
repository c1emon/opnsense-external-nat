<?php

namespace Clemon\ExternalNat;

use InvalidArgumentException;

/** A console-only allowlist of exact WAN -> VIP port pairs in a private lab. */
final class StaticPolicy
{
    public static function validate(array $data, array $gateway): void
    {
        if (array_keys($data) !== ['grant', 'records'] || !is_array($data['records'])
            || count($data['records']) > $gateway['capacity']) {
            throw new InvalidArgumentException();
        }
        $grant = $data['grant'];
        if ($grant === null && !$gateway['capacity']) {
            return;
        }
        $pairs = [];
        foreach ($grant['pairs'] as $port => $target) {
            $pairs[] = "$port:$target";
        }
        if (self::grant($grant['wan'], $grant['target'], implode(',', $pairs)) !== $grant
            || !$gateway['readWan'] || !$gateway['registerAnchors'] || count($pairs) !== $gateway['capacity']) {
            throw new InvalidArgumentException();
        }
        $ports = [];
        foreach ($data['records'] as $key => $row) {
            $entry = $row['entry'];
            if (!MappingRequest::id($entry['mappingId']) || $key !== '@' . $entry['mappingId']
                || count($entry) !== 10
                || !is_int($entry['externalPort']) || isset($ports[$entry['externalPort']])
                || self::denial((object)$entry, $grant) !== null
                || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,14}$/D', $row['device'])
                || !in_array($row['phase'], ['Active', 'Paused', 'Stopped', 'Deleting'], true)
                || !in_array($row['result'], ['Pending', 'Failed', 'Succeeded'], true)
                || !is_array($row['deviations']) || !is_bool($row['withdraw'])
                || !ctype_digit($row['mappingVersion']) || !ctype_digit($row['endpointVersion'])
                || !ctype_digit($row['baseRevision'])
                || ($row['result'] === 'Succeeded') !== is_string($row['appliedAt'])) {
                throw new InvalidArgumentException();
            }
            $ports[$entry['externalPort']] = true;
        }
    }

    public static function grant(string $wan, string $target, string $ports): array
    {
        foreach ([$wan, $target] as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || !preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $ip)) {
                throw new InvalidArgumentException();
            }
        }
        if ($wan === $target) {
            throw new InvalidArgumentException();
        }
        $pairs = [];
        foreach (explode(',', $ports) as $pair) {
            if (!preg_match('/^([1-9]\d{0,4}):([1-9]\d{0,4})$/D', $pair, $m)
                || $m[1] > 65535 || $m[2] > 65535 || isset($pairs[$m[1]])
                || in_array((int)$m[2], $pairs, true) || count($pairs) >= 8) {
                throw new InvalidArgumentException();
            }
            $pairs[$m[1]] = (int)$m[2];
        }
        return compact('wan', 'target', 'pairs');
    }

    public static function denial(object $item, ?array $grant): ?string
    {
        $family = $item->family === 'IPv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if ($item->interface === '' || !in_array($item->family, ['IPv4', 'IPv6'], true)
            || !in_array($item->mode, ['DNAT', 'Firewall'], true)
            || !in_array($item->protocol, ['TCP', 'UDP'], true)
            || !in_array($item->addressType, ['Static', 'Dynamic', 'Direct'], true)
            || ($item->mode === 'Firewall') !== ($item->addressType === 'Direct')
            || ($item->mode === 'Firewall' && ($item->family !== 'IPv6'
                || $item->externalPort !== $item->targetPort
                || @inet_pton($item->externalAddress) !== @inet_pton($item->targetAddress)))
            || $item->externalPort < 1 || $item->externalPort > 65535
            || $item->targetPort < 1 || $item->targetPort > 65535
            || !filter_var($item->targetAddress, FILTER_VALIDATE_IP, $family)
            || ($item->addressType !== 'Dynamic' && !filter_var($item->externalAddress, FILTER_VALIDATE_IP, $family))) {
            return 'InvalidEntry';
        }
        if ($item->family !== 'IPv4' || $item->mode !== 'DNAT' || $item->protocol !== 'TCP'
            || $item->addressType !== 'Static') {
            return 'UnsupportedProfile';
        }
        if ($item->interface !== 'wan' || $grant === null || $item->externalAddress !== $grant['wan']
            || $item->targetAddress !== $grant['target']
            || ($grant['pairs'][$item->externalPort] ?? null) !== $item->targetPort) {
            return 'LocalDenied';
        }
        return null;
    }
}
