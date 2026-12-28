<?php
namespace Clemon\ExternalNat;

function staticLBPolicy(string $scenario): array
{
    $v4 = ['targetPorts' => ['56301'], 'externalPorts' => ['56301'], 'protocols' => ['TCP', 'UDP'],
        'externalCIDRs' => ['10.40.0.2/32'], 'targetCIDRs' => ['10.92.0.40/32']] + rule();
    if ($scenario === 'combined') {
        $combined = ['protocols' => ['TCP'], 'externalPorts' => ['56301-56302'],
            'externalCIDRs' => ['10.40.0.2/32', '10.40.0.3/32']] + $v4;
        $sharing = [['mode' => 'DNAT', 'family' => 'IPv4', 'protocol' => 'TCP', 'addressType' => 'Static',
            'multipleExternalEntries' => ['Combined']]];
        return ['rules' => [$combined], 'sharing' => $sharing, 'maxMappings' => 3, 'maxEndpoints' => 2];
    }
    verify($scenario === 'firewall');
    $vip = '3ffe:6e61:7403::40/128';
    $v6 = ['name' => 'v6', 'families' => ['IPv6'], 'addressCategories' => ['ULA'],
        'targetCIDRs' => [$vip], 'externalCIDRs' => ['fd40::2/128']] + $v4;
    $direct = ['name' => 'direct', 'modes' => ['Firewall'], 'addressTypes' => ['Direct'],
        'addressCategories' => ['GlobalUnicast'], 'externalCIDRs' => [$vip]] + $v6;
    return ['rules' => [$v4, $v6, $direct], 'sharing' => [], 'maxMappings' => 4, 'maxEndpoints' => 4];
}
