<?php

namespace Clemon\ExternalNat;

/** Immutable network identity and the two exclusive reservations of a static mapping. */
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
            'external:' . $protocol . ':' . $entry['externalAddress'] . ':' . $entry['externalPort'],
            'target:' . $protocol . ':' . $entry['targetAddress'] . ':' . $entry['targetPort'],
        ];
    }
}
