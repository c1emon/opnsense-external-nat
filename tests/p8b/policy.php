<?php
namespace Clemon\ExternalNat;

function measurement(array $args): array
{
    if ($args === ['empty']) {
        return ['empty', 0];
    }
    verify(count($args) === 3 && in_array($args[0], ['configure', 'clear'], true));
    [$action, $seed, $batch] = $args;
    if ($seed === 'controller') {
        verify(in_array($batch, ['32', '100'], true));
        return [$action, (int)$batch];
    }
    verify(in_array($seed, ['0', '50', '100', '500'], true) && in_array($batch, ['1', '8'], true));
    return [$action, (int)$seed + (int)$batch];
}

function grant(string $revision, int $total): array
{
    return StaticPolicy::config(['revision' => $revision, 'interface' => 'wan',
        'maxMappings' => $total, 'maxEndpoints' => $total, 'sharing' => [],
        'rules' => !$total ? [] : [['externalCIDRs' => ['10.40.0.2/32'],
            'externalPorts' => ['20000-' . (19999 + $total)], 'targetCIDRs' => ['10.92.0.40/32'],
            'targetPorts' => ['30000-' . (29999 + $total)]] + rule()]]);
}

function checkEmpty(array $state, int $total): void
{
    verify($state['registerAnchors'] && $state['records'] === [] && $state['incidents'] === []
        && $state['orphans'] === [] && !$state['emergencyDisabled'] && !$state['retiring']
        && $state['rollbackId'] === null && empty($state['policyUnreadable']), 'Expected clean empty state');
    verify(StateStore::configuration($state) == grant($state['revision'], $total), 'Unexpected authorization');
}
