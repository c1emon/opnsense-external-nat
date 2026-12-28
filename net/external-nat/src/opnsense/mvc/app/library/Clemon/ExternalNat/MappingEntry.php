<?php

namespace Clemon\ExternalNat;

/** Network invariants, independent of the profiles currently offered for admission. */
final class MappingEntry
{
    public const PROTOCOLS = ['TCP', 'UDP'];

    public static function valid(object $item): bool
    {
        if (!is_string($item->interface ?? null) || $item->interface === ''
            || !in_array($item->family ?? null, ['IPv4', 'IPv6'], true)
            || !in_array($item->protocol ?? null, self::PROTOCOLS, true)
            || !is_int($item->externalPort ?? null) || $item->externalPort < 1 || $item->externalPort > 65535
            || !is_int($item->targetPort ?? null) || $item->targetPort < 1 || $item->targetPort > 65535
            || !is_string($item->targetAddress ?? null) || IpAddress::family($item->targetAddress) !== $item->family
            || !is_string($item->externalAddress ?? null)) {
            return false;
        }
        if (($item->addressType ?? null) === 'Dynamic') {
            // MappingRequest supplies the empty placeholder for the omitted address.
            return ($item->mode ?? null) === 'DNAT' && $item->externalAddress === '';
        }
        if (IpAddress::family($item->externalAddress) !== $item->family) {
            return false;
        }
        $same = IpAddress::canonical($item->externalAddress) === IpAddress::canonical($item->targetAddress);
        return match ($item->mode ?? null) {
            'DNAT' => ($item->addressType ?? null) === 'Static' && !$same,
            'Firewall' => ($item->addressType ?? null) === 'Direct' && $item->family === 'IPv6'
                && $same && $item->externalPort === $item->targetPort
                && IpAddress::category($item->targetAddress) === 'GlobalUnicast',
            default => false,
        };
    }

    /** Only canonical, historically eligible static DNAT pairs have v7 PF ownership tags. */
    public static function validV7(array $entry): bool
    {
        return ($entry['mode'] ?? null) === 'DNAT' && ($entry['addressType'] ?? null) === 'Static'
            && self::valid((object)$entry)
            && IpAddress::canonical($entry['externalAddress']) === $entry['externalAddress']
            && IpAddress::canonical($entry['targetAddress']) === $entry['targetAddress']
            && IpAddress::category($entry['externalAddress']) !== null && IpAddress::category($entry['targetAddress']) !== null;
    }

    public static function validV8(array $entry): bool
    {
        return self::validV7($entry) || (($entry['mode'] ?? null) === 'Firewall' && self::valid((object)$entry)
            && $entry['externalAddress'] === $entry['targetAddress']
            && IpAddress::canonical($entry['targetAddress']) === $entry['targetAddress']);
    }
}
