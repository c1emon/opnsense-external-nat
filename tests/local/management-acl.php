<?php
// Route and privilege isolation. Authentication itself belongs to the appliance.
namespace OPNsense\Core;

class ACL
{
    public static array $paths = [];
    public static bool $readOnly = false;
    public function isPageAccessible($user, $path): bool { return in_array($path, self::$paths, true); }
    public function hasPrivilege($user, $key): bool { return self::$readOnly; }
}

namespace OPNsense\Base;

class ApiControllerBase
{
    public $request;
    public $response;
    public $status = 200;
    public function __construct(public string $path, public string $body = '{}')
    {
        $this->request = $this->response = $this;
    }
    public function getUserName() { return 'local'; }
    public function getURI() { return $this->path; }
    public function getHeader() { return 'application/json'; }
    public function getRawBody() { return $this->body; }
    public function isGet() { return $this->body === ''; }
    public function isPost() { return !$this->isGet(); }
    public function setHeader() {}
    public function setStatusCode($status) { $this->status = $status; }
}

namespace Clemon\ExternalNat;

use OPNsense\Core\ACL;

class MappingChannel
{
    public static int $calls = 0;
    public static function exchange($action, $raw)
    {
        self::$calls++;
        return ['test' => $action];
    }
    public static function request($action, $raw) { return self::exchange($action, $raw); }
}

require __DIR__ . '/../support/common.php';
$base = __DIR__ . '/../../net/external-nat/src/opnsense/mvc/app';
require "$base/library/Clemon/ExternalNat/autoload.php";
require "$base/controllers/Clemon/ExternalNat/Api/SettingsController.php";
require "$base/controllers/Clemon/ExternalNat/Api/MaintenanceController.php";
$acl = simplexml_load_file("$base/models/Clemon/ExternalNat/ACL/ACL.xml");
verify(count($acl->children()) === 6);
$paths = [];
foreach ($acl->children() as $key => $group) {
    foreach ($group->patterns->pattern as $path) {
        $path = '/' . $path;
        verify(!str_contains($path, '*') && !isset($paths[$path]));
        $paths[$path] = $key;
        verify(str_contains($path, '/v1/') === in_array($key, ['page-external-nat-read', 'page-external-nat-write'], true));
    }
}
$basePath = '/api/external_nat/';
$disable = $basePath . 'maintenance/disable';
verify(array_keys($paths, 'page-external-nat-emergency') === [$disable]);
ACL::$paths = [$disable];
$controller = new Api\MaintenanceController($disable);
verify($controller->disableAction()['test'] === 'disable');
$enable = new Api\MaintenanceController($basePath . 'maintenance/enable', '{"expectedRevision":"0"}');
verify($enable->enableAction()['error']['code'] === 'LocalDenied');
ACL::$paths = array_keys($paths, 'page-external-nat-write');
$settings = new Api\SettingsController($basePath . 'settings/commit');
verify($settings->commitAction()['error']['code'] === 'LocalDenied');
ACL::$paths = array_keys($paths, 'page-external-nat-policy');
ACL::$readOnly = true;
verify($settings->commitAction()['error']['code'] === 'LocalDenied');
ACL::$readOnly = false;
$settings->path .= '/';
verify($settings->commitAction()['error']['code'] === 'LocalDenied');
verify(MappingChannel::$calls === 1);
$settings = new Api\SettingsController($basePath . 'settings/commit', '');
$settings->commitAction();
verify($settings->status === 405);
$settings = new Api\SettingsController($basePath . 'settings/get', '');
verify($settings->getAction()['test'] === 'settings');
verify(MappingChannel::$calls === 2);

require "$base/controllers/Clemon/ExternalNat/Api/ManagementController.php";
$api = new Api\ManagementController($basePath . 'management/mappings');
verify($api->mappingsAction()['error']['code'] === 'LocalDenied');
ACL::$paths = array_keys($paths, 'page-external-nat-view');
ACL::$readOnly = true;
verify($api->mappingsAction()['test'] === 'mappings');
verify($api->verifyAction()['error']['code'] === 'LocalDenied');
$api->path = $basePath . 'management/verify';
verify($api->verifyAction()['test'] === 'verifyruntime');
$api->body = str_repeat(' ', ManagementRequest::LIMIT + 1);
$api->verifyAction();
verify($api->status === 413 && MappingChannel::$calls === 4);

// Every fixed management operation must be packaged under its exact configd name.
$configd = file_get_contents("$base/../../service/conf/actions.d/actions_external-nat.conf");
foreach (ManagementRequest::ACTIONS as $action) {
    verify(substr_count($configd, "[$action]\n") === 1);
    verify(str_contains($configd, "mapping.php $action\nparameters:%s\ntype:script\n"));
}

$status = new Api\ManagementController($basePath . 'management/status', '');
verify($status->statusAction()['test'] === 'status');
ACL::$paths = array_keys($paths, 'page-external-nat-read');
verify($status->statusAction()['error']['code'] === 'LocalDenied');

$retry = new Api\MaintenanceController($basePath . 'maintenance/retry');
foreach (['read','write','emergency','view','policy'] as $key) {
    ACL::$paths = array_keys($paths, 'page-external-nat-' . $key);
    ACL::$readOnly = false;
    verify($retry->retryAction()['error']['code'] === 'LocalDenied');
}
ACL::$paths = array_keys($paths, 'page-external-nat-operations');
ACL::$readOnly = true;
verify($retry->retryAction()['error']['code'] === 'LocalDenied');
ACL::$readOnly = false;
verify($retry->retryAction()['test'] === 'retry');
verify($controller->disableAction()['error']['code'] === 'LocalDenied');
verify($enable->enableAction()['test'] === 'enable');
