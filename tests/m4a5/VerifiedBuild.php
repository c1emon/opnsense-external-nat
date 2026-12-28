<?php
namespace Clemon\ExternalNat;

// Only copied over the gate in a separate disposable build tree by build.sh.
final class VerifiedBuild
{
    public const FULL_VERSION = '0.10.0';
    public const COMBINATIONS = [
        'IPv4/DNAT/TCP/Static',
        'IPv4/DNAT/TCP/Dynamic', 'IPv4/DNAT/UDP/Dynamic',
        'IPv6/DNAT/TCP/Dynamic', 'IPv6/DNAT/UDP/Dynamic',
    ];
    private const DYNAMIC = ['mode' => 'DNAT', 'addressType' => 'Dynamic'];
    public const PROFILES = [
        ['family' => 'IPv4', 'protocol' => 'TCP', 'multipleExternalEntries' => ['Ports']] + self::DYNAMIC,
        ['family' => 'IPv6', 'protocol' => 'TCP', 'multipleExternalEntries' => ['Addresses']] + self::DYNAMIC,
        ['family' => 'IPv6', 'protocol' => 'UDP', 'multipleExternalEntries' => ['Addresses']] + self::DYNAMIC,
    ];
}
