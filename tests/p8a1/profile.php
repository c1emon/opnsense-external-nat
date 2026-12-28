<?php
namespace Clemon\ExternalNat;

// Only aggregate labels and monotonic durations leave the test process.
final class Profile
{
    private static array $stack = [];
    private static array $totals = [];
    private static ?int $reply = null;
    private static ?int $start = null;
    public static array $results = [];

    public static function enter(string $key): void
    {
        if (self::$start !== null) {
            // dispatch spans the callback. The next lock acquisition and its children do not.
            self::$stack[] = [self::$reply === null ? $key : 'afterReply.' . $key, hrtime(true), 0];
        }
    }

    public static function leave(): void
    {
        if (self::$start === null) {
            return;
        }
        $end = hrtime(true);
        [$key, $start, $children] = array_pop(self::$stack);
        $ns = $end - $start;
        if (self::$stack) {
            self::$stack[array_key_last(self::$stack)][2] += $ns;
        }
        $row = self::$totals[$key] ?? ['calls' => 0, 'totalNs' => 0, 'selfNs' => 0, 'maxNs' => 0];
        ++$row['calls'];
        $row['totalNs'] += $ns;
        $row['selfNs'] += $ns - $children;
        $row['maxNs'] = max($row['maxNs'], $ns);
        self::$totals[$key] = $row;
    }

    public static function reply(): void
    {
        if (self::$start !== null) {
            self::$reply = hrtime(true) - self::$start;
        }
    }

    public static function run(string $name, callable $fn): mixed
    {
        if (isset(self::$results[$name]) || self::$start !== null) {
            throw new \LogicException('Duplicate or nested measurement');
        }
        self::$reply = null;
        self::$totals = [];
        self::$start = hrtime(true);
        try {
            $result = $fn();
        } finally {
            $elapsed = hrtime(true) - self::$start;
            self::$start = null;
        }
        if (self::$stack || array_sum(array_column(self::$totals, 'selfNs')) > $elapsed) {
            throw new \LogicException('Unbalanced trace');
        }
        self::$results[$name] = [
            'elapsedNs' => $elapsed, 'replyNs' => self::$reply, 'stages' => (object)self::$totals,
        ];
        return $result;
    }
}

function measure(string $name, callable $fn): mixed
{
    return Profile::run($name, $fn);
}

require __DIR__ . '/workload.php';
// Never emit a sample from a partially failed run.
echo json_encode([
    'mode' => getenv('P8A1_MODE'), 'scenario' => $scenario, 'inventory' => $inventory, 'batch' => $batch,
    'operations' => Profile::$results,
], JSON_THROW_ON_ERROR), "\n";
