<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
$src = __DIR__ . '/../../net/external-nat/src';
$lib = "$src/opnsense/mvc/app/library/Clemon/ExternalNat";
require "$lib/autoload.php";
foreach (glob("$lib/[A-Z]*.php") as $path) {
    $class = __NAMESPACE__ . '\\' . basename($path, '.php');
    verify(class_exists($class) || trait_exists($class) || interface_exists($class), $class);
}
verify(!class_exists('OtherVendor\\MappingService') && !class_exists(__NAMESPACE__ . '\\Api\\V1Controller'));
$makefile = file_get_contents(__DIR__ . '/../../net/external-nat/Makefile');
verify(preg_match('/^PLUGIN_VERSION=\s*(\S+)$/m', $makefile, $match) === 1);
verify($match[1] === '0.10.0');
verify(Snapshot::capabilities(['pluginVersion' => $match[1], 'platformVersion' => '26.7',
    'authorized' => true, 'combinations' => StaticProfile::COMBINATIONS, 'registerAnchors' => true, 'verifiedBuild' => true])['compatibility'] === 'Unsupported');
