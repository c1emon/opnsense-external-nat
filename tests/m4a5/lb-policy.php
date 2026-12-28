<?php
namespace Clemon\ExternalNat;

function lbPolicy(): array
{
    $v4 = ['addressTypes' => ['Dynamic'], 'protocols' => ['TCP', 'UDP'], 'targetPorts' => ['56301'],
        'externalPorts' => ['56301'], 'targetCIDRs' => ['10.92.0.40/32'],
        'externalCIDRs' => ['10.40.0.2/32', '10.40.0.3/32']] + rule();
    $v6 = ['name' => 'dual', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
        'targetCIDRs' => ['fd88:92::40/128'], 'externalCIDRs' => ['3ffe:6e61:7404::2/128', '3ffe:6e61:7404::3/128']] + $v4;
    $sharing = array_values(array_filter(VerifiedBuild::PROFILES, static fn($p) => $p['family'] === 'IPv6'));
    verify(count($sharing) === 2 && array_column($sharing, 'multipleExternalEntries') === [['Addresses'], ['Addresses']]);
    return ['rules' => [$v4, $v6], 'sharing' => $sharing, 'maxMappings' => 4, 'maxEndpoints' => 6];
}
