<?php
namespace Clemon\ExternalNat;

// In-memory device boundary. Exercise real request, policy, SQLite and service code.
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

class InterfaceFacts
{
    public static array $addresses = ['10.40.0.2', '10.40.0.3'];
    public static bool $failBinding = false;
    public static string $device = 'vtnet2';
    public static string $link = 'Up';

    public static function binding(string $path, string $name): array
    {
        if (self::$failBinding) {
            self::$failBinding = false;
            throw new \RuntimeException('Pending assignment');
        }
        return ['device' => self::$device];
    }

    public static function current(string $name): array
    {
        if (self::$link === 'Unknown') {
            throw new \RuntimeException('Simulated outage');
        }
        return ['device' => self::$device, 'link' => self::$link,
            'addresses' => self::$link === 'Up' ? self::$addresses : [], 'observedAt' => gmdate('c')];
    }
}

class RuntimeReader
{
    public static int $failOn = 0;
    public static bool $readable = true;
    public static array $local = ['192.168.1.1'];

    public static function localAddresses(): array
    {
        if (!self::$readable || (self::$failOn && --self::$failOn === 0)) {
            throw new \RuntimeException('No local facts');
        }
        return array_merge(self::$local, InterfaceFacts::$addresses);
    }
}

class StaticAnchor
{
    public static array $live = [];
    public static array $nat = [];
    public static ?array $natAfterLoad = null;
    public static int $writes = 0;
    public static int $failLoads = 0;
    public static array $partialOnFailure = [];
    public static bool $disabled = false;
    public static bool $disableAfterLoad = false;
    public static bool $disabledOnce = false;
    public static $onRead;
    public static $beforeLoad;
    public static $afterLoad;
    public static bool $foreign = false;
    public static array $foreignRules = [];
    public static int $missingHooksAt = 0;
    public static bool $preflightFailure = false;
    public static array $partial = [];
    public static array $modified = [];
    public static int $modifyAt = 0;
    public static array $lateRules = [];
    public static bool $readable = true;

    /** Freeze the simulated pfctl output on load, independently of later declarations. */
    private static function pair(array $row): array
    {
        $item = $row['entry'];
        $tag = 'sim_' . $row['endpointVersion'];
        $match = "on {$row['device']} inet proto tcp from any to";
        $rdr = "rdr $match {$item['externalAddress']} port = {$item['externalPort']} tag $tag"
            . " -> {$item['targetAddress']} port {$item['targetPort']}";
        $pass = "pass in quick $match {$item['targetAddress']} port = {$item['targetPort']}"
            . " flags S/SA keep state label \"$tag\" tagged $tag";
        return ['endpointVersion' => $row['endpointVersion'], 'rdrRules' => [$rdr], 'filterRules' => [$pass]];
    }

    public static function read(array $records, bool $cleanup = false): array
    {
        if (self::$onRead) {
            (self::$onRead)();
        }
        if (self::$modifyAt && --self::$modifyAt === 0) {
            self::$modified = self::$lateRules;
        }
        if (self::$disabled || self::$disabledOnce) {
            self::$disabledOnce = false;
            throw new PfUnavailable();
        }
        if (!self::$readable) {
            throw new \RuntimeException('PF unavailable');
        }
        $hooks = !self::$missingHooksAt || --self::$missingHooksAt !== 0;
        if (!$hooks && !$cleanup) {
            throw new PfUnavailable('Unverified hooks');
        }
        $live = $reports = [];
        $complete = true;
        foreach ($records as $key => $row) {
            if ($row['endpointVersion'] === null) {
                continue;
            }
            $entry = $row['entry'];
            if (isset(self::$partial[$key])) {
                $reports[$key] = ['conflict' => 'Clear', 'reasons' => [], 'anchorRisk' => false,
                    'runtime' => ['result' => 'Missing', 'checkedAt' => gmdate('c'), 'rules' => [['kind' => self::$partial[$key]]]]];
                continue;
            }
            if (isset(self::$modified[$key])) {
                $reports[$key] = ['conflict' => 'Clear', 'reasons' => [],
                    'runtime' => ['result' => 'Different', 'checkedAt' => gmdate('c'), 'rules' => self::$modified[$key]]];
                continue;
            }
            $pair = self::$live[$key] ?? null;
            if (($pair['endpointVersion'] ?? null) !== $row['endpointVersion']) {
                $pair = ['rdrRules' => [], 'filterRules' => []];
            }
            // As in StaticAnchor::read, cleanup compares the child rules independently of missing hooks.
            $reports[$key] = PfObservation::compare(
                $pair + ['hooks' => true, 'children' => [], 'nat' => self::$nat],
                $row['device'], $entry['externalAddress'], $entry['externalPort'],
                $entry['targetAddress'], $entry['targetPort'], 'sim_' . $row['endpointVersion']
            );
            if ($reports[$key]['runtime']['result'] === 'Match') {
                $live[$key] = $row;
            } elseif ($reports[$key]['runtime']['result'] === 'Unknown') {
                $complete = false;
            }
        }
        return compact('live', 'reports') + ['hooks' => $hooks,
            'complete' => $complete && !self::$foreign, 'removable' => $complete && $hooks && self::$foreign,
            'foreign' => self::$foreignRules, 'nat' => self::$nat];
    }

    public static function load(array $records, $lock, ?bool &$executed = null, ?callable $stop = null): void
    {
        if (self::$preflightFailure) {
            $executed = false;
            throw new \RuntimeException('Preflight unavailable');
        }
        if (self::$beforeLoad) {
            (self::$beforeLoad)();
            self::$beforeLoad = null;
        }
        if ($stop && $stop()) {
            throw new \RuntimeException('Disable pending');
        }
        $executed = true;
        verify(is_resource($lock));
        self::$writes++;
        self::$disabledOnce = self::$disableAfterLoad;
        self::$disableAfterLoad = false;
        if (self::$failLoads > 0) {
            --self::$failLoads;
            self::$partial = self::$partialOnFailure;
            throw new \RuntimeException('Simulated load failure');
        }
        self::$partial = [];
        self::$modified = [];
        if (self::$natAfterLoad !== null) {
            self::$nat = self::$natAfterLoad;
            self::$natAfterLoad = null;
        }
        self::$live = array_map(self::pair(...), $records);
        if (self::$afterLoad) {
            (self::$afterLoad)();
            self::$afterLoad = null;
        }
    }
}

$dir = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$store = new StateStore($dir, $dir . '.lock');
$store->initialize();
$store->enableAnchors('0');
$service = new MappingService($store);
configure($store, $service, ['maxMappings' => 4, 'maxEndpoints' => 4, 'rules' => [rule()]]);
register_shutdown_function(static function () use ($dir) {
    if (file_exists($dir . '.lock.hint')) {
        unlink($dir . '.lock.hint');
    }
    unlink($dir . '/state.sqlite');
    rmdir($dir);
    unlink($dir . '.lock');
});
