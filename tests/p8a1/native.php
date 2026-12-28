<?php
namespace Clemon\ExternalNat;

use RuntimeException;

// device.php checks the lab identity before requiring this file and loads the returned library only.
return (static function (): string {
    $installed = '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat';
    $mode = getenv('P8A1_MODE');
    if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1'
        || !preg_match('~^/tmp/p8a1\.[a-zA-Z0-9]{8}/tests/p8a1$~D', __DIR__)
        || !in_array($mode, ['plain', 'trace'], true) || !is_file("$installed/autoload.php")
        || spl_autoload_functions() || class_exists(StateStore::class, false)) {
        throw new RuntimeException('Expected a fresh disposable guest CLI process');
    }
    require_once __DIR__ . '/timing.php';
    if ($mode === 'plain') {
        return $installed;
    }

    $trace = __DIR__ . '/trace';
    $checks = json_decode(file_get_contents("$trace/checks.json"), true, 4, JSON_THROW_ON_ERROR);
    if (!isset($checks['VerifiedBuild'], $checks['StateStore'], $checks['StaticAnchor'],
        $checks['InterfaceFacts'], $checks['RuntimeReader'], $checks['MappingStorage'], $checks['PfObservation'])) {
        throw new RuntimeException('Incomplete trace checks');
    }
    $copy = __DIR__ . '/lib.' . bin2hex(random_bytes(6));
    if (!mkdir($copy, 0700)) {
        throw new RuntimeException('Cannot create private trace copy');
    }
    foreach (glob("$installed/*.php") as $file) {
        $class = basename($file, '.php');
        $source = file_get_contents($file);
        if ($source === false || $source === '') {
            throw new RuntimeException('Unreadable library');
        }
        if (isset($checks[$class])) {
            $pair = $checks[$class];
            if (hash('sha256', $source) !== $pair[0]) {
                throw new RuntimeException("Installed input differs: $class");
            }
            if ($class !== 'VerifiedBuild') {
                $source = file_get_contents("$trace/$class.php");
                if ($source === false || hash('sha256', $source) !== $pair[1]) {
                    throw new RuntimeException("Trace overlay differs: $class");
                }
            }
            unset($checks[$class]);
        }
        if (file_put_contents("$copy/$class.php", $source) !== strlen($source)) {
            throw new RuntimeException('Incomplete trace copy');
        }
    }
    if ($checks || !is_file("$copy/autoload.php")) {
        throw new RuntimeException('Missing native measurement target');
    }
    return $copy;
})();
