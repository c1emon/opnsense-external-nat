<?php
namespace Clemon\ExternalNat;

// Only the lab copy. Keep the explicit list independent of future candidate changes.
final class VerifiedBuild
{
    public const FULL_VERSION = '0.10.0';
    public const COMBINATIONS = [
        'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static',
        'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
        'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
        'IPv4/DNAT/TCP/Dynamic', 'IPv4/DNAT/UDP/Dynamic',
        'IPv6/DNAT/TCP/Dynamic', 'IPv6/DNAT/UDP/Dynamic',
    ];
    private const DYNAMIC = ['mode' => 'DNAT', 'addressType' => 'Dynamic', 'multipleExternalEntries' => ['Addresses']];
    public const PROFILES = [
        ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static',
            'multipleExternalEntries' => ['Combined']],
        ['family' => 'IPv6', 'protocol' => 'TCP'] + self::DYNAMIC,
        ['family' => 'IPv6', 'protocol' => 'UDP'] + self::DYNAMIC,
    ];
}
