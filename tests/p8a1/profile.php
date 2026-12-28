<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/timing.php';
require __DIR__ . '/workload.php';
// Never emit a sample from a partially failed run.
echo json_encode([
    'mode' => getenv('P8A1_MODE'), 'scenario' => $scenario, 'inventory' => $inventory, 'batch' => $batch,
    'operations' => Profile::$results,
], JSON_THROW_ON_ERROR), "\n";
