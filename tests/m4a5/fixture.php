<?php
namespace Clemon\ExternalNat;

// Fixed inventory only. No general-purpose guest policy or CLI network parameters.
const WAN4 = ['10.40.0.2', '10.40.0.3'];
const WAN6 = ['3ffe:6e61:7404::2', '3ffe:6e61:7404::3'];
const BACK4 = '10.92.0.40';
const BACK6 = '3ffe:6e61:7403::40';

function entries(): array
{
    $entries = [];
    foreach (['a', 'b', 'c', 'd', 'e', 's'] as $id) {
        $v6 = in_array($id, ['c', 'd'], true);
        $entries[$id] = ['mappingId' => "m-$id", 'interface' => 'wan', 'mode' => 'DNAT',
            'family' => $v6 ? 'IPv6' : 'IPv4', 'protocol' => in_array($id, ['b', 'd'], true) ? 'UDP' : 'TCP',
            'addressType' => $id === 's' ? 'Static' : 'Dynamic',
            'externalPort' => match ($id) { 'e' => 56302, 's' => 56303, default => 56301 },
            'targetAddress' => $v6 ? BACK6 : BACK4, 'targetPort' => 56301];
    }
    $entries['s']['externalAddress'] = WAN4[0];
    return $entries;
}

function labPolicy(string $mode): array
{
    verify(in_array($mode, ['full', 'single', 'narrow', 'mixed', 'clear'], true));
    if ($mode === 'clear') {
        return ['rules' => [], 'sharing' => [], 'maxMappings' => 0, 'maxEndpoints' => 0];
    }
    $v4 = ['addressTypes' => ['Dynamic'], 'protocols' => ['TCP', 'UDP'], 'targetPorts' => ['56301'],
        'externalPorts' => ['56301'], 'targetCIDRs' => [BACK4 . '/32'],
        'externalCIDRs' => [WAN4[0] . '/32', WAN4[1] . '/32']] + rule();
    $rules = [$v4, ['name' => 'fixed-scope', 'protocols' => ['TCP'], 'externalPorts' => ['56302'],
        'externalCIDRs' => [WAN4[0] . '/32']] + $v4,
        ['name' => 'dual', 'families' => ['IPv6'], 'addressCategories' => ['GlobalUnicast'],
            'targetCIDRs' => [BACK6 . '/128'], 'externalCIDRs' => $mode === 'narrow'
                ? [WAN6[1] . '/128'] : [WAN6[0] . '/128', WAN6[1] . '/128']] + $v4];
    if ($mode === 'mixed') {
        $rules[] = ['name' => 'static', 'addressTypes' => ['Static'], 'protocols' => ['TCP'],
            'externalCIDRs' => [WAN4[0] . '/32'], 'externalPorts' => ['56303']] + $v4;
    }
    return ['rules' => $rules, 'sharing' => $mode === 'single' ? [] : VerifiedBuild::PROFILES,
        'maxMappings' => $mode === 'mixed' ? 2 : 5, 'maxEndpoints' => $mode === 'mixed' ? 1 : 7];
}

require __DIR__ . '/shared.php';
