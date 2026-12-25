<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Ethernet IPv4. No Config singleton (it may restore an invalid XML). */
final class InterfaceFacts
{
    public static function binding(string $path, string $interface, string $pending = '/tmp/.interfaces.todo'): array
    {
        $xml = @simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false || $xml->getName() !== 'opnsense' || count($xml->interfaces) !== 1) {
            throw new RuntimeException('Invalid configuration');
        }
        $nicConfig = $xml->interfaces->{$interface};
        if (count($nicConfig) === 0) {
            throw new \OutOfBoundsException('Unknown interface');
        }
        if (
            count($nicConfig) !== 1 || count($nicConfig->if) !== 1 || count($nicConfig->enable) !== 1
            || !in_array((string)$nicConfig->enable, ['', '1'], true)
            || count($nicConfig->ipaddr) > 1 || count($nicConfig->ipaddrv6) > 1
        ) {
            throw new RuntimeException('Ambiguous interface');
        }
        $device = (string)$nicConfig->if;
        foreach ($xml->interfaces->children() as $name => $nic) {
            if ($name !== $interface && (string)$nic->if === $device) {
                throw new RuntimeException('Shared interface device');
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
            if (!is_object($todo) || property_exists($todo, $interface)) {
                throw new RuntimeException('Pending interface assignment');
            }
            foreach ($todo as $change) {
                $action = $change->pending_action ?? null;
                if ($action !== 'delete' && ($action !== 'relink' || !is_string($change->pending_if ?? null)
                    || $change->pending_if === $device)) {
                    throw new RuntimeException('Uncertain interface assignment');
                }
            }
        }
        // Compare the original modes too, including transitions between dynamic modes.
        return ['device' => $device, 'IPv4' => (string)$nicConfig->ipaddr, 'IPv6' => (string)$nicConfig->ipaddrv6];
    }

    /** Compare complete kernel samples, never infer loss from an unstable observation. */
    public static function collect(callable $binding, callable $read): array
    {
        $before = $binding();
        $mode = $before['IPv4'];
        if ($mode !== 'dhcp' && !filter_var($mode, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new RuntimeException('Unverified interface mode');
        }
        $first = self::decode($read($before['device']));
        $last = self::decode($read($before['device']));
        $addresses = self::addresses($last->IPv4 ?? null);
        try {
            $after = $binding();
        } catch (\OutOfBoundsException $error) {
            throw new RuntimeException('Interface disappeared during observation', 0, $error);
        }
        if ($after !== $before || $first->index !== $last->index || $last->now < $first->now
            || $first->link !== $last->link || $last->link === 'Unknown'
            || self::addresses($first->IPv4 ?? null) !== $addresses) {
            throw new RuntimeException('Observation changed');
        }
        return [
            'device' => $before['device'], 'link' => $last->link,
            'addresses' => $last->link === 'Up' ? array_keys($addresses) : [],
            'observedAt' => gmdate('c', $last->observed),
        ];
    }

    public static function current(string $interface): array
    {
        return self::collect(static fn() => self::binding('/conf/config.xml', $interface), RuntimeReader::interface(...));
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

    private static function addresses(mixed $items): array
    {
        if (!is_array($items)) {
            throw new RuntimeException('Missing address sample');
        }
        $addresses = [];
        foreach ($items as $raw) {
            if (!is_string($raw->address ?? null)
                || !filter_var($raw->address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || !is_int($raw->prefixLength ?? null) || $raw->prefixLength < 0 || $raw->prefixLength > 32
                || isset($addresses[$raw->address])) {
                throw new RuntimeException('Invalid address sample');
            }
            $addresses[$raw->address] = $raw->prefixLength;
        }
        ksort($addresses);
        return $addresses;
    }
}
