<?php

namespace Clemon\ExternalNat;

/** Requalify the plugin and combinations before widening these gates. Platform coverage is reported separately. */
final class VerifiedBuild
{
    public const FULL_VERSION = null;
    public const COMBINATIONS = [
        'IPv4/DNAT/TCP/Static', 'IPv4/DNAT/UDP/Static', 'IPv6/DNAT/TCP/Static', 'IPv6/DNAT/UDP/Static',
        'IPv6/Firewall/TCP/Direct', 'IPv6/Firewall/UDP/Direct',
    ];
    public const PROFILES = [];
}
