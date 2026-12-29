<?php

namespace Clemon\ExternalNat;

/** Requalify the plugin and combinations before widening these gates. Platform coverage is reported separately. */
final class VerifiedBuild
{
    public const FULL_VERSION = '1.0.0';
    public const COMBINATIONS = [
        'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
        'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
        'IPv4/DNAT/TCP/Dynamic', 'IPv4/DNAT/UDP/Dynamic', 'IPv6/DNAT/TCP/Dynamic', 'IPv6/DNAT/UDP/Dynamic',
    ];

    // M4A acceptance matrix. Combined covers both pure shapes, never the reverse.
    // Only an explicit local switch for the same tuple can activate sharing.
    public const PROFILES = [
        ['family' => 'IPv4', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Static',
            'multipleExternalEntries' => ['Combined']],
        ['family' => 'IPv6', 'mode' => 'DNAT', 'protocol' => 'TCP', 'addressType' => 'Dynamic',
            'multipleExternalEntries' => ['Addresses']],
        ['family' => 'IPv6', 'mode' => 'DNAT', 'protocol' => 'UDP', 'addressType' => 'Dynamic',
            'multipleExternalEntries' => ['Addresses']],
    ];
}
