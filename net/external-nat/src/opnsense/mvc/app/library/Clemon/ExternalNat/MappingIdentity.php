<?php

namespace Clemon\ExternalNat;

/** An exclusive ingress reservation and the target used for sharing decisions. */
final class MappingIdentity
{
    public static function sameNetwork(array $a, array $b): bool
    {
        unset($a['metadata'], $b['metadata']);
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    // Both reservations span mapping IDs and modes. Never use these internal keys as PF tags.
    public static function reservations(array $entry): array
    {
        $protocol = $entry['protocol'];
        return [
            ($entry['externalAddress'] === '' ? 'dynamic:' . $entry['interface'] . ':' . $entry['family'] : 'external')
                . ':' . $protocol . ':' . $entry['externalAddress'] . ':' . $entry['externalPort'],
            'target:' . $protocol . ':' . $entry['targetAddress'] . ':' . $entry['targetPort'],
        ];
    }
}
