<?php

use Clemon\ExternalNat\PfObservation;
use Clemon\ExternalNat\RuntimeReader;

if (PHP_SAPI !== 'cli' || getenv('ENAT_DISPOSABLE_LAB') !== '1') {
    exit(2);
}
$lib = '/usr/local/opnsense/mvc/app/library/Clemon/ExternalNat/';
foreach (['RuntimeReader', 'DnatConflict', 'PfObservation'] as $name) {
    require_once $lib . $name . '.php';
}

function inspect(callable $read): array
{
    return PfObservation::inspect(
        $read, 'vtnet0', '10.40.0.2', 8443, '10.50.0.10', 443, 'enat_0123456789abcdef'
    );
}

if (basename($_SERVER['SCRIPT_FILENAME']) === 'probe.php') {
    $report = inspect(RuntimeReader::pf(...));
    $rules = $report['runtime']['rules'];
    printf(
        "%s rules=%d target=%s conflict=%s anchorRisk=%d blocked=%d\n",
        $report['runtime']['result'],
        count($rules),
        $rules[0]['translation']['address'] ?? '-',
        $report['conflict'],
        $report['anchorRisk'],
        $report['blocked']
    );
}
