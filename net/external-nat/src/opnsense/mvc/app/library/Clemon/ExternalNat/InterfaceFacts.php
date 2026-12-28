<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Interface bindings. No Config singleton (it may restore an invalid XML). */
final class InterfaceFacts
{
    use InterfaceSample;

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
            $todo = MappingRequest::decode($raw);
            if (property_exists($todo, $interface)) {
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

    public static function current(string $interface): array
    {
        return self::collect(static fn() => self::binding('/conf/config.xml', $interface), RuntimeReader::interfacePair(...));
    }
}
