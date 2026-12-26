<?php
namespace Clemon\ExternalNat;
require __DIR__ . '/../support/common.php';
$lib = __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat';
require "$lib/PfObservation.php";
require "$lib/StaticAnchor.php";
class RuntimeReader
{
    public static function pf(): array
    {
        global $sets;
        return ['nat' => '', 'filter' => '', 'children' => '', 'filterRules' => '',
            'rdrRules' => $sets['rdrRules'][0] . "\n"];
    }
}
$sets = ['stable' => true, 'children' => [], 'hooks' => true, 'filterRules' => [],
    'rdrRules' => ['rdr on vtnet1 inet proto tcp from any to 10.40.0.2 port = 8443 tag stray -> 10.50.0.10 port 443']];
try {
    StaticAnchor::read([]);
    verify(false, 'Normal read needs hooks');
} catch (PfUnavailable) {
}
$pf = StaticAnchor::read([], true);
verify(!$pf['hooks'] && !$pf['removable'] && !$pf['complete']);
$pf = StaticAnchor::reconcile([], $sets);
verify(!$pf['complete'] && $pf['removable'] && !$pf['live']);
rejects(fn() => StaticAnchor::reconcile([], ['children' => ['child']] + $sets));
rejects(fn() => StaticAnchor::reconcile([], ['stable' => false] + $sets));
$sets['filterRules'][] = 'unparsed';
$pf = StaticAnchor::reconcile([], $sets);
verify(!$pf['complete'] && !$pf['removable']);
echo "Foreign rules distinguished from unstable, nested and unreadable anchors\n";
