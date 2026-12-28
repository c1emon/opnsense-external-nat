<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../m4a5/shared.php';

const WAN4 = ['10.40.0.2', '10.40.0.3'];
const WAN6 = ['3ffe:6e61:7404::2', '3ffe:6e61:7404::3'];
const BACK4 = '10.92.0.40';
const BACK6 = '3ffe:6e61:7403::40';

function entries(): array
{
    $entries = [];
    foreach (str_split('tuvwfghijsabcd') as $id) {
        $direct = str_contains('fg', $id);
        $v6 = $direct || str_contains('vwcd', $id);
        $dynamic = str_contains('abcd', $id);
        $entry = ['mappingId' => "m-$id", 'interface' => 'wan', 'mode' => $direct ? 'Firewall' : 'DNAT',
            'family' => $v6 ? 'IPv6' : 'IPv4', 'protocol' => str_contains('uwgbd', $id) ? 'UDP' : 'TCP',
            'addressType' => $dynamic ? 'Dynamic' : ($direct ? 'Direct' : 'Static'),
            'externalPort' => match ($id) { 'h', 'j' => 56302, 's' => 56303, default => 56301 },
            'targetAddress' => $v6 ? BACK6 : BACK4, 'targetPort' => $id === 'a' ? 56302 : 56301];
        if (!$dynamic) {
            $entry['externalAddress'] = $direct ? BACK6 : ($v6 ? 'fd40::2' : WAN4[(int)str_contains('ij', $id)]);
        }
        $entries[$id] = $entry;
    }
    return $entries;
}

function labPolicy(string $mode): array
{
    verify(in_array($mode, ['full', 'addresses', 'ports', 'single', 'quota', 'revoke', 'clear'], true));
    if ($mode === 'clear') {
        return ['rules' => [], 'sharing' => [], 'maxMappings' => 0, 'maxEndpoints' => 0];
    }
    $v4 = ['protocols' => ['TCP', 'UDP'], 'targetPorts' => ['56301'], 'externalPorts' => ['56301'],
        'targetCIDRs' => [BACK4 . '/32'], 'externalCIDRs' => [WAN4[0] . '/32']] + rule();
    $v6 = ['families' => ['IPv6'], 'targetCIDRs' => [BACK6 . '/128'], 'addressCategories' => ['GlobalUnicast']] + $v4;
    $rules = [
        ['protocols' => ['TCP'], 'externalPorts' => ['56301-56303'], 'externalCIDRs' => ['10.40.0.2/32', '10.40.0.3/32']] + $v4,
        ['name' => 'udp', 'protocols' => ['UDP']] + $v4,
        ['name' => 'static6', 'externalCIDRs' => ['fd40::2/128'], 'addressCategories' => ['ULA']] + $v6,
        ['name' => 'direct', 'modes' => ['Firewall'], 'addressTypes' => ['Direct'], 'externalCIDRs' => [BACK6 . '/128']] + $v6,
    ];
    if ($mode !== 'revoke') {
        $dyn = ['addressTypes' => ['Dynamic']];
        $scope = ['externalCIDRs' => ['10.40.0.2/32', '10.40.0.3/32']] + $dyn;
        $rules[] = ['name' => 'dyn-tcp', 'protocols' => ['TCP'], 'targetPorts' => ['56302']] + $scope + $v4;
        $rules[] = ['name' => 'dyn-udp', 'protocols' => ['UDP']] + $scope + $v4;
        $rules[] = ['name' => 'dyn6', 'externalCIDRs' => [WAN6[0] . '/128', WAN6[1] . '/128']] + $dyn + $v6;
    }
    $sharing = VerifiedBuild::PROFILES;
    if ($mode === 'single') {
        $sharing = [];
    } elseif ($mode === 'revoke') {
        $sharing = [$sharing[0]];
    } elseif (in_array($mode, ['addresses', 'ports'], true)) {
        $sharing[0]['multipleExternalEntries'] = [ucfirst($mode)];
    }
    return ['rules' => $rules, 'sharing' => $sharing, 'maxMappings' => $mode === 'quota' ? 2 : 12,
        'maxEndpoints' => $mode === 'quota' ? 1 : 14];
}
