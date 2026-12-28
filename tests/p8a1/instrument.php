<?php
namespace Clemon\ExternalNat;

use RuntimeException;

$root = getcwd();
if (PHP_SAPI !== 'cli' || !is_file('/.dockerenv') || !preg_match('~^/tmp/p8a1\.[a-zA-Z0-9]+$~D', $root)
    || __DIR__ !== "$root/tests/p8a1" || is_dir('/usr/local/opnsense') || getenv('ENAT_DISPOSABLE_LAB') !== false) {
    throw new RuntimeException('Only instrument the disposable run.sh copy');
}

require __DIR__ . '/probes.php';
$lib = 'net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat';
foreach (COMMON_PROBES + [
    'simulation' => ['binding', 'current', 'localAddresses', 'read', 'load'],
] as $class => $methods) {
    $file = $class === 'simulation' ? 'tests/support/simulation.php' : "$lib/$class.php";
    $source = probeSource($class, file_get_contents($file), $methods);
    if (file_put_contents($file, $source) !== strlen($source)) {
        throw new RuntimeException('Incomplete temporary copy');
    }
}
