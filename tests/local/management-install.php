<?php
namespace Clemon\ExternalNat;

require __DIR__ . '/../support/common.php';
require_once __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app/library/Clemon/ExternalNat/autoload.php';

class RuntimeReader
{
    public static bool $free = false;
    public static bool $mounted = true;
    public static bool $neighbors = false;
    public static string $children = '';
    public static function nameAvailable(): bool
    {
        return self::$free;
    }

    public static function pf(): array
    {
        return ['nat' => "rdr-anchor \"external-nat\" all\n" . (self::$neighbors ? "rdr-anchor \"peer\" all\n" : ''),
            'filter' => (self::$mounted ? "anchor \"external-nat\" all\n" : '')
                . (self::$neighbors ? "anchor \"peer\" all\nanchor \"second/*\" all\n" : ''),
            'rdrRules' => '', 'filterRules' => '', 'children' => self::$children];
    }
}

class NativeReload
{
    public static int $calls = 0;
    public static function run(): bool
    {
        global $store;
        // Core must be able to reenter the plugin without a held operation lock.
        $store->firewallLocked(static fn() => []);
        ++self::$calls;
        return false;
    }
}

$dir = sys_get_temp_dir() . '/enat-' . bin2hex(random_bytes(8));
$store = simulatedStore($dir);
$manage = new ManagementService($store);
rejects(fn() => $manage->execute('settings', ''));
rejects(fn() => $manage->execute('initialize', '{}'));
verify(!file_exists($dir));
$init = $manage->execute('initialize', '{"confirmNew":true}');
verify(!$init['registerAnchors'] && $init['configuration']['revision'] === '0'
    && $init['configuration']['stabilitySeconds'] === 60 && $init['configuration']['inspectionMinutes'] === 1);
rejects(fn() => $manage->execute('initialize', '{"confirmNew":true}'));
rejects(fn() => $manage->execute('reload', '{"revision":"0","confirmGlobal":true}'));
$register = fn() => ManagementRequest::execute($store, 'register', '{"revision":"0"}');
verify($register()['error'] === ['status' => 409, 'code' => 'AnchorOccupied']);
verify($manage->execute('verifyAnchors', '{}')['nameAvailable'] === false);
RuntimeReader::$free = true;
verify($manage->execute('verifyAnchors', '{}')['nameAvailable'] === true);
$store->locked(static fn($lock) => [fwrite($lock, "\0")]);
verify($register()['error'] === ['status' => 409, 'code' => 'GatewayProtected']);
$store->locked(static fn($lock) => [ftruncate($lock, 0)]);
$registered = $manage->execute('register', '{"revision":"0"}');
verify($registered === ['revision' => '1', 'registerAnchors' => true]);
verify($register()['error'] === ['status' => 409, 'code' => 'StaleRevision']);
RuntimeReader::$free = false;
verify($manage->execute('register', '{"revision":"1"}') === $registered);
foreach (['{"revision":"1"}', '{"revision":"0","confirmGlobal":true}', '{"revision":"1","confirmGlobal":true,"extra":1}'] as $invalid) {
    rejects(fn() => $manage->execute('reload', $invalid));
}
$reload = fn() => $manage->execute('reload', '{"revision":"1","confirmGlobal":true}');
$check = $manage->execute('verifyAnchors', '{}');
verify($check['anchors'] === 'Verified' && $check['independentCalls'] === ['rdr' => 0, 'filter' => 0]);
RuntimeReader::$neighbors = true;
$check = $manage->execute('verifyAnchors', '{}');
verify($check['anchors'] === 'Verified' && $check['independentCalls'] === ['rdr' => 1, 'filter' => 2]);
$requestReload = fn() => ManagementRequest::execute($store, 'reload', '{"revision":"1","confirmGlobal":true}');
verify($requestReload()['error'] === ['status' => 409, 'code' => 'AlreadyMounted']);
RuntimeReader::$mounted = false;
$check = $manage->execute('verifyAnchors', '{}');
verify($check['anchors'] === 'Mismatch' && $check['independentCalls'] === null);
RuntimeReader::$children = "nested\n";
verify($manage->execute('verifyAnchors', '{}')['anchors'] === 'Unknown');
verify($requestReload()['error'] === ['status' => 409, 'code' => 'MountUnconfirmed']);
verify(NativeReload::$calls === 0);
RuntimeReader::$children = '';
verify(!$reload()['reloadConfirmed'] && NativeReload::$calls === 1);
// The first call may have repaired PF even if confirmation was lost.
RuntimeReader::$mounted = true;
rejects($reload);
verify(NativeReload::$calls === 1);
RuntimeReader::$mounted = false;
verify($store->requestDisable());
verify($manage->execute('verifyAnchors', '{}')['protected']);
rejects($reload);
verify(NativeReload::$calls === 1);
