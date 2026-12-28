<?php
namespace Clemon\ExternalNat;

// The child validates the exact static 0/8 grants, empty anchor and lab identity before writing.
// Leave the accepted mappings in place for independent new-flow checks and explicit deletion.
require __DIR__ . '/../support/common.php';
verify(PHP_SAPI === 'cli' && $argc === 1 && PHP_OS_FAMILY === 'BSD'
    && getenv('ENAT_DISPOSABLE_LAB') === '1' && getenv('P8A1_MODE') === 'plain'
    && trim(shell_exec('hostname')) === 'OPNsense.internal');
classes(require __DIR__ . '/native.php');
$store = new StateStore();
$before = Snapshot::local($store);
verify($before['usage'] === ['mappings' => 0, 'endpoints' => 0]
    && $before['maxMappings'] === 8 && $before['maxEndpoints'] === 8);
$lock = fopen('/var/run/external-nat.lock', 're');
verify(is_resource($lock));
$samples = [];
$failed = false;
$origin = hrtime(true);
$child = proc_open([PHP_BINARY, __DIR__ . '/device.php', 'create', 'static', '0', '8'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
verify(is_resource($child));
try {
    foreach ([1, 2] as $second) {
        $deadline = $origin + $second * 1000000000;
        while (($remaining = $deadline - hrtime(true)) > 0) {
            usleep(min(500000, (int)ceil($remaining / 1000)));
        }
        $start = hrtime(true);
        try {
            $data = Snapshot::local($store);
            $elapsed = hrtime(true) - $start;
            $sample = ['result' => 'ok', 'usage' => $data['usage']];
        } catch (\Throwable $error) {
            $elapsed = hrtime(true) - $start;
            // StateStore reports an open failure and lock contention with the same exception.
            $wouldBlock = 0;
            if (get_class($error) === \RuntimeException::class && $error->getMessage() === 'State operation unavailable'
                && !flock($lock, LOCK_SH | LOCK_NB, $wouldBlock) && $wouldBlock === 1) {
                $sample = ['result' => 'stateLockBusy'];
            } else {
                $failed = true;
                $sample = ['result' => 'otherError'];
            }
            flock($lock, LOCK_UN);
        }
        $samples[] = ['targetSec' => $second, 'offsetNs' => $start - $origin, 'elapsedNs' => $elapsed] + $sample;
    }
    $raw = stream_get_contents($pipes[1], 16384);
} finally {
    fclose($pipes[1]);
    $exit = proc_close($child);
    fclose($lock);
}
$finished = hrtime(true) - $origin;
verify($exit === 0 && is_string($raw), 'Create failed; verify inventory before cleanup');
$reply = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
$create = $reply['operations']['create'];
verify($reply['count'] === 8 && is_int($create['elapsedNs']) && is_int($create['replyNs']));
$start = hrtime(true);
$after = Snapshot::local($store);
$recoveryNs = hrtime(true) - $start;
verify($after['usage'] === ['mappings' => 8, 'endpoints' => 8] && $after['revision'] === $reply['revision']);
verify(!$failed, 'Unexpected snapshot failure; mappings retained for explicit cleanup');
echo json_encode(['samples' => $samples, 'createNs' => $create['elapsedNs'], 'replyNs' => $create['replyNs'],
    'waitCompleteNs' => $finished, 'recoveryNs' => $recoveryNs, 'usage' => $after['usage']],
    JSON_THROW_ON_ERROR), "\n";
