<?php
namespace Clemon\ExternalNat;

// In-memory device boundary. Exercise real request, policy, SQLite and service code.
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

// Supply only product files. Keep the packaged qualification matrix unless a test overrides it.
if (!function_exists(__NAMESPACE__ . '\\file_get_contents')) {
    final class SimulatedBuild
    {
        public static string $platform = '26.7';
        public static string $plugin = VerifiedBuild::FULL_VERSION;
        public static string $architecture = 'amd64';
        public static bool $readable = true;
        public static int $samples = 0;
        public static int $readableThrough = PHP_INT_MAX;
    }

    function file_get_contents(string $filename, ...$args): string|false
    {
        if (!in_array($filename, ['/usr/local/opnsense/version/core', '/usr/local/opnsense/version/external-nat'], true)) {
            return \file_get_contents($filename, ...$args);
        }
        $core = basename($filename) === 'core';
        if ($core && ++SimulatedBuild::$samples > SimulatedBuild::$readableThrough) {
            return false;
        }
        return !SimulatedBuild::$readable ? false : json_encode([
            'product_version' => $core ? SimulatedBuild::$platform : SimulatedBuild::$plugin,
            'product_id' => $core ? 'opnsense' : 'os-external-nat', 'product_arch' => SimulatedBuild::$architecture,
        ], JSON_THROW_ON_ERROR);
    }
}

class InterfaceFacts
{
    use InterfaceSample;

    public static array $addresses = ['10.40.0.2', '10.40.0.3'];
    public static ?array $addresses6 = null;
    public static ?bool $ipv6Enabled = true;
    public static bool $failBinding = false;
    public static string $device = 'vtnet2';
    public static string $link = 'Up';
    public static int $monotonic = 1000;
    public static string $boot = 'boot1';
    public static string $instance = 'instance1';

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
        $ppp = str_starts_with(self::$device, 'pppoe');
        $binding = ['device' => self::$device, 'IPv4' => $ppp ? 'pppoe' : 'dhcp',
            'IPv6' => $ppp ? 'pppoev6' : 'fd40::1'];
        $flags = array_fill_keys(['temporary', 'deprecated', 'tentative', 'duplicated', 'detached', 'anycast'], false);
        $sample = [
            'carrier' => $ppp ? 'PPPoE' : 'Ethernet', 'index' => 10,
            'instance' => $ppp && self::$link === 'Down' ? 'down' : self::$instance,
            'boot' => self::$boot, 'link' => self::$link, 'ipv6Enabled' => self::$ipv6Enabled, 'pppIPv6' => $ppp,
            'monotonic' => self::$monotonic, 'now' => intdiv(self::$monotonic, 1000), 'observed' => time(),
            'IPv4' => array_map(static fn($ip) => ['address' => $ip, 'prefixLength' => 24], self::$addresses),
            'IPv6' => self::$addresses6 === null ? null : array_map(static fn($ip) => [
                'address' => $ip, 'prefixLength' => 64, 'flags' => $flags, 'preferredUntil' => -1, 'validUntil' => -1,
            ], self::$addresses6),
        ];
        return self::collect(static fn() => $binding,
            static fn() => str_repeat(json_encode($sample, JSON_THROW_ON_ERROR) . "\n", 2));
    }
}

class RuntimeReader
{
    public static $onLocalRead;
    public static int $failOn = 0;
    public static bool $readable = true;
    public static array $local = ['192.168.1.1'];

    public static function mountAbsent(): bool
    {
        return false; // The simulated gateway starts registered and mounted.
    }

    public static function localAddresses(): array
    {
        if (self::$onLocalRead) {
            (self::$onLocalRead)();
        }
        if (!self::$readable || (self::$failOn && --self::$failOn === 0)) {
            throw new \RuntimeException('No local facts');
        }
        return array_merge(self::$local, InterfaceFacts::$addresses, InterfaceFacts::$addresses6 ?? []);
    }
}

class StaticAnchor
{
    use StaticAnchorRules;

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
        $tag = self::tag($row);
        $protocol = strtolower($item['protocol']);
        $flags = $protocol === 'tcp' ? ' flags S/SA' : '';
        $family = $item['family'] === 'IPv6' ? 'inet6' : 'inet';
        $match = "on {$row['device']} $family proto $protocol from any to";
        if ($item['mode'] === 'Firewall') {
            $pass = "pass in quick $match {$item['targetAddress']} port = {$item['targetPort']}"
                . "$flags keep state label \"$tag\"";
            return ['endpointVersion' => $row['endpointVersion'], 'rdrRules' => [], 'filterRules' => [$pass]];
        }
        $rdr = "rdr $match {$item['externalAddress']} port = {$item['externalPort']} tag $tag"
            . " -> {$item['targetAddress']} port {$item['targetPort']}";
        $pass = "pass in quick $match {$item['targetAddress']} port = {$item['targetPort']}"
            . "$flags keep state label \"$tag\" tagged $tag";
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
        // Compare the whole child inventory, including rules with no current owner.
        $sets = ['stable' => true, 'hooks' => true, 'children' => [], 'nat' => self::$nat,
            'rdrRules' => [], 'filterRules' => []];
        foreach (self::$live as $key => $pair) {
            if (!isset(self::$partial[$key]) && !isset(self::$modified[$key])) {
                array_push($sets['rdrRules'], ...$pair['rdrRules']);
                array_push($sets['filterRules'], ...$pair['filterRules']);
            }
        }
        $pf = self::reconcile($records, $sets);
        // Explicit fault injections supply parsed evidence instead of pfctl output.
        foreach ($records as $key => $row) {
            if ($row['endpointVersion'] === null) {
                continue;
            }
            if (isset(self::$partial[$key])) {
                $pf['reports'][$key] = ['conflict' => 'Clear', 'reasons' => [], 'anchorRisk' => false,
                    'runtime' => ['result' => 'Missing', 'checkedAt' => gmdate('c'), 'rules' => [['kind' => self::$partial[$key], 'protocol' => $row['entry']['protocol']]]]];
            } elseif (isset(self::$modified[$key])) {
                $pf['reports'][$key] = ['conflict' => 'Clear', 'reasons' => [],
                    'runtime' => ['result' => 'Different', 'checkedAt' => gmdate('c'), 'rules' => self::$modified[$key]]];
            }
        }
        $pf['removable'] = $hooks && ($pf['removable'] || ($pf['complete'] && self::$foreign));
        $pf['complete'] = $pf['complete'] && !self::$foreign;
        $pf['foreign'] = array_merge($pf['foreign'], self::$foreignRules);
        return $pf + ['hooks' => $hooks, 'detached' => !$hooks && PfObservation::bothHooksAbsent($sets + ['filter' => []]),
            'nat' => self::$nat];
    }

    public static function load(array $records, $lock, ?bool &$executed = null, ?callable $stop = null, $filterLock = null): void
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
$store = simulatedStore($dir);
$store->initialize();
$store->enableAnchors('0');
$service = new MappingService($store);
configure($store, $service, ['maxMappings' => 4, 'maxEndpoints' => 4, 'rules' => [rule()]]);
register_shutdown_function(static function () use ($dir) {
    if (file_exists($dir . '.lock.stability')) {
        unlink($dir . '.lock.stability');
    }
    if (file_exists($dir . '.lock.hint')) {
        unlink($dir . '.lock.hint');
    }
    unlink($dir . '/state.sqlite');
    rmdir($dir);
    unlink($dir . '.lock');
});
