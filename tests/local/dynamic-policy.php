<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
classes(__DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat');

$entry = ['addressType' => 'Dynamic', 'externalAddress' => ''] + (array)example('create-delete')[1]->request->body->upsert[0]->mapping;
$a = ['addressTypes' => ['Dynamic'], 'externalCIDRs' => ['10.40.0.2/32']] + rule();
$b = ['externalPorts' => ['8445'], 'externalCIDRs' => ['10.40.0.3/32']] + $a;
$state = ['interface' => 'wan', 'rules' => [$a, $a, $b]];
$grants = DynamicPolicy::grants($state, $entry);
$facts = ['dynamic' => ['IPv4' => ['10.40.0.3' => 'Stabilizing', '10.40.0.2' => 'Available']]];
verify(count($grants) === 2 && DynamicPolicy::candidates($grants, $entry, $facts) === ['10.40.0.2' => 'Available']);
verify(DynamicPolicy::candidates($grants, $entry, null) === null);
$state['rules'][] = ['externalPorts' => ['8443']] + $b;
verify(count(DynamicPolicy::candidates(DynamicPolicy::grants($state, $entry), $entry, $facts)) === 2);
foreach ([['targetPorts' => ['444']], ['externalCIDRs' => ['10.50.0.10/32']], ['externalCIDRs' => ['100.64.0.0/10']],
    ['externalCIDRs' => ['127.0.0.0/8']], ['addressCategories' => ['GlobalUnicast']], ['targetCIDRs' => ['10.40.0.0/24']]] as $bad) {
    verify(!DynamicPolicy::grants(['rules' => [$bad + $a]] + $state, $entry));
}
verify(IpAddress::possible('0.0.0.0/0', ['Shared'], '10.0.0.1'));
verify(IpAddress::possible('10.40.0.3/31', ['Private'], '10.40.0.2'));
verify(!IpAddress::possible('2001:db8::/32', ['GlobalUnicast'], 'fd92::40'));
verify(IpAddress::possible('::/0', ['GlobalUnicast'], 'fd92::40'));
