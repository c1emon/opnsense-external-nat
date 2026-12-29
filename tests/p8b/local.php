<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require __DIR__ . '/policy.php';
verify(PHP_SAPI === 'cli' && is_file('/.dockerenv') && !is_dir('/usr/local/opnsense'));
classes('net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

verify(measurement(['empty']) === ['empty', 0]);
foreach ([[], ['empty', '0', '8'], ['seed', '0', '8'], ['configure', '500', '9'],
    ['configure', '10', '1'], ['clear', '0', '01'], ['clear', 'controller', '101'],
    ['configure', 'controller', '8'], ['configure', '0', '8', 'extra']] as $invalid) {
    rejects(fn() => measurement($invalid));
}
$clean = ['registerAnchors' => true, 'records' => [], 'incidents' => [], 'orphans' => [],
    'emergencyDisabled' => false, 'retiring' => false, 'rollbackId' => null];
$empty = $clean + grant('1', 0);
checkEmpty($empty, 0);
foreach (['registerAnchors' => false, 'records' => [1], 'incidents' => [1], 'orphans' => [1],
    'emergencyDisabled' => true, 'retiring' => true, 'policyUnreadable' => true,
    'rollbackId' => 'x', 'maxMappings' => 1, 'sharing' => [1], 'rules' => [1]] as $key => $value) {
    rejects(fn() => checkEmpty([$key => $value] + $empty, 0));
}
foreach ([['0', '1', 1], ['0', '8', 8], ['50', '1', 51], ['50', '8', 58],
    ['100', '1', 101], ['100', '8', 108], ['500', '1', 501], ['500', '8', 508],
    ['controller', '32', 32], ['controller', '100', 100]] as [$seed, $batch, $n]) {
    foreach (['configure', 'clear'] as $action) {
        verify(measurement([$action, $seed, $batch]) === [$action, $n]);
    }
    $policy = grant('2', $n);
    verify($policy['maxMappings'] === $n && $policy['maxEndpoints'] === $n);
    checkEmpty($clean + $policy, $n);
    rejects(fn() => checkEmpty($clean + $policy, 0));
    rejects(fn() => checkEmpty($empty, $n));
    $entry = ['family' => 'IPv4', 'mode' => 'DNAT', 'interface' => 'wan', 'protocol' => 'TCP',
        'addressType' => 'Static', 'externalAddress' => '10.40.0.2', 'targetAddress' => '10.92.0.40',
        'externalPort' => 20000, 'targetPort' => 30000];
    $allowed = static fn(array $changes) => StaticPolicy::denial((object)($changes + $entry), $policy) === null;
    verify($allowed([]) && $allowed(['externalPort' => 19999 + $n, 'targetPort' => 29999 + $n]));
    foreach ([['externalPort' => 19999], ['targetPort' => 29999], ['externalPort' => 20000 + $n],
        ['targetPort' => 30000 + $n], ['externalAddress' => '10.40.0.3'], ['targetAddress' => '10.92.0.41'],
        ['interface' => 'lan'], ['protocol' => 'UDP'], ['addressType' => 'Dynamic', 'externalAddress' => '']] as $change) {
        verify(!$allowed($change));
    }
}
echo "P8B offline policy and guards OK\n";
