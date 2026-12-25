<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** M1 static Ethernet WAN. No Config singleton (it may restore an invalid XML). */
final class InterfaceFacts
{
    private const FLAGS = ['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'];

    public static function binding(string $path, string $pending = '/tmp/.interfaces.todo'): array
    {
        $xml = @simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false || $xml->getName() !== 'opnsense' || count($xml->interfaces) !== 1) {
            throw new RuntimeException('Invalid configuration');
        }
        $wan = $xml->interfaces->wan;
        if (
            count($wan) !== 1 || count($wan->if) !== 1 || count($wan->enable) !== 1
            || !in_array((string)$wan->enable, ['', '1'], true)
            || count($wan->ipaddr) > 1 || count($wan->ipaddrv6) > 1
        ) {
            throw new RuntimeException('Ambiguous WAN');
        }
        $device = (string)$wan->if;
        foreach ($xml->interfaces->children() as $name => $nic) {
            if ($name !== 'wan' && (string)$nic->if === $device) {
                throw new RuntimeException('Shared WAN device');
            }
        }
        // Assignment apply can reconfigure the kernel before persisting the new XML.
        clearstatcache(true, $pending);
        if (is_link($pending) || file_exists($pending)) {
            if (is_link($pending) || !is_file($pending)) {
                throw new RuntimeException('Unsafe assignment state');
            }
            $raw = @file_get_contents($pending, false, null, 0, 65537);
            if ($raw === false || strlen($raw) > 65536) {
                throw new RuntimeException('Unreadable assignment state');
            }
            $todo = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
            if (!is_object($todo) || property_exists($todo, 'wan')) {
                throw new RuntimeException('Pending WAN assignment');
            }
            foreach ($todo as $change) {
                $action = $change->pending_action ?? null;
                if ($action !== 'delete' && ($action !== 'relink' || !is_string($change->pending_if ?? null)
                    || $change->pending_if === $device)) {
                    throw new RuntimeException('Uncertain WAN assignment');
                }
            }
        }
        // Compare the original modes too, including transitions between dynamic modes.
        return ['device' => $device, 'IPv4' => (string)$wan->ipaddr, 'IPv6' => (string)$wan->ipaddrv6];
    }

    public static function collect(callable $snapshot, callable $binding, callable $read): array
    {
        $before = $snapshot();
        $result = ['revision' => $before['revision']];
        if (!$before['wanAuthorized']) {
            return $result + ['error' => 'LocalDenied'];
        }

        $wan = $binding();
        $device = $wan['device'];
        $first = self::decode($read($device));
        $last = self::decode($read($device));
        if (
            $binding() !== $wan || $snapshot() !== $before
            || $first->index !== $last->index || $last->now < $first->now
        ) {
            throw new RuntimeException('Observation changed');
        }

        $observed = gmdate('c', $last->observed);
        foreach (['IPv4', 'IPv6'] as $family) {
            $v6 = $family === 'IPv6';
            if (!filter_var($wan[$family], FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)) {
                // Only static modes have a confirmed device in M1.3 (e.g. 6rd can use wan_stf).
                $result[$family] = [
                    'interface' => 'wan', 'family' => $family, 'device' => null,
                    'link' => 'Unknown', 'readiness' => 'Unknown', 'complete' => false,
                    'addresses' => [], 'observedAt' => $observed, 'reasons' => ['EvidenceIncomplete'],
                ];
                continue;
            }
            $a = self::addresses($first->$family ?? null, $v6);
            $b = self::addresses($last->$family ?? null, $v6);
            // Compare monotonic deadlines, never the ticking remaining seconds.
            $stable = $first->link === $last->link && $a === $b && $b !== null
                && (!$v6 || $first->ipv6Enabled === $last->ipv6Enabled);
            $ready = 'Unknown';
            $items = [];
            $expected = inet_ntop(inet_pton($wan[$family]));
            // A missing static identity cannot authorize disclosure of other addresses.
            if (!isset($a[$expected], $b[$expected])) {
                $b = [];
                $stable = false;
            }
            foreach ($b ?? [] as $address => $item) {
                $usable = true;
                if ($v6 && $item['flags'] === null) {
                    $stable = false;
                    $item['flags'] = array_fill_keys(self::FLAGS, null);
                    $item['preferredLifetime'] = $item['validLifetime'] = ['kind' => 'Unknown', 'seconds' => null];
                } elseif ($v6) {
                    foreach (['preferred', 'valid'] as $kind) {
                        $lifetime = self::lifetime($item[$kind . 'Until'], $last->now);
                        $item[$kind . 'Lifetime'] = $lifetime;
                        unset($item[$kind . 'Until']);
                        $usable = $usable && $lifetime['kind'] !== 'Expired';
                    }
                    $usable = $usable && !in_array(true, $item['flags'], true);
                }
                if ($last->link === 'Up' && $address === $expected && $usable && (!$v6 || $last->ipv6Enabled === true)) {
                    $ready = 'Ready';
                }
                $items[] = $item;
            }
            if (!$stable) {
                $ready = 'Unknown';
            }
            if ($last->link === 'Down' || ($v6 && $last->ipv6Enabled === false)) {
                $ready = 'NotReady';
            }
            $result[$family] = [
                'interface' => 'wan',
                'family' => $family,
                'device' => $device,
                'link' => $last->link,
                'readiness' => $ready,
                'complete' => $ready === 'Ready',
                'addresses' => $items,
                'observedAt' => $observed,
                'reasons' => $ready === 'Ready' ? [] : ['EvidenceIncomplete'],
            ];
        }
        return $result;
    }

    private static function decode(string $raw): object
    {
        $sample = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
        if (
            !is_int($sample->index ?? null) || $sample->index <= 0
            || !is_int($sample->now ?? null) || $sample->now < 0
            || !is_int($sample->observed ?? null) || $sample->observed <= 0
            || !property_exists($sample, 'ipv6Enabled')
            || !in_array($sample->ipv6Enabled, [true, false, null], true)
            || !in_array($sample->link ?? null, ['Up', 'Down', 'Unknown'], true)
        ) {
            throw new RuntimeException('Invalid device sample');
        }
        return $sample;
    }

    private static function addresses(mixed $items, bool $v6): ?array
    {
        if (!is_array($items)) {
            return null;
        }
        $addresses = [];
        foreach ($items as $raw) {
            if (
                !is_string($raw->address ?? null)
                || !filter_var($raw->address, FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
                || !is_int($raw->prefixLength ?? null)
                || $raw->prefixLength < 0 || $raw->prefixLength > ($v6 ? 128 : 32)
            ) {
                return null;
            }
            $ip = inet_ntop(inet_pton($raw->address));
            if (isset($addresses[$ip])) {
                return null;
            }
            $item = ['address' => $ip, 'prefixLength' => $raw->prefixLength];
            if ($v6 && ($raw->flags ?? null) === null) {
                $item['flags'] = null;
            } elseif ($v6) {
                foreach (self::FLAGS as $name) {
                    if (!is_bool($raw->flags->$name ?? null)) {
                        return null;
                    }
                    $item['flags'][$name] = $raw->flags->$name;
                }
                foreach (['preferredUntil', 'validUntil'] as $key) {
                    if (!is_int($raw->$key ?? null) || $raw->$key < -1) {
                        return null;
                    }
                    $item[$key] = $raw->$key;
                }
                if ($item['validUntil'] !== -1
                    && ($item['preferredUntil'] === -1 || $item['preferredUntil'] > $item['validUntil'])) {
                    return null;
                }
            }
            $addresses[$ip] = $item;
        }
        ksort($addresses);
        return $addresses;
    }

    private static function lifetime(int $until, int $now): array
    {
        if ($until === -1) {
            return ['kind' => 'Infinite', 'seconds' => null];
        }
        $seconds = max(0, $until - $now);
        return ['kind' => $seconds ? 'Finite' : 'Expired', 'seconds' => $seconds];
    }
}
