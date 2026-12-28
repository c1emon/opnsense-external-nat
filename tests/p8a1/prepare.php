<?php
namespace Clemon\ExternalNat;

use RuntimeException;

// The guest PHP may lack tokenizer. Only the offline build container runs the transformation.
if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || __DIR__ !== '/work/tests/p8a1'
    || is_dir('/usr/local/opnsense') || getenv('ENAT_DISPOSABLE_LAB') !== false || !mkdir('/stage/trace', 0700)) {
    throw new RuntimeException('Expected a fresh prepare.sh staging directory');
}
require __DIR__ . '/probes.php';
$targets = COMMON_PROBES + [
    'InterfaceFacts' => ['binding', 'current'],
    'RuntimeReader' => ['interfacePair', 'localAddresses', 'pf', 'read', 'collect'],
    'PfObservation' => ['sample', 'compare'],
    'StaticAnchor' => ['read', 'load'],
];
$lib = 'net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat';
$checks = ['VerifiedBuild' => [hash_file('sha256', 'tests/m4a6/VerifiedBuild.php')]];
foreach ($targets as $class => $methods) {
    $source = file_get_contents("$lib/$class.php");
    $input = hash('sha256', $source);
    $source = probeSource($class, $source, $methods);
    if ($class === 'StaticAnchor') {
        // Each span covers proc_open through proc_close only, excluding the disable check.
        $start = '$proc = proc_open(';
        $end = "throw new RuntimeException('Cannot load anchor');\n            }";
        $source = once($source, $start,
            "Profile::enter(\$mode === '-nf' ? 'pf.preflight' : 'pf.load'); try { $start");
        $source = once($source, $end, "$end } finally { Profile::leave(); }");
        \PhpToken::tokenize($source, TOKEN_PARSE);
    }
    if (file_put_contents("/stage/trace/$class.php", $source) !== strlen($source)) {
        throw new RuntimeException('Incomplete trace overlay');
    }
    $checks[$class] = [$input, hash('sha256', $source)];
}
$json = json_encode($checks, JSON_THROW_ON_ERROR);
if (file_put_contents('/stage/trace/checks.json', $json) !== strlen($json)) {
    throw new RuntimeException('Incomplete trace checks');
}
